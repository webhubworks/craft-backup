<?php

declare(strict_types=1);

namespace webhubworks\backup\services\sanitize;

/**
 * What a sanitized copy run wrote, for the command, the job, and the utility.
 */
final readonly class SanitizedCopyResult
{
    /**
     * @param  string  $path  Path of the zip on every disk, relative to the disk root.
     * @param  array<string, string>  $disks  Disk name => 'ok' or 'failed: <message>'.
     * @param  list<string>  $errors  One message per failed disk.
     */
    public function __construct(
        public string $path,
        public int $size,
        public array $disks,
        public array $errors,
    ) {}
}
