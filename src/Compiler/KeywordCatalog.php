<?php
declare(strict_types=1);

namespace NightWatch\Compiler;

/**
 * Canonical catalog of every keyword in Night Watch Rule Language Section 2:
 * 12 event types, 36 event.* fields, 8 built-in facts, and 49 f.* features.
 */
final class KeywordCatalog
{
    public const EVENT_TYPES = [
        'LOGIN',
        'DEVICE_CHANGE',
        'SIM_SWAP',
        'PASSWORD_RESET',
        'BENEFICIARY_ADD',
        'TRANSFER',
        'MFS_CASHOUT',
        'CARD_TXN',
        'BILL_PAY',
        'SALARY_CREDIT',
        'REMITTANCE_IN',
        'ANALYST_VERDICT',
    ];

    public const BUILTIN_FACTS = [
        'account.balance',
        'txn.hour',
        'txn.geo_is_home',
        'txn.amount_pct_of_monthly_avg',
        'counterparty.is_new',
        'counterparty.first_seen_days',
        'counterparty.confirmed_fraud',
        'counterparty.mins_since_beneficiary_add',
    ];

    public const EVENT_FIELDS = [
        'event.type',
        'event.amount',
        'event.account_id',
        'event.customer.id',
        'event.customer.segment',
        'event.customer.age_band',
        'event.customer.account_age_days',
        'event.customer.last_active_days',
        'event.customer.avg_monthly_out',
        'event.customer.home_geo',
        'event.geo',
        'event.device_id',
        'event.rail',
        'event.memo',
        'event.counterparty.account_id',
        'event.counterparty.bank',
        'event.counterparty.name',
        'event.counterparty.first_seen',
        'event.agent_id',
        'event.card_id',
        'event.merchant.id',
        'event.merchant.category',
        'event.merchant.country',
        'event.entry_mode',
        'event.biller_category',
        'event.source',
        'event.source_country',
        'event.success',
        'event.old_device_id',
        'event.new_device_id',
        'event.method',
        'event.beneficiary.account_id',
        'event.beneficiary.bank',
        'event.beneficiary.name',
        'event.ref_seq',
        'event.verdict',
    ];

    /**
     * Exact 6-tuple feature signatures keyed by canonical signature string:
     * "metric|sorted_events|key|filter|window|inclusive" => feature_keyword.
     *
     * @var array<string, string>
     */
    public const FEATURE_SIGNATURES = [
        // Distinct agent count on MFS_CASHOUT
        'COUNT_DISTINCT:agent_id|MFS_CASHOUT|account_id|none|90|1' => 'f.agents_90m',

        // Bill payments count
        'COUNT|BILL_PAY|account_id|none|20|0' => 'f.bills_20m',

        // Card counts & max
        'COUNT|CARD_TXN|card_id|none|5|0' => 'f.card_cnt_5m',
        'COUNT|CARD_TXN|card_id|none|10|0' => 'f.card_count_10m',
        'COUNT|CARD_TXN|card_id|none|15|0' => 'f.card_txn_15m',
        'COUNT|CARD_TXN|card_id|none|30|0' => 'f.card_30m',
        'COUNT|CARD_TXN|card_id|amount_lte_100|10|0' => 'f.small_card_10m',
        'MAX|CARD_TXN|card_id|none|30|0' => 'f.card_max_30m',
        'MAX|CARD_TXN|card_id|none|120|1' => 'f.card_max_120m',

        // MFS cash-out counts & max
        'COUNT|MFS_CASHOUT|account_id|none|10|0' => 'f.cashouts_10m',
        'COUNT|MFS_CASHOUT|customer.id|none|60|0' => 'f.cash_count_60m',
        'MAX|MFS_CASHOUT|account_id|none|45|0' => 'f.cash_max_45m',

        // Distinct senders to counterparty
        'COUNT_DISTINCT:account_id|TRANSFER|counterparty.account_id|none|15|1' => 'f.senders_15m',
        'COUNT_DISTINCT:account_id|TRANSFER|counterparty.account_id|none|30|1' => 'f.cp_senders_30m',
        'COUNT_DISTINCT:account_id|TRANSFER|counterparty.account_id|none|60|0' => 'f.payers_60m',
        'COUNT_DISTINCT:account_id|TRANSFER|counterparty.account_id|none|60|1' => 'f.senders_to_cp_60m',

        // Customer transfer/login amount sum
        'SUM|LOGIN,TRANSFER|customer.id|none|60|0' => 'f.cust_amt_60m',

        // Device features
        'COUNT|MFS_CASHOUT,TRANSFER|device_id|amount_gte_10000|60|0' => 'f.dev_big_60m',
        'COUNT|LOGIN_FAIL|device_id|none|30|0' => 'f.dev_fail_30m',
        'COUNT_DISTINCT:customer.id|LOGIN,TRANSFER|device_id|none|60|0' => 'f.dev_people_60m',
        'COUNT_DISTINCT:device_id|LOGIN|customer.id|none|60|0' => 'f.devices_60m',

        // Failed logins of same customer
        'COUNT|LOGIN_FAIL|customer.id|none|20|0' => 'f.failed_logins_20m',
        'COUNT|LOGIN_FAIL|customer.id|none|25|0' => 'f.failed_25m',
        'COUNT|LOGIN_FAIL|customer.id|none|30|0' => 'f.failed_logins_30m',
        'COUNT|LOGIN_FAIL|customer.id|none|45|0' => 'f.failed_logins_45m',
        'COUNT|LOGIN_FAIL|customer.id|none|60|0' => 'f.failed_logins_60m',

        // Latest field features
        'LATEST:memo|TRANSFER|account_id|none|0|0' => 'f.last_memo',
        'LATEST:memo|MFS_CASHOUT,TRANSFER|account_id|none|0|0' => 'f.last_out_memo',
        'LATEST:method|PASSWORD_RESET|customer.id|none|0|0' => 'f.last_reset_method',
        'LATEST:new_device_id|DEVICE_CHANGE|customer.id|none|0|0' => 'f.new_device',

        // Minutes since latest event features
        'MINS_SINCE|DEVICE_CHANGE|customer.id|none|0|0' => 'f.mins_since_device_change',
        'MINS_SINCE|LOGIN_FAIL|customer.id|none|0|0' => 'f.mins_since_fail',
        'MINS_SINCE|LOGIN_OK|customer.id|none|0|0' => 'f.mins_since_login',
        'MINS_SINCE|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|0|0' => 'f.mins_since_out',
        'MINS_SINCE|PASSWORD_RESET|customer.id|none|0|0' => 'f.mins_since_reset',
        'MINS_SINCE|SIM_SWAP|customer.id|none|0|0' => 'f.mins_since_sim_swap',

        // Outgoing payment counts
        'COUNT|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|10|0' => 'f.out_count_10m',
        'COUNT|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|15|0' => 'f.out_count_15m',
        'COUNT|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|20|0' => 'f.out_count_20m',
        'COUNT|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|25|0' => 'f.out_count_25m',
        'COUNT|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|30|0' => 'f.out_count_30m',
        'COUNT|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|60|0' => 'f.out_cnt_60m',

        // Outgoing sums & new payee transfer sum & max transfer
        'SUM|TRANSFER|account_id|first_seen_null|90|0' => 'f.out_new_sum_90m',
        'SUM|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|15|0' => 'f.out_sum_15m',
        'SUM|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|30|0' => 'f.out_sum_30m',
        'SUM|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|30|1' => 'f.out_sum_30m_inc',
        'SUM|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|60|0' => 'f.out_sum_60m',
        'SUM|BILL_PAY,CARD_TXN,MFS_CASHOUT,TRANSFER|account_id|none|90|0' => 'f.out_sum_90m',
        'MAX|TRANSFER|account_id|none|60|0' => 'f.tr_max_60m',
    ];

    public static function isBuiltinOrFeature(string $keyword): bool
    {
        return self::isBuiltinFact($keyword) || self::isFeature($keyword);
    }

    public static function isBuiltinFact(string $keyword): bool
    {
        return in_array($keyword, self::BUILTIN_FACTS, true);
    }

    public static function isFeature(string $keyword): bool
    {
        return in_array($keyword, self::FEATURE_SIGNATURES, true);
    }

    public static function isKnownKeyword(string $keyword): bool
    {
        return in_array($keyword, self::EVENT_FIELDS, true)
            || self::isBuiltinOrFeature($keyword);
    }

    /**
     * Build canonical lookup key for a 6-tuple feature signature.
     *
     * @param array<int, string> $events
     */
    public static function signatureKey(
        string $metric,
        array $events,
        string $keyField,
        string $filter,
        int $windowMinutes,
        bool $inclusive
    ): string {
        $sorted = array_values(array_unique($events));
        sort($sorted, SORT_STRING);
        return implode('|', [
            $metric,
            implode(',', $sorted),
            $keyField,
            $filter,
            (string)$windowMinutes,
            $inclusive ? '1' : '0',
        ]);
    }
}
