<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Console;

use Illuminate\Console\Command;
use Laraplate\Core\Console\Concerns\HasCommandUtils;
use ReflectionMethod;

final class HasCommandUtilsTestCommand extends Command
{
    use HasCommandUtils;

    protected $signature = 'test:utils';

    protected $description = 'test';

    public function testValidationCallback(string $attribute, string $value, array $validations): ?string
    {
        $method = new ReflectionMethod($this, 'validationCallback');

        return $method->invoke($this, $attribute, $value, $validations);
    }
}
