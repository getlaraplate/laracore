<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Laraplate\Core\Import\Enums\ExternalRecordState;
use Laraplate\Core\Import\ValueObjects\ExternalRecordIdentity;
use Laraplate\Core\Import\ValueObjects\RecordOriginSnapshot;
use Laraplate\Core\Models\RecordOrigin;

final class RecordOriginRegistry
{
    /**
     * External ids per lookup query: below every driver's limit on bound values in one IN list.
     */
    private const int LOOKUP_CHUNK = 500;

    public function inspect(Model $referable, ExternalRecordIdentity $identity): ExternalRecordState
    {
        $origin = $this->identityQuery($referable, $identity)->first(['fingerprint']);

        if ($origin === null) {
            return ExternalRecordState::Missing;
        }

        if ($identity->fingerprint === null) {
            return ExternalRecordState::Unchanged;
        }

        $stored_fingerprint = is_string($origin->fingerprint) ? $origin->fingerprint : '';

        return hash_equals($stored_fingerprint, $identity->fingerprint)
            ? ExternalRecordState::Unchanged
            : ExternalRecordState::Changed;
    }

    public function referableId(Model $referable, string $source_key, string $external_id): ?int
    {
        $id = $this->connectionFor($referable)
            ->table((new RecordOrigin)->getTable())
            ->where('referable_type', $referable->getMorphClass())
            ->where('source_key', $source_key)
            ->where('external_id', $external_id)
            ->value('referable_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * The origins of many external ids of one source and record type, read in one
     * query per {@see self::LOOKUP_CHUNK} ids. An id the registry does not know is
     * absent from the result.
     *
     * @param  list<string>  $external_ids
     * @return array<string, RecordOriginSnapshot> external id => origin
     */
    public function origins(Model $referable, string $source_key, array $external_ids): array
    {
        $origins = [];

        foreach (array_chunk(array_values(array_unique($external_ids)), self::LOOKUP_CHUNK) as $chunk) {
            $rows = $this->connectionFor($referable)
                ->table((new RecordOrigin)->getTable())
                ->where('referable_type', $referable->getMorphClass())
                ->where('source_key', $source_key)
                ->whereIn('external_id', $chunk)
                ->get(['external_id', 'referable_id', 'fingerprint', 'source_updated_at', 'updated_at']);

            foreach ($rows as $row) {
                $origins[(string) $row->external_id] = new RecordOriginSnapshot(
                    referableId: (int) $row->referable_id,
                    fingerprint: is_string($row->fingerprint) && $row->fingerprint !== '' ? $row->fingerprint : null,
                    sourceUpdatedAt: is_string($row->source_updated_at) ? CarbonImmutable::parse($row->source_updated_at, 'UTC') : null,
                    registeredAt: is_string($row->updated_at) ? CarbonImmutable::parse($row->updated_at, (string) config('app.timezone')) : null,
                );
            }
        }

        return $origins;
    }

    public function register(
        Model $referable,
        ExternalRecordIdentity $identity,
        ?string $source_label = null,
        ?string $url = null,
    ): void {
        $now = now();
        $identity_values = [
            'referable_type' => $referable->getMorphClass(),
            'source_key' => $identity->sourceKey,
            'external_id' => $identity->externalId,
        ];

        if ($identity->externalId === null) {
            $identity_values['referable_id'] = $referable->getKey();
        }

        $values = [
            'referable_id' => $referable->getKey(),
            'source_label' => $source_label,
            // A malformed link from the source is dropped: it must not cost the record its import.
            'url' => RecordOrigin::isValidUrl($url) ? $url : null,
            'updated_at' => $now,
        ];

        if ($identity->fingerprint !== null) {
            $values['fingerprint'] = $identity->fingerprint;
        }

        if ($identity->sourceUpdatedAt !== null) {
            $values['source_updated_at'] = $identity->sourceUpdatedAt->utc();
        }

        $this->connectionFor($referable)
            ->table((new RecordOrigin)->getTable())
            ->updateOrInsert(
                $identity_values,
                static fn (bool $exists): array => $exists
                    ? $values
                    : [...$values, 'created_at' => $now],
            );
    }

    private function identityQuery(Model $referable, ExternalRecordIdentity $identity): Builder
    {
        return $this->connectionFor($referable)
            ->table((new RecordOrigin)->getTable())
            ->where('referable_type', $referable->getMorphClass())
            ->where('source_key', $identity->sourceKey)
            ->when(
                $identity->externalId !== null,
                static fn (Builder $query): Builder => $query->where('external_id', $identity->externalId),
                static fn (Builder $query): Builder => $query
                    ->whereNull('external_id')
                    ->where('referable_id', $referable->getKey()),
            );
    }

    private function connectionFor(Model $referable): ConnectionInterface
    {
        return $referable->getConnection();
    }
}
