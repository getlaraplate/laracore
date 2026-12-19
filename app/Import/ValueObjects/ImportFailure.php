<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\ValueObjects;

use Laraplate\Core\Import\Enums\ImportFailureKind;
use Laraplate\Core\Import\Enums\ImportFailureStage;

/**
 * One record a bulk import could not bring in: which record, at which stage, and why.
 *
 * It carries ids, the exception class and a readable first line only, never payload
 * content. The signature groups failures that share a cause whatever their ids.
 */
final readonly class ImportFailure
{
    public function __construct(
        public string $resource,
        public string $externalId,
        public ImportFailureStage $stage,
        public ImportFailureKind $kind,
        public string $exceptionClass,
        public string $message,
        public string $signature,
    ) {}

    /**
     * @return array{resource: string, external_id: string, stage: string, kind: string, exception: string, message: string, signature: string}
     */
    public function toArray(): array
    {
        return [
            'resource' => $this->resource,
            'external_id' => $this->externalId,
            'stage' => $this->stage->value,
            'kind' => $this->kind->value,
            'exception' => $this->exceptionClass,
            'message' => $this->message,
            'signature' => $this->signature,
        ];
    }
}
