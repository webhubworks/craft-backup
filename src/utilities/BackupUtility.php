<?php

declare(strict_types=1);

namespace webhubworks\backup\utilities;

use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Utility\Utility;
use Override;
use webhubworks\backup\Plugin;

use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

/**
 * The Backups utility. Its content is a static shell; utility.js loads each
 * card from routes/cp.php, so a slow backup disk doesn't hold up the page.
 */
class BackupUtility extends Utility
{
    #[Override]
    public static function id(): string
    {
        // Craft's own Database Backup utility used this id, so whoever could open it keeps access.
        return 'db-backup';
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Backups', category: Plugin::HANDLE);
    }

    #[Override]
    public static function icon(): string
    {
        return 'database';
    }

    #[Override]
    public static function contentHtml(): string
    {
        $resources = dirname(__DIR__, 2).'/resources';
        HtmlStack::css((string) file_get_contents("$resources/css/utility.css"));
        HtmlStack::js((string) file_get_contents("$resources/js/utility.js"));

        return template('backup/_utility');
    }
}
