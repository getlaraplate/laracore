<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Override;

/**
 * Module requirements read from a map. The default map is the direct `getlaraplate/*` requires of the eight modules.
 */
final class FakeModuleDependencies implements ModuleDependencies
{
    /**
     * @var list<string>
     */
    public array $asked = [];

    /**
     * @param  array<string, list<string>>  $requires
     */
    public function __construct(private array $requires = [
        'getlaraplate/larames' => ['getlaraplate/laraerp'],
        'getlaraplate/laraerp' => ['getlaraplate/laracore', 'getlaraplate/laracrm'],
        'getlaraplate/larashop' => ['getlaraplate/laracore', 'getlaraplate/laracms', 'getlaraplate/laraerp', 'getlaraplate/larasao'],
        'getlaraplate/laracrm' => ['getlaraplate/laracore'],
        'getlaraplate/larasao' => ['getlaraplate/laracore'],
        'getlaraplate/laracms' => ['getlaraplate/laracore'],
        'getlaraplate/laraai' => ['getlaraplate/laracore'],
    ]) {}

    /**
     * @return list<string>
     */
    #[Override]
    public function requires(string $package): array
    {
        $this->asked[] = $package;

        return $this->requires[$package] ?? [];
    }
}
