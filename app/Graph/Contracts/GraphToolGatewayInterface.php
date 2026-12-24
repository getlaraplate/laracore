<?php

declare(strict_types=1);

namespace Laraplate\Core\Graph\Contracts;

use Laraplate\Core\Graph\Data\GraphExpandToolInput;
use Laraplate\Core\Graph\Data\GraphSearchToolInput;
use Laraplate\Core\Graph\Data\GraphStatsToolInput;

interface GraphToolGatewayInterface
{
    /**
     * @return array<string, mixed>
     */
    public function search(GraphSearchToolInput $input): array;

    /**
     * @return array<string, mixed>
     */
    public function expand(GraphExpandToolInput $input): array;

    /**
     * @return array<string, mixed>
     */
    public function stats(GraphStatsToolInput $input): array;
}
