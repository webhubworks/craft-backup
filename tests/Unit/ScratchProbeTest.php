<?php

use webhubworks\backup\services\sanitize\CraftBackups;

// Runs against ddev's MySQL, where the `db` user only has rights on the `db` database.
// Grants and revokes go through root, so the test is skipped where root can't connect.

function rootPdo(): ?PDO
{
    try {
        return new PDO('mysql:host=' . getenv('CRAFT_DB_SERVER'), 'root', 'root');
    } catch (PDOException) {
        return null;
    }
}

beforeEach(function() {
    // CI runs a MySQL service next to PostgreSQL, so check what Craft itself runs on, not only whether root connects.
    if (!Craft::$app->getDb()->getIsMysql()) {
        $this->markTestSkipped('Craft runs on PostgreSQL; the grant check is MySQL only.');
    }
    $this->root = rootPdo() ?? $this->markTestSkipped('No MySQL root access, as in ddev.');
    // In memory, because PHPUnit reports the warnings FileCache suppresses for missing entries.
    $this->cache = Craft::$app->getCache();
    Craft::$app->set('cache', new yii\caching\ArrayCache());
    $this->revoke = function() {
        try {
            $this->root->exec("REVOKE ALL PRIVILEGES ON `db\\_sanitize\\_%`.* FROM 'db'@'%'");
        } catch (PDOException) {
            // Nothing was granted.
        }
        CraftBackups::forgetProbe();
    };
    ($this->revoke)();
});

afterEach(function() {
    if (isset($this->revoke)) {
        ($this->revoke)();
        Craft::$app->set('cache', $this->cache);
    }
});

it('reports the grant that fixes a missing privilege, and passes once it ran', function() {
    $problem = (new CraftBackups())->scratchProblem();

    expect($problem['fix'])->toBe("GRANT ALL PRIVILEGES ON `db\\_sanitize\\_%`.* TO 'db'@'%';");

    $this->root->exec($problem['fix']);

    expect((new CraftBackups())->scratchProblem())->toBeNull()
        ->and($this->root->query("SHOW DATABASES LIKE 'db\\_sanitize\\_probe'")->fetchAll())->toBe([]);

    // Cached: a revoke goes unnoticed until the cache is cleared or a run fails.
    $this->root->exec("REVOKE ALL PRIVILEGES ON `db\\_sanitize\\_%`.* FROM 'db'@'%'");
    expect((new CraftBackups())->scratchProblem())->toBeNull();
    CraftBackups::forgetProbe();
    expect((new CraftBackups())->scratchProblem())->not->toBeNull();
});

it('reports a restore command without the database token', function() {
    Craft::$app->getConfig()->getGeneral()->restoreCommand = 'mysql db < {file}';
    try {
        expect((new CraftBackups())->scratchProblem())->toMatchArray(['fix' => null])
            ->and((new CraftBackups())->scratchProblem()['reason'])->toContain('restoreCommand');
    } finally {
        Craft::$app->getConfig()->getGeneral()->restoreCommand = null;
    }
});
