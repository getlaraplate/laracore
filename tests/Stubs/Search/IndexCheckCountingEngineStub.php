<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;

/**
 * Scout-shaped engine double that counts index existence checks, so the memo can be asserted
 * without a search server.
 */
final class IndexCheckCountingEngineStub
{
    public int $check_calls = 0;

    public function checkIndex(string|Model $model): bool
    {
        $this->check_calls++;

        return true;
    }

    public function createIndex(mixed $model): void {}
}
