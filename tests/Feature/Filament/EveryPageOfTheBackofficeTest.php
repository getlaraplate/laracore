<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as RouteOfAPage;
use Illuminate\Support\Facades\Route;
use Laraplate\Core\Casts\FieldType;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Field;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\License;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Module;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\Unattended;

/*
 * Who opens each page of the backoffice. The list is written by hand, and a page that is not in it fails the first
 * test: who adds one says here who opens it.
 */

const SIGNED_OUT = 'who is signed out';
const BY_MAIL = 'who follows a link sent by mail';
const EVERYBODY = 'who enters';
const SUPERADMIN = 'the superadmin';
const DECIDES_OR_ASKED = 'who may approve, or has sent a request';

/**
 * The name of each page, without `filament.admin.`, and who opens it: one of the above, or who holds the permissions.
 */
const WHO_OPENS = [
    'auth.login' => SIGNED_OUT,
    'auth.password-reset.request' => SIGNED_OUT,
    'auth.password-reset.reset' => BY_MAIL,
    'auth.email-verification.prompt' => BY_MAIL,
    'auth.email-verification.verify' => BY_MAIL,
    'auth.email-change-verification.verify' => BY_MAIL,
    'auth.email-change-verification.block-verification' => BY_MAIL,
    'auth.profile' => EVERYBODY,
    'pages.dashboard' => EVERYBODY,
    'pages.documentation.welcome' => EVERYBODY,
    'pages.documentation.swagger' => EVERYBODY,
    'pages.documentation.phpinfo' => SUPERADMIN,
    'pages.health.cache' => SUPERADMIN,
    'pages.health.queues' => SUPERADMIN,
    'pages.deleted-records' => SUPERADMIN,
    'resources.cms.fields.index' => ['select'],
    'resources.cms.fields.create' => ['select', 'insert'],
    'resources.cms.fields.edit' => ['select', 'update'],
    'resources.core.acls.index' => ['select'],
    'resources.core.acls.create' => ['select', 'insert'],
    'resources.core.acls.edit' => ['select', 'update'],
    'resources.core.cron-jobs.index' => ['select'],
    'resources.core.cron-jobs.create' => SUPERADMIN,
    'resources.core.cron-jobs.edit' => SUPERADMIN,
    'resources.core.import-sessions.index' => ['select'],
    'resources.core.import-sessions.view' => ['select'],
    'resources.core.licenses.index' => ['select'],
    'resources.core.licenses.create' => ['select', 'insert'],
    'resources.core.licenses.edit' => ['select', 'update'],
    'resources.core.media.index' => ['select'],
    'resources.core.media.view' => ['select'],
    'resources.core.modifications.index' => DECIDES_OR_ASKED,
    'resources.core.modules.index' => ['select'],
    'resources.core.modules.edit' => ['select', 'update'],
    'resources.core.permissions.index' => ['select'],
    'resources.core.permissions.create' => ['select', 'insert'],
    'resources.core.permissions.edit' => ['select', 'update'],
    'resources.core.roles.index' => ['select'],
    'resources.core.roles.create' => ['select', 'insert'],
    'resources.core.roles.edit' => ['select', 'update'],
    'resources.core.settings.index' => ['select'],
    'resources.core.settings.edit' => ['select', 'update'],
    'resources.core.tags.index' => ['select'],
    'resources.core.tags.create' => ['select', 'insert'],
    'resources.core.tags.edit' => ['select', 'update'],
    'resources.core.users.index' => ['select'],
    'resources.core.users.create' => ['select', 'insert'],
    'resources.core.users.edit' => ['select', 'update'],
];

/**
 * @return list<string>
 */
function pagesOfTheCore(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(static fn (RouteOfAPage $route): bool => str_starts_with((string) $route->getName(), 'filament.admin.') && in_array('GET', $route->methods(), true))
        // The pages of the other modules are in the tests of theirs.
        ->reject(static fn (RouteOfAPage $route): bool => preg_match('/^Laraplate\\\\(?!Core\\\\)/', (string) $route->getControllerClass()) === 1)
        ->map(static fn (RouteOfAPage $route): string => mb_substr((string) $route->getName(), mb_strlen('filament.admin.')))
        ->unique()->sort()->values()->all();
}

function aRecordOf(string $page): Model
{
    return Unattended::run(static fn (): Model => match (explode('.', $page)[2]) {
        'acls' => tap(new ACL, static function (ACL $acl): void {
            $acl->forceFill(['permission_id' => Permission::findOrCreate('default.core_tags.select', 'web')->getKey(), 'unrestricted' => true])->save();
        }),
        'cron-jobs' => CronJob::factory()->create(['command' => 'inspire']),
        'fields' => Field::query()->create(['name' => 'a_field', 'type' => FieldType::Text, 'options' => new stdClass]),
        'import-sessions' => ImportSession::factory()->create(),
        'licenses' => License::factory()->create(),
        'media' => tap(new Media, static fn (Media $media): bool => $media->forceFill([
            'collection_name' => 'default', 'name' => 'photo', 'file_name' => 'photo.bin', 'mime_type' => 'image/jpeg', 'disk' => 'public', 'size' => 1024,
            'model_type' => User::class, 'model_id' => 1, 'custom_properties' => [], 'manipulations' => [], 'generated_conversions' => [], 'responsive_images' => [],
        ])->saveQuietly()),
        'modules' => Module::query()->create(['name' => 'Demo', 'is_active' => true]),
        'permissions' => Permission::findOrCreate('default.core_tags.select', 'web'),
        'roles' => Role::findOrCreate('a_role', 'web'),
        'settings' => Setting::factory()->create(),
        'tags' => Tag::factory()->create(),
        'users' => User::factory()->create(),
    });
}

it('knows who opens every page', function (): void {
    expect(pagesOfTheCore())->toBe(collect(array_keys(WHO_OPENS))->sort()->values()->all());
});

it('opens a page to who is said to', function (string $page, string|array $who): void {
    config(['core.auth.licenses.enabled' => true]);
    $record = str_starts_with($page, 'resources.') && $page !== 'resources.core.modifications.index' ? aRecordOf($page) : new Role;
    $url = route('filament.admin.' . $page, str_contains((string) Route::getRoutes()->getByName('filament.admin.' . $page)?->uri(), '{record}') ? ['record' => $record] : []);

    if ($who === SIGNED_OUT) {
        $this->get($url)->assertOk();

        return;
    }

    $this->get($url)->assertRedirect(route('filament.admin.auth.login'));

    $user = BackofficeBrowser::signIn($record);
    $answer = BackofficeBrowser::open($url);
    $who === EVERYBODY ? $answer->assertOk() : $answer->assertForbidden();

    if (is_array($who)) {
        $this->flushSession();
        $user = BackofficeBrowser::signIn($record, ...$who);
        BackofficeBrowser::open($url)->assertOk();
    }

    if ($who === DECIDES_OR_ASKED) {
        $this->flushSession();
        BackofficeBrowser::grant(BackofficeBrowser::signIn($record), 'default.core_settings.approve');
        BackofficeBrowser::open($url)->assertOk();

        $this->flushSession();
        $user = BackofficeBrowser::signIn($record);
        Unattended::run(static fn (): Modification => Modification::query()->create([
            'modifiable_type' => Setting::class, 'modifiable_id' => Setting::factory()->persistedWithoutApprovalCapture()->create()->getKey(),
            'modifier_id' => $user->getKey(), 'modifier_type' => $user::class,
            'active' => true, 'operation' => 'update', 'approvers_required' => 1, 'disapprovers_required' => 1, 'md5' => md5('one'),
            'modifications' => ['value' => ['original' => 'one', 'modified' => 'another']],
        ]));
        BackofficeBrowser::open($url)->assertOk();
    }

    Unattended::run(static fn () => $user->syncRoles(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));
    BackofficeBrowser::open($url)->assertOk();
})->with(static function (): Generator {
    foreach (WHO_OPENS as $page => $who) {
        if ($who !== BY_MAIL) {
            yield $page => [$page, $who];
        }
    }
});
