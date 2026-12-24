<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

/**
 * A value with every kind of state PHP serializes under a class name: private, private readonly, protected and
 * public properties, a parent's private property, a nested object, an enum case, arrays and a class-name string.
 */
final class QueuedProbe extends QueuedProbeBase
{
    /**
     * @var list<string>
     */
    protected array $tags;

    /**
     * @param  list<string>  $tags
     * @param  array<string, mixed>  $items
     * @param  class-string  $target
     */
    public function __construct(
        private int $id,
        private readonly string $token,
        array $tags,
        public ProbeKind $kind,
        public ?Probe $nested,
        public array $items,
        public string $target,
        string $origin,
    ) {
        parent::__construct($origin);
        $this->tags = $tags;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function token(): string
    {
        return $this->token;
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return $this->tags;
    }
}
