<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/**
 * The suite runs on SQLite, so the Oracle branch of the permission migration cannot be executed here.
 * These assertions read the DDL it emits.
 */
function oraclePermissionBranch(): string
{
    $contents = File::get(module_path('Core', 'database/migrations/2024_03_15_224941_create_permission_tables.php'));
    $start = mb_strpos($contents, "getDriverName() === 'oracle'");
    $end = mb_strpos($contents, "throw new RuntimeException('Unsupported database driver')");

    expect($start)->toBeInt()->and($end)->toBeInt()->and($start)->toBeLessThan((int) $end);

    return mb_substr($contents, (int) $start, (int) $end - (int) $start);
}

it('derives the permission name parts with virtual columns on oracle', function (): void {
    $branch = oraclePermissionBranch();

    expect(mb_substr_count($branch, 'GENERATED ALWAYS AS'))->toBe(3)
        ->and($branch)->toContain('VIRTUAL)')
        ->and($branch)->toContain("INSTR({\$name}, '.', 1, 2)");
});

it('keeps regular expressions out of the oracle virtual columns', function (): void {
    $branch = oraclePermissionBranch();
    $check_position = (int) mb_strpos($branch, 'ADD CONSTRAINT');

    // Oracle accepts only pure functions in a virtual column; REGEXP_* is used in the CHECK alone.
    expect(mb_substr($branch, 0, $check_position))->not->toContain('REGEXP')
        ->and(mb_substr($branch, $check_position))->toContain("REGEXP_LIKE({\$name}, '^\\\\w+\\\\.\\\\w+\\\\.\\\\w+\$')");
});
