<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Laraplate\Core\Actions\Users\HandleSocialLoginAction;
use Laraplate\Core\Events\SocialLoginCompleted;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Stubs\HandleSocialLoginActionTestUserDouble;
use Laravel\Socialite\Contracts\Factory as SocialiteFactory;
use Laravel\Socialite\Contracts\User as SocialUser;
use Laravel\Socialite\Two\User as SocialiteTwoUser;
use Symfony\Component\HttpFoundation\Response;

afterEach(function (): void {
    Mockery::close();
});

it('uses updateOrCreate and logs in when userUpserter is null', function (): void {
    $socialUser = new class implements SocialUser
    {
        public string $token = 'token';

        public ?string $refreshToken = 'refresh';

        public ?string $tokenSecret = 'secret';

        public function getId()
        {
            return 'social-123';
        }

        public function getNickname()
        {
            return 'nick';
        }

        public function getName()
        {
            return 'Social User';
        }

        public function getEmail()
        {
            return 'social@example.com';
        }

        public function getAvatar()
        {
            return '';
        }
    };

    $driver = Mockery::mock();
    $driver->shouldReceive('user')->once()->andReturn($socialUser);
    $socialite = Mockery::mock(SocialiteFactory::class);
    $socialite->shouldReceive('driver')->with('github')->andReturn($driver);

    $userFromDb = User::factory()->create();
    $queryBuilder = Mockery::mock();
    $queryBuilder->shouldReceive('updateOrCreate')
        ->once()
        ->with(
            Mockery::on(fn (array $where) => ($where['social_id'] ?? null) === 'social-123'),
            Mockery::on(fn (array $attrs) => ($attrs['name'] ?? null) === 'Social User'
                && ($attrs['email'] ?? null) === 'social@example.com'
                && ($attrs['username'] ?? null) === 'nick'
                && ($attrs['social_service'] ?? null) === 'github'
                && ($attrs['social_token'] ?? null) === 'token'
                && ($attrs['social_refresh_token'] ?? null) === 'refresh'
                && ($attrs['social_token_secret'] ?? null) === 'secret'),
        )
        ->andReturn($userFromDb);

    $queryBuilder->shouldReceive('where')->andReturnSelf();
    $queryBuilder->shouldReceive('exists')->andReturn(false);

    HandleSocialLoginActionTestUserDouble::$queryBuilder = $queryBuilder;
    config([
        'auth.providers.users.model' => HandleSocialLoginActionTestUserDouble::class,
        'core.auth.registration.enabled' => true,
    ]);

    Auth::shouldReceive('hasResolvedGuards')->andReturn(true);
    Auth::shouldReceive('guard')->andReturnSelf();
    Auth::shouldReceive('setDispatcher')->andReturnNull();
    Auth::shouldReceive('login')->once()->with($userFromDb);
    Event::fake();

    $action = new HandleSocialLoginAction(socialite: $socialite);

    $response = $action('github');

    expect($response->getStatusCode())->toBe(Response::HTTP_FOUND);
    expect($response->getTargetUrl())->toContain('/admin');
    Event::assertDispatched(SocialLoginCompleted::class, fn ($e) => $e->user === $userFromDb && $e->service === 'github');
});

it('handles social login and dispatches event', function (): void {
    $socialite = Mockery::mock(SocialiteFactory::class);
    $driver = Mockery::mock();
    $socialUser = new class implements SocialUser
    {
        public string $token = 'token';

        public ?string $refreshToken = 'refresh';

        public ?string $tokenSecret = null;

        public function getId()
        {
            return '123';
        }

        public function getNickname()
        {
            return 'nick';
        }

        public function getName()
        {
            return 'name';
        }

        public function getEmail()
        {
            return 'mail@example.com';
        }

        public function getAvatar()
        {
            return '';
        }
    };

    $driver->shouldReceive('user')->once()->andReturn($socialUser);
    $socialite->shouldReceive('driver')->with('github')->andReturn($driver);

    $authUser = new class implements Authenticatable
    {
        public function getAuthIdentifierName()
        {
            return 'id';
        }

        public function getAuthIdentifier()
        {
            return 1;
        }

        public function getAuthPassword()
        {
            return '';
        }

        public function getRememberToken()
        {
            return null;
        }

        public function setRememberToken($value): void {}

        public function getRememberTokenName()
        {
            return 'remember_token';
        }

        public function getAuthPasswordName(): string
        {
            return 'password';
        }
    };

    Auth::shouldReceive('hasResolvedGuards')->andReturn(true);
    Auth::shouldReceive('guard')->andReturnSelf();
    Auth::shouldReceive('setDispatcher')->andReturnNull();
    Auth::shouldReceive('login')->once()->with($authUser);
    Event::fake();

    $action = new HandleSocialLoginAction(
        socialite: $socialite,
        userUpserter: fn (SocialUser $user, string $service) => $authUser,
    );

    $response = $action('github');

    expect($response->getStatusCode())->toBe(302);
    expect($response->getTargetUrl())->toContain('/admin');
    Event::assertDispatched(SocialLoginCompleted::class);
});

it('redirect returns redirect response from socialite driver', function (): void {
    $redirectResponse = new RedirectResponse('https://github.com/login/oauth/authorize');
    $driver = Mockery::mock();
    $driver->shouldReceive('redirect')->once()->andReturn($redirectResponse);
    $socialite = Mockery::mock(SocialiteFactory::class);
    $socialite->shouldReceive('driver')->with('google')->once()->andReturn($driver);

    $action = new HandleSocialLoginAction(socialite: $socialite);

    $response = $action->redirect('google');

    expect($response)->toBe($redirectResponse);
});

it('refuses a new social user and does not log in while registration is disabled', function (): void {
    $socialUser = new class implements SocialUser
    {
        public string $token = 'token';

        public ?string $refreshToken = null;

        public ?string $tokenSecret = null;

        public function getId()
        {
            return 'social-closed';
        }

        public function getNickname()
        {
            return 'nick';
        }

        public function getName()
        {
            return 'Closed';
        }

        public function getEmail()
        {
            return 'closed@example.com';
        }

        public function getAvatar()
        {
            return '';
        }
    };

    $driver = Mockery::mock();
    $driver->shouldReceive('user')->once()->andReturn($socialUser);
    $socialite = Mockery::mock(SocialiteFactory::class);
    $socialite->shouldReceive('driver')->with('github')->andReturn($driver);

    $queryBuilder = Mockery::mock();
    $queryBuilder->shouldReceive('where')->andReturnSelf();
    $queryBuilder->shouldReceive('exists')->andReturn(false);
    $queryBuilder->shouldNotReceive('updateOrCreate');

    HandleSocialLoginActionTestUserDouble::$queryBuilder = $queryBuilder;
    config([
        'auth.providers.users.model' => HandleSocialLoginActionTestUserDouble::class,
        'core.auth.registration.enabled' => false,
    ]);

    Auth::shouldReceive('hasResolvedGuards')->andReturn(true);
    Auth::shouldReceive('guard')->andReturnSelf();
    Auth::shouldReceive('setDispatcher')->andReturnNull();
    Auth::shouldReceive('login')->never();
    Event::fake();

    $response = (new HandleSocialLoginAction(socialite: $socialite))('github');

    expect($response->getStatusCode())->toBe(Response::HTTP_FOUND);
    Event::assertNotDispatched(SocialLoginCompleted::class);
});

it('refuses a social user whose email belongs to another account and does not log in', function (): void {
    $socialUser = new class implements SocialUser
    {
        public string $token = 'token';

        public ?string $refreshToken = null;

        public ?string $tokenSecret = null;

        public function getId()
        {
            return 'social-conflict';
        }

        public function getNickname()
        {
            return 'nick';
        }

        public function getName()
        {
            return 'Conflict';
        }

        public function getEmail()
        {
            return 'taken@example.com';
        }

        public function getAvatar()
        {
            return '';
        }
    };

    $driver = Mockery::mock();
    $driver->shouldReceive('user')->once()->andReturn($socialUser);
    $socialite = Mockery::mock(SocialiteFactory::class);
    $socialite->shouldReceive('driver')->with('github')->andReturn($driver);

    $queryBuilder = Mockery::mock();
    $queryBuilder->shouldReceive('where')->andReturnSelf();
    $queryBuilder->shouldReceive('exists')->once()->andReturn(true);
    $queryBuilder->shouldNotReceive('updateOrCreate');

    HandleSocialLoginActionTestUserDouble::$queryBuilder = $queryBuilder;
    config([
        'auth.providers.users.model' => HandleSocialLoginActionTestUserDouble::class,
        'core.auth.registration.enabled' => true,
    ]);

    Auth::shouldReceive('hasResolvedGuards')->andReturn(true);
    Auth::shouldReceive('guard')->andReturnSelf();
    Auth::shouldReceive('setDispatcher')->andReturnNull();
    Auth::shouldReceive('login')->never();
    Event::fake();

    $response = (new HandleSocialLoginAction(socialite: $socialite))('github');

    expect($response->getStatusCode())->toBe(Response::HTTP_FOUND)
        ->and(session('errors')->first('social'))->toBe('User already registered with another account type');
    Event::assertNotDispatched(SocialLoginCompleted::class);
});

/**
 * A socialite factory whose driver returns the social user once.
 */
function handle_social_login_socialite(SocialiteTwoUser $socialUser): SocialiteFactory
{
    $driver = Mockery::mock();
    $driver->shouldReceive('user')->once()->andReturn($socialUser);
    $socialite = Mockery::mock(SocialiteFactory::class);
    $socialite->shouldReceive('driver')->with('github')->andReturn($driver);

    return $socialite;
}

it('keeps the username of a known social user when a later login brings no nickname', function (): void {
    $known = User::factory()->create(['name' => 'Known Social', 'username' => 'kept-username', 'social_id' => 'social-known']);
    $socialUser = (new SocialiteTwoUser)
        ->map(['id' => 'social-known', 'name' => 'Known Social', 'nickname' => null, 'email' => $known->email])
        ->setToken('token-known');
    config(['core.auth.registration.enabled' => false]);
    Event::fake([SocialLoginCompleted::class]);

    (new HandleSocialLoginAction(socialite: handle_social_login_socialite($socialUser)))('github');

    expect($known->fresh()?->username)->toBe('kept-username')
        ->and(Auth::id())->toBe($known->getKey());
    Event::assertDispatched(SocialLoginCompleted::class);
});

it('gives a new social user whose nickname is taken a username from the name', function (): void {
    User::factory()->create(['name' => 'Nickname Holder', 'username' => 'taken_nick']);
    $socialUser = (new SocialiteTwoUser)
        ->map(['id' => 'social-taken-nick', 'name' => 'Fresh Face', 'nickname' => 'taken_nick', 'email' => 'fresh-face@example.test'])
        ->setToken('token-taken-nick');
    config(['core.auth.registration.enabled' => true]);
    Event::fake([SocialLoginCompleted::class]);

    (new HandleSocialLoginAction(socialite: handle_social_login_socialite($socialUser)))('github');

    expect(user_class()::query()->where('social_id', 'social-taken-nick')->value('username'))->toBe('fresh-face');
});

it('derives the username from the name when a concurrent first login takes the free nickname before the insert', function (bool $afterValidation): void {
    $socialUser = (new SocialiteTwoUser)
        ->map(['id' => 'social-race', 'name' => 'Racing Face', 'nickname' => 'race_nick', 'email' => 'racing-face@example.test'])
        ->setToken('token-race');
    config(['core.auth.registration.enabled' => true]);
    $taken = false;

    // The nickname is free when the action checks it; another login inserts it before the model validates it, or
    // after, right before the insert. A model booted first runs its own creating listener, the validation, first.
    if ($afterValidation) {
        new (user_class())();
    }

    user_class()::creating(static function (User $user) use (&$taken): void {
        if (! $taken && $user->getAttribute('username') === 'race_nick') {
            $taken = true;
            User::factory()->create(['name' => 'Other Racer', 'username' => 'race_nick']);
        }
    });
    Event::fake([SocialLoginCompleted::class]);

    (new HandleSocialLoginAction(socialite: handle_social_login_socialite($socialUser)))('github');

    // The save of the first attempt rolls the competing row back with it: a real concurrent login commits its own.
    expect($taken)->toBeTrue()
        ->and(user_class()::query()->where('social_id', 'social-race')->value('username'))->toBe('racing-face');
})->with(['before the validation' => [false], 'between the validation and the insert' => [true]]);
