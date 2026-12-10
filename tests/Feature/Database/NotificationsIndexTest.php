<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('creates the unread notifications index', function (): void {
    expect(Schema::hasIndex('notifications', 'notifications_unread_idx'))->toBeTrue();

    $indexed_columns = array_map(
        static fn (array $definition): array => $definition['columns'],
        Schema::getIndexes('notifications'),
    );

    expect($indexed_columns)->toContain(['notifiable_type', 'notifiable_id', 'read_at', 'created_at']);
});
