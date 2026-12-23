<?php

declare(strict_types=1);

namespace App\Services;

/**
 * How one Custom Test reads analyzer results, from its test_results_config.
 *
 * Each result group lists the names analyzers give its test
 * (analyzer_names[group]), and each of its answers the values analyzers send for
 * it (qualitative.analyzerValues[group][answer]). An answer always reads as itself.
 * A lab types several, separated by commas or semicolons.
 *
 * Nothing is guessed: a name or value the test does not list reads as nothing.
 */
final readonly class CustomTestAnalyzerSetup
{
    public const UNKNOWN_TEST = 'custom_test_not_set_up';
    public const AMBIGUOUS_TEST = 'analyzer_name_ambiguous';
    public const UNKNOWN_RESULT = 'result_not_on_form';
    public const UNKNOWN_UNIT = 'unit_not_on_form';

    /**
     * @param array<string, mixed> $config  test_results_config, decoded
     * @param array<int, string>   $methods method id => name
     * @param array<int, string>   $units   the test's units, id => name
     */
    public function __construct(private array $config, private array $methods, private array $units)
    {
    }

    public function listsAnyName(): bool
    {
        foreach ((array) ($this->config['analyzer_names'] ?? []) as $names) {
            if (self::listed($names) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * The result groups that list one of these names.
     *
     * @param list<string> $names
     * @return list<int|string>
     */
    public function groupsNamed(array $names): array
    {
        $names = array_filter(array_map(self::normalized(...), $names), static fn(string $n): bool => $n !== '');
        $groups = [];
        foreach ((array) ($this->config['analyzer_names'] ?? []) as $group => $listed) {
            // A group removed from the test can leave its names behind.
            if (isset($this->config['sub_test_name'][$group]) && array_intersect($names, self::listed($listed)) !== []) {
                $groups[] = $group;
            }
        }
        return $groups;
    }

    /**
     * The method, result and unit to record, or the reason nothing can be.
     *
     * @return array{method: string, result: string, unit: ?int}|string
     */
    public function read(int|string $group, string $result, string $unit): array|string
    {
        // The method is what the result form files a test under, so it has to be one,
        // and no other group's: their results could not be told apart.
        $methods = $this->methodsOf($group);
        foreach (array_keys((array) ($this->config['sub_test_name'] ?? [])) as $other) {
            if ((string) $other !== (string) $group && array_intersect($methods, $this->methodsOf($other)) !== []) {
                return self::UNKNOWN_TEST;
            }
        }
        $method = count($methods) === 1 ? trim($this->methods[$methods[0]] ?? '') : '';
        if ($method === '') {
            return self::UNKNOWN_TEST;
        }

        if (($this->config['result_type'][$group] ?? '') === 'quantitative') {
            $number = $this->number($result, $unit);
            return is_string($number) ? $number : ['method' => $method] + $number;
        }

        $answer = $this->answer($group, $result);
        return $answer === null
            ? self::UNKNOWN_RESULT
            : ['method' => $method, 'result' => $answer, 'unit' => null];
    }

    /** @return list<int> */
    private function methodsOf(int|string $group): array
    {
        $ids = array_map(intval(...), (array) ($this->config['methods'][$group] ?? []));
        return array_values(array_unique(array_filter($ids)));
    }

    /** The answer this value stands for. None when two answers claim it. */
    private function answer(int|string $group, string $result): ?string
    {
        $value = self::normalized($result);
        if ($value === '') {
            return null;
        }
        $matches = [];
        foreach ((array) ($this->config['qualitative']['expectedResult'][$group] ?? []) as $key => $answer) {
            $answer = trim((string) $answer);
            if ($answer === '') {
                continue;
            }
            $listed = self::listed($this->config['qualitative']['analyzerValues'][$group][$key] ?? '');
            if ($value === self::normalized($answer) || in_array($value, $listed, true)) {
                $matches[$answer] = $answer;
            }
        }
        return count($matches) === 1 ? (string) reset($matches) : null;
    }

    /**
     * A plain number, in a unit of the test when the analyzer names one. The result
     * form holds no "<20" and converts no units, so neither is read.
     *
     * @return array{result: string, unit: ?int}|string
     */
    private function number(string $result, string $unit): array|string
    {
        if (preg_match('/^([+-]?\d+(?:\.\d+)?(?:e[+-]?\d+)?)(?:\s*([^\d\s.,].*))?$/i', trim($result), $parts) !== 1) {
            return self::UNKNOWN_RESULT;
        }
        $inResult = self::unitKey($parts[2] ?? '');
        $reported = self::unitKey($unit);
        if ($inResult !== '' && $reported !== '' && $inResult !== $reported) {
            return self::UNKNOWN_UNIT;
        }
        $reported = $reported !== '' ? $reported : $inResult;
        if ($reported === '') {
            return ['result' => $parts[1], 'unit' => null];
        }
        foreach ($this->units as $id => $name) {
            if (self::unitKey($name) === $reported) {
                return ['result' => $parts[1], 'unit' => $id];
            }
        }
        return self::UNKNOWN_UNIT;
    }

    /**
     * The typed list, and the whole text too: an analyzer value can hold a comma.
     *
     * @return list<string>
     */
    private static function listed(mixed $typed): array
    {
        if (!is_string($typed)) {
            return [];
        }
        // Decoded first: the form saves "<" as "&lt;", whose semicolon is no separator.
        $typed = html_entity_decode($typed, ENT_QUOTES | ENT_HTML5);
        $values = array_map(self::normalized(...), [$typed, ...(preg_split('/[,;\r\n]+/', $typed) ?: [])]);
        return array_values(array_unique(array_filter($values, static fn(string $v): bool => $v !== '')));
    }

    private static function normalized(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }

    /**
     * Units compared without spaces or case, and with either micro sign. A leading
     * capital M stays apart, because MIU is not mIU.
     */
    private static function unitKey(string $unit): string
    {
        $mega = preg_match('/^\s*M(?!ol)/', html_entity_decode($unit, ENT_QUOTES | ENT_HTML5)) === 1 ? 'mega:' : '';
        return $mega . str_replace([' ', "\u{00B5}", "\u{03BC}"], ['', 'u', 'u'], self::normalized($unit));
    }
}
