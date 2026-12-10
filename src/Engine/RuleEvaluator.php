<?php
declare(strict_types=1);

namespace NightWatch\Engine;

use NightWatch\Compiler\KeywordCatalog;
use NightWatch\Compiler\UnicodeNormalizer;

/**
 * Evaluates compiled ruleset against a FeatureComputer strictly per Rule Language §1.2–§1.4.
 */
final class RuleEvaluator
{
    private const DECISION_SEVERITY = [
        'APPROVE' => 1,
        'HOLD' => 2,
        'DECLINE' => 3,
    ];

    /**
     * Evaluate all enabled rules in priority / ascending code-point id order.
     *
     * @param array{version: string, default: array{decision: string, reason: string}, rules: array<int, array<string, mixed>>} $ruleset
     * @return array{
     *   decision: string,
     *   reason_codes: array<int, string>,
     *   matched_rules: array<int, string>,
     *   freeze: bool,
     *   facts: array<string, mixed>
     * }
     */
    public function evaluate(array $ruleset, FeatureComputer $fc): array
    {
        $enabledRules = array_values(array_filter(
            $ruleset['rules'],
            static fn(array $r): bool => (bool)$r['enabled']
        ));

        usort($enabledRules, static function (array $a, array $b): int {
            $cmp = ((int)$a['priority']) <=> ((int)$b['priority']);
            return $cmp !== 0 ? $cmp : strcmp((string)$a['id'], (string)$b['id']);
        });

        // Compute every built-in fact and f.* feature read by any enabled rule
        $neededKeys = [];
        foreach ($enabledRules as $rule) {
            $this->collectFactNames($rule['when'], $neededKeys);
        }

        $factsOut = [];
        foreach (array_keys($neededKeys) as $kw) {
            if (KeywordCatalog::isBuiltinOrFeature($kw)) {
                $factsOut[$kw] = $fc->get($kw);
            }
        }

        $matchedRules = [];
        $reasonsByDecision = [
            'APPROVE' => [],
            'HOLD' => [],
            'DECLINE' => [],
        ];
        $finalDecision = null;
        $freeze = false;

        foreach ($enabledRules as $rule) {
            if (!$this->evalCondition($rule['when'], $fc)) {
                continue;
            }

            $matchedRules[] = (string)$rule['id'];
            $then = $rule['then'];
            $ruleDecision = (string)$then['decision'];
            $ruleReason = (string)$then['reason'];

            if ($finalDecision === null || self::DECISION_SEVERITY[$ruleDecision] > self::DECISION_SEVERITY[$finalDecision]) {
                $finalDecision = $ruleDecision;
            }

            if ($ruleDecision === 'DECLINE' && !empty($then['freeze'])) {
                $freeze = true;
            }

            if ($ruleReason !== 'NONE' && !in_array($ruleReason, $reasonsByDecision[$ruleDecision], true)) {
                $reasonsByDecision[$ruleDecision][] = $ruleReason;
            }

            if (!empty($rule['stop'])) {
                break;
            }
        }

        if ($matchedRules === []) {
            $finalDecision = (string)$ruleset['default']['decision'];
            $reasonCodes = [(string)$ruleset['default']['reason']];
            $freeze = false;
        } else {
            $winningReasons = $reasonsByDecision[$finalDecision] ?? [];
            $reasonCodes = $winningReasons !== [] ? $winningReasons : ['NONE'];
        }

        return [
            'decision' => $finalDecision,
            'reason_codes' => $reasonCodes,
            'matched_rules' => $matchedRules,
            'freeze' => $freeze,
            'facts' => $factsOut,
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, bool> $out
     */
    private function collectFactNames(array $node, array &$out): void
    {
        if (isset($node['fact']) && is_string($node['fact'])) {
            $out[$node['fact']] = true;
            return;
        }
        if (isset($node['all']) && is_array($node['all'])) {
            foreach ($node['all'] as $child) {
                if (is_array($child)) {
                    $this->collectFactNames($child, $out);
                }
            }
            return;
        }
        if (isset($node['any']) && is_array($node['any'])) {
            foreach ($node['any'] as $child) {
                if (is_array($child)) {
                    $this->collectFactNames($child, $out);
                }
            }
            return;
        }
        if (isset($node['not']) && is_array($node['not'])) {
            $this->collectFactNames($node['not'], $out);
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function evalCondition(array $node, FeatureComputer $fc): bool
    {
        if (array_key_exists('all', $node)) {
            foreach ($node['all'] as $child) {
                if (!$this->evalCondition($child, $fc)) {
                    return false;
                }
            }
            return true;
        }
        if (array_key_exists('any', $node)) {
            foreach ($node['any'] as $child) {
                if ($this->evalCondition($child, $fc)) {
                    return true;
                }
            }
            return false;
        }
        if (array_key_exists('not', $node)) {
            return !$this->evalCondition($node['not'], $fc);
        }

        $factName = (string)($node['fact'] ?? '__undefined__');
        $op = (string)($node['op'] ?? '');
        $target = $node['value'] ?? null;

        $factVal = KeywordCatalog::isKnownKeyword($factName) ? $fc->get($factName) : null;
        return $this->evalLeaf($factVal, $op, $target);
    }

    private function evalLeaf(mixed $factVal, string $op, mixed $target): bool
    {
        if ($op === 'is_missing') {
            return $factVal === null;
        }

        // For every other operator, missing/null fact is always false (even neq and not_in)
        if ($factVal === null) {
            return false;
        }

        switch ($op) {
            case 'eq':
                if (gettype($factVal) !== gettype($target)) {
                    return false;
                }
                return $factVal === $target;

            case 'neq':
                if (gettype($factVal) !== gettype($target)) {
                    return false;
                }
                return $factVal !== $target;

            case 'gt':
                return is_int($factVal) && is_int($target) && $factVal > $target;

            case 'gte':
                return is_int($factVal) && is_int($target) && $factVal >= $target;

            case 'lt':
                return is_int($factVal) && is_int($target) && $factVal < $target;

            case 'lte':
                return is_int($factVal) && is_int($target) && $factVal <= $target;

            case 'in':
                if (!is_scalar($factVal) || !is_array($target)) {
                    return false;
                }
                return in_array($factVal, $target, true);

            case 'not_in':
                if (!is_scalar($factVal) || !is_array($target)) {
                    return false;
                }
                return !in_array($factVal, $target, true);

            case 'contains_any':
                if (!is_string($factVal) || !is_array($target) || $target === []) {
                    return false;
                }
                $haystack = UnicodeNormalizer::nfcLower($factVal);
                foreach ($target as $needle) {
                    if (!is_string($needle)) {
                        continue;
                    }
                    if ($needle === '' || str_contains($haystack, UnicodeNormalizer::nfcLower($needle))) {
                        return true;
                    }
                }
                return false;
        }

        return false;
    }
}
