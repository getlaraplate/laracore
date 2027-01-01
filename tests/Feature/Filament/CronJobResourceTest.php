<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Resources\CronJobs\CronJobResource;
use Laraplate\Core\Filament\Resources\CronJobs\Pages\CreateCronJob;
use Laraplate\Core\Filament\Resources\CronJobs\Pages\EditCronJob;
use Laraplate\Core\Filament\Resources\CronJobs\Pages\ListCronJobs;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Support\HttpContext;
use Laraplate\Core\Tests\Support\Unattended;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->admin = User::factory()->create([
        'email' => 'admin@example.com',
        'password' => 'Aa1!FilamentAdminPass',
    ]);

    $adminRole = Role::factory()->create(['name' => 'admin']);
    $this->admin->roles()->attach($adminRole);
});

it('defines Filament pages for cron jobs', function (): void {
    $pages = CronJobResource::getPages();

    expect($pages)
        ->toHaveKey('index')
        ->and($pages)->toHaveKey('create')
        ->and($pages)->toHaveKey('edit');
});

it('cron job resource has required form fields', function (): void {
    $schema = CronJobResource::form(new Schema());
    $components = $schema->getComponents();

    $names = array_map(static fn ($c): ?string => method_exists($c, 'getName') ? $c->getName() : null, $components);

    expect($names)->toContain('name')
        ->and($names)->toContain('command')
        ->and($names)->toContain('schedule')
        ->and($names)->toContain('description')
        ->and($names)->toContain('is_active');
});

it('cron job resource edits the scheduling flags, on by default, and the parameters', function (): void {
    $components = collect(CronJobResource::form(new Schema())->getComponents())
        ->filter(static fn ($component): bool => method_exists($component, 'getName'))
        ->keyBy(static fn ($component): string => $component->getName());

    expect($components->keys()->all())->toContain('on_one_server', 'without_overlapping', 'parameters')
        ->and($components['on_one_server']->getDefaultState())->toBeTrue()
        ->and($components['without_overlapping']->getDefaultState())->toBeTrue();
});

it('cron job resource has no field for a column that the table does not have', function (): void {
    $names = collect(CronJobResource::form(new Schema())->getComponents())
        ->map(static fn ($component): ?string => method_exists($component, 'getName') ? $component->getName() : null);

    expect($names->intersect(['timeout', 'tries', 'retry_after'])->all())->toBe([]);
});

function signInForTheScheduler(): void
{
    $user = HttpContext::panelActorWithoutApproval(new CronJob, ['select', 'insert']);
    Unattended::run(static fn () => $user->assignRole(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));
}

it('creates a cron job from the panel with its parameters as a list and the flags it was given', function (): void {
    signInForTheScheduler();

    Livewire::test(CreateCronJob::class)
        ->fillForm([
            'name' => 'prune-probe',
            'command' => 'model:prune',
            'parameters' => ['--model=Laraplate\\AI\\Models\\ContextualSuggestion', '--force'],
            'schedule' => '0 3 * * *',
            'on_one_server' => false,
            'without_overlapping' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $cron = CronJob::query()->where('name', 'prune-probe')->firstOrFail();

    expect($cron->parameters)->toBe(['--model=Laraplate\\AI\\Models\\ContextualSuggestion', '--force'])
        ->and($cron->on_one_server)->toBeFalse()
        ->and($cron->without_overlapping)->toBeTrue();
});

it('refuses a command that carries arguments in the panel', function (): void {
    signInForTheScheduler();

    Livewire::test(CreateCronJob::class)
        ->fillForm(['name' => 'prune-probe', 'command' => 'model:prune --force', 'schedule' => '0 3 * * *'])
        ->call('create')
        ->assertHasFormErrors(['command']);
});

it('refuses a parameter that would be run by the shell in the panel', function (): void {
    signInForTheScheduler();

    Livewire::test(CreateCronJob::class)
        ->fillForm(['name' => 'prune-probe', 'command' => 'model:prune', 'parameters' => ['--force; rm -rf /'], 'schedule' => '0 3 * * *'])
        ->call('create')
        ->assertHasFormErrors(['parameters']);
});

it('cron job resource has required table columns', function (): void {
    test()->markTestSkipped('Table column configuration is exercised at app level with full Filament panel wiring.');
});

it('cron job resource has required actions', function (): void {
    test()->markTestSkipped('Table actions configuration is exercised at app level with full Filament panel wiring.');
});

it('opens a cron job for a change and saves it', function (): void {
    signInForTheScheduler();
    $job = CronJob::factory()->create(['schedule' => '0 3 * * *']);

    Livewire::test(EditCronJob::class, ['record' => $job->getKey()])
        ->assertFormSet(['schedule' => '0 3 * * *'])
        ->fillForm(['schedule' => '0 4 * * *'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($job->fresh()->schedule->getExpression())->toBe('0 4 * * *');
});

it('runs a cron job from the list and says how it ended', function (string $command, string $message): void {
    signInForTheScheduler();
    $job = CronJob::factory()->create(['command' => $command, 'parameters' => ['--raw']]);

    Livewire::test(ListCronJobs::class)->loadTable()
        ->callAction(TestAction::make('run')->table($job))
        ->assertNotified(__($message));
})->with([
    'well' => ['list', 'app.messages.cronJobRan'],
    'with an error' => ['no:such-command', 'app.messages.cronJobFailed'],
]);
