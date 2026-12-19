<?php

declare(strict_types=1);

namespace Laraplate\Core\ApplicationContent\Contracts;

use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;

interface ApplicationContentRetrievalProviderRegistryInterface
{
    public function register(ApplicationContentRetrievalProviderInterface $provider): void;

    public function providerFor(string $source): ?ApplicationContentRetrievalProviderInterface;

    public function descriptorFor(string $source): ?ApplicationContentSourceDescriptor;

    /**
     * @return list<ApplicationContentSourceDescriptor>
     */
    public function descriptors(): array;
}
