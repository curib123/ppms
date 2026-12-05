<?php
declare(strict_types=1);

namespace App\Modules\Forms;

use App\Modules\Core\Values;
use DomainException;

/**
 * A sheet draws a controlled paper form: the printed cells, and which of them
 * receive each field. A table's row order is its line order on the sheet.
 */
final class SheetLayout
{
    public static function load(string $id): array
    {
        static $cache = [];
        $file = __DIR__ . '/Sheets/' . $id . '.json';
        if (!preg_match('/^[a-z0-9-]{1,80}$/D', $id) || !is_file($file)) {
            throw new DomainException('Unknown sheet layout.');
        }
        return $cache[$id] ??= Values::decode(file_get_contents($file)) + ['id' => $id];
    }

    /**
     * The sheet for a schema, only while the schema still holds the inputs and
     * lines it was drawn with. A revision that changed them uses the standard
     * worksheet, so no field or row can be hidden by an outdated drawing.
     */
    public static function forSchema(array $schema): ?array
    {
        if (empty($schema['sheet'])) {
            return null;
        }
        $layout = self::load($schema['sheet']);
        return self::fits($layout, $schema) ? $layout : null;
    }

    public static function fits(array $layout, array $schema): bool
    {
        [$inputs, $totals] = self::controls($layout);
        $required = [];
        $known = [];
        foreach ($schema['header'] as $field) {
            $known[$field['key']] = [0 => true];
            if (!isset($field['formula'])) {
                $required[] = $field['key'];
            }
        }
        foreach (Schema::tables($schema) as $table) {
            $max = $table['max_rows'] ?? 500;
            if (($table['min_rows'] ?? 0) !== 0) {
                return false;
            }
            foreach ($table['columns'] as $field) {
                $known[$field['key']] = array_fill(1, $max, true);
                if (!isset($field['formula'])) {
                    $required[] = $field['key'];
                }
            }
        }
        if (array_diff($required, array_keys($inputs))
            || array_diff($totals, array_column($schema['summary'], 'key'))) {
            return false;
        }
        foreach ($inputs as $key => $lines) {
            if (!isset($known[$key]) || array_diff_key($lines, $known[$key]) || array_diff_key($known[$key], $lines)) {
                return false;
            }
        }
        $fields = array_column([...$schema['header'], ...Schema::columns($schema)], null, 'key');
        foreach (self::choices($layout) as $key => $values) {
            if (($fields[$key]['type'] ?? null) !== 'select' || array_diff($values, $fields[$key]['options'])
                || array_diff($fields[$key]['options'], $values)) {
                return false;
            }
        }
        return true;
    }

    /** @return array{0: array<string, array<int, true>>, 1: list<string>} inputs by field and line (0 = header), and totals */
    public static function controls(array $layout): array
    {
        $inputs = [];
        $totals = [];
        self::walk($layout['pages'], static function (array $control) use (&$inputs, &$totals): void {
            if (isset($control['f'])) {
                $inputs[$control['f']][$control['n'] ?? 0] = true;
            } elseif (isset($control['sum'])) {
                $totals[] = $control['sum'];
            }
        });
        return [$inputs, array_values(array_unique($totals))];
    }

    private static function choices(array $layout): array
    {
        $choices = [];
        self::walk($layout['pages'], static function (array $control) use (&$choices): void {
            if (isset($control['choice'])) {
                $choices[$control['f']][$control['choice']] = $control['choice'];
            }
        });
        return array_map('array_values', $choices);
    }

    private static function walk(array $node, callable $visit): void
    {
        foreach ($node as $key => $value) {
            if ($key === 'k') {
                $visit($value);
            } elseif (is_array($value)) {
                self::walk($value, $visit);
            }
        }
    }

    /** An unused printed line: nothing was written in any of its cells. */
    public static function blank(array $fields, array $row): bool
    {
        foreach ($fields as $field) {
            $value = $row[$field['key']] ?? null;
            if (!isset($field['formula']) && $value !== null && (!is_string($value) || trim($value) !== '')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Keep unused lines between entries, because position is the printed line
     * number, and drop the unused lines after the last entry of each table.
     */
    public static function trimRows(array $definitions, array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['_table'] ?? 'main'][] = $row;
        }
        $result = [];
        foreach ($definitions as $key => $definition) {
            $lines = $grouped[$key] ?? [];
            while ($lines && self::blank($definition['columns'], $lines[array_key_last($lines)])) {
                array_pop($lines);
            }
            array_push($result, ...$lines);
        }
        return $result;
    }
}
