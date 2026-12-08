<?php

declare(strict_types=1);

use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use Illuminate\Support\Facades\DB;

// Boots Craft and installs the plugin from composer.json for every test.
pest()->extend(PluginTestCase::class)->in('Unit', 'Integration');

/**
 * Commits the test transaction, for tests that create databases: PostgreSQL refuses CREATE DATABASE inside a
 * transaction, and MySQL commits it implicitly. The test case notices and migrates fresh before the next test.
 */
function withoutTestTransaction(): void
{
    while (DB::transactionLevel() > 0) {
        DB::commit();
    }
}
