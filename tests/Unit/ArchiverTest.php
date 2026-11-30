<?php

use craft\helpers\FileHelper;
use webhubworks\backup\services\Archiver;

beforeEach(function() {
    $this->dir = sys_get_temp_dir() . '/craft-backup-archiver-' . bin2hex(random_bytes(4));
    FileHelper::createDirectory("{$this->dir}/staging");
    FileHelper::createDirectory("{$this->dir}/media/photos");
    file_put_contents("{$this->dir}/staging/db.sql", 'dump');
    file_put_contents("{$this->dir}/media/photos/cat.jpg", 'meow');
});

afterEach(function() {
    FileHelper::removeDirectory($this->dir);
});

it('archives the staging folder and source files under their archive names', function(string $format) {
    $output = "{$this->dir}/out.{$format}";

    (new Archiver())->archive("{$this->dir}/staging", $output, $format, null, ['files/web/cat.jpg' => "{$this->dir}/media/photos/cat.jpg"]);

    $entries = [];
    if ($format === 'zip') {
        $zip = new ZipArchive();
        $zip->open($output);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
    } else {
        // The system tar, because PharData reads empty contents from an archive built in the same process.
        exec('tar -tzf ' . escapeshellarg($output), $names);
        foreach ($names as $name) {
            $entries[$name] = shell_exec('tar -xzOf ' . escapeshellarg($output) . ' ' . escapeshellarg($name));
        }
    }
    ksort($entries);

    expect($entries)->toBe(['db.sql' => 'dump', 'files/web/cat.jpg' => 'meow'])
        // Read in place, not copied into the staging folder.
        ->and(scandir("{$this->dir}/staging"))->toBe(['.', '..', 'db.sql']);
})->with(['zip', 'tar.gz']);
