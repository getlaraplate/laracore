<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\Copy\CopyOptions;
use Laraplate\Core\Database\Copy\CopyReport;
use Laraplate\Core\Database\Copy\DatabaseCopier;
use Laraplate\Core\Database\Copy\TableOrder;

beforeEach(function (): void {
    $this->target_file = tempnam(sys_get_temp_dir(), 'db-copy-');
    config(['database.connections.copy_dst' => [
        'driver' => 'sqlite',
        'database' => $this->target_file,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);

    foreach ([null, 'copy_dst'] as $connection) {
        $schema = Schema::connection($connection);
        $schema->dropIfExists('copy_child');
        $schema->dropIfExists('copy_parent');
        $schema->create('copy_parent', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->json('meta')->nullable();
            $table->boolean('is_inactive')->virtualAs('active = 0');
        });
        $schema->create('copy_child', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('copy_parent_id')->constrained('copy_parent');
            $table->string('label');
        });
    }

    DB::table('copy_parent')->insert([
        ['id' => 1, 'name' => 'one', 'active' => 1, 'meta' => '{"a":1}'],
        ['id' => 2, 'name' => 'two', 'active' => 0, 'meta' => null],
        ['id' => 3, 'name' => 'three', 'active' => 1, 'meta' => null],
    ]);
    DB::table('copy_child')->insert([['id' => 1, 'copy_parent_id' => 3, 'label' => 'child']]);
});

afterEach(function (): void {
    Schema::dropIfExists('copy_child');
    Schema::dropIfExists('copy_parent');
    DB::purge('copy_dst');
    @unlink($this->target_file);
});

it('copies the default connection into the target, parents before children, and reports the counts', function (): void {
    $this->artisan('db:copy', ['target' => 'copy_dst', '--no-migrate' => true, '--only' => ['copy_child', 'copy_parent'], '--chunk' => 2])
        ->expectsOutputToContain('2 table(s) copied')
        ->assertSuccessful();

    expect(DB::connection('copy_dst')->table('copy_parent')->orderBy('id')->pluck('name')->all())->toBe(['one', 'two', 'three'])
        ->and(DB::connection('copy_dst')->table('copy_child')->count())->toBe(1)
        ->and((int) DB::connection('copy_dst')->table('copy_parent')->where('id', 2)->value('active'))->toBe(0)
        ->and((int) DB::connection('copy_dst')->table('copy_parent')->where('id', 2)->value('is_inactive'))->toBe(1)
        ->and(DB::connection('copy_dst')->table('copy_parent')->where('id', 1)->value('meta'))->toBe('{"a":1}');
});

it('leaves out a table named by --except and the tables of the skip list', function (): void {
    $this->artisan('db:copy', ['target' => 'copy_dst', '--no-migrate' => true, '--only' => ['copy_parent', 'copy_child', 'migrations'], '--except' => ['copy_child']])
        ->assertSuccessful();

    expect(DB::connection('copy_dst')->table('copy_parent')->count())->toBe(3)
        ->and(DB::connection('copy_dst')->table('copy_child')->count())->toBe(0);
});

it('reads from the connection named by --source instead of the default one', function (): void {
    $second = tempnam(sys_get_temp_dir(), 'db-copy-');
    config(['database.connections.copy_dst2' => [
        'driver' => 'sqlite',
        'database' => $second,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);
    Schema::connection('copy_dst2')->create('copy_parent', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->boolean('active')->default(true);
        $table->json('meta')->nullable();
    });
    DB::connection('copy_dst')->table('copy_parent')->insert(['id' => 9, 'name' => 'from the second', 'active' => 1]);

    $this->artisan('db:copy', ['target' => 'copy_dst2', '--source' => 'copy_dst', '--no-migrate' => true, '--only' => ['copy_parent']])
        ->assertSuccessful();

    expect(DB::connection('copy_dst2')->table('copy_parent')->pluck('name')->all())->toBe(['from the second']);

    DB::purge('copy_dst2');
    @unlink($second);
});

it('copies between two databases of the same connection when --set names another database', function (): void {
    $other = tempnam(sys_get_temp_dir(), 'db-copy-');
    config(['database.connections.copy_other' => [
        'driver' => 'sqlite',
        'database' => $other,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);
    Schema::connection('copy_other')->create('copy_parent', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->boolean('active')->default(true);
        $table->json('meta')->nullable();
        $table->boolean('is_inactive')->virtualAs('active = 0');
    });
    DB::purge('copy_other');
    DB::connection('copy_dst')->table('copy_parent')->insert(['id' => 5, 'name' => 'in the first file', 'active' => 1]);

    $this->artisan('db:copy', ['target' => 'copy_dst', '--source' => 'copy_dst', '--set' => ['database=' . $other], '--no-migrate' => true, '--only' => ['copy_parent']])
        ->assertSuccessful();

    expect(DB::connection('copy_other')->table('copy_parent')->pluck('name')->all())->toBe(['in the first file'])
        ->and(DB::connection('copy_dst')->table('copy_parent')->pluck('name')->all())->toBe(['in the first file']);

    DB::purge('copy_other');
    @unlink($other);
});

it('migrates the source first and then rebuilds the target, so both are at the same version', function (): void {
    $calls = [];
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('call')->twice()->andReturnUsing(function (string $command, array $parameters) use (&$calls): int {
        $calls[] = [$command, $parameters['--database']];

        return 0;
    });

    (new DatabaseCopier(app('db'), $kernel))->copy((string) config('database.default'), 'copy_dst', new CopyOptions(only: ['copy_parent']));

    expect($calls)->toBe([['migrate', (string) config('database.default')], ['migrate:fresh', 'copy_dst']])
        ->and(DB::connection('copy_dst')->table('copy_parent')->count())->toBe(3);
});

it('does not migrate either side with --no-migrate', function (): void {
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldNotReceive('call');

    (new DatabaseCopier(app('db'), $kernel))->copy((string) config('database.default'), 'copy_dst', new CopyOptions(only: ['copy_parent'], migrate: false));

    expect(DB::connection('copy_dst')->table('copy_parent')->count())->toBe(3);
});

it('stops before touching the target when the source cannot be migrated', function (): void {
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('call')->once()->andReturn(1);
    $kernel->shouldReceive('output')->andReturn('boom');
    DB::connection('copy_dst')->table('copy_parent')->insert(['id' => 9, 'name' => 'kept', 'active' => 1]);

    expect(fn (): CopyReport => (new DatabaseCopier(app('db'), $kernel))->copy((string) config('database.default'), 'copy_dst', new CopyOptions(only: ['copy_parent'])))
        ->toThrow(RuntimeException::class, 'migrate failed on the source: boom')
        ->and(DB::connection('copy_dst')->table('copy_parent')->pluck('name')->all())->toBe(['kept']);
});

it('refuses a target that is the source', function (): void {
    $this->artisan('db:copy', ['target' => (string) config('database.default'), '--no-migrate' => true])
        ->expectsOutputToContain('same database as the source')
        ->assertFailed();
});

it('refuses a target whose host is not local unless forced', function (): void {
    config(['database.connections.copy_remote' => ['driver' => 'mysql', 'host' => '10.20.30.40', 'port' => 3306, 'database' => 'x']]);

    $this->artisan('db:copy', ['target' => 'copy_remote'])
        ->expectsOutputToContain('not local')
        ->assertFailed();
});

it('refuses a connection that is not defined', function (): void {
    $this->artisan('db:copy', ['target' => 'no_such_connection'])
        ->expectsOutputToContain('is not defined')
        ->assertFailed();
});

it('replaces what the target already holds in the tables it copies', function (): void {
    DB::connection('copy_dst')->table('copy_parent')->insert(['id' => 1, 'name' => 'already there', 'active' => 1]);

    $this->artisan('db:copy', ['target' => 'copy_dst', '--no-migrate' => true, '--only' => ['copy_parent']])
        ->assertSuccessful();

    expect(DB::connection('copy_dst')->table('copy_parent')->orderBy('id')->pluck('name')->all())->toBe(['one', 'two', 'three']);
});

it('fails and names the table when a row cannot be written', function (): void {
    Schema::create('copy_loose', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
    });
    Schema::connection('copy_dst')->create('copy_loose', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    DB::table('copy_loose')->insert(['id' => 1, 'name' => null]);

    $this->artisan('db:copy', ['target' => 'copy_dst', '--no-migrate' => true, '--only' => ['copy_loose']])
        ->expectsOutputToContain('Copy incomplete: copy_loose')
        ->assertFailed();

    Schema::dropIfExists('copy_loose');
});

it('puts a table after the tables it points to and names the ones left in a cycle', function (): void {
    $schema = Schema::connection('copy_dst');
    $schema->create('cycle_a', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('b_id')->nullable();
        $table->foreign('b_id')->references('id')->on('cycle_b');
    });
    $schema->create('cycle_b', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('a_id')->nullable();
        $table->foreign('a_id')->references('id')->on('cycle_a');
    });

    $order = TableOrder::sort($schema, ['copy_child', 'cycle_a', 'copy_parent', 'cycle_b']);

    expect(array_search('copy_parent', $order['ordered'], true))->toBeLessThan(array_search('copy_child', $order['ordered'], true))
        ->and($order['cyclic'])->toBe(['cycle_a', 'cycle_b']);

    $schema->drop('cycle_a');
    $schema->drop('cycle_b');
});
