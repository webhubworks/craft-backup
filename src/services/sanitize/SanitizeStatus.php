<?php

declare(strict_types=1);

namespace webhubworks\backup\services\sanitize;

use Illuminate\Support\Facades\Cache;

/**
 * The state of the last sanitized copy queued from the utility. The
 * controller writes `queued`, SanitizedCopyJob the rest, and the utility
 * polls get().
 */
final class SanitizeStatus
{
    private const string CACHE_KEY = 'backup.sanitize-status';

    /**
     * @return array{state: 'queued'|'running'|'finished'|'failed', at: int, file?: string, size?: int, message?: string}|null
     *                                                                                                                         `at` is the Unix time of the change; `file` and `size` come with `finished`, `message` with `failed`.
     */
    public static function get(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }

    public static function queued(): void
    {
        self::put(['state' => 'queued']);
    }

    public static function running(): void
    {
        self::put(['state' => 'running']);
    }

    public static function finished(SanitizedCopyResult $result): void
    {
        self::put(['state' => 'finished', 'file' => basename($result->path), 'size' => $result->size]);
    }

    public static function failed(string $message): void
    {
        self::put(['state' => 'failed', 'message' => $message]);
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private static function put(array $status): void
    {
        Cache::forever(self::CACHE_KEY, [...$status, 'at' => now()->getTimestamp()]);
    }
}
