<?php
use App\Modules\Forms\Schema;

$builder = $mode === 'builder';
[$pageWidth, $pageHeight] = $paper['size'];
$styleBox = static function (array $box) use ($pageWidth, $pageHeight): string {
    [$left, $top, $width, $height] = $box;
    return sprintf('left:%.6F%%;top:%.6F%%;width:%.6F%%;height:%.6F%%',
        100 * $left / $pageWidth, 100 * $top / $pageHeight, 100 * $width / $pageWidth, 100 * $height / $pageHeight);
};
$headers = array_column($schema['header'], null, 'key');
$tables = array_column(Schema::tables($schema), null, 'key');
$summaries = array_column($schema['summary'], null, 'key');
$displayMetadata = $metadata ?? [];
$paperDesigner = !empty($paper['designer']);
$decimal = static fn ($value): string => preg_replace('/(\.\d*?[1-9])0+$|\.0+$/D', '$1', (string) $value);
$fieldButton = static function (string $key, string $label, string $section): string {
    return '<button type="button" class="paper-edit-cell" data-paper-edit="' . esc($key, 'attr')
        . '" data-paper-section="' . esc($section, 'attr') . '" aria-label="Edit ' . esc($label, 'attr')
        . '" title="' . esc($label, 'attr') . '"></button>';
};
?>
<div class="paper-pages">
<?php foreach ($paper['pages'] as $pageIndex => $page):
    $table = $tables[$page['table']];
    $fields = array_column($table['columns'], null, 'key');
    $lineField = $page['line_field'];
    $rows = array_column($tableRows[$page['table']] ?? [], null, $lineField);
    $columnWidth = array_sum(array_column($page['columns'], 'width'));
    $assetPath = 'assets/paper/' . ($page['artwork_layout'] ?? $paper['id']) . '/';
    $grid = $page['grid'];
    if ($builder) {
        $grid[3] /= $page['rows'];
    }
    $date = $record['production_date'] ?? '';
    [$year, $month, $day] = $date === '' ? ['', '', ''] : explode('-', $date); ?>
    <section class="paper-sheet" data-paper-page="<?= esc($page['table'], 'attr') ?>" aria-label="<?= esc($page['label'] . ' Word sheet', 'attr') ?>">
        <img class="paper-art" src="<?= base_url($assetPath . $page['artwork']) ?>"
             width="<?= (int) $pageWidth ?>" height="<?= (int) ($page['art_height'] ?? $pageHeight) ?>"
             <?= isset($page['art_height']) ? 'style="height:' . sprintf('%.6F', 100 * $page['art_height'] / $pageHeight) . '%"' : '' ?>
             alt="<?= esc($page['label'] . ' paper form', 'attr') ?>">
        <?php foreach ($paper['metadata'] ?? [] as $key => $item):
            $value = (string) ($displayMetadata[$key] ?? '');
            $printed = match ($key) {
                'effective_on' => $value === '' ? '–' : date('d-M-y', strtotime($value)),
                'title' => mb_strtoupper($value),
                default => $value === '' ? '–' : $value,
            }; ?>
            <span class="paper-ink <?= $key === 'title' ? 'paper-ink-title' : '' ?>" data-paper-metadata="<?= esc($key, 'attr') ?>"
                  style="<?= $styleBox($item['box']) ?>" <?= $value === $item['source'] ? 'hidden' : '' ?>><?= esc($printed) ?></span>
        <?php endforeach ?>
        <?php if (!$builder): ?>
        <div class="paper-slot paper-date" style="<?= $styleBox($page['date']) ?>">
            <span class="paper-date-parts" <?= $readonly ? 'aria-label="Production date ' . esc($date, 'attr') . '"' : 'aria-hidden="true"' ?>>
                <span data-paper-day><?= esc($day) ?></span><span data-paper-month><?= esc($month) ?></span><span data-paper-year><?= esc(substr($year, -2)) ?></span>
            </span>
            <?php if (!$readonly): ?>
            <input type="date" class="paper-date-control" aria-label="<?= esc('Production date, ' . $page['label'] . ' sheet', 'attr') ?>"
                   data-paper-date value="<?= esc($date, 'attr') ?>" <?= $pageIndex === 0 ? 'name="production_date" id="production-date" required' : '' ?>>
            <?php endif ?>
        </div>
        <?php endif ?>
        <?php foreach ($page['header'] ?? [] as $slot):
            $key = $slot['field'];
            $field = $headers[$key]; ?>
            <?php if (isset($slot['caption_box'])): ?>
                <span class="paper-ink" data-paper-caption="<?= esc($key, 'attr') ?>"
                      style="<?= $styleBox($slot['caption_box']) ?>" <?= $field['label'] === $slot['source_label'] ? 'hidden' : '' ?>><?= esc($field['label']) ?></span>
            <?php endif ?>
            <div class="paper-slot paper-capture <?= !empty($slot['multiline']) ? 'paper-multiline' : '' ?>"
                 style="<?= $styleBox($slot['box']) ?>" data-header-field data-field-cell="<?= esc($key, 'attr') ?>"
                 data-paper-type="<?= esc($field['type'], 'attr') ?>">
                <?php if ($builder): ?>
                    <?= $fieldButton($key, $field['label'], 'fields') ?>
                <?php else: ?>
                    <?= $renderField($field, 'header[' . $key . ']', $header[$key] ?? '', !empty($slot['multiline'])) ?>
                    <?php if (!$readonly): ?><span class="paper-print-value" aria-hidden="true"></span><?php endif ?>
                <?php endif ?>
            </div>
        <?php endforeach ?>
        <?php foreach ($page['summary'] ?? [] as $slot):
            $key = $slot['field']; ?>
            <?php if (isset($slot['caption_box'])): ?>
                <span class="paper-ink" data-paper-caption="<?= esc($key, 'attr') ?>"
                      style="<?= $styleBox($slot['caption_box']) ?>" <?= $summaries[$key]['label'] === $slot['source_label'] ? 'hidden' : '' ?>><?= esc($summaries[$key]['label']) ?></span>
            <?php endif ?>
            <div class="paper-slot paper-total" style="<?= $styleBox($slot['box']) ?>">
                <?php if ($builder): ?>
                    <?= $fieldButton($key, $summaries[$key]['label'], 'calculations') ?>
                <?php else: ?>
                    <span data-summary="<?= esc($key, 'attr') ?>" aria-label="<?= esc($summaries[$key]['label'], 'attr') ?>"><?= esc($decimal($record['summary'][$key] ?? '')) ?></span>
                <?php endif ?>
            </div>
        <?php endforeach ?>
        <?php if ($paperDesigner):
            $drawing = $page['grid_header'];
            $drawing[3] += $page['grid'][3]; ?>
            <div class="paper-grid-drawing" style="<?= $styleBox($drawing) ?>;--paper-heading:<?= sprintf('%.6F',100 * $page['grid_header'][3] / $drawing[3]) ?>%;--paper-lines:<?= (int) $page['rows'] ?>"
                 aria-hidden="true" <?= empty($page['draw_grid']) ? 'hidden' : '' ?>>
                <?php foreach ($page['columns'] as $column): ?>
                    <div class="paper-drawn-column" style="width:<?= sprintf('%.6F',100 * $column['width'] / $columnWidth) ?>%">
                        <span><?= esc($column['label']) ?></span><i></i>
                    </div>
                <?php endforeach ?>
            </div>
        <?php endif ?>
        <section class="paper-grid" style="<?= $styleBox($grid) ?>" aria-label="<?= esc($page['label'] . ' entries', 'attr') ?>"
                 data-document-table="<?= esc($page['table'], 'attr') ?>" data-max-rows="<?= (int) $page['rows'] ?>">
            <table aria-label="<?= esc($page['label'] . ' entries', 'attr') ?>">
                <colgroup>
                    <?php foreach ($page['columns'] as $column): ?>
                        <col style="width:<?= sprintf('%.6F', 100 * $column['width'] / $columnWidth) ?>%">
                    <?php endforeach ?>
                </colgroup>
                <tbody data-table-rows="<?= esc($page['table'], 'attr') ?>" data-paper-line="<?= esc($lineField, 'attr') ?>">
                <?php for ($index = 0; $index < ($builder ? 1 : $page['rows']); $index++):
                    $line = $index + 1;
                    $row = isset($rows[$line]) ? Schema::defaults($table['columns'], $rows[$line], ['user_id' => $user->id]) : [];
                    $prefix = 'tables[' . $page['table'] . '][' . $index . ']';
                    $choices = []; ?>
                    <tr data-record-row style="height:<?= sprintf('%.6F', $builder ? 100 : 100 / $page['rows']) ?>%">
                    <?php foreach ($page['columns'] as $columnIndex => $column):
                        $key = $column['field'];
                        $field = $fields[$key];
                        $type = $field['type'];
                        $choice = $column['choice'] ?? null;
                        $label = $page['label'] . ' line ' . $line . ', ' . ($choice ?? $field['label']);
                        $value = $row[$key] ?? ''; ?>
                        <td data-field-cell="<?= esc($key, 'attr') ?>">
                            <?php if ($builder): ?>
                                <?= $fieldButton($key, $page['label'] . ' ' . ($choice ?? $field['label']), 'fields') ?>
                            <?php elseif ($choice !== null): ?>
                                <?php if ($readonly): ?>
                                    <span class="paper-mark" aria-label="<?= esc($label, 'attr') ?>"><?= $value === $choice ? '✓' : '' ?></span>
                                <?php else: ?>
                                    <button type="button" class="paper-check" data-paper-choice="<?= esc($key, 'attr') ?>"
                                            data-paper-value="<?= esc($choice, 'attr') ?>" aria-label="<?= esc($label, 'attr') ?>"
                                            aria-pressed="<?= $value === $choice ? 'true' : 'false' ?>"></button>
                                    <?php if (!isset($choices[$key])): ?>
                                        <span hidden><?= $renderField($field, $prefix . '[' . $key . ']', $value) ?></span>
                                        <?php $choices[$key] = true; ?>
                                    <?php endif ?>
                                <?php endif ?>
                            <?php else: ?>
                                <div class="paper-capture" data-paper-type="<?= esc($type, 'attr') ?>">
                                    <?php
                                    $field['label'] = $label;
                                    if ($readonly && $type === 'decimal') {
                                        $value = $decimal($value);
                                    }
                                    ?>
                                    <?= $renderField($field, $prefix . '[' . $key . ']', $value) ?>
                                    <?php if (!$readonly): ?><span class="paper-print-value" aria-hidden="true"></span><?php endif ?>
                                </div>
                            <?php endif ?>
                            <?php if ($columnIndex === 0 && !$builder && !$readonly): ?>
                                <input type="hidden" name="<?= esc($prefix . '[' . $lineField . ']', 'attr') ?>" value="<?= $line ?>"
                                       data-field="<?= esc($lineField, 'attr') ?>">
                            <?php endif ?>
                        </td>
                    <?php endforeach ?>
                    </tr>
                <?php endfor ?>
                </tbody>
            </table>
        </section>
    </section>
<?php endforeach ?>
</div>
