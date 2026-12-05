<?php
use App\Modules\Forms\Schema;

/*
 * Draws a form as its controlled paper sheet. Every control carries the same
 * data attributes as the standard worksheet, so document.js drafts, validates
 * and prints both. A table's rows are its printed line numbers.
 *
 * $layout, $schema, $template, $record, $header, $tableRows, $readonly, $canAmend, $renderField
 */
$definitions = array_column($schema['header'], null, 'key');
$tableOf = [];
$lines = [];
foreach (Schema::tables($schema) as $table) {
    foreach ($table['columns'] as $field) {
        $definitions[$field['key']] = $field;
        $tableOf[$field['key']] = $table['key'];
    }
    $lines[$table['key']] = array_values($tableRows[$table['key']] ?? []);
}
// Amendments address stored rows; show that number beside each used line.
$recordRows = [];
$position = [];
if ($canAmend) {
    foreach (array_values($record['rows'] ?? []) as $index => $row) {
        $key = $row['_table'] ?? 'main';
        $position[$key] = ($position[$key] ?? 0) + 1;
        $values = array_diff_key($row, ['_table' => true]);
        if (array_filter($values, static fn (mixed $value): bool => $value !== null && $value !== '')) {
            $recordRows[$key][$position[$key]] = $index + 1;
        }
    }
}
$number = static function (mixed $value): string {
    $value = (string) $value;
    return preg_match('/^-?\d+\.\d+$/D', $value) ? rtrim(rtrim($value, '0'), '.') : $value;
};
$printedDate = static function (string $date): string {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed ? $parsed->format('d / m / y') : $date;
};
$state = ['date' => false, 'selects' => [], 'referenced' => []];

$control = static function (array $control, bool $inline) use (
    &$state, $definitions, $tableOf, $lines, $header, $record, $readonly, $renderField, $recordRows, $number, $printedDate
): array {
    if (isset($control['date'])) {
        $date = (string) $record['production_date'];
        if ($readonly) {
            $html = '<time class="record-value sheet-date-value" datetime="' . esc($date, 'attr') . '">' . esc($printedDate($date)) . '</time>';
        } elseif (!$state['date']) {
            $html = '<input class="form-control sheet-date-input" name="production_date" id="production-date" type="date" required aria-label="Production date" value="' . esc($date, 'attr') . '">';
        } else {
            $html = '<span class="sheet-date-value" data-date-mirror>' . esc($printedDate($date)) . '</span>';
        }
        $state['date'] = true;
        return ['attributes' => 'data-field-cell="production_date"', 'html' => $html];
    }
    if (isset($control['sum'])) {
        $value = $record['summary'][$control['sum']] ?? null;
        $html = '<strong class="sheet-total" data-summary="' . esc($control['sum'], 'attr') . '">' . esc($value === null ? '—' : $number($value)) . '</strong>';
        return ['attributes' => '', 'html' => $html];
    }

    $key = $control['f'];
    $field = $definitions[$key];
    $line = $control['n'] ?? null;
    $table = $line === null ? null : $tableOf[$key];
    $value = $line === null ? ($header[$key] ?? '') : ($lines[$table][$line - 1][$key] ?? '');
    if ($line !== null) {
        $name = ($table === 'main' ? 'rows' : 'tables[' . $table . ']') . '[' . ($line - 1) . '][' . $key . ']';
        $field['label'] .= ', line ' . $line;
    } else {
        $name = 'header[' . $key . ']';
    }
    $attributes = 'data-field-cell="' . esc($key, 'attr') . '" data-field-type="' . esc($field['type'], 'attr') . '" data-label="' . esc($field['label'], 'attr') . '"'
        . ($line === null ? ' data-header-field' : ' data-table="' . esc($table, 'attr') . '" data-line="' . $line . '"');

    $html = '';
    if ($line !== null && isset($recordRows[$table][$line]) && !isset($state['referenced'][$table][$line])) {
        $state['referenced'][$table][$line] = true;
        $html .= '<small class="sheet-row-reference d-print-none">Record row ' . $recordRows[$table][$line] . '</small>';
    }
    if (isset($control['choice'])) {
        $checked = (string) $value === $control['choice'];
        if ($readonly) {
            $html .= '<span class="record-value sheet-mark" aria-label="' . esc($field['label'] . ' ' . $control['choice'], 'attr') . '">' . ($checked ? '✓' : '') . '</span>';
        } else {
            if (!isset($state['selects'][$name])) {
                $state['selects'][$name] = true;
                $html .= '<select class="sheet-choice-value" name="' . esc($name, 'attr') . '" data-field="' . esc($key, 'attr') . '" data-search="off" tabindex="-1" aria-hidden="true"><option value=""></option>';
                foreach ($field['options'] as $option) {
                    $html .= '<option value="' . esc($option, 'attr') . '"' . ((string) $value === $option ? ' selected' : '') . '>' . esc($option) . '</option>';
                }
                $html .= '</select>';
            }
            $html .= '<input type="checkbox" class="sheet-check" data-choice="' . esc($key, 'attr') . '" data-choice-name="' . esc($name, 'attr') . '" value="' . esc($control['choice'], 'attr') . '"'
                . ' aria-label="' . esc($field['label'] . ', ' . $control['choice'], 'attr') . '"' . ($checked ? ' checked' : '') . '>';
        }
    } else {
        $html .= $renderField($field, $name, $value, !empty($control['multi']));
    }
    return ['attributes' => $attributes, 'html' => $html];
};

$paragraphs = static function (array $list) use ($control): string {
    $out = '';
    foreach ($list as $paragraph) {
        $style = '';
        if (isset($paragraph['a'])) {
            $style .= 'text-align:' . ($paragraph['a'] === 'justify' ? 'justify' : ($paragraph['a'] === 'center' ? 'center' : 'right')) . ';';
        }
        if (!empty($paragraph['indent'])) {
            $style .= 'padding-inline-start:' . ((int) $paragraph['indent'] * 1.4) . 'em;';
        }
        $html = '';
        foreach ($paragraph['r'] as $run) {
            if (is_string($run)) {
                $html .= esc($run);
                continue;
            }
            if (isset($run['k'])) {
                $part = $control($run['k'], true);
                $kind = isset($run['k']['date']) ? ' sheet-inline-date' : (isset($run['k']['choice']) ? ' sheet-inline-choice' : '');
                // A printed blank keeps its length, about half an em per underscore.
                $width = isset($run['k']['len']) ? ' style="min-width:0;width:min(' . ($run['k']['len'] * 0.5) . 'em, 100%)"' : '';
                $html .= '<span class="sheet-inline' . $kind . '"' . $width . ' ' . $part['attributes'] . '>' . $part['html'] . '</span>';
                continue;
            }
            $css = (!empty($run['b']) ? 'font-weight:700;' : '') . (!empty($run['i']) ? 'font-style:italic;' : '')
                . (!empty($run['u']) ? 'text-decoration:underline;' : '')
                . (isset($run['s']) ? 'font-size:' . round($run['s'] * 1.4, 1) . 'px;' /* CSS px per document point */ : '');
            $text = esc($run['t']);
            if (isset($run['v'])) {
                $tag = $run['v'] === 'sub' ? 'sub' : 'sup';
                $text = '<' . $tag . '>' . $text . '</' . $tag . '>';
            }
            $html .= $css === '' ? $text : '<span style="' . $css . '">' . $text . '</span>';
        }
        $out .= '<p class="sheet-p"' . ($style !== '' ? ' style="' . $style . '"' : '') . '>' . ($html !== '' ? $html : '&nbsp;') . '</p>';
    }
    return $out;
};

$omitted = $layout['print']['omit'] ?? [];
$block = static function (array $node) use (&$block, $paragraphs, $control, $omitted): string {
    if (isset($node['box'])) {
        return '<div class="sheet-box">' . implode('', array_map($block, $node['box'])) . '</div>';
    }
    if (isset($node['img'])) {
        return '<img class="sheet-figure" src="' . esc(base_url('assets/images/' . basename($node['img'])), 'attr') . '" alt="' . esc($node['alt'] ?? '', 'attr') . '">';
    }
    if (isset($node['p'])) {
        return '<div class="sheet-text">' . $paragraphs($node['p']) . '</div>';
    }
    $total = array_sum($node['cols']) ?: 1;
    $html = '<table class="sheet-table"><colgroup>';
    foreach ($node['cols'] as $width) {
        $html .= '<col style="width:' . round($width / $total * 100, 4) . '%">';
    }
    $html .= '</colgroup><tbody>';
    $occupied = [];
    foreach ($node['rows'] as $r => $row) {
        $cells = '';
        $column = 0;
        $hasLine = false;
        $omit = false;
        foreach ($row['cells'] as $cell) {
            // Word may start a row part-way across the grid.
            while ($column < $cell['c']) {
                if (($occupied[$column] ?? 0) <= $r) {
                    $cells .= '<td class="sheet-nb-t sheet-nb-b sheet-nb-l"></td>';
                }
                ++$column;
            }
            for ($i = 0; $i < $cell['w']; ++$i) {
                $occupied[$cell['c'] + $i] = $r + ($cell['h'] ?? 1);
            }
            $column = $cell['c'] + $cell['w'];
            $classes = [];
            foreach (str_split($cell['nb'] ?? '') as $side) {
                if ($side !== '') {
                    $classes[] = 'sheet-nb-' . $side;
                }
            }
            if (isset($cell['v'])) {
                $classes[] = $cell['v'] === 'bottom' ? 'align-bottom' : ($cell['v'] === 'middle' ? 'align-middle' : 'align-top');
            }
            if (!empty($cell['vert'])) {
                $classes[] = 'sheet-vertical';
            }
            $attributes = '';
            $content = isset($cell['p']) ? $paragraphs($cell['p']) : '';
            if (isset($cell['k'])) {
                $part = $control($cell['k'], false);
                $attributes = $part['attributes'];
                $hasLine = $hasLine || isset($cell['k']['n']);
                $omit = $omit || in_array($cell['k']['f'] ?? '', $omitted, true);
                $classes[] = isset($cell['k']['sum']) ? 'sheet-total-cell' : 'sheet-input-cell';
                if (isset($cell['k']['choice'])) {
                    $classes[] = 'sheet-choice-cell';
                }
                $content = !empty($cell['k']['unit'])
                    ? '<div class="sheet-with-unit">' . $part['html'] . $content . '</div>'
                    : $content . $part['html'];
            }
            $cells .= '<td' . ($cell['w'] > 1 ? ' colspan="' . (int) $cell['w'] . '"' : '') . (($cell['h'] ?? 1) > 1 ? ' rowspan="' . (int) $cell['h'] . '"' : '')
                . ($classes ? ' class="' . implode(' ', $classes) . '"' : '') . ' ' . $attributes . '>' . $content . '</td>';
        }
        $html .= '<tr' . (isset($row['h']) ? ' style="height:' . (int) $row['h'] . 'px"' : '')
            . ($hasLine ? ' data-sheet-lines' : '') . ($omit ? ' class="sheet-print-omit"' : '') . '>' . $cells . '</tr>';
    }
    return $html . '</tbody></table>';
};

$effective = $template['effective_on'] ?? null;
if ($effective) {
    $effective = (new DateTimeImmutable($effective))->format('d-M-y');
} elseif ($template['document_number'] === 'PI-001') {
    $effective = '09/01/19'; // printed on the source; its day and month are ambiguous
}
$documentNumber = $template['document_number'] === 'UNASSIGNED' ? '' : $template['document_number'];
$dashed = $documentNumber !== '' ? '-' : '';
$total = count($layout['pages']);
$bodies = [];
$optional = [];
foreach ($layout['pages'] as $index => $page) {
    $bodies[$index] = implode('', array_map($block, $page['blocks']));
    // A continuation page holds only grid lines, so printing may leave it out when unused.
    $optional[$index] = $index > 0 && str_contains($bodies[$index], 'data-line=')
        && !str_contains($bodies[$index], 'data-header-field') && !str_contains($bodies[$index], 'data-summary=');
}
// Printable area of the source paper inside its margins, in CSS px.
$paper = $layout['paper'];
$printWidth = floor(($paper[0] - 48) * 96 / 72);
$printHeight = floor(($paper[1] - 48) * 96 / 72);
?>
<style>
    @media print {
        @page ppms-sheet { size: <?= (float) $paper[0] ?>pt <?= (float) $paper[1] ?>pt; margin: 24pt; }
        .sheet-page { zoom: <?= round(min(1, $printWidth / $layout['width']), 4) ?>; }
    }
</style>
<?php if (!$state['date']): ?>
    <div class="sheet-datebar d-print-none">
        <?php $part = $control(['date' => 1], true); ?>
        <span>Production date</span> <span class="sheet-inline sheet-inline-date" <?= $part['attributes'] ?>><?= $part['html'] ?></span>
    </div>
<?php endif ?>
<?php if (!$readonly): ?>
    <div class="record-grid-status small d-print-none" role="status" data-sheet-status></div>
<?php endif ?>
<div class="sheet-pages" data-print-width="<?= $printWidth ?>" data-print-height="<?= $printHeight ?>">
    <?php foreach ($bodies as $index => $body): ?>
        <section class="sheet-page" data-sheet-page="<?= $index + 1 ?>" <?= $optional[$index] ? 'data-optional' : '' ?>
                 style="width:<?= (int) $layout['width'] ?>px" aria-label="Sheet <?= $index + 1 ?> of <?= $total ?>">
            <table class="sheet-letterhead">
                <colgroup><col style="width:61%"><col style="width:22%"><col style="width:17%"></colgroup>
                <tbody>
                    <tr>
                        <td rowspan="5" class="sheet-logo"><img src="<?= esc(base_url('assets/images/letterhead.png'), 'attr') ?>" alt="Bucarez Food Processing Corporation"></td>
                        <th scope="row">Document Number</th><td><?= esc($documentNumber) ?></td>
                    </tr>
                    <tr><th scope="row">Revision Number</th><td><?= esc((string) ($template['document_revision'] ?? '')) ?></td></tr>
                    <tr><th scope="row">Effectivity Date</th><td><?= esc((string) $effective) ?></td></tr>
                    <tr><th scope="row">Series Number</th><td><?= esc((string) ($template['series_number'] ?? $dashed)) ?></td></tr>
                    <tr><th scope="row">Page Number</th><td data-page-number><?= $index + 1 ?> of <?= $total ?></td></tr>
                </tbody>
            </table>
            <?php if ($index === 0): ?>
                <h1 class="sheet-title record-sheet-title"><?= esc($layout['title'] ?? $template['title']) ?></h1>
            <?php else: ?>
                <div class="sheet-title" aria-hidden="true"><?= esc($layout['title'] ?? $template['title']) ?></div>
            <?php endif ?>
            <?= $body ?>
        </section>
    <?php endforeach ?>
</div>
