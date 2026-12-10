<?php
declare(strict_types=1);

namespace NightWatch\Validation;

use NightWatch\Http\ApiErrorException;
use NightWatch\Support\TimeUtil;
use stdClass;

/**
 * Validates incoming event payloads strictly against Problem Statement Section 7 & Section 8.4.
 */
final class EventValidator
{
    public const VALID_TYPES = [
        'ANALYST_VERDICT',
        'BENEFICIARY_ADD',
        'BILL_PAY',
        'CARD_TXN',
        'DEVICE_CHANGE',
        'LOGIN',
        'MFS_CASHOUT',
        'PASSWORD_RESET',
        'REMITTANCE_IN',
        'RULES_UPDATE',
        'SALARY_CREDIT',
        'SESSION_END',
        'SESSION_START',
        'SIM_SWAP',
        'TRANSFER',
    ];

    public const MONEY_IN_TYPES = ['SALARY_CREDIT', 'REMITTANCE_IN'];
    public const MONEY_OUT_TYPES = ['TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'];
    public const MONEY_TYPES = ['SALARY_CREDIT', 'REMITTANCE_IN', 'TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'];

    /**
     * Exact top-level non-envelope fields defined per event type (§7.3). Any unlisted field is ignored (§7.2).
     *
     * @var array<string, array<int, string>>
     */
    public const ALLOWED_TOP_FIELDS_BY_TYPE = [
        'ANALYST_VERDICT' => ['ref_seq', 'verdict'],
        'BENEFICIARY_ADD' => ['customer', 'beneficiary'],
        'BILL_PAY' => ['customer', 'account_id', 'amount', 'biller_category'],
        'CARD_TXN' => ['customer', 'account_id', 'amount', 'card_id', 'merchant', 'entry_mode'],
        'DEVICE_CHANGE' => ['customer', 'old_device_id', 'new_device_id'],
        'LOGIN' => ['customer', 'device_id', 'geo', 'success'],
        'MFS_CASHOUT' => ['customer', 'account_id', 'amount', 'agent_id', 'geo', 'memo'],
        'PASSWORD_RESET' => ['customer', 'device_id', 'method'],
        'REMITTANCE_IN' => ['customer', 'account_id', 'amount', 'source_country'],
        'RULES_UPDATE' => ['rules'],
        'SALARY_CREDIT' => ['customer', 'account_id', 'amount', 'source'],
        'SESSION_END' => [],
        'SESSION_START' => ['config'],
        'SIM_SWAP' => ['customer'],
        'TRANSFER' => ['customer', 'account_id', 'amount', 'rail', 'device_id', 'geo', 'counterparty', 'memo'],
    ];

    public const ENVELOPE_FIELDS = ['session_id', 'seq', 'type', 'ts', 'received_at'];

    public static function isFieldAllowedForType(string $type, string $topField): bool
    {
        if (in_array($topField, self::ENVELOPE_FIELDS, true)) {
            return true;
        }
        return in_array($topField, self::ALLOWED_TOP_FIELDS_BY_TYPE[$type] ?? [], true);
    }

    private const SEGMENTS = ['STUDENT', 'SALARIED', 'BUSINESS', 'ELDERLY', 'EXPAT_FAMILY', 'GENERAL'];
    private const AGE_BANDS = ['18-25', '26-35', '36-45', '46-59', '60+'];
    private const RAILS = ['NPSB', 'BEFTN', 'RTGS', 'INTERNAL'];
    private const ENTRY_MODES = ['ONLINE', 'POS'];
    private const VERDICTS = ['FRAUD', 'LEGIT'];
    private const DECISIONS = ['APPROVE', 'HOLD', 'DECLINE'];
    private const REASONS = [
        'ACCOUNT_TAKEOVER',
        'MULE_ACTIVITY',
        'SOCIAL_ENGINEERING_SCAM',
        'CARD_TESTING',
        'DORMANT_REACTIVATION',
        'NONE',
    ];

    /**
     * Validate stateless structure, required fields, types, enums, and timestamps.
     *
     * @return array{session_id: string, seq: int, type: string, ts_sec: int, received_at_sec: int}
     * @throws ApiErrorException
     */
    public static function validateStateless(stdClass $event): array
    {
        $sessionId = self::requireNonEmptyString($event, 'session_id');
        $seq = self::requireIntMin($event, 'seq', 1);

        $rawType = self::requirePresent($event, 'type');
        if (!is_string($rawType)) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        if (!in_array($rawType, self::VALID_TYPES, true)) {
            throw new ApiErrorException(400, 'UNKNOWN_TYPE');
        }

        $ts = self::requireTimestamp($event, 'ts');
        $receivedAt = self::requireTimestamp($event, 'received_at');
        if ($receivedAt < $ts) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }

        if ($rawType === 'SESSION_START' && $seq !== 1) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }

        self::validateTypeSpecific($rawType, $event);

        return [
            'session_id' => $sessionId,
            'seq' => $seq,
            'type' => $rawType,
            'ts_sec' => $ts,
            'received_at_sec' => $receivedAt,
        ];
    }

    private static function validateTypeSpecific(string $type, stdClass $event): void
    {
        switch ($type) {
            case 'SESSION_START':
                self::validateSessionConfig(self::requireObject($event, 'config'));
                return;

            case 'SESSION_END':
                return;

            case 'RULES_UPDATE':
                self::validateRuleset(self::requireObject($event, 'rules'));
                return;

            case 'ANALYST_VERDICT':
                self::requireIntMin($event, 'ref_seq', 1);
                self::requireEnum($event, 'verdict', self::VERDICTS);
                return;

            case 'SIM_SWAP':
                self::validateCustomer(self::requireObject($event, 'customer'));
                return;

            case 'LOGIN':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'device_id');
                self::requireNonEmptyString($event, 'geo');
                self::requireBool($event, 'success');
                return;

            case 'DEVICE_CHANGE':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'old_device_id');
                self::requireNonEmptyString($event, 'new_device_id');
                return;

            case 'PASSWORD_RESET':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'device_id');
                self::requireNonEmptyString($event, 'method');
                return;

            case 'BENEFICIARY_ADD':
                self::validateCustomer(self::requireObject($event, 'customer'));
                $ben = self::requireObject($event, 'beneficiary');
                self::requireNonEmptyString($ben, 'account_id');
                self::requireString($ben, 'bank');
                self::requireString($ben, 'name');
                return;

            case 'BILL_PAY':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'account_id');
                self::requireIntMin($event, 'amount', 1);
                self::requireNonEmptyString($event, 'biller_category');
                return;

            case 'CARD_TXN':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'account_id');
                self::requireIntMin($event, 'amount', 1);
                self::requireNonEmptyString($event, 'card_id');
                $merchant = self::requireObject($event, 'merchant');
                self::requireNonEmptyString($merchant, 'id');
                self::requireNonEmptyString($merchant, 'category');
                self::requireNonEmptyString($merchant, 'country');
                self::requireEnum($event, 'entry_mode', self::ENTRY_MODES);
                return;

            case 'MFS_CASHOUT':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'account_id');
                self::requireIntMin($event, 'amount', 1);
                self::requireNonEmptyString($event, 'agent_id');
                self::requireNonEmptyString($event, 'geo');
                self::validateOptionalNullableString($event, 'memo');
                return;

            case 'REMITTANCE_IN':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'account_id');
                self::requireIntMin($event, 'amount', 1);
                self::requireNonEmptyString($event, 'source_country');
                return;

            case 'SALARY_CREDIT':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'account_id');
                self::requireIntMin($event, 'amount', 1);
                self::requireString($event, 'source');
                return;

            case 'TRANSFER':
                self::validateCustomer(self::requireObject($event, 'customer'));
                self::requireNonEmptyString($event, 'account_id');
                self::requireIntMin($event, 'amount', 1);
                self::requireEnum($event, 'rail', self::RAILS);
                self::requireNonEmptyString($event, 'device_id');
                self::requireNonEmptyString($event, 'geo');
                $cp = self::requireObject($event, 'counterparty');
                self::requireNonEmptyString($cp, 'account_id');
                self::requireString($cp, 'bank');
                self::requireString($cp, 'name');
                if (!property_exists($cp, 'first_seen')) {
                    throw new ApiErrorException(400, 'MISSING_FIELD');
                }
                if ($cp->first_seen !== null) {
                    if (!is_string($cp->first_seen) || !TimeUtil::isValidDateYmd($cp->first_seen)) {
                        throw new ApiErrorException(400, 'INVALID_FIELD');
                    }
                }
                self::validateOptionalNullableString($event, 'memo');
                return;
        }
    }

    private static function validateCustomer(stdClass $cust): void
    {
        self::requireNonEmptyString($cust, 'id');
        self::requireEnum($cust, 'segment', self::SEGMENTS);
        self::requireEnum($cust, 'age_band', self::AGE_BANDS);
        self::requireIntMin($cust, 'account_age_days', 0);
        self::requireIntMin($cust, 'last_active_days', 0);
        self::requireIntMin($cust, 'avg_monthly_out', 0);
        self::requireNonEmptyString($cust, 'home_geo');
    }

    private static function validateSessionConfig(stdClass $cfg): void
    {
        $startTs = self::requireTimestamp($cfg, 'night_start');
        $endTs = self::requireTimestamp($cfg, 'night_end');
        if ($endTs < $startTs) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        self::requireIntMin($cfg, 'hold_capacity_per_hour', 0);
        self::requireIntMin($cfg, 'gap_timeout_ms', 0);

        $accounts = self::requireArray($cfg, 'accounts');
        foreach ($accounts as $acct) {
            if (!($acct instanceof stdClass)) {
                throw new ApiErrorException(400, 'INVALID_FIELD');
            }
            self::requireNonEmptyString($acct, 'account_id');
            self::requireNonEmptyString($acct, 'customer_id');
            self::requireIntMin($acct, 'balance', 0);
        }

        self::validateRuleset(self::requireObject($cfg, 'rules'));
    }

    private static function validateRuleset(stdClass $rules): void
    {
        self::requireNonEmptyString($rules, 'version');
        $default = self::requireObject($rules, 'default');
        self::requireEnum($default, 'decision', self::DECISIONS);
        self::requireEnum($default, 'reason', self::REASONS);

        $list = self::requireArray($rules, 'rules');
        foreach ($list as $rule) {
            if (!($rule instanceof stdClass)) {
                throw new ApiErrorException(400, 'INVALID_FIELD');
            }
            self::requireNonEmptyString($rule, 'id');
            self::requireInt($rule, 'priority');
            self::requireBool($rule, 'enabled');
            self::requireNonEmptyString($rule, 'text');
        }
    }

    private static function requirePresent(stdClass $obj, string $key): mixed
    {
        if (!property_exists($obj, $key) || $obj->{$key} === null) {
            throw new ApiErrorException(400, 'MISSING_FIELD');
        }
        return $obj->{$key};
    }

    private static function requireString(stdClass $obj, string $key): string
    {
        $val = self::requirePresent($obj, $key);
        if (!is_string($val)) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $val;
    }

    private static function requireNonEmptyString(stdClass $obj, string $key): string
    {
        $val = self::requireString($obj, $key);
        if ($val === '') {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $val;
    }

    private static function validateOptionalNullableString(stdClass $obj, string $key): void
    {
        if (!property_exists($obj, $key) || $obj->{$key} === null) {
            return;
        }
        if (!is_string($obj->{$key})) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
    }

    private static function requireInt(stdClass $obj, string $key): int
    {
        $val = self::requirePresent($obj, $key);
        if (!is_int($val)) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $val;
    }

    private static function requireIntMin(stdClass $obj, string $key, int $min): int
    {
        $val = self::requireInt($obj, $key);
        if ($val < $min) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $val;
    }

    private static function requireBool(stdClass $obj, string $key): bool
    {
        $val = self::requirePresent($obj, $key);
        if (!is_bool($val)) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $val;
    }

    private static function requireTimestamp(stdClass $obj, string $key): int
    {
        $val = self::requireString($obj, $key);
        $ts = TimeUtil::parseDhakaTimestamp($val);
        if ($ts === null) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $ts;
    }

    private static function requireObject(stdClass $obj, string $key): stdClass
    {
        $val = self::requirePresent($obj, $key);
        if (!($val instanceof stdClass)) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $val;
    }

    /**
     * @return array<int, mixed>
     */
    private static function requireArray(stdClass $obj, string $key): array
    {
        $val = self::requirePresent($obj, $key);
        if (!is_array($val)) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $val;
    }

    /**
     * @param array<int, string> $allowed
     */
    private static function requireEnum(stdClass $obj, string $key, array $allowed): string
    {
        $val = self::requireString($obj, $key);
        if (!in_array($val, $allowed, true)) {
            throw new ApiErrorException(400, 'INVALID_FIELD');
        }
        return $val;
    }
}
