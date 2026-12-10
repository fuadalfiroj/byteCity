<?php
declare(strict_types=1);

namespace NightWatch\Engine;

use NightWatch\Http\Response;
use NightWatch\Support\TimeUtil;
use NightWatch\Validation\EventValidator;
use PDO;
use stdClass;

/**
 * Executes Problem Statement §10 bank mechanics (Steps 1-7, holds, analyst verdicts, freezes).
 */
final class BankPipeline
{
    public function __construct(
        private readonly RuleEvaluator $evaluator = new RuleEvaluator()
    ) {
    }

    /**
     * Execute money event (money-in or money-out) inside an active transaction holding session lock.
     *
     * @param array<string, mixed> $sessionRow
     * @param array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int} $meta
     * @return array{status: int, body: string, inbox_status: string}
     */
    public function processMoneyEvent(PDO $pdo, array $sessionRow, stdClass $event, array $meta): array
    {
        $sessionId = $meta['session_id'];
        $seq = $meta['seq'];
        $type = $meta['type'];
        $accountId = (string)$event->account_id;
        $amount = (int)$event->amount;

        // Lock source account row
        $acctStmt = $pdo->prepare('SELECT * FROM accounts WHERE session_id = ? AND account_id = ? FOR UPDATE');
        $acctStmt->execute([$sessionId, $accountId]);
        $account = $acctStmt->fetch();
        if (!is_array($account)) {
            throw new \RuntimeException('Missing account row after validation');
        }

        $availBefore = (int)$account['available_balance'];
        $isFrozen = (int)$account['is_frozen'] === 1;

        // Step 1: Money coming in (SALARY_CREDIT, REMITTANCE_IN)
        if (in_array($type, EventValidator::MONEY_IN_TYPES, true)) {
            $newBalance = $availBefore + $amount;
            $upd = $pdo->prepare('UPDATE accounts SET available_balance = ? WHERE session_id = ? AND account_id = ?');
            $upd->execute([$newBalance, $sessionId, $accountId]);

            $payload = [
                'decision' => 'APPROVE',
                'reason_codes' => ['NONE'],
                'matched_rules' => [],
                'actions' => [],
                'balance_after' => $newBalance,
                'explanation' => sprintf('APPROVE incoming %s of %d Taka credited to %s.', $type, $amount, $accountId),
            ];
            return ['status' => 200, 'body' => Response::encode($payload), 'inbox_status' => 'DONE'];
        }

        // Step 2: Frozen account
        if ($isFrozen) {
            $payload = [
                'decision' => 'DECLINE',
                'reason_codes' => ['ACCOUNT_FROZEN'],
                'matched_rules' => [],
                'actions' => [],
                'balance_after' => $availBefore,
                'explanation' => sprintf('DECLINE %s of %d Taka: account %s is frozen (ACCOUNT_FROZEN).', $type, $amount, $accountId),
            ];
            return ['status' => 200, 'body' => Response::encode($payload), 'inbox_status' => 'DONE'];
        }

        // Step 3: Funds check
        if ($availBefore < $amount) {
            $payload = [
                'decision' => 'DECLINE',
                'reason_codes' => ['INSUFFICIENT_FUNDS'],
                'matched_rules' => [],
                'actions' => [],
                'balance_after' => $availBefore,
                'explanation' => sprintf(
                    'DECLINE %s of %d Taka: available balance %d is insufficient (INSUFFICIENT_FUNDS).',
                    $type,
                    $amount,
                    $availBefore
                ),
            ];
            return ['status' => 200, 'body' => Response::encode($payload), 'inbox_status' => 'DONE'];
        }

        // Step 4: Rule engine
        $compiledRules = json_decode((string)$sessionRow['compiled_rules_json'], true);
        $ruleset = [
            'version' => (string)($sessionRow['active_ruleset_version'] ?? 'default'),
            'default' => [
                'decision' => (string)$sessionRow['default_decision'],
                'reason' => (string)$sessionRow['default_reason'],
            ],
            'rules' => is_array($compiledRules) ? $compiledRules : [],
        ];

        $fc = new FeatureComputer($pdo, $sessionId, $seq, $meta['ts_sec'], $event, $availBefore);
        $eval = $this->evaluator->evaluate($ruleset, $fc);

        $decision = $eval['decision'];
        $reasonCodes = $eval['reason_codes'];
        $matchedRules = $eval['matched_rules'];
        $freezeTriggered = $eval['freeze'];
        $facts = $eval['facts'];

        // Step 5: Hold capacity check (Dhaka clock hour)
        if ($decision === 'HOLD') {
            $hourBucket = TimeUtil::dhakaHourBucket((string)$event->ts);
            $capLimit = (int)$sessionRow['hold_capacity_per_hour'];

            $capStmt = $pdo->prepare('SELECT holds_used FROM hold_hour_usage WHERE session_id = ? AND dhaka_hour = ? FOR UPDATE');
            $capStmt->execute([$sessionId, $hourBucket]);
            $holdsUsed = $capStmt->fetchColumn();
            $usedInt = $holdsUsed === false ? 0 : (int)$holdsUsed;

            if ($usedInt >= $capLimit) {
                $decision = 'APPROVE';
                $reasonCodes = ['HOLD_CAPACITY_EXCEEDED'];
            } else {
                if ($holdsUsed === false) {
                    $insCap = $pdo->prepare('INSERT INTO hold_hour_usage (session_id, dhaka_hour, holds_used) VALUES (?, ?, 1)');
                    $insCap->execute([$sessionId, $hourBucket]);
                } else {
                    $updCap = $pdo->prepare('UPDATE hold_hour_usage SET holds_used = holds_used + 1 WHERE session_id = ? AND dhaka_hour = ?');
                    $updCap->execute([$sessionId, $hourBucket]);
                }
            }
        }

        // Step 6: Freeze action
        $actions = [];
        if ($decision === 'DECLINE' && $freezeTriggered) {
            $actions[] = ['type' => 'FREEZE', 'account_id' => $accountId];
            $freezeStmt = $pdo->prepare('UPDATE accounts SET is_frozen = 1 WHERE session_id = ? AND account_id = ?');
            $freezeStmt->execute([$sessionId, $accountId]);
        }

        // Step 7: Apply money effect
        $balanceAfter = $availBefore;
        if ($decision === 'APPROVE') {
            $balanceAfter = $availBefore - $amount;
            $updSrc = $pdo->prepare('UPDATE accounts SET available_balance = ? WHERE session_id = ? AND account_id = ?');
            $updSrc->execute([$balanceAfter, $sessionId, $accountId]);

            if ($type === 'TRANSFER' && $event->rail === 'INTERNAL') {
                $targetId = (string)$event->counterparty->account_id;
                $creditTarget = $pdo->prepare('UPDATE accounts SET available_balance = available_balance + ? WHERE session_id = ? AND account_id = ?');
                $creditTarget->execute([$amount, $sessionId, $targetId]);
            }
        } elseif ($decision === 'HOLD') {
            $balanceAfter = $availBefore - $amount;
            $updSrc = $pdo->prepare(
                'UPDATE accounts SET available_balance = ?, held_balance = held_balance + ? WHERE session_id = ? AND account_id = ?'
            );
            $updSrc->execute([$balanceAfter, $amount, $sessionId, $accountId]);

            $isInternal = ($type === 'TRANSFER' && $event->rail === 'INTERNAL') ? 1 : 0;
            $targetId = $isInternal === 1 ? (string)$event->counterparty->account_id : null;
            $insHold = $pdo->prepare(
                "INSERT INTO holds (session_id, event_seq, account_id, amount, is_internal_transfer, target_account_id, status) " .
                "VALUES (?, ?, ?, ?, ?, ?, 'OPEN')"
            );
            $insHold->execute([$sessionId, $seq, $accountId, $amount, $isInternal, $targetId]);
        }

        $explanation = $this->buildExplanation($decision, $matchedRules, $reasonCodes, $facts, $actions);

        $payload = [
            'decision' => $decision,
            'reason_codes' => $reasonCodes,
            'matched_rules' => $matchedRules,
            'actions' => $actions,
            'balance_after' => $balanceAfter,
            'facts' => (object)$facts,
            'explanation' => $explanation,
        ];

        return ['status' => 200, 'body' => Response::encode($payload), 'inbox_status' => 'DONE'];
    }

    /**
     * Execute ANALYST_VERDICT side effects inside active session transaction.
     */
    public function processAnalystVerdict(PDO $pdo, string $sessionId, int $currentSeq, stdClass $event): void
    {
        $refSeq = (int)$event->ref_seq;
        $verdict = (string)$event->verdict;

        if ($refSeq >= $currentSeq) {
            return;
        }

        // Check referenced earlier processed event
        $histStmt = $pdo->prepare(
            'SELECT event_type, counterparty_account_id FROM event_history WHERE session_id = ? AND seq = ?'
        );
        $histStmt->execute([$sessionId, $refSeq]);
        $hist = $histStmt->fetch();

        if (!is_array($hist)) {
            // Never processed or given up
            return;
        }

        // FRAUD verdict on a TRANSFER always marks its payee as confirmed_fraud regardless of original decision
        if ($verdict === 'FRAUD' && $hist['event_type'] === 'TRANSFER' && is_string($hist['counterparty_account_id'])) {
            $insFraud = $pdo->prepare(
                'INSERT IGNORE INTO confirmed_fraud_payees (session_id, payee_account_id) VALUES (?, ?)'
            );
            $insFraud->execute([$sessionId, $hist['counterparty_account_id']]);
        }

        // Resolve OPEN hold if applicable
        $holdStmt = $pdo->prepare('SELECT * FROM holds WHERE session_id = ? AND event_seq = ? FOR UPDATE');
        $holdStmt->execute([$sessionId, $refSeq]);
        $hold = $holdStmt->fetch();

        if (!is_array($hold) || $hold['status'] !== 'OPEN') {
            return;
        }

        $holdAmount = (int)$hold['amount'];
        $accountId = (string)$hold['account_id'];

        if ($verdict === 'FRAUD') {
            $updHold = $pdo->prepare("UPDATE holds SET status = 'RELEASED_FRAUD' WHERE session_id = ? AND event_seq = ?");
            $updHold->execute([$sessionId, $refSeq]);

            $updAcct = $pdo->prepare(
                'UPDATE accounts SET available_balance = available_balance + ?, held_balance = held_balance - ? WHERE session_id = ? AND account_id = ?'
            );
            $updAcct->execute([$holdAmount, $holdAmount, $sessionId, $accountId]);
        } else {
            // LEGIT: capture held funds and credit receiver if INTERNAL transfer
            $updHold = $pdo->prepare("UPDATE holds SET status = 'CAPTURED_LEGIT' WHERE session_id = ? AND event_seq = ?");
            $updHold->execute([$sessionId, $refSeq]);

            $updAcct = $pdo->prepare(
                'UPDATE accounts SET held_balance = held_balance - ? WHERE session_id = ? AND account_id = ?'
            );
            $updAcct->execute([$holdAmount, $sessionId, $accountId]);

            if ((int)$hold['is_internal_transfer'] === 1 && is_string($hold['target_account_id'])) {
                $creditTarget = $pdo->prepare(
                    'UPDATE accounts SET available_balance = available_balance + ? WHERE session_id = ? AND account_id = ?'
                );
                $creditTarget->execute([$holdAmount, $sessionId, $hold['target_account_id']]);
            }
        }
    }

    /**
     * @param array<int, string> $matchedRules
     * @param array<int, string> $reasonCodes
     * @param array<string, mixed> $facts
     * @param array<int, array<string, string>> $actions
     */
    private function buildExplanation(
        string $decision,
        array $matchedRules,
        array $reasonCodes,
        array $facts,
        array $actions
    ): string {
        $rulePart = $matchedRules !== [] ? ('by ' . implode(', ', $matchedRules)) : 'by default ruleset policy';
        $reasonPart = '(' . implode(', ', $reasonCodes) . ')';
        $actionPart = $actions !== [] ? '; account frozen' : '';

        $factParts = [];
        foreach ($facts as $k => $v) {
            $factParts[] = $k . '=' . ($v === null ? 'null' : (is_bool($v) ? ($v ? 'true' : 'false') : (string)$v));
        }
        $factsStr = $factParts !== [] ? '; facts: ' . implode(', ', $factParts) : '';

        return "{$decision} {$rulePart} {$reasonPart}{$actionPart}{$factsStr}.";
    }
}
