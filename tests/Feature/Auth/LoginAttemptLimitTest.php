<?php

declare(strict_types=1);

use App\Models\User as AppUser;
use Illuminate\Auth\Events\Failed;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Auth\LoginAttemptLimit;
use Laraplate\Core\Auth\LoginIdentifier;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Tests\Support\LoginAttemptSetting;
use Laravel\Fortify\Features;

const LOGIN_LIMIT_ADDRESS = '203.0.113.5';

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
    config()->set('core.' . LoginAttemptLimit::SETTING, null);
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

/**
 * Makes the database match usernames and emails as the default collation of MySQL and MariaDB does (the Unicode
 * algorithm at its first level): case and accents do not count, and U+2776, a one in a circle, equals 1.
 */
function matchAccountsLikeMySql(): void
{
    $collator = new Collator('root');
    $collator->setStrength(Collator::PRIMARY);
    $pdo = DB::connection()->getPdo();
    $compare = static fn (string $first, string $second): int => (int) $collator->compare($first, $second);

    $pdo instanceof Pdo\Sqlite
        ? $pdo->createCollation('unicode_ci', $compare)
        : $pdo->sqliteCreateCollation('unicode_ci', $compare);

    Schema::table((new User)->getTable(), static function (Blueprint $table): void {
        $table->string('username')->nullable()->collation('unicode_ci')->change();
        $table->string('email')->nullable()->collation('unicode_ci')->change();
    });
}

describe('the setting', function (): void {
    it('is seeded with five attempts a minute and says that 0 is no limit', function (): void {
        $definition = collect(CoreDatabaseSeeder::runtimeSettingDefinitions())->firstWhere('name', 'auth.login.max_attempts');

        expect($definition)->not->toBeNull()
            ->and($definition['value'])->toBe(5)
            ->and($definition['type'])->toBe(SettingTypeEnum::Integer)
            ->and($definition['group_name'])->toBe('auth')
            ->and($definition['description'])->toContain('0 = no limit')->toContain('the backoffice counts the whole address')
            ->and($definition)->not->toHaveKey('is_public');
    });

    it('is the number of attempts a minute', function (int $limit): void {
        LoginAttemptSetting::save($limit);
        loginLimitAccount('victim');

        expect(answeredLogins($limit + 2, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test'])))->toBe($limit);

        attemptLogin(['email' => 'victim@example.test', 'password' => 'Password1!'])->assertTooManyRequests();
        $this->assertGuest();

        $this->travel(61)->seconds();
        attemptLogin(['email' => 'victim@example.test', 'password' => 'Password1!'])->assertSuccessful();
    })->with(['two' => 2, 'five' => 5, 'eight' => 8]);

    it('turns the limit off with 0', function (): void {
        LoginAttemptSetting::save(0);
        loginLimitAccount('victim');

        expect(answeredLogins(12, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test'])))->toBe(12);

        attemptLogin(['email' => 'victim@example.test', 'password' => 'Password1!'])->assertSuccessful();
    });

    it('counts as five when there is no row', function (): void {
        expect(Setting::query()->where('name', LoginAttemptLimit::SETTING)->exists())->toBeFalse()
            ->and(answeredLogins(7, static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test'])))->toBe(5);
    });

    it('counts as five when the value is not a number of attempts', function (mixed $value): void {
        LoginAttemptSetting::save($value);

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
        LoginAttemptSetting::save(2);
        $attempt = static fn (): TestResponse => attemptLogin(['email' => 'victim@example.test']);
        expect(answeredLogins(3, $attempt))->toBe(2);

        LoginAttemptSetting::save(4);
        expect(answeredLogins(3, $attempt))->toBe(2);

        LoginAttemptSetting::save(0);
        expect(answeredLogins(3, $attempt))->toBe(3);

        LoginAttemptSetting::save(1);
        expect(answeredLogins(1, $attempt))->toBe(0);
    });
});

it('lets nobody in and asks for no password while the settings cannot be read', function (): void {
    loginLimitAccount('victim');
    Event::fake([Failed::class]);

    foreach (['wrong', 'Password1!', 'Password1!'] as $password) {
        $settings = Mockery::mock(PerModelSettingResolver::class)->makePartial();
        $settings->shouldReceive('overlay')->andThrow(new RuntimeException('settings out of reach'));
        config()->set('core.' . LoginAttemptLimit::SETTING, null);
        $this->app->instance(PerModelSettingResolver::class, $settings);

        $response = $this->postJson(route('login.store'), ['email' => 'victim@example.test', 'password' => $password]);

        $response->assertInternalServerError();
        expect($response->exception?->getMessage())->toBe('settings out of reach');
        $this->assertGuest();
    }

    Event::assertNotDispatched(Failed::class);
});

describe('a database that matches more spellings than the limit folds', function (): void {
    beforeEach(function (): void {
        LoginAttemptSetting::save(3);
        matchAccountsLikeMySql();
    });

    it('never signs in an account counted under another key', function (string $column, string $suffix): void {
        $account = loginLimitAccount('user-20417');
        $spelling = "user-204\u{2776}7" . $suffix;
        expect(User::query()->where($column, $spelling)->first()?->is($account))->toBeTrue();

        attemptLogin(['email' => 'someone@example.test', $column => $spelling, 'password' => 'Password1!'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => trans('auth.failed')]);
        $this->assertGuest();
    })->with([
        'username' => ['username', ''],
        'email' => ['email', '@example.test'],
    ]);

    it('signs in with capitals and accents the database matches', function (array $credentials): void {
        $account = loginLimitAccount('jose.nunez');

        attemptLogin(['email' => 'someone@example.test', ...$credentials, 'password' => 'Password1!'])->assertSuccessful();
        $this->assertAuthenticatedAs($account);
    })->with([
        'username in capitals' => [['username' => 'JOSE.NUNEZ']],
        'username with accents' => [['username' => 'José.Núñez']],
        'email in capitals' => [['email' => 'JOSE.NUNEZ@EXAMPLE.TEST']],
        'email with accents' => [['email' => 'josé.núñez@example.test']],
    ]);

    it('folds a capital letter as its small one, also where the two are written differently in ASCII', function (): void {
        // Fortify lowercases the email between the limiter and the provider. Transliterated, a capital xi is "Ks" and
        // a small one is "x": folded before the case, one account would have two keys.
        $account = loginLimitAccount('ξένια');

        attemptLogin(['username' => 'ΞΈΝΙΑ', 'email' => 'x@example.test', 'password' => 'Password1!'])->assertSuccessful();
        $this->assertAuthenticatedAs($account);
        auth()->logout();

        expect(answeredLogins(3, static fn (): TestResponse => attemptLogin(['email' => 'ΞΈΝΙΑ@example.test'])))->toBe(3);
        attemptLogin(['email' => 'ξένια@example.test', 'password' => 'Password1!'])->assertTooManyRequests();
    });

    it('signs in a name without an ASCII letter', function (string $name): void {
        $account = loginLimitAccount('someone');
        $account->forceFill(['username' => $name])->saveQuietly();

        attemptLogin(['username' => $name, 'email' => 'x@example.test', 'password' => 'Password1!'])->assertSuccessful();
        $this->assertAuthenticatedAs($account);
    })->with(['kanji' => '山田太郎', 'cyrillic' => 'Мария', 'pictures' => "\u{1F642}\u{1F680}"]);
});

describe('who is counted', function (): void {
    beforeEach(function (): void {
        LoginAttemptSetting::save(3);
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
        LoginAttemptSetting::save(0);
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
