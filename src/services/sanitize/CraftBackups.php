<?php

namespace webhubworks\backup\services\sanitize;

use Craft;
use craft\db\Connection;
use craft\events\BackupEvent;
use craft\helpers\Db;
use Throwable;
use webhubworks\backup\exceptions\BackupFailedException;

/**
 * Dumps the site database and creates scratch databases, on Craft 4 and 5
 * (Yii connections) and Craft 6 (Laravel connections).
 */
class CraftBackups
{
    /**
     * Dumps the default connection. Rows of $ignoreTables are left out; their
     * structure stays, so the scratch copy has every table.
     *
     * @param list<string> $ignoreTables Unprefixed table names.
     */
    public function dumpSource(string $file, array $ignoreTables): void
    {
        if (CraftSchema::isCraft6()) {
            $connection = \Illuminate\Support\Facades\DB::connection();
            $backups = app(\CraftCms\Cms\Database\Backups::class);
            $backups->backupTo($file, $connection, ignoreTables: [...self::craft6DefaultIgnoredTables(), ...$ignoreTables]);
            return;
        }

        $db = Craft::$app->getDb();
        $handler = function(BackupEvent $event) use ($ignoreTables) {
            foreach ($ignoreTables as $table) {
                $event->ignoreTables[] = "{{%{$table}}}";
            }
        };
        $db->on(Connection::EVENT_BEFORE_CREATE_BACKUP, $handler);
        try {
            $db->backupTo($file);
        } finally {
            $db->off(Connection::EVENT_BEFORE_CREATE_BACKUP, $handler);
        }

        if (!is_file($file)) {
            throw new BackupFailedException('Craft DB backup did not produce a file.');
        }
    }

    /**
     * Creates an empty database next to the site database, on the same server
     * and with the same credentials.
     */
    public function createScratch(string $runId): ScratchDatabase
    {
        $this->assertCommandsTargetConnection();

        try {
            return CraftSchema::isCraft6() ? $this->createLaravelScratch($runId) : $this->createYiiScratch($runId);
        } catch (BackupFailedException $e) {
            throw $e;
        } catch (Throwable $e) {
            // The utility's button stays enabled on a cached pass, so make it check again.
            self::forgetProbe();
            throw new BackupFailedException(
                'Could not create the scratch database for the sanitized copy. The database user needs the CREATE DATABASE and DROP DATABASE privileges. '
                . 'Error: ' . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    private function createYiiScratch(string $runId): ScratchDatabase
    {
        $db = Craft::$app->getDb();
        $source = Db::parseDsn($db->dsn)['dbname'] ?? null;
        if (!$source) {
            throw new BackupFailedException('Could not read the database name from the DB connection DSN.');
        }

        $name = self::scratchName($source, $runId);
        $db->createCommand('CREATE DATABASE ' . $db->quoteTableName($name))->execute();

        // Cloning resets the PDO instance and schema, so the copy talks to the new database only.
        $scratch = clone $db;
        $scratch->dsn = (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $name, $db->dsn);
        if ((Db::parseDsn($scratch->dsn)['dbname'] ?? null) !== $name) {
            throw new BackupFailedException('Could not point the scratch connection at the scratch database.');
        }

        return new YiiScratchDatabase($scratch, $db, $name);
    }

    private function createLaravelScratch(string $runId): ScratchDatabase
    {
        $source = \Illuminate\Support\Facades\DB::connection();
        $name = self::scratchName($source->getDatabaseName(), $runId);
        $connectionName = 'craft_backup_scratch_' . $runId;

        $source->statement('CREATE DATABASE ' . $source->getQueryGrammar()->wrap($name));
        config(["database.connections.{$connectionName}" => [...$source->getConfig(), 'database' => $name]]);

        return new LaravelScratchDatabase($connectionName, $source, $name);
    }

    /**
     * A custom backupCommand or restoreCommand string with a hardcoded
     * database name would restore into the live database and dump it
     * unsanitized. Only commands that use the {database} token follow the
     * scratch connection.
     */
    private function assertCommandsTargetConnection(): void
    {
        $general = CraftSchema::isCraft6()
            ? app(\CraftCms\Cms\Config\GeneralConfig::class)
            : Craft::$app->getConfig()->getGeneral();

        foreach (['backupCommand' => $general->backupCommand, 'restoreCommand' => $general->restoreCommand] as $setting => $command) {
            if (is_string($command) && !str_contains($command, '{database}')) {
                throw new BackupFailedException("The {$setting} general config setting doesn't use the {database} token, so it can't be pointed at the scratch database. Use {database} in it, or a closure, to create sanitized copies.");
            }
        }
    }

    /**
     * Returns why a sanitized copy can't run, with the SQL that fixes it when
     * there is one, or null when it can run. Only creating and dropping a
     * throwaway database proves the privileges, so it does that. A pass is
     * cached for a day; a failure is checked again on the next call.
     *
     * @return array{reason: string, fix: ?string}|null
     */
    public function scratchProblem(): ?array
    {
        try {
            $this->assertCommandsTargetConnection();
        } catch (BackupFailedException $e) {
            return ['reason' => $e->getMessage(), 'fix' => null];
        }

        // shortcut: Craft 6 isn't probed, so the button stays enabled there; add a Laravel probe once Craft 6 is supported.
        if (CraftSchema::isCraft6()) {
            return null;
        }

        $db = Craft::$app->getDb();
        $cache = Craft::$app->getCache();
        $cacheKey = self::probeCacheKey();
        if ($cache->get($cacheKey)) {
            return null;
        }

        $source = (string) (Db::parseDsn($db->dsn)['dbname'] ?? '');
        $name = $db->quoteTableName(self::scratchName($source, 'probe'));
        try {
            $db->createCommand("DROP DATABASE IF EXISTS {$name}")->execute();
            $db->createCommand("CREATE DATABASE {$name}")->execute();
            // MySQL gives the creator no rights inside the new database, so the restore needs a table to prove them.
            // PostgreSQL makes the creator the owner and can't reach another database from this connection.
            if (!$db->getIsPgsql()) {
                $db->createCommand("CREATE TABLE {$name}.`probe` (`id` INT)")->execute();
            }
            $db->createCommand("DROP DATABASE {$name}")->execute();
        } catch (Throwable $e) {
            try {
                $db->createCommand("DROP DATABASE IF EXISTS {$name}")->execute();
            } catch (Throwable) {
            }
            return [
                'reason' => Craft::t('backup', 'The database user can’t create the scratch database that sanitized copies need. Ask a database admin to run:'),
                'fix' => $this->grantStatement($source),
            ];
        }

        $cache->set($cacheKey, true, 86400);
        return null;
    }

    /**
     * Forgets a passing probe, for example after a run failed on privileges anyway.
     */
    public static function forgetProbe(): void
    {
        if (!CraftSchema::isCraft6()) {
            Craft::$app->getCache()->delete(self::probeCacheKey());
        }
    }

    private static function probeCacheKey(): string
    {
        $db = Craft::$app->getDb();
        return 'backup.sanitize-probe.' . md5($db->dsn . '|' . $db->username);
    }

    private function grantStatement(string $source): string
    {
        $db = Craft::$app->getDb();
        if ($db->getIsPgsql()) {
            return 'ALTER ROLE ' . $db->quoteTableName((string) $db->createCommand('SELECT current_user')->queryScalar()) . ' CREATEDB;';
        }

        // CURRENT_USER() is the account the server matched, `user@host`, which is what GRANT needs.
        [$user, $host] = explode('@', (string) $db->createCommand('SELECT CURRENT_USER()')->queryScalar(), 2) + [1 => '%'];
        // Only databases named like the scratch ones, so the live database's grants stay as they are.
        $pattern = addcslashes(self::scratchName($source, ''), '_%') . '%';

        return "GRANT ALL PRIVILEGES ON `{$pattern}`.* TO '{$user}'@'{$host}';";
    }

    public static function scratchName(string $source, string $runId): string
    {
        // MySQL caps database names at 64 characters.
        return substr($source, 0, 40) . '_sanitize_' . $runId;
    }

    /**
     * @return list<string>
     */
    private static function craft6DefaultIgnoredTables(): array
    {
        return ['assetindexdata', 'cache', 'imagetransformindex', 'resourcepaths', 'sessions'];
    }
}
