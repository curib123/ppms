<?php
declare(strict_types=1);

namespace App\Modules\Forms;

/** Display defaults for the four controlled Egg Preparation forms. */
final class EggFormPresentation
{
    private const MAIN_TABLE_LABELS = [
        'egg_whites' => 'Egg white releases',
        'frozen_eggyolk' => 'Frozen egg yolk batches',
    ];

    private const TABLE_LABELS = [
        'egg_preparation' => [
            'whole_eggs' => ['Whole eggs (pieces)', 'Whole egg receiving'],
            'eggwhites' => ['Egg breaking — Egg whites', 'Egg white production'],
            'eggyolks' => ['Egg breaking — Egg yolk', 'Egg yolk production'],
            'breakers' => ['Egg breakers', 'Egg breaking crew'],
        ],
        'egg_yolk' => [
            'ric' => ['RIC entries', 'RIC releases'],
            'wic' => ['WIC entries', 'WIC releases'],
        ],
    ];

    private const COLUMN_GROUPS = [
        'egg_preparation' => [
            'Egg count' => ['delivered', 'accepted', 'damaged', 'cracked'],
            'Delivery & timing' => ['egg_delivery', 'started', 'ended', 'yolk_delivery', 'yolk_started', 'yolk_ended'],
            'Production output' => ['egg_broke', 'eggwhite_qty', 'yolk_eggs_broken', 'eggyolk_qty'],
            'Container & batch' => ['pail', 'production_code', 'pitcher', 'pitcher_code'],
            'Cold storage' => ['wic_transfer', 'wic_temp', 'yolk_transfer', 'yolk_temp'],
            'Operating summary' => ['white_operating_time', 'white_personnel_count', 'yolk_operating_time', 'yolk_personnel_count'],
        ],
        'egg_whites' => [
            'Release' => ['time', 'qty'],
            'Pail' => ['pail', 'pail_code'],
            'Pitcher' => ['pitcher', 'pitcher_code'],
            'Handoff' => ['withdrawn_by', 'released_by'],
        ],
        'egg_yolk' => [
            'Product movement' => ['time', 'qty', 'code', 'wic_time', 'wic_qty', 'wic_code'],
            'Storage conditions' => ['storage', 'ric_temp', 'freezer_temp', 'wic_storage', 'wic_temp', 'wic_freezer_temp'],
            'Handoff' => ['released_by', 'customer', 'document_ref', 'wic_released_by', 'wic_customer', 'wic_document_ref'],
            'Calculated split' => ['chilled', 'frozen', 'wic_chilled', 'wic_frozen'],
        ],
        'frozen_eggyolk' => [
            'Sugar' => ['sugar_qty', 'sugar_code'],
            'Egg yolk' => ['yolk_qty', 'yolk_code'],
            'Processing' => ['temp', 'started', 'ended', 'operator'],
            'Quantity produced' => ['output_kg', 'output_packs'],
            'Packaging' => ['tape_color', 'supplier'],
            'Storage & traceability' => ['consume_before_code', 'storage_temp'],
        ],
    ];

    private const FIELD_LABELS = [
        'egg_preparation' => [
            'ending_whole_eggs' => ['Ending whole eggs', 'Whole eggs in stock'],
            'eggwhite_qty' => ['Egg whites (kg)', 'Egg whites produced'],
            'eggyolk_qty' => ['Egg yolk (kg)', 'Egg yolk produced'],
            'white_damaged' => ['Damaged / wastage', 'Waste weight'],
            'yolk_damaged' => ['Damaged / wastage', 'Waste weight'],
            'total_accepted' => ['Accepted whole eggs', 'Whole eggs accepted (pcs)'],
        ],
        'egg_whites' => [
            'ending_inventory' => ['Ending inventory', 'Egg whites in stock'],
            'qty' => ['Quantity', 'Quantity released'],
        ],
        'egg_yolk' => [
            'ending_inventory' => ['Eggyolk Ending Inventory (kg)', 'Egg yolk in stock'],
            'qty' => ['Qty (kg)', 'Quantity released'],
            'wic_qty' => ['Qty (kg)', 'Quantity released'],
            'code' => ['Code', 'Egg yolk code'],
            'wic_code' => ['Code', 'Egg yolk code'],
            'storage' => ['Storage', 'Storage type'],
            'wic_storage' => ['Storage', 'Storage type'],
            'ric_temp' => ['RIC Temp', 'RIC temperature'],
            'wic_temp' => ['WIC Temp', 'WIC temperature'],
            'freezer_temp' => ['Chest Freezer Temp', 'Chest freezer temperature'],
            'wic_freezer_temp' => ['Chest Freezer Temp', 'Chest freezer temperature'],
            'document_ref' => ['SI/OR/DR/SD no.', 'Document reference (SI/OR/DR/SD)'],
            'wic_document_ref' => ['SI/OR/DR/SD no.', 'Document reference (SI/OR/DR/SD)'],
            'chilled' => ['Chilled quantity (kg)', 'Chilled quantity'],
            'wic_chilled' => ['Chilled quantity (kg)', 'Chilled quantity'],
            'frozen' => ['Frozen quantity (kg)', 'Frozen quantity'],
            'wic_frozen' => ['Frozen quantity (kg)', 'Frozen quantity'],
            'total_chilled' => ['Total Chilled Eggyolk Released (kg)', 'Chilled egg yolk released (kg)'],
            'total_frozen' => ['Total Frozen Eggyolk Released (kg)', 'Frozen egg yolk released (kg)'],
        ],
        'frozen_eggyolk' => [
            'temp' => ['Temperature', 'Egg yolk temperature'],
            'output_kg' => ['Quantity produced (kg)', 'Weight produced'],
            'output_packs' => ['Quantity produced (packs)', 'Packs produced'],
        ],
    ];

    private const FIELD_UNITS = [
        'egg_preparation' => [
            'pcs' => ['ending_whole_eggs', 'delivered', 'accepted', 'damaged', 'cracked', 'egg_broke', 'yolk_eggs_broken'],
            'kg' => ['eggwhite_qty', 'eggyolk_qty', 'white_damaged', 'yolk_damaged'],
            '°C' => ['wic_temp', 'yolk_temp'],
        ],
        'egg_yolk' => [
            'kg' => ['ending_inventory', 'qty', 'wic_qty', 'chilled', 'wic_chilled', 'frozen', 'wic_frozen'],
        ],
        'frozen_eggyolk' => [
            'kg' => ['sugar_qty', 'yolk_qty', 'output_kg'],
            '°C' => ['storage_temp'],
        ],
    ];

    public static function mainTableLabel(string $templateKey): ?string
    {
        return self::MAIN_TABLE_LABELS[$templateKey] ?? null;
    }

    public static function apply(string $templateKey, array $schema): array
    {
        if (!isset(self::COLUMN_GROUPS[$templateKey])) {
            return $schema;
        }
        $labels = self::FIELD_LABELS[$templateKey];
        $groups = self::attributes(self::COLUMN_GROUPS[$templateKey]);
        $units = self::attributes(self::FIELD_UNITS[$templateKey] ?? []);

        foreach (['header', 'columns', 'summary'] as $section) {
            if (isset($schema[$section])) {
                $schema[$section] = self::fields($schema[$section], $labels, $groups, $units);
            }
        }
        if (isset($schema['tables'])) {
            foreach ($schema['tables'] as &$table) {
                $table['label'] = self::label($table['label'], self::TABLE_LABELS[$templateKey][$table['key']] ?? null);
                $table['columns'] = self::fields($table['columns'], $labels, $groups, $units);
            }
            unset($table);
        }
        return $schema;
    }

    private static function attributes(array $categories): array
    {
        $attributes = [];
        foreach ($categories as $attribute => $keys) {
            foreach ($keys as $key) {
                $attributes[$key] = $attribute;
            }
        }
        return $attributes;
    }

    private static function fields(array $fields, array $labels, array $groups, array $units): array
    {
        foreach ($fields as &$field) {
            $key = $field['key'];
            $field['label'] = self::label($field['label'], $labels[$key] ?? null);
            if (!isset($field['group']) && isset($groups[$key])) {
                $field['group'] = $groups[$key];
            }
            if (!isset($field['unit']) && isset($units[$key]) && in_array($field['type'] ?? null, ['decimal', 'number'], true)) {
                $field['unit'] = $units[$key];
            }
        }
        unset($field);
        return $fields;
    }

    private static function label(string $label, ?array $default): string
    {
        return $default !== null && $label === $default[0] ? $default[1] : $label;
    }
}
