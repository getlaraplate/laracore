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
            ],
            ['', "use Laraplate\\Core\\Models\\User as CoreUser;\n", 'class User extends CoreUser', ''],
            $plain,
        ))
        ->and($patch->patched)->toContain("#[Fillable(['name', 'email', 'password'])]")
        ->and($patch->patched)->toContain("// use Illuminate\\Contracts\\Auth\\MustVerifyEmail;\n")
        ->and($patch->patched)->toContain('protected function casts(): array')
        ->and($patch->overlaps)->toBe(['casts']);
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
        ->and($patch->refusal)->toBeNull();
})->with([
    'imported as CoreUser' => fn (): string => InstallSandbox::userModel('AlreadyCore'),
    'fully qualified' => "<?php\n\nnamespace App\\Models;\n\nclass User extends \\Laraplate\\Core\\Models\\User\n{\n}\n",
]);

it('lists members core user also defines', function (): void {
    $patch = new UserModelPatcher()->patch(InstallSandbox::userModel('OwnCasts'));

    expect($patch->overlaps)->toBe(['casts', 'fillable'])
        ->and($patch->safe)->toBeTrue()
        ->and($patch->patched)->toContain("    protected \$fillable = [\n        'name',")
        ->and($patch->patched)->toContain("            'nickname' => 'string',")
        ->and($patch->patched)->toContain('public function orders(): HasMany');
});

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
