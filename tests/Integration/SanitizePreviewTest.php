<?php

declare(strict_types=1);

use webhubworks\backup\services\sanitize\CraftSchema;
use webhubworks\backup\services\sanitize\SanitizePreview;

function previewFor(array $sanitize): array
{
    config([
        'craft.backup.sanitize' => $sanitize,
        'backup.backup.destination.disks' => ['local', 'offsite'],
    ]);

    return (new SanitizePreview(new CraftSchema))->describe();
}

it('describes the built-in rules against the live schema without warnings', function () {
    $preview = previewFor([]);

    expect($preview['targets'])->toBe(['local', 'offsite'])
        ->and($preview['password'])->toBe('password')
        ->and($preview['keepUsers'])->toBe('admins')
        ->and($preview['users'])->toHaveKey('email')
        ->and($preview['users'])->not->toHaveKey('password')
        ->and($preview['users']['firstName'])->toBe(['formatter' => 'firstName', 'description' => null, 'custom' => false])
        ->and($preview['users']['fullName'])->toBe(['formatter' => null, 'description' => 'First and last name combined', 'custom' => false])
        ->and($preview['tables'])->toHaveKey('addresses')
        ->and(array_column($preview['emptied'], 'pattern'))->toContain('searchindex')
        ->and($preview['emptiedCount'])->toBeGreaterThan(0)
        ->and($preview['warnings'])->toBe([]);
});

it('marks project rules as custom and closures without a formatter', function () {
    $preview = previewFor([
        'tables' => ['users' => ['photoId' => fn () => null]],
        'keep_users' => null,
        'password' => null,
    ]);

    expect($preview['users']['photoId'])->toBe(['formatter' => null, 'description' => null, 'custom' => true])
        ->and($preview['keepUsers'])->toBe('none')
        ->and($preview['password'])->toBeNull();
});

it('warns about tables, columns, patterns, and fields that don’t exist', function () {
    $preview = previewFor([
        'tables' => ['missing_table' => ['email' => 'safeEmail'], 'addresses' => ['missingColumn' => 'word']],
        'empty_tables' => ['missing_*'],
        'fields' => ['missingField' => 'word'],
    ]);

    expect($preview['tables'])->not->toHaveKey('missing_table')
        ->and($preview['fields'])->toBe([])
        ->and($preview['warnings'])->toBe([
            'No table matches missing_* in sanitize.empty_tables.',
            'Columns in sanitize.tables.addresses don’t exist: missingColumn',
            'Table missing_table in sanitize.tables doesn’t exist.',
            'Field handles in sanitize.fields aren’t in any field layout: missingField',
        ]);
});

it('lists every table a pattern matches', function () {
    $entry = collect(previewFor(['empty_tables' => ['search*']])['emptied'])->firstWhere('pattern', 'search*');

    expect($entry['tables'])->toContain('searchindex', 'searchindexqueue');
});
