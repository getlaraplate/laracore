<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Support;

use Laraplate\Core\Import\Contracts\SourceReaderInterface;
use Laraplate\Core\Import\Enums\ImportSourceFormat;
use Laraplate\Core\Import\Readers\CsvSourceReader;
use Laraplate\Core\Import\Readers\JsonSourceReader;
use Laraplate\Core\Import\Readers\SpreadsheetSourceReader;

/**
 * Resolves the {@see SourceReaderInterface} for a source format. CSV → league/csv,
 * XLSX/ODS → openspout, JSON → in-process decode.
 */
final class SourceReaderFactory
{
    public function for(ImportSourceFormat $format): SourceReaderInterface
    {
        return match ($format) {
            ImportSourceFormat::Csv => new CsvSourceReader,
            ImportSourceFormat::Xlsx, ImportSourceFormat::Ods => new SpreadsheetSourceReader,
            ImportSourceFormat::Json => new JsonSourceReader,
        };
    }
}
