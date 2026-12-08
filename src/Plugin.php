<?php

declare(strict_types=1);

namespace webhubworks\backup;

use CraftCms\Cms\Plugin\Plugin as BasePlugin;

/**
 * Backups for Craft CMS 6, built on spatie/laravel-backup.
 */
class Plugin extends BasePlugin
{
    public const HANDLE = 'backup';

    // Craft passes config/craft/backup.php in as settings; the plugin reads it via config('craft.backup') and has no settings model, so skip the warning.
    public function setSettings(array $settings): void
    {
    }
}
