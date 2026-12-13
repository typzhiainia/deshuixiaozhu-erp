<?php
return [
    'cutoff' => env('ORDER_CUTOFF', '21:00'),
    'backup_keep_days' => (int) env('BACKUP_KEEP_DAYS', 30),
];
