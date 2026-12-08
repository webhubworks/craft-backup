<?php

declare(strict_types=1);

namespace webhubworks\backup\console;

use Illuminate\Console\Command;
use Illuminate\Support\Number;
use Throwable;
use webhubworks\backup\services\sanitize\SanitizedCopy;

/**
 * Creates a sanitized copy of the site database on every backup disk.
 */
class SanitizeCommand extends Command
{
    protected $signature = 'craft:backup:sanitize';

    protected $description = 'Creates a sanitized copy of the database: personal data replaced, secrets removed. Written to every backup disk.';

    public function handle(SanitizedCopy $copy): int
    {
        try {
            $result = $copy->run();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('File', $result->path);
        $this->components->twoColumnDetail('Size', Number::fileSize($result->size, 1));
        foreach ($result->disks as $disk => $status) {
            $this->components->twoColumnDetail("Disk <comment>{$disk}</comment>", $status === 'ok' ? '<info>ok</info>' : "<error>{$status}</error>");
        }

        return $result->errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
