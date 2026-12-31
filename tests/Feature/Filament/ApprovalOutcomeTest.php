<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\Core\Filament\Resources\Modifications\Pages\ListModifications;
use Laraplate\Core\Filament\Resources\Settings\Pages\EditSetting;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['type' => 'string', 'value' => 'x', 'choices' => null, 'is_public' => false]);
});

it('reports a save blocked by a pending deletion', function (): void {
    HttpContext::panelActorWithoutApproval(new Setting);
    $this->setting->delete();

    Livewire::test(EditSetting::class, ['record' => $this->setting->getKey()])
        ->fillForm(['is_public' => true])
        ->call('save')
        ->assertNotified('A deletion of this record is waiting for approval');

    expect($this->setting->fresh()->is_public)->toBeFalse();
});

it('offers the author a withdraw action in Modifications', function (): void {
    HttpContext::panelActorWithoutApproval(new Setting);
    $this->setting->delete();
    $modification = $this->setting->pendingModification();

    Livewire::test(ListModifications::class)
        ->assertTableActionVisible('withdraw', $modification)
        ->callTableAction('withdraw', $modification);

    expect(Modification::query()->find($modification->id))->toBeNull();
});

it('hides the withdraw action from anybody but the author', function (): void {
    HttpContext::panelActorWithoutApproval(new Setting);
    $this->setting->delete();
    $modification = $this->setting->pendingModification();

    // Who may decide on the entity reads its requests too.
    HttpContext::panelActorWithoutApproval(new Setting, ['select', 'approve']);

    Livewire::test(ListModifications::class)->assertTableActionHidden('withdraw', $modification);
});
