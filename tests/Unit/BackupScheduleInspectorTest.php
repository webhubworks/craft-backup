<?php

declare(strict_types=1);

use webhubworks\backup\services\BackupScheduleInspector;

it('humanizes common cron expressions', function (string $cron, string $expected) {
    expect((new BackupScheduleInspector)->humanize($cron))->toBe($expected);
})->with([
    'every minute' => ['* * * * *', 'Every minute'],
    'every 5 minutes' => ['*/5 * * * *', 'Every 5 minutes'],
    'hourly on the hour' => ['0 * * * *', 'Hourly'],
    'hourly at quarter past' => ['15 * * * *', 'Hourly at :15'],
    'daily at 01:30' => ['30 1 * * *', 'Daily at 01:30'],
    'three times daily' => ['0 6,12,18 * * *', 'Daily at 06:00, 12:00, 18:00'],
    'weekly on sunday' => ['0 0 * * 0', 'Weekly on Sunday at 00:00'],
    'weekly on monday' => ['30 9 * * 1', 'Weekly on Monday at 09:30'],
    'unrecognized falls back to raw' => ['1-5 0 1 1 *', '1-5 0 1 1 *'],
    'blank passes through' => ['', ''],
]);
