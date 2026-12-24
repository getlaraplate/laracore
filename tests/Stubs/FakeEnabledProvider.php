<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs;

use Illuminate\Http\Request;
use Laraplate\Core\Auth\Contracts\IAuthenticationProvider;

class FakeEnabledProvider implements IAuthenticationProvider
{
    public bool $handleCalled = false;

    public bool $secondFactor = false;

    public function __construct(private readonly string $name) {}

    public function canHandle(Request $request): bool
    {
        return $this->name === $request->attributes->get('provider');
    }

    public function authenticate(Request $request): array
    {
        $this->handleCalled = true;

        $user = new FakeAuthUser(['name' => 'John', 'email' => 'john@example.com']);

        return [
            'success' => true,
            'user' => $user,
            'error' => null,
            'license' => null,
        ];
    }

    public function satisfiesSecondFactor(): bool
    {
        return $this->secondFactor;
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getProviderName(): string
    {
        return $this->name;
    }
}
