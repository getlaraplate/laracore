<?php

declare(strict_types=1);

use Laraplate\Core\Install\UserModelPatcher;
use Laraplate\Core\Tests\Support\InstallSandbox;

/*
 * The patcher rebases the application's model on Core's User on the AST and prints it format-preserving. `Plain` is
 * the stock Laravel 13 app/Models/User.php; its HasFactory and Notifiable are dropped because Core's User already
 * uses them, and using them again would redeclare methods Core overrides with return types, which PHP refuses.
 */

it('rebases a plain model on core user', function (): void {
    $plain = InstallSandbox::userModel('Plain');

    $patch = new UserModelPatcher()->patch($plain);

    expect($patch->safe)->toBeTrue()
        ->and($patch->refusal)->toBeNull()
        ->and($patch->patched)->toBe(str_replace(
            [
                "use Database\\Factories\\UserFactory;\n",
                "use Illuminate\\Database\\Eloquent\\Factories\\HasFactory;\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\nuse Illuminate\\Notifications\\Notifiable;\n",
                'class User extends Authenticatable',
                "    /** @use HasFactory<UserFactory> */\n    use HasFactory, Notifiable;\n\n",
                "        return [\n            'email_verified_at'",
            ],
            ['', "use Laraplate\\Core\\Models\\User as CoreUser;\n", 'class User extends CoreUser', '', "        return [\n            ...parent::casts(),\n            'email_verified_at'"],
            $plain,
        ))
        ->and($patch->patched)->toContain("#[Fillable(['name', 'email', 'password'])]")
        ->and($patch->patched)->toContain("// use Illuminate\\Contracts\\Auth\\MustVerifyEmail;\n")
        ->and($patch->merged)->toBe(['casts'])
        ->and($patch->overlaps)->toBe([]);
});

it('keeps the traits and members of its own', function (): void {
    $source = <<<'PHP'
        <?php

        namespace App\Models;

        use App\Models\Concerns\HasOrders;
        use Illuminate\Foundation\Auth\User as Authenticatable;
        use Illuminate\Notifications\Notifiable;
        use Laravel\Scout\Searchable;

        class User extends Authenticatable
        {
            use Notifiable, Searchable;

            public function shippingAddress(): string
            {
                return '';
            }
        }

        PHP;

    $patch = new UserModelPatcher()->patch($source);

    expect($patch->safe)->toBeTrue()
        ->and($patch->patched)->toBe(str_replace(
            ["use Illuminate\\Foundation\\Auth\\User as Authenticatable;\nuse Illuminate\\Notifications\\Notifiable;\nuse Laravel\\Scout\\Searchable;\n", 'extends Authenticatable', 'use Notifiable, Searchable;'],
            ["use Laraplate\\Core\\Models\\User as CoreUser;\nuse Laravel\\Scout\\Searchable;\n", 'extends CoreUser', 'use Searchable;'],
            $source,
        ))
        ->and($patch->patched)->toContain('use App\Models\Concerns\HasOrders;');
});

it('drops the use tags of the traits it drops from a trait use it keeps', function (string $doc, string $expected): void {
    $source = <<<PHP
        <?php

        namespace App\Models;

        use Database\Factories\UserFactory;
        use Illuminate\Database\Eloquent\Factories\HasFactory;
        use Illuminate\Foundation\Auth\User as Authenticatable;
        use Laravel\Scout\Searchable;

        class User extends Authenticatable
        {
        {$doc}
            use HasFactory, Searchable;
        }

        PHP;

    $patch = new UserModelPatcher()->patch($source);

    expect($patch->safe)->toBeTrue()
        ->and($patch->patched)->toBe(<<<PHP
            <?php

            namespace App\Models;

            use Laraplate\Core\Models\User as CoreUser;
            use Laravel\Scout\Searchable;

            class User extends CoreUser
            {
            {$expected}
            }

            PHP);
})->with([
    'a one-line docblock' => ['    /** @use HasFactory<UserFactory> */', '    use Searchable;'],
    'a docblock with its own text' => [
        "    /**\n     * The traits of the model.\n     *\n     * @use HasFactory<UserFactory>\n     */",
        "    /**\n     * The traits of the model.\n     */\n    use Searchable;",
    ],
    'a docblock that also tags a kept trait' => [
        "    /**\n     * @use HasFactory<UserFactory>\n     * @use Searchable<self>\n     */",
        "    /**\n     * @use Searchable<self>\n     */\n    use Searchable;",
    ],
]);

it('prunes the group use imports the change leaves unused', function (): void {
    $source = <<<'PHP'
        <?php

        namespace App\Models;

        use Illuminate\Database\Eloquent\Factories\{HasFactory};
        use Illuminate\Foundation\Auth\User as Authenticatable;
        use Illuminate\{Notifications\Notifiable, Support\Str};

        class User extends Authenticatable
        {
            use HasFactory, Notifiable;

            public function initials(): string
            {
                return Str::upper(mb_substr($this->name, 0, 1));
            }
        }

        PHP;

    $patch = new UserModelPatcher()->patch($source);

    expect($patch->safe)->toBeTrue()
        ->and($patch->patched)->toBe(str_replace(
            [
                "use Illuminate\\Database\\Eloquent\\Factories\\{HasFactory};\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\nuse Illuminate\\{Notifications\\Notifiable, Support\\Str};\n",
                'extends Authenticatable',
                "    use HasFactory, Notifiable;\n\n",
            ],
            ["use Illuminate\\{Support\\Str};\nuse Laraplate\\Core\\Models\\User as CoreUser;\n", 'extends CoreUser', ''],
            $source,
        ));
});

it('does not import core user again when a group use imports it', function (): void {
    $source = "<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\nuse Laraplate\\Core\\Models\\{User as CoreUser};\n\nclass User extends Authenticatable\n{\n}\n";

    $patched = (string) new UserModelPatcher()->patch($source)->patched;

    expect($patched)->toBe("<?php\n\nnamespace App\\Models;\n\nuse Laraplate\\Core\\Models\\{User as CoreUser};\n\nclass User extends CoreUser\n{\n}\n");
});

it('keeps a final model final', function (): void {
    $patch = new UserModelPatcher()->patch(InstallSandbox::userModel('Final'));

    expect($patch->safe)->toBeTrue()
        ->and($patch->patched)->toContain("final class User extends CoreUser\n{")
        ->and($patch->patched)->toContain('use Laraplate\Core\Models\User as CoreUser;')
        ->and($patch->patched)->not->toContain('Authenticatable');
});

it('leaves a model that already extends core user unchanged', function (string $source): void {
    $patch = new UserModelPatcher()->patch($source);

    expect($patch->patched)->toBeNull()
        ->and($patch->safe)->toBeTrue()
        ->and($patch->refusal)->toBeNull()
        ->and($patch->overlaps)->toBe([]);
})->with([
    'imported as CoreUser' => fn (): string => InstallSandbox::userModel('AlreadyCore'),
    'fully qualified' => "<?php\n\nnamespace App\\Models;\n\nclass User extends \\Laraplate\\Core\\Models\\User\n{\n}\n",
]);

it('lists every member a model already on core user replaces, mergeable ones included', function (string $members, array $overlaps): void {
    $patch = new UserModelPatcher()->patch(str_replace("    //\n", $members, InstallSandbox::userModel('AlreadyCore')));

    expect($patch->patched)->toBeNull()
        ->and($patch->safe)->toBeTrue()
        ->and($patch->merged)->toBe([])
        ->and($patch->overlaps)->toBe($overlaps);
})->with([
    'a hidden property' => ["    protected \$hidden = ['password'];\n", ['hidden']],
    'fillable and hidden properties' => ["    protected \$hidden = ['password'];\n\n    protected \$fillable = ['name'];\n", ['fillable', 'hidden']],
    'a casts method of its own' => ["    protected function casts(): array\n    {\n        return ['nickname' => 'string'];\n    }\n", ['casts']],
    'a casts method that starts from the parent' => ["    protected function casts(): array\n    {\n        return [...parent::casts(), 'nickname' => 'string'];\n    }\n", []],
    'a guarded list' => ["    protected \$guarded = ['is_admin'];\n", ['guarded']],
]);

it('lists nothing for a model it rebased itself', function (string $stub): void {
    $patched = (string) new UserModelPatcher()->patch(InstallSandbox::userModel($stub))->patched;

    expect(new UserModelPatcher()->patch($patched)->overlaps)->toBe([]);
})->with(['Plain', 'OwnCasts', 'Properties', 'AttributeAndProperty']);

it('merges its casts method and fillable property with core user', function (): void {
    $patch = new UserModelPatcher()->patch(InstallSandbox::userModel('OwnCasts'));

    expect($patch->merged)->toBe(['casts', 'fillable'])
        ->and($patch->overlaps)->toBe([])
        ->and($patch->safe)->toBeTrue()
        ->and($patch->patched)->toBe(<<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Database\Eloquent\Attributes\Fillable;
            use Illuminate\Database\Eloquent\Relations\HasMany;
            use Laraplate\Core\Models\User as CoreUser;

            #[Fillable(['name', 'email', 'password', 'nickname'])]
            class User extends CoreUser
            {
                /**
                 * The orders the user placed.
                 *
                 * @return HasMany<Order, $this>
                 */
                public function orders(): HasMany
                {
                    return $this->hasMany(Order::class);
                }

                /**
                 * Get the attributes that should be cast.
                 *
                 * @return array<string, string>
                 */
                protected function casts(): array
                {
                    return [
                        ...parent::casts(),
                        'email_verified_at' => 'datetime',
                        'password' => 'hashed',
                        'nickname' => 'string',
                    ];
                }
            }

            PHP);
});

it('turns the fillable hidden and casts properties into attributes and a casts method on core user', function (): void {
    $patch = new UserModelPatcher()->patch(InstallSandbox::userModel('Properties'));

    expect($patch->merged)->toBe(['casts', 'fillable', 'hidden'])
        ->and($patch->overlaps)->toBe([])
        ->and($patch->patched)->toBe(<<<'PHP'
            <?php

            namespace App\Models;

            // use Illuminate\Contracts\Auth\MustVerifyEmail;
            use Illuminate\Database\Eloquent\Attributes\Fillable;
            use Illuminate\Database\Eloquent\Attributes\Hidden;
            use Laraplate\Core\Models\User as CoreUser;

            #[Fillable(['name', 'email', 'password', 'nickname'])]
            #[Hidden(['password', 'remember_token', 'api_secret'])]
            class User extends CoreUser
            {
                /**
                 * Get the attributes that should be cast, Core's first.
                 *
                 * @return array<string, string>
                 */
                protected function casts(): array
                {
                    return [
                        ...parent::casts(),
                        'email_verified_at' => 'datetime',
                        'password' => 'hashed',
                        'nickname' => 'string',
                    ];
                }
            }

            PHP);
});

it('keeps the hidden fillable columns and casts of core user and of the model once patched', function (): void {
    $class = InstallSandbox::loadPatchedModel((string) new UserModelPatcher()->patch(InstallSandbox::userModel('Properties'))->patched);

    /** @var Laraplate\Core\Models\User $user */
    $user = new $class();
    $user->setRawAttributes([
        'name' => 'Ada',
        'email' => 'ada@example.test',
        'password' => 'hashed-secret',
        'remember_token' => 'remembered',
        'social_token' => 'token',
        'social_refresh_token' => 'refresh',
        'two_factor_secret' => 'second factor',
        'api_secret' => 'the application secret',
    ]);

    expect(array_keys($user->toArray()))->toContain('name', 'email')
        ->not->toContain('password', 'remember_token', 'social_token', 'social_refresh_token', 'two_factor_secret', 'api_secret')
        ->and($user->getCasts())->toMatchArray([
            'social_token' => 'encrypted',
            'social_refresh_token' => 'encrypted',
            'social_token_secret' => 'encrypted',
            'preferences' => 'array',
            'is_service_account' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'nickname' => 'string',
        ])
        ->and($user->getFillable())->toContain('social_id', 'preferences', 'name', 'nickname')
        ->and($user->getHidden())->toContain('social_token', 'two_factor_secret', 'remember_token', 'api_secret');
});

it('keeps the hidden fillable columns and casts of core user for the stock model once patched', function (): void {
    $class = InstallSandbox::loadPatchedModel((string) new UserModelPatcher()->patch(InstallSandbox::userModel('Plain'))->patched);

    /** @var Laraplate\Core\Models\User $user */
    $user = new $class();

    expect($user->getCasts())->toMatchArray(['social_token' => 'encrypted', 'preferences' => 'array', 'email_verified_at' => 'datetime', 'password' => 'hashed'])
        ->and($user->getHidden())->toContain('social_token', 'two_factor_secret', 'remember_token')
        ->and($user->getFillable())->toContain('social_id', 'preferences', 'email');
});

it('merges a hidden property into the hidden attribute of the model', function (): void {
    $patch = new UserModelPatcher()->patch(InstallSandbox::userModel('AttributeAndProperty'));

    expect($patch->merged)->toBe(['hidden'])
        ->and($patch->patched)->toContain("#[Hidden(['password', 'remember_token', 'api_secret'])]\nclass User extends CoreUser\n{\n}")
        ->and($patch->patched)->not->toContain('protected $hidden');
});

it('leaves a casts method that already starts from the parent casts as it is', function (): void {
    $source = str_replace("        return [\n", "        return [\n            ...parent::casts(),\n", InstallSandbox::userModel('Plain'));

    $patch = new UserModelPatcher()->patch($source);

    expect($patch->merged)->toBe([])
        ->and($patch->overlaps)->toBe([])
        ->and(mb_substr_count((string) $patch->patched, '...parent::casts()'))->toBe(1);
});

it('lists the members core user also defines that it cannot merge', function (string $stub, array $overlaps): void {
    $patch = new UserModelPatcher()->patch(InstallSandbox::userModel($stub));

    expect($patch->safe)->toBeTrue()
        ->and($patch->overlaps)->toBe($overlaps)
        ->and($patch->merged)->toBe([])
        ->and($patch->patched)->toContain('extends CoreUser')
        ->and($patch->patched)->toContain('return $casts;');
})->with([
    'a casts method that builds its array' => ['BuiltCasts', ['casts']],
]);

it('refuses a model it cannot parse safely', function (string $source, string $reason): void {
    $patch = new UserModelPatcher()->patch($source);

    expect($patch->safe)->toBeFalse()
        ->and($patch->patched)->toBeNull()
        ->and($patch->refusal)->toContain($reason);
})->with([
    'a parse error' => ["<?php\n\nclass User extends {\n", 'it does not parse'],
    'two classes' => ["<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\n\nclass User extends Authenticatable {}\n\nclass Admin extends User {}\n", 'more than one class'],
    'another parent' => ["<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass User extends Model {}\n", 'extends Illuminate\Database\Eloquent\Model'],
    'no parent' => ["<?php\n\nnamespace App\\Models;\n\nclass User {}\n", 'extends no class'],
    'an anonymous class' => ["<?php\n\nreturn new class extends \\Illuminate\\Foundation\\Auth\\User {};\n", 'no named class'],
    'no class' => ["<?php\n\nreturn [];\n", 'no named class'],
    'a trait' => ["<?php\n\nnamespace App\\Models;\n\ntrait User {}\n", 'not a class'],
    'CoreUser taken' => ["<?php\n\nnamespace App\\Models;\n\nuse App\\Support\\CoreUser;\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\n\nclass User extends Authenticatable {}\n", 'CoreUser already names App\Support\CoreUser'],
    'a boot without return type' => ["<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\n\nclass User extends Authenticatable\n{\n    protected static function boot()\n    {\n        parent::boot();\n    }\n}\n", 'boot() cannot override Core\'s User: it declares no return type and Core\'s returns void'],
    'fewer parameters' => ["<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\n\nclass User extends Authenticatable\n{\n    public function approve(\$modification): bool\n    {\n        return true;\n    }\n}\n", 'approve() cannot override Core\'s User: it takes fewer parameters'],
    'a typed property' => ["<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\n\nclass User extends Authenticatable\n{\n    protected array \$hidden = [];\n}\n", '$hidden cannot redeclare Core\'s User property'],
    'an adapted core trait' => ["<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\nuse Illuminate\\Notifications\\Notifiable;\n\nclass User extends Authenticatable\n{\n    use Notifiable {\n        notify as protected baseNotify;\n    }\n}\n", 'has adaptations'],
]);

it('does not merge an empty fillable list or a guarded list, and lists them as overlaps', function (string $member, array $overlaps): void {
    $source = str_replace(
        "    protected \$fillable = [\n        'name',\n        'email',\n        'password',\n        'nickname',\n    ];",
        $member,
        InstallSandbox::userModel('Properties'),
    );

    $patch = new UserModelPatcher()->patch($source);

    expect($patch->safe)->toBeTrue()
        ->and($patch->overlaps)->toBe($overlaps)
        ->and($patch->merged)->not->toContain('fillable')
        ->and($patch->patched)->toContain('extends CoreUser')
        ->and($patch->patched)->toContain($member)
        ->and($patch->patched)->not->toContain('#[Fillable(');
})->with([
    'an empty fillable' => ['    protected $fillable = [];', ['fillable']],
    'a guarded list' => ["    protected \$guarded = ['is_admin'];", ['guarded']],
]);
