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

    // A bit above SanitizedCopyJob's timeout, so a cleared or lost job can't block the button for good.
    private const int PENDING_TTL = 3700;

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
        self::put(['state' => 'queued'], self::PENDING_TTL);
    }

    public static function running(): void
    {
        self::put(['state' => 'running'], self::PENDING_TTL);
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
     * @param  int|null  $ttl  Seconds; null keeps it until the next change.
     */
    private static function put(array $status, ?int $ttl = null): void
    {
        Cache::put(self::CACHE_KEY, [...$status, 'at' => now()->getTimestamp()], $ttl);
    }
}
