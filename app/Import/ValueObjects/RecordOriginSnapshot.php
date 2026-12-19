<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * What the registry knows of one imported record: its local id, the fingerprint and
 * the source date of its last import, and when that import was registered.
 *
 * `sourceUpdatedAt` is in UTC, as stored. `registeredAt` is the registry row's own
 * `updated_at`, in the application timezone like every other timestamp the
 * application writes, so it compares with the record's `updated_at`.
 */
final readonly class RecordOriginSnapshot
{
    public function __construct(
        public int $referableId,
        public ?string $fingerprint,
        public ?CarbonImmutable $sourceUpdatedAt,
        public ?CarbonImmutable $registeredAt,
    ) {}
}
