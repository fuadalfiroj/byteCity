<?php
declare(strict_types=1);

namespace NightWatch\Sequencer;

use NightWatch\Config;
use NightWatch\Database\Connection;
use NightWatch\Engine\NightProcessor;
use NightWatch\Http\ApiErrorException;
use NightWatch\Http\Request;
use NightWatch\Http\Response;
use NightWatch\Support\TimeUtil;
use NightWatch\Validation\EventValidator;
use PDO;
use stdClass;

/**
 * Per-session strict sequence ordering, gap-timeout waiting, idempotency, and conflict detection.
 */
final class SessionSequencer
{
    public function __construct(
        private readonly NightProcessor $processor
    ) {
    }

    /**
     * Handle a validated event payload and return [httpStatus, jsonBody].
     *
     * @param array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int} $meta
     * @return array{0: int, 1: string}
     * @throws ApiErrorException
     */
    public function handle(stdClass $event, array $meta): array
    {
        $pdo = Connection::get();
        $sessionId = $meta['session_id'];
        $seq = $meta['seq'];
        $payloadHash = Request::canonicalHash($event);

        if ($meta['type'] === 'SESSION_START') {
            return $this->handleSessionStart($pdo, $event, $meta, $payloadHash);
        }

        // Fast existence and account checks outside long transactions
        $sessionCheck = $pdo->prepare('SELECT session_id FROM sessions WHERE session_id = ?');
        $sessionCheck->execute([$sessionId]);
        if ($sessionCheck->fetchColumn() === false) {
            throw new ApiErrorException(400, 'UNKNOWN_SESSION');
        }

        $this->validateAccountsExist($pdo, $sessionId, $meta['type'], $event);

        $cfg = Config::load();
        $startMs = TimeUtil::nowMs();

        // Step 1: Atomic registration / duplicate / conflict / stale check / immediate execution
        $reg = $this->registerOrExecute($pdo, $sessionId, $seq, $payloadHash, $event, $meta, $startMs);
        if ($reg['done']) {
            return [$reg['status'], $reg['body']];
        }

        $gapTimeoutMs = $reg['gap_timeout_ms'];
        $pollUs = (int)$cfg['poll_interval_us'];
        $deadlineMs = $startMs + (int)$cfg['request_deadline_ms'];

        // Step 2: Lock-free polling loop until our seq is next or an earlier AWAITING slot times out
        while (true) {
            $nowMs = TimeUtil::nowMs();
            if ($nowMs >= $deadlineMs) {
                // Last-chance attempt under lock before HTTP 8s budget expires
                $res = $this->tryAdvanceAndExecute($pdo, $sessionId, $seq, $event, $meta, $nowMs, $gapTimeoutMs);
                if ($res !== null) {
                    return $res;
                }
                throw new ApiErrorException(500, 'TIMEOUT');
            }

            // Autocommit non-locking read sees freshest committed next_seq & inbox state
            $ownStmt = $pdo->prepare(
                'SELECT status, http_status, response_json FROM session_inbox WHERE session_id = ? AND seq = ?'
            );
            $ownStmt->execute([$sessionId, $seq]);
            $ownRow = $ownStmt->fetch();
            if (is_array($ownRow) && in_array($ownRow['status'], ['DONE', 'COMPILATION_FAILED'], true)) {
                return [(int)$ownRow['http_status'], (string)$ownRow['response_json']];
            }

            $stateStmt = $pdo->prepare(
                'SELECT s.next_seq, i.status AS next_status, i.first_awaited_at_ms ' .
                'FROM sessions s LEFT JOIN session_inbox i ' .
                'ON i.session_id = s.session_id AND i.seq = s.next_seq ' .
                'WHERE s.session_id = ?'
            );
            $stateStmt->execute([$sessionId]);
            $state = $stateStmt->fetch();
            if (!is_array($state)) {
                throw new ApiErrorException(400, 'UNKNOWN_SESSION');
            }

            $nextSeq = (int)$state['next_seq'];
            $nextStatus = $state['next_status'];
            $firstAwaitedMs = $state['first_awaited_at_ms'] !== null ? (int)$state['first_awaited_at_ms'] : null;

            $canAct = ($nextSeq >= $seq)
                || ($nextStatus === 'AWAITING' && $firstAwaitedMs !== null && ($nowMs - $firstAwaitedMs) >= $gapTimeoutMs);

            if ($canAct) {
                $res = $this->tryAdvanceAndExecute($pdo, $sessionId, $seq, $event, $meta, $nowMs, $gapTimeoutMs);
                if ($res !== null) {
                    return $res;
                }
            }

            // Compute smart sleep interval so we wake sharply at gap expiry without busy-spinning
            $sleepUs = $pollUs;
            if ($nextStatus === 'AWAITING' && $firstAwaitedMs !== null) {
                $remainingMs = ($firstAwaitedMs + $gapTimeoutMs) - TimeUtil::nowMs();
                if ($remainingMs <= 0) {
                    $sleepUs = 2000;
                } elseif ($remainingMs * 1000 < $sleepUs) {
                    $sleepUs = max(2000, $remainingMs * 1000);
                }
            }
            usleep($sleepUs);
        }
    }

    /**
     * @param array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int} $meta
     * @return array{0: int, 1: string}
     */
    private function handleSessionStart(PDO $pdo, stdClass $event, array $meta, string $payloadHash): array
    {
        $sessionId = $meta['session_id'];
        $lockName = 'nw_init_' . sha1($sessionId);
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 8)');
        $lockStmt->execute([$lockName]);

        try {
            $pdo->beginTransaction();

            $inboxStmt = $pdo->prepare(
                'SELECT status, payload_hash, http_status, response_json FROM session_inbox WHERE session_id = ? AND seq = 1 FOR UPDATE'
            );
            $inboxStmt->execute([$sessionId]);
            $existing = $inboxStmt->fetch();

            if (is_array($existing)) {
                $pdo->rollBack();
                if ($existing['payload_hash'] !== $payloadHash) {
                    throw new ApiErrorException(409, 'PAYLOAD_MISMATCH');
                }
                return [(int)$existing['http_status'], (string)$existing['response_json']];
            }

            $res = $this->processor->createSessionInTx($pdo, $event, $meta);

            $insInbox = $pdo->prepare(
                'INSERT INTO session_inbox (session_id, seq, status, payload_hash, http_status, response_json) ' .
                'VALUES (?, 1, ?, ?, ?, ?)'
            );
            $insInbox->execute([
                $sessionId,
                $res['inbox_status'],
                $payloadHash,
                $res['status'],
                $res['body'],
            ]);

            $pdo->commit();
            return [$res['status'], $res['body']];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            $rel = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $rel->execute([$lockName]);
        }
    }

    private function validateAccountsExist(PDO $pdo, string $sessionId, string $type, stdClass $event): void
    {
        if (!in_array($type, EventValidator::MONEY_TYPES, true)) {
            return;
        }

        $acctStmt = $pdo->prepare('SELECT 1 FROM accounts WHERE session_id = ? AND account_id = ?');
        $acctStmt->execute([$sessionId, $event->account_id]);
        if ($acctStmt->fetchColumn() === false) {
            throw new ApiErrorException(400, 'UNKNOWN_ACCOUNT');
        }

        if ($type === 'TRANSFER' && $event->rail === 'INTERNAL') {
            $acctStmt->execute([$sessionId, $event->counterparty->account_id]);
            if ($acctStmt->fetchColumn() === false) {
                throw new ApiErrorException(400, 'UNKNOWN_ACCOUNT');
            }
        }
    }

    /**
     * Register incoming event in inbox; if next_seq == seq, execute immediately inside the same TX.
     *
     * @param array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int} $meta
     * @return array{done: bool, status?: int, body?: string, gap_timeout_ms?: int}
     */
    private function registerOrExecute(
        PDO $pdo,
        string $sessionId,
        int $seq,
        string $payloadHash,
        stdClass $event,
        array $meta,
        int $nowMs
    ): array {
        $pdo->beginTransaction();
        try {
            $sessStmt = $pdo->prepare('SELECT * FROM sessions WHERE session_id = ? FOR UPDATE');
            $sessStmt->execute([$sessionId]);
            $session = $sessStmt->fetch();
            if (!is_array($session)) {
                $pdo->rollBack();
                throw new ApiErrorException(400, 'UNKNOWN_SESSION');
            }

            $nextSeq = (int)$session['next_seq'];
            $gapTimeoutMs = (int)$session['gap_timeout_ms'];

            $inboxStmt = $pdo->prepare(
                'SELECT status, payload_hash, http_status, response_json FROM session_inbox WHERE session_id = ? AND seq = ? FOR UPDATE'
            );
            $inboxStmt->execute([$sessionId, $seq]);
            $existing = $inboxStmt->fetch();

            if (is_array($existing)) {
                $status = $existing['status'];
                if ($status === 'GIVEN_UP') {
                    $pdo->rollBack();
                    throw new ApiErrorException(409, 'STALE_SEQ');
                }
                if ($status === 'AWAITING') {
                    $upd = $pdo->prepare(
                        "UPDATE session_inbox SET status = 'PENDING', payload_hash = ? WHERE session_id = ? AND seq = ?"
                    );
                    $upd->execute([$payloadHash, $sessionId, $seq]);
                } else {
                    if ($existing['payload_hash'] !== $payloadHash) {
                        $pdo->rollBack();
                        throw new ApiErrorException(409, 'PAYLOAD_MISMATCH');
                    }
                    if (in_array($status, ['DONE', 'COMPILATION_FAILED'], true)) {
                        $pdo->rollBack();
                        return [
                            'done' => true,
                            'status' => (int)$existing['http_status'],
                            'body' => (string)$existing['response_json'],
                        ];
                    }
                    // Status is PENDING: duplicate arrived while original is waiting; share wait loop
                    $pdo->commit();
                    return ['done' => false, 'gap_timeout_ms' => $gapTimeoutMs];
                }
            } else {
                if ($seq < $nextSeq) {
                    $pdo->rollBack();
                    throw new ApiErrorException(409, 'STALE_SEQ');
                }

                $ins = $pdo->prepare(
                    "INSERT INTO session_inbox (session_id, seq, status, payload_hash) VALUES (?, ?, 'PENDING', ?)"
                );
                $ins->execute([$sessionId, $seq, $payloadHash]);

                if ($seq > $nextSeq) {
                    $this->markMissingSlotsAwaiting($pdo, $sessionId, $nextSeq, $seq - 1, $nowMs);
                }
            }

            if ($seq === $nextSeq) {
                $res = $this->executeAndAdvanceInTx($pdo, $session, $event, $meta, $seq);
                $pdo->commit();
                return ['done' => true, 'status' => $res['status'], 'body' => $res['body']];
            }

            $pdo->commit();
            return ['done' => false, 'gap_timeout_ms' => $gapTimeoutMs];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Under session lock, expire any timed-out AWAITING slots before $seq, and execute $seq if ready.
     *
     * @param array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int} $meta
     * @return array{0: int, 1: string}|null
     */
    private function tryAdvanceAndExecute(
        PDO $pdo,
        string $sessionId,
        int $seq,
        stdClass $event,
        array $meta,
        int $nowMs,
        int $gapTimeoutMs
    ): ?array {
        $pdo->beginTransaction();
        try {
            $sessStmt = $pdo->prepare('SELECT * FROM sessions WHERE session_id = ? FOR UPDATE');
            $sessStmt->execute([$sessionId]);
            $session = $sessStmt->fetch();
            if (!is_array($session)) {
                $pdo->rollBack();
                throw new ApiErrorException(400, 'UNKNOWN_SESSION');
            }

            $ownStmt = $pdo->prepare(
                'SELECT status, http_status, response_json FROM session_inbox WHERE session_id = ? AND seq = ? FOR UPDATE'
            );
            $ownStmt->execute([$sessionId, $seq]);
            $own = $ownStmt->fetch();
            if (is_array($own) && in_array($own['status'], ['DONE', 'COMPILATION_FAILED'], true)) {
                $pdo->commit();
                return [(int)$own['http_status'], (string)$own['response_json']];
            }

            $nextSeq = (int)$session['next_seq'];
            $initialNextSeq = $nextSeq;

            $slotStmt = $pdo->prepare(
                'SELECT status, first_awaited_at_ms FROM session_inbox WHERE session_id = ? AND seq = ? FOR UPDATE'
            );
            $giveUpStmt = $pdo->prepare(
                "UPDATE session_inbox SET status = 'GIVEN_UP' WHERE session_id = ? AND seq = ?"
            );

            while ($nextSeq < $seq) {
                $slotStmt->execute([$sessionId, $nextSeq]);
                $slot = $slotStmt->fetch();
                if (!is_array($slot)) {
                    // Safety net: ensure missing slot has an awaiting timestamp
                    $this->markMissingSlotsAwaiting($pdo, $sessionId, $nextSeq, $nextSeq, $nowMs);
                    break;
                }
                if ($slot['status'] === 'GIVEN_UP' || $slot['status'] === 'DONE' || $slot['status'] === 'COMPILATION_FAILED') {
                    $nextSeq++;
                    continue;
                }
                if (
                    $slot['status'] === 'AWAITING' &&
                    $slot['first_awaited_at_ms'] !== null &&
                    ($nowMs - (int)$slot['first_awaited_at_ms']) >= $gapTimeoutMs
                ) {
                    $giveUpStmt->execute([$sessionId, $nextSeq]);
                    $nextSeq++;
                    continue;
                }
                break;
            }

            if ($nextSeq !== $initialNextSeq) {
                $updSeq = $pdo->prepare('UPDATE sessions SET next_seq = ? WHERE session_id = ?');
                $updSeq->execute([$nextSeq, $sessionId]);
                $session['next_seq'] = $nextSeq;
            }

            if ($nextSeq === $seq) {
                $res = $this->executeAndAdvanceInTx($pdo, $session, $event, $meta, $seq);
                $pdo->commit();
                return [$res['status'], $res['body']];
            }

            $pdo->commit();
            return null;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $session
     * @param array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int} $meta
     * @return array{status: int, body: string}
     */
    private function executeAndAdvanceInTx(
        PDO $pdo,
        array $session,
        stdClass $event,
        array $meta,
        int $seq
    ): array {
        $res = $this->processor->processEventInTx($pdo, $session, $event, $meta);

        $updInbox = $pdo->prepare(
            'UPDATE session_inbox SET status = ?, http_status = ?, response_json = ? WHERE session_id = ? AND seq = ?'
        );
        $updInbox->execute([
            $res['inbox_status'],
            $res['status'],
            $res['body'],
            $meta['session_id'],
            $seq,
        ]);

        $updSeq = $pdo->prepare('UPDATE sessions SET next_seq = ? WHERE session_id = ?');
        $updSeq->execute([$seq + 1, $meta['session_id']]);

        return ['status' => $res['status'], 'body' => $res['body']];
    }

    private function markMissingSlotsAwaiting(PDO $pdo, string $sessionId, int $fromSeq, int $toSeq, int $nowMs): void
    {
        $insAwait = $pdo->prepare(
            "INSERT IGNORE INTO session_inbox (session_id, seq, status, first_awaited_at_ms) VALUES (?, ?, 'AWAITING', ?)"
        );
        for ($m = $fromSeq; $m <= $toSeq; $m++) {
            $insAwait->execute([$sessionId, $m, $nowMs]);
        }
    }
}
