<?php

declare(strict_types=1);

use App\Models\User as AppUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Auth\LoginIdentifier;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Services\SettingsCacheCoordinator;
use Laravel\Fortify\Features;

const LOGIN_LIMIT_SETTING = 'auth.login.max_attempts';
const LOGIN_LIMIT_ADDRESS = '203.0.113.5';

/**
 * Stores the value as an operator does, replacing the one saved before.
 */
function saveLoginLimit(mixed $value): void
{
    $setting = Setting::query()->where('name', LOGIN_LIMIT_SETTING)->first();

    if ($setting instanceof Setting) {
        $setting->setSkipValidation(true);
        $setting->setForcedApprovalUpdate(true);
        $setting->forceFill(['value' => $value])->save();

        return;
    }

    // The column refuses an SQL null: a row without a value holds the JSON one, which only a raw write leaves.
    if ($value === null) {
        saveLoginLimit(7);
        Setting::query()->toBase()->where('name', LOGIN_LIMIT_SETTING)->update(['value' => 'null']);
        app(SettingsCacheCoordinator::class)->flushAll();

        return;
    }

    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => LOGIN_LIMIT_SETTING,
        'module' => 'Core',
        'value' => $value,
        'choices' => null,
        'encrypted' => false,
        'type' => SettingTypeEnum::Integer,
        'group_name' => 'auth',
    ]);
}

function loginLimitAccount(string $username): AppUser
{
    $account = AppUser::query()->findOrFail(User::factory()->create([
        'username' => $username,
        'email' => $username . '@example.test',
        'password' => 'Password1!',
        'email_verified_at' => now(),
    ])->getKey());
    $account->assignRole(Role::findOrCreate('login_limit_member', 'web'));

    return $account;
}

/**
 * One request to the sign in address, served as by a new process: nothing an earlier request copied from the
 * settings into the configuration, or kept in memory, is left.
 *
 * @param  array<string, mixed>  $credentials
 * @param  array<string, string>  $query
 */
function attemptLogin(array $credentials, string $address = LOGIN_LIMIT_ADDRESS, array $query = []): TestResponse
{
    config()->set('core.' . LOGIN_LIMIT_SETTING, null);
    app()->forgetInstance(PerModelSettingResolver::class);

    return test()
        ->withServerVariables(['REMOTE_ADDR' => $address])
        ->post(route('login.store', $query), [...['password' => 'wrong'], ...$credentials], ['Accept' => 'application/json']);
}

/**
 * How many of the attempts were answered before the first one the limit refused.
 *
 * @param  Closure(int): TestResponse  $attempt
 */
function answeredLogins(int $attempts, Closure $attempt): int
{
    for ($number = 1; $number <= $attempts; $number++) {
        $response = $attempt($number);

        if ($response->getStatusCode() === 429) {
            return $number - 1;
        }

        $response->assertUnprocessable();
    }

    return $attempts;
}

describe('the setting', function (): void {
    it('is seeded with five attempts a minute and says that 0 is no limit', function (): void {
        $definition = collect(CoreDatabaseSeeder::runtimeSettingDefinitions())->firstWhere('name', LOGIN_LIMIT_SETTING);

        expect($definition)->not->toBeNull()
            ->and($definition['value'])->toBe(5)
            ->and($definition['type'])->toBe(SettingTypeEnum::Integer)
            ->and($definition['group_name'])->toBe('auth')
            ->and($definition['description'])->toContain('0 = no limit')
            ->and($definition)->not->toHaveKey('is_public');
    });

    it('is the number of attempts a minute', function (int $limit): void {
        saveLoginLimit($limit);
        loginLimitAccount('victim');

        expect(answeredLogins($limit + 2, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test'])))->toBe($limit);

        attemptLogin(['email' => 'victim@example.test', 'password' => 'Password1!'])->assertTooManyRequests();
        $this->assertGuest();

        $this->travel(61)->seconds();
        attemptLogin(['email' => 'victim@example.test', 'password' => 'Password1!'])->assertSuccessful();
    })->with(['two' => 2, 'five' => 5, 'eight' => 8]);

    it('turns the limit off with 0', function (): void {
        saveLoginLimit(0);
        loginLimitAccount('victim');

        expect(answeredLogins(12, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test'])))->toBe(12);

        attemptLogin(['email' => 'victim@example.test', 'password' => 'Password1!'])->assertSuccessful();
    });

    it('counts as five when there is no row', function (): void {
        expect(Setting::query()->where('name', LOGIN_LIMIT_SETTING)->exists())->toBeFalse()
            ->and(answeredLogins(7, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test'])))->toBe(5);
    });

    it('counts as five when the value is not a number of attempts', function (mixed $value): void {
        saveLoginLimit($value);

        expect(answeredLogins(7, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test'])))->toBe(5);
    })->with([
        'null' => [null],
        'negative' => [-1],
        'fraction' => [0.5],
        'text' => ['many'],
        'false' => [false],
        'list' => [[]],
    ]);

    it('holds from the next request after a change', function (): void {
        saveLoginLimit(2);
        $attempt = static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test']);
        expect(answeredLogins(3, $attempt))->toBe(2);

        saveLoginLimit(4);
        expect(answeredLogins(3, $attempt))->toBe(2);

        saveLoginLimit(0);
        expect(answeredLogins(3, $attempt))->toBe(3);

        saveLoginLimit(1);
        expect(answeredLogins(1, $attempt))->toBe(0);
    });
});

describe('who is counted', function (): void {
    beforeEach(function (): void {
        saveLoginLimit(3);
    });

    it('is the username when the request has one, whatever the email', function (): void {
        loginLimitAccount('victim');

        expect(answeredLogins(5, static fn (int $number): TestResponse => attemptLogin([
            'username' => 'victim',
            'email' => "someone{$number}@example.test",
        ])))->toBe(3);
    });

    it('signs in by the same username it counts', function (): void {
        $account = loginLimitAccount('victim');

        attemptLogin(['username' => 'victim', 'email' => 'someone@example.test', 'password' => 'Password1!'])->assertSuccessful();
        $this->assertAuthenticatedAs($account);
    });

    it('is the one in the body when the query string names another', function (string $field, string $victim): void {
        loginLimitAccount('victim');

        // The query string cannot aim the attempt at an account the limit does not count.
        attemptLogin(
            ['email' => 'someone@example.test', $field => 'someone', 'password' => 'Password1!'],
            query: [$field => $victim],
        )->assertUnprocessable();
        $this->assertGuest();

        // Nor can it make every attempt on the account in the body look like a new one.
        expect(answeredLogins(5, static fn (int $number): TestResponse => attemptLogin(
            ['email' => 'victim@example.test', $field => $victim],
            query: [$field => "someone{$number}"],
        )))->toBe(3);
    })->with([
        'email' => ['email', 'victim@example.test'],
        'username' => ['username', 'victim'],
    ]);

    it('reads the password from the body too', function (): void {
        loginLimitAccount('victim');

        attemptLogin(['email' => 'victim@example.test'], query: ['password' => 'Password1!'])->assertUnprocessable();
        $this->assertGuest();
    });

    it('is the same account in any spelling', function (string $spelling): void {
        attemptLogin(['username' => 'victim', 'email' => 'a@example.test'])->assertUnprocessable();
        attemptLogin(['username' => 'victim', 'email' => 'b@example.test'])->assertUnprocessable();
        attemptLogin(['username' => $spelling, 'email' => 'c@example.test'])->assertUnprocessable();

        attemptLogin(['username' => $spelling, 'email' => 'd@example.test'])->assertTooManyRequests();
        attemptLogin(['username' => 'victim', 'email' => 'e@example.test'])->assertTooManyRequests();
    })->with([
        'capitals' => 'VICTIM',
        'accents' => 'víctìm',
        'combining accent' => "vi\u{0301}ctim",
        'spaces around' => '  victim ',
        'full width letters' => "\u{FF36}ictim",
        'zero width space inside' => "vic\u{200B}tim",
        'variation selector inside' => "vic\u{FE0F}tim",
    ]);

    it('is one account, not every account of the address', function (): void {
        expect(answeredLogins(5, static fn (): TestResponse => attemptLogin(['email' => 'first@example.test'])))->toBe(3)
            ->and(answeredLogins(5, static fn (): TestResponse => attemptLogin(['email' => 'second@example.test'])))->toBe(3);
    });

    it('is one address, so nobody can lock an account for the others', function (): void {
        loginLimitAccount('victim');
        expect(answeredLogins(5, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test'])))->toBe(3);

        attemptLogin(['email' => 'victim@example.test', 'password' => 'Password1!'], '203.0.113.6')->assertSuccessful();
    });

    it('is the address when the request names nobody, and the answer is the ordinary refusal', function (array $credentials): void {
        loginLimitAccount('victim');

        expect(answeredLogins(5, static fn (): TestResponse => attemptLogin($credentials)))->toBe(3);
        $this->assertGuest();
    })->with([
        'email as a list' => [['email' => ['victim@example.test'], 'password' => 'Password1!']],
        'email missing' => [['password' => 'Password1!']],
        'email empty' => [['email' => '  ', 'password' => 'Password1!']],
        'username as a list' => [['username' => ['victim'], 'email' => 'victim@example.test', 'password' => 'Password1!']],
        'username not in UTF-8' => [['username' => "victim\xFF", 'email' => 'victim@example.test', 'password' => 'Password1!']],
        'username with a NUL byte' => [['username' => "vic\0tim", 'email' => 'victim@example.test', 'password' => 'Password1!']],
    ]);

    it('never hands the database a text it cannot read', function (string $username): void {
        // SQLite takes these; PostgreSQL answers with an error, which would end the sign in in a 500.
        $request = Request::create('/', 'POST', ['username' => $username]);

        expect(LoginIdentifier::fromRequest($request)->value)->toBeNull();
    })->with(['not in UTF-8' => "victim\xFF", 'with a NUL byte' => "vic\0tim"]);

    it('refuses a password sent as a list', function (): void {
        loginLimitAccount('victim');

        expect(answeredLogins(5, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test', 'password' => ['Password1!']])))->toBe(3);
    });
});

describe('the second factor', function (): void {
    beforeEach(function (): void {
        saveLoginLimit(0);
    });

    it('keeps its five codes a minute when the sign in has no limit', function (): void {
        config()->set('fortify.features', [Features::twoFactorAuthentication(['confirm' => true])]);
        Route::prefix(config()->string('fortify.prefix'))->group(base_path('vendor/laravel/fortify/routes/routes.php'));
        $account = loginLimitAccount('victim');
        $account->forceFill([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => encrypt('[]'),
        ])->saveQuietly();
        $challenge = fn (): TestResponse => $this->withSession(['login.id' => $account->getKey()])
            ->postJson('/app/auth/two-factor-challenge', ['code' => 'wrong']);

        expect(answeredLogins(7, $challenge))->toBe(5);
    });

    it('leaves the limit of the session check alone', function (): void {
        $request = Request::create('/');
        $request->setLaravelSession(app('session.store'));

        expect(RateLimiter::limiter('im-still-here')($request)->maxAttempts)->toBe(6);
    });
});
