<?php

declare(strict_types=1);

namespace webhubworks\backup\services\sanitize;

use CraftCms\Cms\Database\Backups;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use webhubworks\backup\exceptions\BackupFailedException;

/**
 * A scratch database reached through its own Laravel connection, a copy of
 * the site connection that points at another database.
 */
class LaravelScratchDatabase implements ScratchDatabase
{
    private bool $dropped = false;

    public function __construct(
        private readonly string $connectionName,
        private readonly Connection $source,
        private readonly string $name,
    ) {}

    private function db(): Connection
    {
        return DB::connection($this->connectionName);
    }

    public function restore(string $file): void
    {
        // The restore overwrites every table, so make sure it can only ever hit the scratch database.
        $current = $this->db()->getDriverName() === 'pgsql'
            ? $this->db()->scalar('SELECT current_database()')
            : $this->db()->scalar('SELECT DATABASE()');
        if ($current !== $this->name) {
            throw new BackupFailedException("Refusing to restore into '{$current}': expected the scratch database '{$this->name}'.");
        }

        // No restoreFormat: Craft then pipes the plain dump through psql or mysql.
        CraftBackups::runCommand('Restoring into the scratch database', fn () => app(Backups::class)->restore($file, $this->db()));
    }

    public function dump(string $file): void
    {
        // Plain SQL whatever backups.commandFormat says, so the copy loads with psql or mysql.
        CraftBackups::runCommand('Dumping the scratch database', fn () => app(Backups::class)->backupTo($file, $this->db(), backupFormat: 'plain', ignoreTables: []));

        if (! is_file($file)) {
            throw new BackupFailedException('Dumping the scratch database did not produce a file.');
        }
    }

    public function tables(): array
    {
        $schema = $this->db()->getSchemaBuilder();
        $prefix = $this->db()->getTablePrefix();
        $tables = [];
        // Without a schema, MySQL lists the tables of every database the user can see.
        foreach ($schema->getTableListing($schema->getCurrentSchemaListing(), false) as $table) {
            if ($prefix === '' || str_starts_with($table, $prefix)) {
                $tables[] = substr($table, strlen($prefix));
            }
        }

        return $tables;
    }

    public function columns(string $table): ?array
    {
        $schema = $this->db()->getSchemaBuilder();

        return $schema->hasTable($table) ? $schema->getColumnListing($table) : null;
    }

    public function deleteAll(string $table): void
    {
        $this->db()->table($table)->delete();
    }

    public function eachBatch(string $table, array $columns, callable $callback): void
    {
        $this->db()->table($table)
            ->select(array_values(array_unique(['id', ...$columns])))
            ->chunkById(500, fn ($rows) => $callback($rows->map(fn ($row) => (array) $row)->all()));
    }

    public function updateById(string $table, int $id, array $values): void
    {
        $this->db()->table($table)->where('id', $id)->update($values);
    }

    public function drop(): void
    {
        if ($this->dropped) {
            return;
        }
        // PostgreSQL refuses to drop a database with open connections.
        DB::purge($this->connectionName);
        config(["database.connections.{$this->connectionName}" => null]);
        $this->source->statement('DROP DATABASE IF EXISTS '.$this->source->getQueryGrammar()->wrap($this->name));
        $this->dropped = true;
    }
}
