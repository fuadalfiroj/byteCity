<?php
declare(strict_types=1);

namespace NightWatch\Compiler;

use NightWatch\Config;
use PDO;
use stdClass;

/**
 * Hybrid pure-PHP rule compiler:
 * 1. Deterministic structural + 86-keyword semantic compiler (< 2ms).
 * 2. Optional Gemini API fallback (pure PHP curl + MySQL cache) when deterministic compilation
 *    fails or resolves an unfamiliar phrasing to __undefined__.
 */
final class RuleCompiler
{
    public function __construct(
        private readonly ?GeminiFallback $geminiFallback = null
    ) {
    }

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
        $cfg = Config::load()['compiler'];
        $hybridActive = ($cfg['mode'] === 'hybrid' && ($cfg['gemini_api_key'] !== '' || $this->geminiFallback !== null));
        $rev = self::compilerRevision();

        $compiledByIdx = [];
        $needsLlm = [];

        foreach ($ruleset->rules as $idx => $ruleObj) {
            $text = (string)$ruleObj->text;
            $hash = hash('sha256', $rev . ':' . ($hybridActive ? 'H' : 'D') . "\0" . $text);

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
                        $compiledByIdx[$idx] = $decoded;
                        continue;
                    }
                }
            }

            $detCore = null;
            $detException = null;
            try {
                $detCore = self::compileDeterministicCore($text);
                if (!self::containsUndefinedFact($detCore['when'])) {
                    self::storeCache($pdo, $hash, $detCore);
                    $compiledByIdx[$idx] = self::attachMeta($ruleObj, $detCore);
                    continue;
                }
            } catch (CompilationFailedException $e) {
                $detException = $e;
            }

            if ($hybridActive && preg_match('/\b(?:approve|hold|decline)\b/i', $text)) {
                $needsLlm[$idx] = [
                    'ruleObj' => $ruleObj,
                    'text' => $text,
                    'hash' => $hash,
                    'detCore' => $detCore,
                    'detException' => $detException,
                ];
            } elseif ($detCore !== null) {
                self::storeCache($pdo, $hash, $detCore);
                $compiledByIdx[$idx] = self::attachMeta($ruleObj, $detCore);
            } else {
                throw $detException ?? new CompilationFailedException('Unable to compile rule');
            }
        }

        if ($needsLlm !== []) {
            $fallback = $this->geminiFallback ?? new GeminiFallback();
            $texts = array_map(static fn(array $item): string => $item['text'], $needsLlm);
            $batchResults = $fallback->compileBatch($texts);

            foreach ($needsLlm as $idx => $item) {
                $res = $batchResults[$idx] ?? [];
                if (isset($res['ast'])) {
                    $finalCore = $item['detCore'] !== null
                        ? [
                            'when' => self::mergeUndefinedLeaves($item['detCore']['when'], $res['ast']['when']),
                            'then' => $item['detCore']['then'],
                            'stop' => $item['detCore']['stop'],
                        ]
                        : $res['ast'];
                    self::storeCache($pdo, $item['hash'], $finalCore);
                    $compiledByIdx[$idx] = self::attachMeta($item['ruleObj'], $finalCore);
                } elseif ($item['detCore'] !== null) {
                    $err = $res['error'] ?? null;
                    if ($err instanceof CompilationFailedException) {
                        error_log('[NightWatch] GeminiFallback error: ' . $err->getMessage());
                    }
                    $compiledByIdx[$idx] = self::attachMeta($item['ruleObj'], $item['detCore']);
                } else {
                    $err = $res['error'] ?? null;
                    if ($err instanceof CompilationFailedException) {
                        error_log('[NightWatch] GeminiFallback error: ' . $err->getMessage());
                    }
                    throw $item['detException'] ?? ($err instanceof CompilationFailedException ? $err : new CompilationFailedException('Unable to compile rule'));
                }
            }
        }

        $compiledRules = array_values($compiledByIdx);

        // Sort rules by priority ASC, then id ascending UTF-8 code-point order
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
        $cfg = Config::load()['compiler'];
        $hybridActive = ($cfg['mode'] === 'hybrid' && ($cfg['gemini_api_key'] !== '' || $this->geminiFallback !== null));

        $hash = hash('sha256', self::compilerRevision() . ':' . ($hybridActive ? 'H' : 'D') . "\0" . $text);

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

        $cacheable = true;
        $compiledCore = $this->compileCore($text, $hybridActive, $cacheable);

        if ($cacheable) {
            self::storeCache($pdo, $hash, $compiledCore);
        }

        return self::attachMeta($ruleObj, $compiledCore);
    }

    private static function compilerRevision(): int
    {
        return (int)max(
            @filemtime(__FILE__) ?: 0,
            @filemtime(__DIR__ . '/RuleTokenizer.php') ?: 0,
            @filemtime(__DIR__ . '/ConditionParser.php') ?: 0,
            @filemtime(__DIR__ . '/LeafMapper.php') ?: 0,
            @filemtime(__DIR__ . '/KeywordCatalog.php') ?: 0,
            @filemtime(__DIR__ . '/GeminiFallback.php') ?: 0
        );
    }

    /**
     * @return array{when: array<string, mixed>, then: array{decision: string, reason: string, freeze: bool}, stop: bool}
     * @throws CompilationFailedException
     */
    private static function compileDeterministicCore(string $text): array
    {
        $split = RuleTokenizer::splitRule($text);
        $parser = new ConditionParser();
        $when = $parser->parse($split['condition_text'], $split['quotes']);
        return [
            'when' => $when,
            'then' => $split['then'],
            'stop' => $split['stop'],
        ];
    }

    /**
     * @param array<string, mixed> $core
     * @return array<string, mixed>
     */
    private static function attachMeta(stdClass $ruleObj, array $core): array
    {
        return [
            'id' => (string)$ruleObj->id,
            'priority' => (int)$ruleObj->priority,
            'enabled' => (bool)$ruleObj->enabled,
            'when' => $core['when'],
            'then' => $core['then'],
            'stop' => $core['stop'],
        ];
    }

    /**
     * @param array<string, mixed> $core
     */
    private static function storeCache(?PDO $pdo, string $hash, array $core): void
    {
        if ($pdo === null) {
            return;
        }
        $ins = $pdo->prepare('INSERT IGNORE INTO compiled_rule_cache (text_hash, compiled_json) VALUES (?, ?)');
        $ins->execute([$hash, json_encode($core, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    /**
     * @return array{when: array<string, mixed>, then: array{decision: string, reason: string, freeze: bool}, stop: bool}
     * @throws CompilationFailedException
     */
    private function compileCore(string $text, bool $hybridActive, bool &$cacheable): array
    {
        $cacheable = true;
        $detCore = null;
        $detException = null;

        try {
            $detCore = self::compileDeterministicCore($text);
            if (!self::containsUndefinedFact($detCore['when'])) {
                return $detCore;
            }
        } catch (CompilationFailedException $e) {
            $detException = $e;
        }

        if ($hybridActive && preg_match('/\b(?:approve|hold|decline)\b/i', $text)) {
            $fallback = $this->geminiFallback ?? new GeminiFallback();
            try {
                $llmCore = $fallback->compile($text);
                if ($detCore !== null) {
                    // Preserve every leaf deterministic already resolved; only fill __undefined__ leaves from LLM
                    $mergedWhen = self::mergeUndefinedLeaves($detCore['when'], $llmCore['when']);
                    return [
                        'when' => $mergedWhen,
                        'then' => $detCore['then'],
                        'stop' => $detCore['stop'],
                    ];
                }
                return $llmCore;
            } catch (CompilationFailedException $llmErr) {
                error_log('[NightWatch] GeminiFallback error: ' . $llmErr->getMessage());
                // If deterministic parsed structure cleanly (with __undefined__), preserve it rather than failing 422,
                // and avoid poisoning compiled_rule_cache on transient LLM failure.
                if ($detCore !== null) {
                    $cacheable = false;
                    return $detCore;
                }
                throw $detException ?? $llmErr;
            }
        }

        if ($detCore !== null) {
            return $detCore;
        }
        throw $detException ?? new CompilationFailedException('Unable to compile rule');
    }

    /**
     * @param array<string, mixed> $node
     */
    public static function containsUndefinedFact(array $node): bool
    {
        if (isset($node['fact'])) {
            return $node['fact'] === '__undefined__';
        }
        foreach (['all', 'any'] as $group) {
            if (isset($node[$group]) && is_array($node[$group])) {
                foreach ($node[$group] as $child) {
                    if (is_array($child) && self::containsUndefinedFact($child)) {
                        return true;
                    }
                }
            }
        }
        if (isset($node['not']) && is_array($node['not'])) {
            return self::containsUndefinedFact($node['not']);
        }
        return false;
    }

    /**
     * Surgically fill only __undefined__ deterministic leaves from a structurally aligned LLM AST,
     * never overwriting facts that deterministic compilation already identified.
     *
     * @param array<string, mixed> $detNode
     * @param array<string, mixed> $llmNode
     * @return array<string, mixed>
     */
    public static function mergeUndefinedLeaves(array $detNode, array $llmNode): array
    {
        if (isset($detNode['fact'])) {
            if ($detNode['fact'] === '__undefined__' && isset($llmNode['fact']) && $llmNode['fact'] !== '__undefined__') {
                $detNode['fact'] = $llmNode['fact'];
            }
            return $detNode;
        }
        foreach (['all', 'any'] as $group) {
            if (isset($detNode[$group]) && is_array($detNode[$group])) {
                $llmChildren = (isset($llmNode[$group]) && is_array($llmNode[$group])) ? $llmNode[$group] : [];
                $merged = [];
                foreach ($detNode[$group] as $idx => $child) {
                    $llmChild = (isset($llmChildren[$idx]) && is_array($llmChildren[$idx])) ? $llmChildren[$idx] : [];
                    $merged[] = self::mergeUndefinedLeaves($child, $llmChild);
                }
                return [$group => $merged];
            }
        }
        if (isset($detNode['not']) && is_array($detNode['not'])) {
            $llmChild = (isset($llmNode['not']) && is_array($llmNode['not'])) ? $llmNode['not'] : [];
            return ['not' => self::mergeUndefinedLeaves($detNode['not'], $llmChild)];
        }
        return $detNode;
    }
}
