<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning\Contracts;

use Laraplate\Core\Models\Version;
use Laraplate\Core\Versioning\Data\VersionChange;

interface VersionWriterInterface
{
    public function write(VersionChange $change): Version;
}
