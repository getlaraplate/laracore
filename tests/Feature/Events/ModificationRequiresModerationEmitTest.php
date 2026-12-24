<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Events\ModificationRequiresModeration;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\User;

it('emits ModificationRequiresModeration when an active modification is created', function (): void {
    Event::fake([ModificationRequiresModeration::class]);

    $user = User::factory()->create();

    $modification = Modification::query()->create([
        'modifiable_type' => User::class,
        'modifiable_id' => null,
        'modifier_id' => $user->id,
        'modifier_type' => User::class,
        'active' => true,
        'operation' => Operation::Create,
        'md5' => md5('emit-test'),
        'modifications' => ['name' => ['original' => 'a', 'modified' => 'b']],
    ]);

    Event::assertDispatched(ModificationRequiresModeration::class, function (ModificationRequiresModeration $event) use ($modification): bool {
        return $event->modification->is($modification);
    });
});
