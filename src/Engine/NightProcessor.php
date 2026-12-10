<?php
declare(strict_types=1);

namespace NightWatch\Engine;

use NightWatch\Compiler\CompilationFailedException;
use NightWatch\Compiler\RuleCompiler;
use NightWatch\Http\Response;
use NightWatch\Support\TimeUtil;
use NightWatch\Validation\EventValidator;
use PDO;
use stdClass;

/**
 * Coordinates session creation, rules updates, event history persistence, and decision pipeline execution.
 */
final class NightProcessor
{
    public function __construct(
        private readonly RuleCompiler $compiler,
        private readonly BankPipeline $pipeline = new BankPipeline()
    ) {
    }

    /**
     * Handle seq = 1 SESSION_START inside an active DB transaction.
     *
     * @param array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int} $meta
     * @return array{status: int, body: string, inbox_status: string}
     */
    public function createSessionInTx(PDO $pdo, stdClass $event, array $meta): array
    {
        $sessionId = $meta['session_id'];
        $cfg = $event->config;

        $nightStartTs = TimeUtil::parseDhakaTimestamp((string)$cfg->night_start);
        $nightEndTs = TimeUtil::parseDhakaTimestamp((string)$cfg->night_end);
        $defaultDecision = (string)$cfg->rules->default->decision;
        $defaultReason = (string)$cfg->rules->default->reason;

        $compiledRulesJson = '[]';
        $rulesetVersion = (string)$cfg->rules->version;
        $compileFailed = false;

        try {
            $compiled = $this->compiler->compileRuleset($cfg->rules, $pdo);
            $compiledRulesJson = json_encode($compiled['rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        } catch (CompilationFailedException) {
            // Rule Language §1.8: session still exists with config and accounts, but NO rules
            $compileFailed = true;
        }

        $insSess = $pdo->prepare(
            'INSERT INTO sessions ' .
            '(session_id, night_start_ts, night_end_ts, hold_capacity_per_hour, gap_timeout_ms, next_seq, ' .
            'active_ruleset_version, default_decision, default_reason, compiled_rules_json, ended) ' .
            'VALUES (?, ?, ?, ?, ?, 2, ?, ?, ?, ?, 0)'
        );
        $insSess->execute([
            $sessionId,
            $nightStartTs,
            $nightEndTs,
            (int)$cfg->hold_capacity_per_hour,
            (int)$cfg->gap_timeout_ms,
            $rulesetVersion,
            $defaultDecision,
            $defaultReason,
            $compiledRulesJson,
        ]);

        $insAcct = $pdo->prepare(
            'INSERT INTO accounts (session_id, account_id, customer_id, available_balance, held_balance, is_frozen) ' .
            'VALUES (?, ?, ?, ?, 0, 0)'
        );
        foreach ($cfg->accounts as $acct) {
            $insAcct->execute([
                $sessionId,
                (string)$acct->account_id,
                (string)$acct->customer_id,
                (int)$acct->balance,
            ]);
        }

        $this->recordHistory($pdo, $sessionId, 1, 'SESSION_START', $meta['ts_sec'], $event);

        if ($compileFailed) {
            return [
                'status' => 422,
                'body' => '{"error":"COMPILATION_FAILED"}',
                'inbox_status' => 'COMPILATION_FAILED',
            ];
        }

        return [
            'status' => 200,
            'body' => Response::ackJson(),
            'inbox_status' => 'DONE',
        ];
    }

    /**
     * Process seq >= 2 in exact seq order inside active transaction holding session row lock.
     *
     * @param array<string, mixed> $sessionRow
     * @param array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int} $meta
     * @return array{status: int, body: string, inbox_status: string}
     */
    public function processEventInTx(PDO $pdo, array $sessionRow, stdClass $event, array $meta): array
    {
        $sessionId = $meta['session_id'];
        $seq = $meta['seq'];
        $type = $meta['type'];

        if (in_array($type, EventValidator::MONEY_TYPES, true)) {
            $res = $this->pipeline->processMoneyEvent($pdo, $sessionRow, $event, $meta);
            $this->recordHistory($pdo, $sessionId, $seq, $type, $meta['ts_sec'], $event);
            return $res;
        }

        if ($type === 'RULES_UPDATE') {
            try {
                $compiled = $this->compiler->compileRuleset($event->rules, $pdo);
                $upd = $pdo->prepare(
                    'UPDATE sessions SET active_ruleset_version = ?, default_decision = ?, default_reason = ?, compiled_rules_json = ? ' .
                    'WHERE session_id = ?'
                );
                $upd->execute([
                    $compiled['version'],
                    $compiled['default']['decision'],
                    $compiled['default']['reason'],
                    json_encode($compiled['rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
                    $sessionId,
                ]);
                $this->recordHistory($pdo, $sessionId, $seq, $type, $meta['ts_sec'], $event);
                return ['status' => 200, 'body' => Response::ackJson(), 'inbox_status' => 'DONE'];
            } catch (CompilationFailedException) {
                // Rule Language §1.8: previous ruleset stays in force, event still takes seq's turn
                $this->recordHistory($pdo, $sessionId, $seq, $type, $meta['ts_sec'], $event);
                return ['status' => 422, 'body' => '{"error":"COMPILATION_FAILED"}', 'inbox_status' => 'COMPILATION_FAILED'];
            }
        }

        if ($type === 'ANALYST_VERDICT') {
            $this->pipeline->processAnalystVerdict($pdo, $sessionId, $seq, $event);
            $this->recordHistory($pdo, $sessionId, $seq, $type, $meta['ts_sec'], $event);
            return ['status' => 200, 'body' => Response::ackJson(), 'inbox_status' => 'DONE'];
        }

        if ($type === 'SESSION_END') {
            $upd = $pdo->prepare('UPDATE sessions SET ended = 1 WHERE session_id = ?');
            $upd->execute([$sessionId]);
            $this->recordHistory($pdo, $sessionId, $seq, $type, $meta['ts_sec'], $event);
            return ['status' => 200, 'body' => Response::ackJson(), 'inbox_status' => 'DONE'];
        }

        // Remaining non-money events: LOGIN, SIM_SWAP, DEVICE_CHANGE, PASSWORD_RESET, BENEFICIARY_ADD
        $this->recordHistory($pdo, $sessionId, $seq, $type, $meta['ts_sec'], $event);
        return ['status' => 200, 'body' => Response::ackJson(), 'inbox_status' => 'DONE'];
    }

    private function recordHistory(
        PDO $pdo,
        string $sessionId,
        int $seq,
        string $type,
        int $tsSec,
        stdClass $event
    ): void {
        $customerId = (isset($event->customer) && $event->customer instanceof stdClass) ? (string)$event->customer->id : null;
        $accountId = property_exists($event, 'account_id') && is_string($event->account_id) ? $event->account_id : null;
        $cardId = property_exists($event, 'card_id') && is_string($event->card_id) ? $event->card_id : null;
        $deviceId = property_exists($event, 'device_id') && is_string($event->device_id) ? $event->device_id : null;
        $newDeviceId = property_exists($event, 'new_device_id') && is_string($event->new_device_id) ? $event->new_device_id : null;
        $agentId = property_exists($event, 'agent_id') && is_string($event->agent_id) ? $event->agent_id : null;

        $cpAccountId = null;
        $cpFirstSeen = null;
        if (isset($event->counterparty) && $event->counterparty instanceof stdClass) {
            $cpAccountId = is_string($event->counterparty->account_id) ? $event->counterparty->account_id : null;
            $cpFirstSeen = is_string($event->counterparty->first_seen) ? $event->counterparty->first_seen : null;
        }

        $benAccountId = null;
        if (isset($event->beneficiary) && $event->beneficiary instanceof stdClass) {
            $benAccountId = is_string($event->beneficiary->account_id) ? $event->beneficiary->account_id : null;
        }

        $amount = (property_exists($event, 'amount') && is_int($event->amount)) ? $event->amount : null;
        $loginSuccess = (property_exists($event, 'success') && is_bool($event->success)) ? ($event->success ? 1 : 0) : null;
        $memo = (property_exists($event, 'memo') && is_string($event->memo)) ? $event->memo : null;
        $resetMethod = (property_exists($event, 'method') && is_string($event->method)) ? $event->method : null;

        $stmt = $pdo->prepare(
            'INSERT INTO event_history ' .
            '(session_id, seq, event_type, ts_sec, customer_id, account_id, card_id, device_id, new_device_id, ' .
            'agent_id, counterparty_account_id, counterparty_first_seen, beneficiary_account_id, amount, ' .
            'login_success, memo, reset_method) ' .
            'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $sessionId,
            $seq,
            $type,
            $tsSec,
            $customerId,
            $accountId,
            $cardId,
            $deviceId,
            $newDeviceId,
            $agentId,
            $cpAccountId,
            $cpFirstSeen,
            $benAccountId,
            $amount,
            $loginSuccess,
            $memo,
            $resetMethod,
        ]);
    }
}
