<?php

namespace webhubworks\backup\jobs;

use Craft;
use craft\queue\BaseJob;
use webhubworks\backup\exceptions\BackupFailedException;
use webhubworks\backup\models\BackupConfig;
use webhubworks\backup\Plugin;

/**
 * Runs `backup/run` from the Backups utility, in the queue because
 * archiving the files takes longer than a web request should.
 */
class BackupJob extends BaseJob
{
    public bool $onlyDb = false;

    public function execute($queue): void
    {
        $result = Plugin::getInstance()->runner->run(BackupConfig::load(), ['only_db' => $this->onlyDb]);

        if (!$result->skipped && !$result->isSuccessful()) {
            throw new BackupFailedException($result->summary());
        }
    }

    protected function defaultDescription(): ?string
    {
        return $this->onlyDb
            ? Craft::t('backup', 'Creating database backup')
            : Craft::t('backup', 'Creating full backup');
    }
}
