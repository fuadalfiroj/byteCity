<?php
declare(strict_types=1);

namespace NightWatch\Compiler;

use NightWatch\Database\Connection;
use PDO;
use stdClass;

/**
 * Compiles an entire English ruleset from SESSION_START or RULES_UPDATE into deterministic AST rules.
 */
final class RuleCompiler
{
    /**
     * Compile every rule in the ruleset (all-or-nothing), caching individual rules by text SHA-256.
     *
     * @return array{
     *   version: string,
     *   default: array{decision: string, reason: string},
     *   rules: array<int, array<string, mixed>>
     * }
     * @throws CompilationFailedException
     */
    public function compileRuleset(stdClass $ruleset, ?PDO $pdo = null): array
    {
        $compiledRules = [];

        foreach ($ruleset->rules as $ruleObj) {
            $compiled = $this->compileSingleRule($ruleObj, $pdo);
            $compiledRules[] = $compiled;
        }

        // Sort enabled/all rules cleanly by priority ASC, then id ascending UTF-8 code-point order
        usort($compiledRules, static function (array $a, array $b): int {
            $cmp = $a['priority'] <=> $b['priority'];
            return $cmp !== 0 ? $cmp : strcmp($a['id'], $b['id']);
        });

        return [
            'version' => (string)$ruleset->version,
            'default' => [
                'decision' => (string)$ruleset->default->decision,
                'reason' => (string)$ruleset->default->reason,
            ],
            'rules' => $compiledRules,
        ];
    }

    /**
     * Compile one rule object {id, priority, enabled, text}.
     *
     * @return array<string, mixed>
     * @throws CompilationFailedException
     */
    public function compileSingleRule(stdClass $ruleObj, ?PDO $pdo = null): array
    {
        $text = (string)$ruleObj->text;
        $rev = (int)max(
            @filemtime(__FILE__) ?: 0,
            @filemtime(__DIR__ . '/RuleTokenizer.php') ?: 0,
            @filemtime(__DIR__ . '/ConditionParser.php') ?: 0,
            @filemtime(__DIR__ . '/LeafMapper.php') ?: 0,
            @filemtime(__DIR__ . '/KeywordCatalog.php') ?: 0
        );
        $hash = hash('sha256', $rev . "\0" . $text);

        if ($pdo !== null) {
            $stmt = $pdo->prepare('SELECT compiled_json FROM compiled_rule_cache WHERE text_hash = ?');
            $stmt->execute([$hash]);
            $cached = $stmt->fetchColumn();
            if (is_string($cached)) {
                $decoded = json_decode($cached, true);
                if (is_array($decoded)) {
                    $decoded['id'] = (string)$ruleObj->id;
                    $decoded['priority'] = (int)$ruleObj->priority;
                    $decoded['enabled'] = (bool)$ruleObj->enabled;
                    return $decoded;
                }
            }
        }

        $split = RuleTokenizer::splitRule($text);
        $parser = new ConditionParser();
        $when = $parser->parse($split['condition_text'], $split['quotes']);

        $compiledCore = [
            'when' => $when,
            'then' => $split['then'],
            'stop' => $split['stop'],
        ];

        if ($pdo !== null) {
            $ins = $pdo->prepare('INSERT IGNORE INTO compiled_rule_cache (text_hash, compiled_json) VALUES (?, ?)');
            $ins->execute([$hash, json_encode($compiledCore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }

        return [
            'id' => (string)$ruleObj->id,
            'priority' => (int)$ruleObj->priority,
            'enabled' => (bool)$ruleObj->enabled,
            'when' => $when,
            'then' => $split['then'],
            'stop' => $split['stop'],
        ];
    }
}
