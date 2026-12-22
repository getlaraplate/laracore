<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\User;

/*
 * A username derived from the name that a user created meanwhile took makes the insert fail on the unique index, and
 * User::insertAndSetId() retries it once with the placeholder. On PostgreSQL a failed statement aborts the open
 * transaction, so the first attempt runs in a savepoint there: without it, the retry and every later statement of
 * the transaction fail with 25P02. The engines group runs this on every engine.
 */

uses()->group('engines');

it('retries the clashing insert inside an open transaction, which stays usable, on the database it runs on', function (): void {
    // The other user commits between the check and the insert: after the model's validation, before its insert.
    User::creating(static function (User $user): void {
        if ($user->username === 'anna-rossi') {
            DB::table(CoreTables::Users->value)->insert([
                'name' => 'Racer',
                'email' => 'racer@example.test',
                'password' => 'secret',
                'username' => 'anna-rossi',
            ]);
        }
    });

    $committed = 0;

    $user = DB::transaction(static function () use (&$committed): User {
        DB::afterCommit(static function () use (&$committed): void {
            $committed++;
        });

        $created = User::factory()->create(['name' => 'Anna Rossi', 'username' => null]);

        // A statement after the retry, in the same transaction: on PostgreSQL it fails when the transaction aborted.
        expect(DB::table(CoreTables::Users->value)->where('email', 'racer@example.test')->count())->toBe(1);

        return $created;
    });

    expect($user->username)->toBe('anna-rossi-' . $user->getKey())
        ->and($user->fresh()?->username)->toBe('anna-rossi-' . $user->getKey())
        ->and(User::query()->withoutGlobalScopes()->where('username', 'anna-rossi')->value('name'))->toBe('Racer')
        ->and($committed)->toBe(1);
});
