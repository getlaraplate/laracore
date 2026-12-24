<?php

declare(strict_types=1);

use Laraplate\Core\Filament\Resources\Fields\Pages\CreateField;
use Laraplate\Core\Models\Field;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;

it('does not offer the soft-delete flag, which follows deleted_at', function (): void {
    HttpContext::panelActorWithoutApproval(new Field, ['select', 'insert']);

    Livewire::test(CreateField::class)->assertFormFieldDoesNotExist('is_deleted');
});
