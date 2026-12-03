<?php
declare(strict_types=1);

namespace App\Modules\Forms;

use App\Modules\Core\Values;
use DomainException;

/** The artwork and named field positions are versioned together. */
final class PaperLayout
{
    public static function load(?string $id): ?array
    {
        if ($id === null) {
            return null;
        }
        if (!preg_match('/^[a-z0-9-]{1,80}$/D', $id)) {
            throw new DomainException('Unknown paper layout.');
        }
        $file = __DIR__ . '/PaperLayouts/' . $id . '.json';
        if (!is_file($file)) {
            throw new DomainException('Unknown paper layout.');
        }
        return Values::decode(file_get_contents($file)) + ['id' => $id];
    }

    public static function validate(array $layout, array $schema): void
    {
        $tables = array_column(Schema::tables($schema), null, 'key');
        $headers = [];
        $summaries = [];
        $paperTables = [];
        foreach ($layout['pages'] as $page) {
            $headers = array_merge($headers, array_column($page['header'] ?? [], 'field'));
            $summaries = array_merge($summaries, array_column($page['summary'] ?? [], 'field'));
            $table = $tables[$page['table']] ?? null;
            $fields = array_column($table['columns'] ?? [], null, 'key');
            if (($table['max_rows'] ?? null) !== $page['rows']
                || ($table['min_rows'] ?? 0) !== 0
                || ($fields[$page['line_field']]['type'] ?? null) !== 'number'
                || isset($fields[$page['line_field']]['formula'])) {
                throw new DomainException('Keep the line-number field and row limits for the ' . $page['label'] . ' paper grid.');
            }
            unset($fields[$page['line_field']]);
            $mapped = array_unique(array_column($page['columns'], 'field'));
            $editable = array_keys(array_filter($fields, static fn (array $field): bool => !isset($field['formula'])));
            if (array_diff($editable, $mapped) || array_diff($mapped, array_keys($fields))) {
                throw new DomainException('Keep the mapped fields in the ' . $page['label'] . ' paper grid.');
            }
            $choices = [];
            foreach ($page['columns'] as $column) {
                if (isset($column['choice'])) {
                    $choices[$column['field']][] = $column['choice'];
                }
            }
            foreach ($choices as $key => $options) {
                if ($fields[$key]['type'] !== 'select' || array_diff($options, $fields[$key]['options'])
                    || array_diff($fields[$key]['options'], $options)) {
                    throw new DomainException('The ' . $page['label'] . ' checkbox labels must match the field options.');
                }
            }
            $paperTables[] = $page['table'];
        }
        foreach ([
            [$paperTables, array_keys($tables)],
            [$headers, array_column($schema['header'], 'key')],
            [$summaries, array_column($schema['summary'], 'key')],
        ] as [$mapped, $defined]) {
            if (array_diff($mapped, $defined) || array_diff($defined, $mapped)) {
                throw new DomainException('The paper layout needs its original tables, header fields, and totals.');
            }
        }
    }

    /** Save only used lines, keeping their positions on a fixed-size sheet. */
    public static function placeRows(array $layout, array $tables, array $rows): array
    {
        $pages = array_column($layout['pages'], null, 'table');
        $inputFields = [];
        foreach ($pages as $key => $page) {
            foreach ($tables[$key]['columns'] as $field) {
                if ($field['key'] !== $page['line_field'] && !isset($field['formula'])) {
                    $inputFields[$key][] = $field['key'];
                }
            }
        }
        $used = [];
        $occupied = [];
        foreach ($rows as $row) {
            $key = $row['_table'] ?? 'main';
            $hasValue = false;
            foreach ($inputFields[$key] as $field) {
                $value = $row[$field] ?? null;
                if ($value !== null && (!is_string($value) || trim($value) !== '')) {
                    $hasValue = true;
                    break;
                }
            }
            if (!$hasValue) {
                continue;
            }
            $lineField = $pages[$key]['line_field'];
            $line = $row[$lineField] ?? null;
            if ($line !== null && $line !== '') {
                if ((!is_int($line) && (!is_string($line) || !ctype_digit($line)))
                    || (int) $line < 1 || (int) $line > $pages[$key]['rows']
                    || isset($occupied[$key][(int) $line])) {
                    throw new DomainException('Use a unique printed line number in the ' . $pages[$key]['label'] . ' grid.');
                }
                $row[$lineField] = (string) (int) $line;
                $occupied[$key][(int) $line] = true;
            } else {
                unset($row[$lineField]);
            }
            $used[] = $row;
        }

        $ordered = [];
        foreach ($used as $row) {
            $key = $row['_table'] ?? 'main';
            $page = $pages[$key];
            $lineField = $page['line_field'];
            if (!isset($row[$lineField])) {
                $line = 1;
                while (isset($occupied[$key][$line])) {
                    $line++;
                }
                if ($line > $page['rows']) {
                    throw new DomainException('The ' . $page['label'] . ' grid is full.');
                }
                $row[$lineField] = (string) $line;
                $occupied[$key][$line] = true;
            }
            $ordered[$key][(int) $row[$lineField]] = $row;
        }
        $result = [];
        foreach (array_keys($tables) as $key) {
            $lines = $ordered[$key] ?? [];
            ksort($lines, SORT_NUMERIC);
            array_push($result, ...array_values($lines));
        }
        return $result;
    }
}
