<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Fixtures;

use Laraplate\Core\Logging\GelfAdditionalInfoProcessor;
use Monolog\LogRecord;

final class GelfProcessorInvoker
{
    public static function invoke(GelfAdditionalInfoProcessor $processor, LogRecord $record): LogRecord
    {
        return $processor($record);
    }
}
