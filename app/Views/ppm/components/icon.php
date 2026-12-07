<?php
$paths = [
    'dashboard'=>'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
    'production'=>'M8 3h8v4H8z M8 5H5v16h14V5h-3 M8 12h8 M8 16h5',
    'trace'=>'M12 3v5 M5 16v-5h14v5 M12 8v3 M2 17h6v4H2z M16 17h6v4h-6z M9 1h6v4H9z',
    'inventory'=>'M3 7l9-4 9 4v13H3z M3 8h18 M8 12h8v8 M12 12v8',
    'reports'=>'M5 3h10l4 4v14H5z M15 3v5h4 M8 17v-4 M12 17v-7 M16 17v-3',
    'stock'=>'M4 7h16 M16 3l4 4-4 4 M20 17H4 M8 13l-4 4 4 4',
    'audit'=>'M4 4h16v16H4z M8 8h8 M8 12h8 M8 16h5',
    'forms'=>'M4 3h16v18H4z M8 7h8 M8 11h3 M8 15h3 M14 11h2 M14 15h2',
    'quality'=>'M12 3l8 3v6c0 5-8 9-8 9s-8-4-8-9V6z M8 12l3 3 5-6',
    'people'=>'M15 7a3 3 0 1 1-6 0a3 3 0 1 1 6 0 M5 21v-3a7 7 0 0 1 14 0v3 M4 5a2 2 0 0 0 0 4 M20 5a2 2 0 0 1 0 4',
    'search'=>'M17 10a7 7 0 1 1-14 0a7 7 0 1 1 14 0 M15 15l6 6',
    'sun'=>'M16 12a4 4 0 1 1-8 0a4 4 0 1 1 8 0 M12 2v2 M12 20v2 M2 12h2 M20 12h2 M5 5l1 1 M18 18l1 1 M5 19l1-1 M18 6l1-1',
    'moon'=>'M20 15A9 9 0 0 1 9 4a9 9 0 1 0 11 11z',
    'menu'=>'M4 6h16 M4 12h16 M4 18h16',
    'close'=>'M6 6l12 12 M6 18L18 6',
    'plus'=>'M12 5v14 M5 12h14',
    'logout'=>'M9 4H4v16h5 M9 12h12 M17 8l4 4-4 4',
    'calendar'=>'M5 5h14v16H5z M8 2v6 M16 2v6 M5 10h14',
    'chevron'=>'M9 5l7 7-7 7',
    'check'=>'M5 12l4 4L19 6',
    'clock'=>'M21 12a9 9 0 1 1-18 0a9 9 0 1 1 18 0 M12 7v5l3 2',
    'back'=>'M15 5l-7 7 7 7',
    'print'=>'M7 9V3h10v6 M7 18H3V9h18v9h-4 M7 14h10v7H7z',
    'expand'=>'M4 9V4h5 M15 4h5v5 M20 15v5h-5 M9 20H4v-5',
];
?>
<svg class="icon <?= esc($class ?? '', 'attr') ?>" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?= $paths[$name ?? 'dashboard'] ?? $paths['dashboard'] ?>"/></svg>
