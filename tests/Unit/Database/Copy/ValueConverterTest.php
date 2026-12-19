<?php

declare(strict_types=1);

use Laraplate\Core\Database\Copy\ValueConverter;

it('writes a boolean as a real boolean on PostgreSQL and as 0 or 1 elsewhere', function (): void {
    expect((new ValueConverter('pgsql'))->convert(1, 'bool'))->toBeTrue()
        ->and((new ValueConverter('pgsql'))->convert('0', 'bool'))->toBeFalse()
        ->and((new ValueConverter('oracle'))->convert(true, 'number'))->toBe(1)
        ->and((new ValueConverter('db2'))->convert(true, 'boolean'))->toBe(1)
        ->and((new ValueConverter('mysql'))->convert(false, 'tinyint'))->toBe(0);
});

it('keeps null, plain values and the text of a vector', function (): void {
    $converter = new ValueConverter('pgsql');

    expect($converter->convert(null, 'bool'))->toBeNull()
        ->and($converter->convert('hello', 'varchar'))->toBe('hello')
        ->and($converter->convert('[0.1,0.2]', 'vector'))->toBe('[0.1,0.2]')
        ->and($converter->convert([0.5, 1.5], 'vector'))->toBe('[0.5,1.5]');
});

it('encodes an array for a json column and leaves a json string alone', function (): void {
    $converter = new ValueConverter('pgsql');

    expect($converter->convert(['a' => 1], 'jsonb'))->toBe('{"a":1}')
        ->and($converter->convert('{"a":1}', 'json'))->toBe('{"a":1}');
});

it('turns a MySQL zero date into null and reads a stream', function (): void {
    $converter = new ValueConverter('pgsql');
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, 'payload');
    rewind($stream);

    expect($converter->convert('0000-00-00 00:00:00', 'timestamp'))->toBeNull()
        ->and($converter->convert($stream, 'bytea'))->toBe('payload');
});

it('converts every column of a row by the target type', function (): void {
    $row = (new ValueConverter('pgsql'))->convertRow(['active' => 1, 'name' => 'x', 'meta' => ['k' => 'v']], ['active' => 'bool', 'meta' => 'json']);

    expect($row)->toBe(['active' => true, 'name' => 'x', 'meta' => '{"k":"v"}'])
        ->and((new ValueConverter('db2'))->family())->toBe('db2');
});
