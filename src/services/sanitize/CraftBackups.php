<?php

declare(strict_types=1);

namespace webhubworks\backup\services\sanitize;

use Closure;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Database\Backups;
use CraftCms\Cms\Database\Exceptions\CommandFailedException;
use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ReflectionClassConstant;
use ReflectionException;
use Throwable;
use webhubworks\backup\exceptions\BackupFailedException;

use function CraftCms\Cms\t;

/**
 * Dumps the site database and creates scratch databases next to it.
 */
class CraftBackups
{
    /**
     * Dumps the default connection. Rows of $ignoreTables are left out; their
     * structure stays, so the scratch copy has every table.
     *
     * @param  list<string>  $ignoreTables  Unprefixed table names.
     */
    public function dumpSource(string $file, array $ignoreTables): void
    {
        // Passing ignoreTables replaces Craft's own list (caches, sessions), so keep it.
        // shortcut: reads a private constant (6.0.0-beta.3) with a copied fallback; use a public API once Craft exposes one.
        try {
            $defaults = (new ReflectionClassConstant(Backups::class, 'DEFAULT_IGNORED_TABLES'))->getValue();
        } catch (ReflectionException) {
            $defaults = ['assetindexdata', 'cache', 'imagetransformindex', 'resourcepaths', 'sessions'];
        }
        // Plain SQL whatever backups.commandFormat says: restore() reads the scratch copy back with psql, which takes nothing else.
        self::runCommand('Dumping the site database', fn () => app(Backups::class)->backupTo($file, DB::connection(), backupFormat: 'plain', ignoreTables: array_values(array_unique([...$defaults, ...$ignoreTables]))));

        if (! is_file($file)) {
            throw new BackupFailedException('Craft DB backup did not produce a file.');
        }
    }

    /**
     * Runs a Craft backup or restore. Craft's CommandFailedException message
     * holds the whole shell command, which a custom command can fill with the
     * database password, so only the exit code and error output go on.
     *
     * @param  Closure(): void  $command
     *
     * @throws BackupFailedException
     */
    public static function runCommand(string $operation, Closure $command): void
    {
        try {
            $command();
        } catch (CommandFailedException $e) {
            // Not chained: loggers print every message in the chain.
            throw new BackupFailedException("{$operation} failed with exit code {$e->exitCode}".($e->error !== null ? ": {$e->error}" : '.'));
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
            $source = DB::connection();
            $name = self::scratchName($source->getDatabaseName(), $runId);
            $connectionName = 'craft_backup_scratch_'.$runId;

            $source->statement('CREATE DATABASE '.$source->getQueryGrammar()->wrap($name));
            // Without `name`, Laravel names the copy after the key it's registered under.
            config(["database.connections.{$connectionName}" => [...Arr::except($source->getConfig(), ['name']), 'database' => $name]]);

            return new LaravelScratchDatabase($connectionName, $source, $name);
        } catch (Throwable $e) {
            // The utility's button stays enabled on a cached pass, so make it check again.
            self::forgetProbe();
            throw new BackupFailedException(
                'Could not create the scratch database for the sanitized copy. The database user needs the CREATE DATABASE and DROP DATABASE privileges. '
                .'Error: '.$e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * A custom backup or restore command string with a hardcoded database
     * name would restore into the live database and dump it unsanitized.
     * Only commands that use the {database} token follow the scratch
     * connection. A disabled (false) command can't run at all.
     */
    private function assertCommandsTargetConnection(): void
    {
        $backups = Cms::config()->backups;

        foreach (['backupCommand' => $backups->command, 'restoreCommand' => $backups->restoreCommand] as $setting => $command) {
            if ($command === false) {
                throw new BackupFailedException("The {$setting} general config setting is disabled, so sanitized copies can't run.");
            }
            if (is_string($command) && ! str_contains($command, '{database}')) {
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

        $cacheKey = self::probeCacheKey();
        if (Cache::get($cacheKey)) {
            return null;
        }

        $db = DB::connection();
        $source = $db->getDatabaseName();
        $name = $db->getQueryGrammar()->wrap(self::scratchName($source, 'probe'));
        try {
            $db->statement("DROP DATABASE IF EXISTS {$name}");
            $db->statement("CREATE DATABASE {$name}");
            // MySQL gives the creator no rights inside the new database, so the restore needs a table to prove them.
            // PostgreSQL makes the creator the owner and can't reach another database from this connection.
            if (! $db->isPgsql()) {
                $db->statement("CREATE TABLE {$name}.`probe` (`id` INT)");
            }
            $db->statement("DROP DATABASE {$name}");
        } catch (Throwable) {
            try {
                $db->statement("DROP DATABASE IF EXISTS {$name}");
            } catch (Throwable) {
            }

            return [
                'reason' => t('The database user can’t create the scratch database that sanitized copies need. Ask a database admin to run:', category: 'backup'),
                'fix' => $this->grantStatement($db, $source),
            ];
        }

        Cache::put($cacheKey, true, now()->addDay());

        return null;
    }

    /**
     * Forgets a passing probe, for example after a run failed on privileges anyway.
     */
    public static function forgetProbe(): void
    {
        Cache::forget(self::probeCacheKey());
    }

    private static function probeCacheKey(): string
    {
        $db = DB::connection();

        return 'backup.sanitize-probe.'.md5(implode('|', [$db->getDriverName(), $db->getConfig('host'), $db->getConfig('port'), $db->getDatabaseName(), $db->getConfig('username')]));
    }

    private function grantStatement(Connection $db, string $source): string
    {
        if ($db->isPgsql()) {
            return 'ALTER ROLE '.$db->getQueryGrammar()->wrap((string) $db->scalar('SELECT current_user')).' CREATEDB;';
        }

        // CURRENT_USER() is the account the server matched, `user@host`, which is what GRANT needs.
        [$user, $host] = explode('@', (string) $db->scalar('SELECT CURRENT_USER()'), 2) + [1 => '%'];
        // Only databases named like the scratch ones, so the live database's grants stay as they are.
        $pattern = addcslashes(self::scratchName($source, ''), '_%').'%';

        return "GRANT ALL PRIVILEGES ON `{$pattern}`.* TO '{$user}'@'{$host}';";
    }

    /**
     * Drops scratch databases a killed run left behind. Only call it while holding the run lock.
     */
    public function dropStaleScratches(): void
    {
        $source = DB::connection();
        $pattern = '/^'.preg_quote(self::scratchName($source->getDatabaseName(), ''), '/').'[0-9a-f]{8}$/';

        try {
            $names = $source->isPgsql()
                ? array_column($source->select('SELECT datname AS name FROM pg_database'), 'name')
                : array_map(fn (object $row) => array_values((array) $row)[0], $source->select('SHOW DATABASES'));
            foreach (preg_grep($pattern, $names) as $name) {
                $source->statement('DROP DATABASE IF EXISTS '.$source->getQueryGrammar()->wrap($name));
            }
        } catch (Throwable $e) {
            Log::warning('Could not drop stale sanitize scratch databases: '.$e->getMessage());
        }
    }

    public static function scratchName(string $source, string $runId): string
    {
        // MySQL caps database names at 64 characters.
        return substr($source, 0, 40).'_sanitize_'.$runId;
    }
}
