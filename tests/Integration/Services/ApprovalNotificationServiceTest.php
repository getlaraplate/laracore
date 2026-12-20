<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Notification;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Notifications\PendingApprovalsNotification;
use Laraplate\Core\Services\ApprovalNotificationService;
use Laraplate\Core\Tests\Stubs\FakeModuleTree;
use Laraplate\Core\Tests\Stubs\ModuleTree\Ledger\Models\ApprovedEntry;

/**
 * A module tree holding one module, Ledger, whose root is where its stub models live. The repository of the tree is
 * the only one installed while it is, so the real modules are not scanned.
 */
function approval_notification_tree(): FakeModuleTree
{
    return new FakeModuleTree(Container::getInstance())
        ->module('Ledger', 'ledger-package', 'Laraplate\\Core\\Tests\\Stubs\\ModuleTree\\Ledger');
}

it('returns early when approvals notifications are disabled', function (): void {
    Config::set('core.notifications.enabled', false);

    $service = new ApprovalNotificationService();

    $result = $service->checkAndNotify();

    expect($result)->toMatchArray([
        'sent' => false,
        'pending_count' => 0,
        'entities' => [],
    ]);
});

it('getPendingApprovalsByEntity returns empty collection when no models have approvals', function (): void {
    $service = new ApprovalNotificationService();

    $pending = $service->getPendingApprovalsByEntity();

    expect($pending)->toBeInstanceOf(Illuminate\Support\Collection::class)
        ->and($pending->isEmpty())->toBeTrue();
});

it('getModelsWithApprovals returns array and caches result', function (): void {
    $service = new ApprovalNotificationService();

    $models1 = $service->getModelsWithApprovals();
    $models2 = $service->getModelsWithApprovals();

    expect($models1)->toBeArray()->and($models2)->toBe($models1);
});

it('getThresholdForTable returns default when no setting exists', function (): void {
    $service = new ApprovalNotificationService();

    expect($service->getThresholdForTable('posts', 8))->toBe(8)
        ->and($service->getThresholdForTable('unknown_table', 24))->toBe(24);
});

it('checkAndNotify returns sent=false when no pending approvals are found', function (): void {
    $service = new ApprovalNotificationService();

    $result = $service->checkAndNotify();

    expect($result)->toMatchArray([
        'sent' => false,
        'pending_count' => 0,
        'entities' => [],
    ]);
});

it('getPendingApprovalsByEntity returns entities over threshold and sorts by count', function (): void {
    Config::set('core.notifications.threshold.default', 8);

    $service = new ApprovalNotificationService();

    $models_cache = [
        'settings' => Setting::class,
        'users' => User::class,
    ];

    $cache = new ReflectionProperty($service, 'models_cache');
    $cache->setAccessible(true);
    $cache->setValue($service, $models_cache);

    $old = now()->subHours(9);
    $recent = now()->subHours(2);

    // Settings: 2 old pending modifications (counted), 1 recent (ignored)
    Modification::query()->create([
        'modifiable_type' => Setting::class,
        'modifiable_id' => 1,
        'active' => true,
        'operation' => Operation::Update,
        'modifications' => ['name' => ['original' => 'a', 'modified' => 'b']],
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('a'),
        'created_at' => $old,
        'updated_at' => $old,
    ]);

    Modification::query()->create([
        'modifiable_type' => Setting::class,
        'modifiable_id' => 2,
        'active' => true,
        'operation' => Operation::Update,
        'modifications' => ['name' => ['original' => 'c', 'modified' => 'd']],
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('b'),
        'created_at' => $old->copy()->addMinute(),
        'updated_at' => $old->copy()->addMinute(),
    ]);

    Modification::query()->create([
        'modifiable_type' => Setting::class,
        'modifiable_id' => 3,
        'active' => true,
        'operation' => Operation::Update,
        'modifications' => ['name' => ['original' => 'e', 'modified' => 'f']],
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('c'),
        'created_at' => $recent,
        'updated_at' => $recent,
    ]);

    // Users: 1 old pending modification (counted), 1 inactive old (ignored)
    Modification::query()->create([
        'modifiable_type' => User::class,
        'modifiable_id' => 1,
        'active' => true,
        'operation' => Operation::Update,
        'modifications' => ['email' => ['original' => 'a', 'modified' => 'b']],
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('d'),
        'created_at' => $old,
        'updated_at' => $old,
    ]);

    Modification::query()->create([
        'modifiable_type' => User::class,
        'modifiable_id' => 2,
        'active' => false,
        'operation' => Operation::Update,
        'modifications' => ['email' => ['original' => 'x', 'modified' => 'y']],
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('e'),
        'created_at' => $old,
        'updated_at' => $old,
    ]);

    $pending = $service->getPendingApprovalsByEntity();

    expect($pending)->toHaveCount(2);
    expect($pending->first()['entity'])->toBe('Setting');
    expect($pending->first()['count'])->toBe(2);
    expect($pending->first()['oldest_at'])->toBe($old->toIso8601String());

    expect($pending->last()['entity'])->toBe('User');
    expect($pending->last()['count'])->toBe(1);
});

it('checkAndNotify sends notification when pending approvals exist', function (): void {
    Notification::fake();
    Config::set('core.notifications.threshold.default', 1);
    Config::set('core.notifications.approvals.recipients.roles', ['approval_admin']);

    /** @var Role $role */
    $role = Role::factory()->create(['name' => 'approval_admin', 'guard_name' => 'web']);
    $user = User::factory()->create(['email' => 'approver_' . uniqid() . '@example.com']);
    $user->assignRole($role);

    $service = new ApprovalNotificationService();

    $models_cache = [
        'settings' => Setting::class,
    ];
    $cache = new ReflectionProperty($service, 'models_cache');
    $cache->setAccessible(true);
    $cache->setValue($service, $models_cache);

    $old = now()->subHours(2);

    Modification::query()->create([
        'modifiable_type' => Setting::class,
        'modifiable_id' => 1,
        'active' => true,
        'operation' => Operation::Update,
        'modifications' => ['name' => ['original' => 'a', 'modified' => 'b']],
        'approvers_required' => 1,
        'disapprovers_required' => 1,
        'md5' => md5('z'),
        'created_at' => $old,
        'updated_at' => $old,
    ]);

    $result = $service->checkAndNotify();

    expect($result['sent'])->toBeTrue();
    expect($result['pending_count'])->toBe(1);
    expect($result['entities'])->toMatchArray(['Setting' => 1]);

    Notification::assertSentTo($user, PendingApprovalsNotification::class);
});

it('getThresholdForTable returns the stored setting value', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'notifications.threshold.posts',
        'value' => '48',
        'type' => SettingTypeEnum::String,
    ]);

    $service = new ApprovalNotificationService();

    expect($service->getThresholdForTable('posts', 8))->toBe(48);
});

it('usesHasApprovalsTrait detects the trait on models that use it', function (): void {
    $service = new ApprovalNotificationService();
    $method = (new ReflectionClass($service))->getMethod('usesHasApprovalsTrait');
    $method->setAccessible(true);

    expect($method->invoke($service, Setting::class))->toBeTrue()
        ->and($method->invoke($service, User::class))->toBeFalse();
});

it('sendNotifications dispatches PendingApprovalsNotification to configured role users', function (): void {
    Notification::fake();

    Config::set('core.notifications.approvals.recipients.roles', ['approval_admin']);

    /** @var Role $role */
    $role = Role::factory()->create(['name' => 'approval_admin', 'guard_name' => 'web']);
    $user = User::factory()->create(['email' => 'approver_' . uniqid() . '@example.com']);
    $user->assignRole($role);

    $service = new ApprovalNotificationService();
    $pending = collect([
        [
            'entity' => 'Setting',
            'table' => 'core_settings',
            'count' => 2,
            'oldest_at' => now()->subDay()->toIso8601String(),
        ],
    ]);

    $send = (new ReflectionClass($service))->getMethod('sendNotifications');
    $send->setAccessible(true);
    $send->invoke($service, $pending);

    Notification::assertSentTo($user, PendingApprovalsNotification::class);
});

it('sendNotifications sends nothing when there are no recipients', function (): void {
    Notification::fake();

    Role::factory()->create(['name' => 'role_without_assigned_users', 'guard_name' => 'web']);
    Config::set('core.notifications.approvals.recipients.roles', ['role_without_assigned_users']);

    $service = new ApprovalNotificationService();
    $pending = collect([
        [
            'entity' => 'Setting',
            'table' => 'core_settings',
            'count' => 1,
            'oldest_at' => null,
        ],
    ]);

    $send = (new ReflectionClass($service))->getMethod('sendNotifications');
    $send->setAccessible(true);
    $send->invoke($service, $pending);

    Notification::assertNothingSent();
});

it('usesHasApprovalsTrait returns true when trait is declared in parent class', function (): void {
    $service = new ApprovalNotificationService();
    $method = (new ReflectionClass($service))->getMethod('usesHasApprovalsTrait');
    $method->setAccessible(true);

    eval('namespace Laraplate\\Core\\Tests\\Tmp; class ApprovalParent extends \Illuminate\Database\Eloquent\Model { use \Laraplate\Core\Models\Concerns\HasApprovals; }');
    eval('namespace Laraplate\\Core\\Tests\\Tmp; class ApprovalChild extends ApprovalParent {}');

    expect($method->invoke($service, 'Laraplate\\Core\\Tests\\Tmp\\ApprovalChild'))->toBeTrue();
});

it('usesHasApprovalsTrait returns false when reflection fails', function (): void {
    $service = new ApprovalNotificationService();
    $method = (new ReflectionClass($service))->getMethod('usesHasApprovalsTrait');
    $method->setAccessible(true);

    expect($method->invoke($service, 'Laraplate\\Core\\Tests\\Tmp\\DefinitelyMissingClass'))->toBeFalse();
});

it('getModelsWithApprovals discovers the models that need approvals in the enabled modules, under the root each declares', function (): void {
    $tree = approval_notification_tree();
    $tree->file('Ledger', 'app/Models/ApprovedEntry.php')
        ->file('Ledger', 'app/Models/PlainEntry.php')
        ->file('Ledger', 'app/Models/AbstractApprovedEntry.php')
        ->file('Ledger', 'app/Models/MissingEntry.php')
        ->file('Ledger', 'app/Models/readme.txt', 'not a model')
        ->install();

    try {
        expect(new ApprovalNotificationService()->getModelsWithApprovals())->toBe(['ledger_approved_entries' => ApprovedEntry::class]);
    } finally {
        $tree->cleanUp();
    }
});

it('getModelsWithApprovals skips a module that is installed but not enabled', function (): void {
    $tree = approval_notification_tree()->file('Ledger', 'app/Models/ApprovedEntry.php')->disable('Ledger')->install();

    try {
        expect(new ApprovalNotificationService()->getModelsWithApprovals())->toBe([]);
    } finally {
        $tree->cleanUp();
    }
});

it('getModelsWithApprovals returns an empty list when no enabled module has a models folder', function (): void {
    $tree = approval_notification_tree()->install();

    try {
        expect(new ApprovalNotificationService()->getModelsWithApprovals())->toBe([]);
    } finally {
        $tree->cleanUp();
    }
});
