<?php
declare(strict_types=1);

namespace NightWatch\Engine;

use NightWatch\Support\TimeUtil;
use NightWatch\Validation\EventValidator;
use PDO;
use stdClass;

/**
 * Computes event.* fields, the 8 built-in facts, and all 49 f.* historical features
 * strictly per Rule Language §1.5, §1.6, and §2.
 */
final class FeatureComputer
{
    /**
     * Table-driven definitions for all 49 f.* features.
     *
     * @var array<string, array{
     *   metric: string,
     *   events: array<int, string>,
     *   key: string,
     *   filter: string,
     *   window: int,
     *   inclusive: bool,
     *   default: int|null,
     *   target?: string
     * }>
     */
    private const FEATURES = [
        'f.agents_90m' => ['metric' => 'COUNT_DISTINCT', 'target' => 'agent_id', 'events' => ['MFS_CASHOUT'], 'key' => 'account_id', 'filter' => 'none', 'window' => 90, 'inclusive' => true, 'default' => 0],
        'f.bills_20m' => ['metric' => 'COUNT', 'events' => ['BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 20, 'inclusive' => false, 'default' => 0],
        'f.card_30m' => ['metric' => 'COUNT', 'events' => ['CARD_TXN'], 'key' => 'card_id', 'filter' => 'none', 'window' => 30, 'inclusive' => false, 'default' => 0],
        'f.card_cnt_5m' => ['metric' => 'COUNT', 'events' => ['CARD_TXN'], 'key' => 'card_id', 'filter' => 'none', 'window' => 5, 'inclusive' => false, 'default' => 0],
        'f.card_count_10m' => ['metric' => 'COUNT', 'events' => ['CARD_TXN'], 'key' => 'card_id', 'filter' => 'none', 'window' => 10, 'inclusive' => false, 'default' => 0],
        'f.card_max_120m' => ['metric' => 'MAX', 'target' => 'amount', 'events' => ['CARD_TXN'], 'key' => 'card_id', 'filter' => 'none', 'window' => 120, 'inclusive' => true, 'default' => null],
        'f.card_max_30m' => ['metric' => 'MAX', 'target' => 'amount', 'events' => ['CARD_TXN'], 'key' => 'card_id', 'filter' => 'none', 'window' => 30, 'inclusive' => false, 'default' => null],
        'f.card_txn_15m' => ['metric' => 'COUNT', 'events' => ['CARD_TXN'], 'key' => 'card_id', 'filter' => 'none', 'window' => 15, 'inclusive' => false, 'default' => 0],
        'f.cash_count_60m' => ['metric' => 'COUNT', 'events' => ['MFS_CASHOUT'], 'key' => 'customer_id', 'filter' => 'none', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.cash_max_45m' => ['metric' => 'MAX', 'target' => 'amount', 'events' => ['MFS_CASHOUT'], 'key' => 'account_id', 'filter' => 'none', 'window' => 45, 'inclusive' => false, 'default' => null],
        'f.cashouts_10m' => ['metric' => 'COUNT', 'events' => ['MFS_CASHOUT'], 'key' => 'account_id', 'filter' => 'none', 'window' => 10, 'inclusive' => false, 'default' => 0],
        'f.cp_senders_30m' => ['metric' => 'COUNT_DISTINCT', 'target' => 'account_id', 'events' => ['TRANSFER'], 'key' => 'counterparty_account_id', 'filter' => 'none', 'window' => 30, 'inclusive' => true, 'default' => 0],
        'f.cust_amt_60m' => ['metric' => 'SUM', 'target' => 'amount', 'events' => ['TRANSFER', 'LOGIN'], 'key' => 'customer_id', 'filter' => 'none', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.dev_big_60m' => ['metric' => 'COUNT', 'events' => ['TRANSFER', 'MFS_CASHOUT'], 'key' => 'device_id', 'filter' => 'amount_gte_10000', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.dev_fail_30m' => ['metric' => 'COUNT', 'events' => ['LOGIN'], 'key' => 'device_id', 'filter' => 'login_fail', 'window' => 30, 'inclusive' => false, 'default' => 0],
        'f.dev_people_60m' => ['metric' => 'COUNT_DISTINCT', 'target' => 'customer_id', 'events' => ['LOGIN', 'TRANSFER'], 'key' => 'device_id', 'filter' => 'none', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.devices_60m' => ['metric' => 'COUNT_DISTINCT', 'target' => 'device_id', 'events' => ['LOGIN'], 'key' => 'customer_id', 'filter' => 'none', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.failed_25m' => ['metric' => 'COUNT', 'events' => ['LOGIN'], 'key' => 'customer_id', 'filter' => 'login_fail', 'window' => 25, 'inclusive' => false, 'default' => 0],
        'f.failed_logins_20m' => ['metric' => 'COUNT', 'events' => ['LOGIN'], 'key' => 'customer_id', 'filter' => 'login_fail', 'window' => 20, 'inclusive' => false, 'default' => 0],
        'f.failed_logins_30m' => ['metric' => 'COUNT', 'events' => ['LOGIN'], 'key' => 'customer_id', 'filter' => 'login_fail', 'window' => 30, 'inclusive' => false, 'default' => 0],
        'f.failed_logins_45m' => ['metric' => 'COUNT', 'events' => ['LOGIN'], 'key' => 'customer_id', 'filter' => 'login_fail', 'window' => 45, 'inclusive' => false, 'default' => 0],
        'f.failed_logins_60m' => ['metric' => 'COUNT', 'events' => ['LOGIN'], 'key' => 'customer_id', 'filter' => 'login_fail', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.last_memo' => ['metric' => 'LATEST', 'target' => 'memo', 'events' => ['TRANSFER'], 'key' => 'account_id', 'filter' => 'none', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.last_out_memo' => ['metric' => 'LATEST', 'target' => 'memo', 'events' => ['TRANSFER', 'MFS_CASHOUT'], 'key' => 'account_id', 'filter' => 'none', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.last_reset_method' => ['metric' => 'LATEST', 'target' => 'reset_method', 'events' => ['PASSWORD_RESET'], 'key' => 'customer_id', 'filter' => 'none', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.mins_since_device_change' => ['metric' => 'MINS_SINCE', 'events' => ['DEVICE_CHANGE'], 'key' => 'customer_id', 'filter' => 'none', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.mins_since_fail' => ['metric' => 'MINS_SINCE', 'events' => ['LOGIN'], 'key' => 'customer_id', 'filter' => 'login_fail', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.mins_since_login' => ['metric' => 'MINS_SINCE', 'events' => ['LOGIN'], 'key' => 'customer_id', 'filter' => 'login_ok', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.mins_since_out' => ['metric' => 'MINS_SINCE', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.mins_since_reset' => ['metric' => 'MINS_SINCE', 'events' => ['PASSWORD_RESET'], 'key' => 'customer_id', 'filter' => 'none', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.mins_since_sim_swap' => ['metric' => 'MINS_SINCE', 'events' => ['SIM_SWAP'], 'key' => 'customer_id', 'filter' => 'none', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.new_device' => ['metric' => 'LATEST', 'target' => 'new_device_id', 'events' => ['DEVICE_CHANGE'], 'key' => 'customer_id', 'filter' => 'none', 'window' => 0, 'inclusive' => false, 'default' => null],
        'f.out_cnt_60m' => ['metric' => 'COUNT', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.out_count_10m' => ['metric' => 'COUNT', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 10, 'inclusive' => false, 'default' => 0],
        'f.out_count_15m' => ['metric' => 'COUNT', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 15, 'inclusive' => false, 'default' => 0],
        'f.out_count_20m' => ['metric' => 'COUNT', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 20, 'inclusive' => false, 'default' => 0],
        'f.out_count_25m' => ['metric' => 'COUNT', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 25, 'inclusive' => false, 'default' => 0],
        'f.out_count_30m' => ['metric' => 'COUNT', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 30, 'inclusive' => false, 'default' => 0],
        'f.out_new_sum_90m' => ['metric' => 'SUM', 'target' => 'amount', 'events' => ['TRANSFER'], 'key' => 'account_id', 'filter' => 'first_seen_null', 'window' => 90, 'inclusive' => false, 'default' => 0],
        'f.out_sum_15m' => ['metric' => 'SUM', 'target' => 'amount', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 15, 'inclusive' => false, 'default' => 0],
        'f.out_sum_30m' => ['metric' => 'SUM', 'target' => 'amount', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 30, 'inclusive' => false, 'default' => 0],
        'f.out_sum_30m_inc' => ['metric' => 'SUM', 'target' => 'amount', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 30, 'inclusive' => true, 'default' => 0],
        'f.out_sum_60m' => ['metric' => 'SUM', 'target' => 'amount', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.out_sum_90m' => ['metric' => 'SUM', 'target' => 'amount', 'events' => ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'], 'key' => 'account_id', 'filter' => 'none', 'window' => 90, 'inclusive' => false, 'default' => 0],
        'f.payers_60m' => ['metric' => 'COUNT_DISTINCT', 'target' => 'account_id', 'events' => ['TRANSFER'], 'key' => 'counterparty_account_id', 'filter' => 'none', 'window' => 60, 'inclusive' => false, 'default' => 0],
        'f.senders_15m' => ['metric' => 'COUNT_DISTINCT', 'target' => 'account_id', 'events' => ['TRANSFER'], 'key' => 'counterparty_account_id', 'filter' => 'none', 'window' => 15, 'inclusive' => true, 'default' => 0],
        'f.senders_to_cp_60m' => ['metric' => 'COUNT_DISTINCT', 'target' => 'account_id', 'events' => ['TRANSFER'], 'key' => 'counterparty_account_id', 'filter' => 'none', 'window' => 60, 'inclusive' => true, 'default' => 0],
        'f.small_card_10m' => ['metric' => 'COUNT', 'events' => ['CARD_TXN'], 'key' => 'card_id', 'filter' => 'amount_lte_100', 'window' => 10, 'inclusive' => false, 'default' => 0],
        'f.tr_max_60m' => ['metric' => 'MAX', 'target' => 'amount', 'events' => ['TRANSFER'], 'key' => 'account_id', 'filter' => 'none', 'window' => 60, 'inclusive' => false, 'default' => null],
    ];

    /** @var array<string, mixed> */
    private array $cache = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $sessionId,
        private readonly int $seq,
        private readonly int $tsSec,
        private readonly stdClass $event,
        private readonly int $availableBalanceBefore
    ) {
    }

    /**
     * Get any fact (event.* field, built-in fact, f.* feature, or null if undefined).
     */
    public function get(string $keyword): mixed
    {
        if (array_key_exists($keyword, $this->cache)) {
            return $this->cache[$keyword];
        }

        if (str_starts_with($keyword, 'event.')) {
            $val = $this->readEventPath(substr($keyword, 6));
            return $this->cache[$keyword] = $val;
        }

        if (isset(self::FEATURES[$keyword])) {
            return $this->cache[$keyword] = $this->computeFeature(self::FEATURES[$keyword]);
        }

        return $this->cache[$keyword] = $this->computeBuiltin($keyword);
    }

    private function readEventPath(string $path): mixed
    {
        $parts = explode('.', $path);
        $topField = $parts[0] ?? '';
        $type = (string)$this->event->type;
        if (!EventValidator::isFieldAllowedForType($type, $topField)) {
            return null;
        }
        $curr = $this->event;
        foreach ($parts as $part) {
            if (!($curr instanceof stdClass) || !property_exists($curr, $part)) {
                return null;
            }
            $curr = $curr->{$part};
        }
        if ($curr === null || is_array($curr) || $curr instanceof stdClass) {
            return null;
        }
        return $curr;
    }

    private function computeBuiltin(string $keyword): mixed
    {
        $type = (string)$this->event->type;
        $isMoneyOut = in_array($type, EventValidator::MONEY_OUT_TYPES, true);

        return match ($keyword) {
            'account.balance' => $isMoneyOut ? $this->availableBalanceBefore : null,
            'txn.hour' => $isMoneyOut ? TimeUtil::dhakaHourInt((string)$this->event->ts) : null,
            'txn.geo_is_home' => ($isMoneyOut && property_exists($this->event, 'geo') && is_string($this->event->geo))
                ? ($this->event->geo === $this->event->customer->home_geo)
                : null,
            'txn.amount_pct_of_monthly_avg' => $isMoneyOut ? $this->computePctMonthlyAvg() : null,
            'counterparty.is_new' => ($type === 'TRANSFER') ? ($this->event->counterparty->first_seen === null) : null,
            'counterparty.first_seen_days' => ($type === 'TRANSFER' && is_string($this->event->counterparty->first_seen))
                ? TimeUtil::calendarDaysDiff(
                    TimeUtil::dhakaDate((string)$this->event->ts),
                    $this->event->counterparty->first_seen
                )
                : null,
            'counterparty.confirmed_fraud' => ($type === 'TRANSFER') ? $this->isPayeeConfirmedFraud() : null,
            'counterparty.mins_since_beneficiary_add' => ($type === 'TRANSFER') ? $this->minsSinceBeneficiaryAdd() : null,
            default => null,
        };
    }

    private function computePctMonthlyAvg(): int
    {
        $amount = (int)$this->event->amount;
        $avg = max(1, (int)$this->event->customer->avg_monthly_out);
        if ($amount <= intdiv(PHP_INT_MAX, 100)) {
            return intdiv($amount * 100, $avg);
        }
        // Arbitrary-precision fallback for >64-bit intermediate products
        $prod = bcmul((string)$amount, '100', 0);
        return (int)bcdiv($prod, (string)$avg, 0);
    }

    private function isPayeeConfirmedFraud(): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM confirmed_fraud_payees WHERE session_id = ? AND payee_account_id = ?'
        );
        $stmt->execute([$this->sessionId, (string)$this->event->counterparty->account_id]);
        return $stmt->fetchColumn() !== false;
    }

    private function minsSinceBeneficiaryAdd(): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT ts_sec FROM event_history " .
            "WHERE session_id = ? AND customer_id = ? AND beneficiary_account_id = ? " .
            "AND event_type = 'BENEFICIARY_ADD' AND seq < ? ORDER BY seq DESC LIMIT 1"
        );
        $stmt->execute([
            $this->sessionId,
            (string)$this->event->customer->id,
            (string)$this->event->counterparty->account_id,
            $this->seq,
        ]);
        $pastTs = $stmt->fetchColumn();
        if ($pastTs === false || $pastTs === null) {
            return null;
        }
        return intdiv($this->tsSec - (int)$pastTs, 60);
    }

    /**
     * @param array<string, mixed> $def
     */
    private function computeFeature(array $def): mixed
    {
        $keyVal = $this->currentKeyValue($def['key']);
        if ($keyVal === null) {
            return null;
        }

        $keyCol = $def['key'];
        $events = $def['events'];
        $placeholders = implode(',', array_fill(0, count($events), '?'));
        $params = [$this->sessionId, $keyVal];
        foreach ($events as $ev) {
            $params[] = $ev;
        }

        $filterSql = match ($def['filter']) {
            'amount_gte_10000' => ' AND amount >= 10000',
            'amount_lte_100' => ' AND amount <= 100',
            'first_seen_null' => ' AND counterparty_first_seen IS NULL',
            'login_fail' => ' AND login_success = 0',
            'login_ok' => ' AND login_success = 1',
            default => '',
        };

        $windowSql = '';
        if ($def['window'] > 0) {
            $minTs = $this->tsSec - ($def['window'] * 60);
            $windowSql = ' AND ts_sec >= ? AND ts_sec <= ?';
            $params[] = $minTs;
            $params[] = $this->tsSec;
        }

        $params[] = $this->seq;
        $baseWhere = "session_id = ? AND {$keyCol} = ? AND event_type IN ({$placeholders}){$filterSql}{$windowSql} AND seq < ?";

        switch ($def['metric']) {
            case 'COUNT':
                $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM event_history WHERE {$baseWhere}");
                $stmt->execute($params);
                return (int)$stmt->fetchColumn();

            case 'SUM':
                $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM event_history WHERE {$baseWhere} AND amount IS NOT NULL");
                $stmt->execute($params);
                $sum = (int)$stmt->fetchColumn();
                if ($def['inclusive'] && $this->currentQualifies($def)) {
                    $currAmt = $this->currentColumnValue('amount');
                    if (is_int($currAmt)) {
                        $sum += $currAmt;
                    }
                }
                return $sum;

            case 'MAX':
                $stmt = $this->pdo->prepare("SELECT MAX(amount) FROM event_history WHERE {$baseWhere} AND amount IS NOT NULL");
                $stmt->execute($params);
                $raw = $stmt->fetchColumn();
                $max = ($raw === false || $raw === null) ? null : (int)$raw;
                if ($def['inclusive'] && $this->currentQualifies($def)) {
                    $currAmt = $this->currentColumnValue('amount');
                    if (is_int($currAmt)) {
                        $max = ($max === null) ? $currAmt : max($max, $currAmt);
                    }
                }
                return $max;

            case 'COUNT_DISTINCT':
                $col = $def['target'];
                $stmt = $this->pdo->prepare("SELECT DISTINCT {$col} FROM event_history WHERE {$baseWhere} AND {$col} IS NOT NULL");
                $stmt->execute($params);
                $seen = [];
                while (($val = $stmt->fetchColumn()) !== false) {
                    if ($val !== null) {
                        $seen[gettype($val) . ':' . json_encode($val)] = true;
                    }
                }
                if ($def['inclusive'] && $this->currentQualifies($def)) {
                    $currVal = $this->currentColumnValue($col);
                    if ($currVal !== null) {
                        $seen[gettype($currVal) . ':' . json_encode($currVal)] = true;
                    }
                }
                return count($seen);

            case 'MINS_SINCE':
                $stmt = $this->pdo->prepare("SELECT ts_sec FROM event_history WHERE {$baseWhere} ORDER BY seq DESC LIMIT 1");
                $stmt->execute($params);
                $pastTs = $stmt->fetchColumn();
                if ($pastTs === false || $pastTs === null) {
                    return null;
                }
                return intdiv($this->tsSec - (int)$pastTs, 60);

            case 'LATEST':
                $col = $def['target'];
                $stmt = $this->pdo->prepare("SELECT {$col} FROM event_history WHERE {$baseWhere} ORDER BY seq DESC LIMIT 1");
                $stmt->execute($params);
                $val = $stmt->fetchColumn();
                if ($val === false || $val === null) {
                    return null;
                }
                return $val;
        }

        return null;
    }

    private function currentKeyValue(string $keyCol): mixed
    {
        return $this->currentColumnValue($keyCol);
    }

    private function currentColumnValue(string $col): mixed
    {
        return match ($col) {
            'account_id' => $this->readEventPath('account_id'),
            'customer_id' => $this->readEventPath('customer.id'),
            'card_id' => $this->readEventPath('card_id'),
            'device_id' => $this->readEventPath('device_id'),
            'new_device_id' => $this->readEventPath('new_device_id'),
            'agent_id' => $this->readEventPath('agent_id'),
            'counterparty_account_id' => $this->readEventPath('counterparty.account_id'),
            'amount' => $this->readEventPath('amount'),
            'memo' => $this->readEventPath('memo'),
            'reset_method' => $this->readEventPath('method'),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $def
     */
    private function currentQualifies(array $def): bool
    {
        $type = (string)$this->event->type;
        if (!in_array($type, $def['events'], true)) {
            return false;
        }
        return match ($def['filter']) {
            'amount_gte_10000' => is_int($this->readEventPath('amount')) && $this->readEventPath('amount') >= 10000,
            'amount_lte_100' => is_int($this->readEventPath('amount')) && $this->readEventPath('amount') <= 100,
            'first_seen_null' => $type === 'TRANSFER' && $this->event->counterparty->first_seen === null,
            'login_fail' => $type === 'LOGIN' && $this->event->success === false,
            'login_ok' => $type === 'LOGIN' && $this->event->success === true,
            default => true,
        };
    }
}
