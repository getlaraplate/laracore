<?php

declare(strict_types=1);

use Carbon\Exceptions\InvalidFormatException;
use Carbon\Exceptions\InvalidTimeZoneException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laraplate\Core\Import\Enums\ImportFailureKind;
use Laraplate\Core\Import\Enums\ImportFailureStage;
use Laraplate\Core\Import\Exceptions\RowImportException;
use Laraplate\Core\Import\Support\ImportFailureClassifier;

function classifierQueryException(string $sql_state, int $driver_code, string $driver_message): QueryException
{
    $pdo = new PDOException("SQLSTATE[{$sql_state}]: {$driver_message}");
    $pdo->errorInfo = [$sql_state, $driver_code, $driver_message];

    $is_unique = str_contains($driver_message, 'Duplicate entry') || str_contains(mb_strtolower($driver_message), 'unique constraint');

    return $is_unique
        ? new UniqueConstraintViolationException('mysql', 'insert into cms_contents (slug) values (?)', ['secret-slug-value'], $pdo)
        : new QueryException('mysql', 'insert into cms_contents (slug) values (?)', ['secret-slug-value'], $pdo);
}

function classifierHttpException(int $status): RequestException
{
    return new RequestException(new Response(new PsrResponse($status, [], 'body')));
}

it('classifies record errors', function (Throwable $exception, ImportFailureStage $stage): void {
    expect((new ImportFailureClassifier)->kind($exception, $stage))->toBe(ImportFailureKind::Record);
})->with([
    'row import exception' => [RowImportException::withErrors(['title' => ['Required']]), ImportFailureStage::Save],
    'model not found' => [(new ModelNotFoundException)->setModel('Laraplate\\CMS\\Models\\Content', [74]), ImportFailureStage::Save],
    'integrity violation' => [classifierQueryException('23000', 1062, "Duplicate entry 'x' for key 'cms_contents_slug_unique'"), ImportFailureStage::Save],
    'error while mapping one payload' => [new RuntimeException('Undefined array key "title"'), ImportFailureStage::Map],
    'type error while mapping one payload' => [new TypeError('Argument #1 must be of type string, null given'), ImportFailureStage::Map],
    'invalid argument while mapping one payload' => [new InvalidArgumentException('Unknown status value'), ImportFailureStage::Map],
    'unreadable date while mapping one payload' => [new InvalidFormatException('Could not parse date'), ImportFailureStage::Map],
    'unknown timezone while mapping one payload' => [new InvalidTimeZoneException('Unknown timezone'), ImportFailureStage::Map],
    'http 404' => [classifierHttpException(404), ImportFailureStage::Fetch],
    'http 422' => [classifierHttpException(422), ImportFailureStage::Fetch],
]);

it('classifies transient errors', function (Throwable $exception, ImportFailureStage $stage): void {
    expect((new ImportFailureClassifier)->kind($exception, $stage))->toBe(ImportFailureKind::Transient);
})->with([
    'http timeout' => [new ConnectionException('cURL error 28: Operation timed out'), ImportFailureStage::Fetch],
    'http 500' => [classifierHttpException(500), ImportFailureStage::Fetch],
    'http 503' => [classifierHttpException(503), ImportFailureStage::Fetch],
    'http 429' => [classifierHttpException(429), ImportFailureStage::Fetch],
    'mysql deadlock' => [classifierQueryException('40001', 1213, 'Deadlock found when trying to get lock'), ImportFailureStage::Save],
    'mysql lock wait' => [classifierQueryException('HY000', 1205, 'Lock wait timeout exceeded'), ImportFailureStage::Save],
]);

it('classifies systemic errors', function (Throwable $exception, ImportFailureStage $stage): void {
    expect((new ImportFailureClassifier)->kind($exception, $stage))->toBe(ImportFailureKind::Systemic);
})->with([
    'logic exception' => [new LogicException('Declared import model does not match'), ImportFailureStage::Save],
    'logic exception while mapping' => [new LogicException('Mapper misconfigured'), ImportFailureStage::Map],
    'invalid argument while saving' => [new InvalidArgumentException('Unknown column type'), ImportFailureStage::Save],
    'missing preset' => [new RuntimeException('CMS preset not found: contents/default'), ImportFailureStage::Save],
    'missing entity' => [new RuntimeException('No CMS entity exists for type [contents]. Create one before importing.'), ImportFailureStage::Save],
    'http 401' => [classifierHttpException(401), ImportFailureStage::Fetch],
    'http 403' => [classifierHttpException(403), ImportFailureStage::Fetch],
    'lost database connection' => [classifierQueryException('HY000', 2006, 'MySQL server has gone away'), ImportFailureStage::Save],
    'unknown error' => [new RuntimeException('Something nobody expected'), ImportFailureStage::Save],
]);

it('gives one signature to the same constraint failing on two records', function (): void {
    $classifier = new ImportFailureClassifier;

    $first = $classifier->signature(
        classifierQueryException('23000', 1062, "Duplicate entry 'budget-74' for key 'cms_contents_slug_unique'"),
        ImportFailureStage::Save,
        'stories',
    );
    $second = $classifier->signature(
        classifierQueryException('23000', 1062, "Duplicate entry 'taxes-75' for key 'cms_contents_slug_unique'"),
        ImportFailureStage::Save,
        'stories',
    );

    expect($first)->toBe($second);
});

it('gives two signatures to two different constraints', function (): void {
    $classifier = new ImportFailureClassifier;

    $slug = $classifier->signature(
        classifierQueryException('23000', 1062, "Duplicate entry 'x' for key 'cms_contents_slug_unique'"),
        ImportFailureStage::Save,
        'stories',
    );
    $uuid = $classifier->signature(
        classifierQueryException('23000', 1062, "Duplicate entry 'x' for key 'cms_contents_uuid_unique'"),
        ImportFailureStage::Save,
        'stories',
    );

    expect($slug)->not->toBe($uuid);
});

it('reads the constraint name of a sqlite and a postgres violation', function (): void {
    $classifier = new ImportFailureClassifier;

    $sqlite = $classifier->signature(
        classifierQueryException('23000', 19, 'UNIQUE constraint failed: cms_contents.slug'),
        ImportFailureStage::Save,
        'stories',
    );
    $postgres = $classifier->signature(
        classifierQueryException('23505', 7, 'ERROR:  duplicate key value violates unique constraint "cms_contents_slug_unique"'),
        ImportFailureStage::Save,
        'stories',
    );

    expect($sqlite)->toContain('cms_contents.slug')
        ->and($postgres)->toContain('cms_contents_slug_unique');
});

it('gives two signatures to a 404 and a 500 on the same resource', function (): void {
    $classifier = new ImportFailureClassifier;

    expect($classifier->signature(classifierHttpException(404), ImportFailureStage::Fetch, 'stories'))
        ->not->toBe($classifier->signature(classifierHttpException(500), ImportFailureStage::Fetch, 'stories'));
});

it('gives one signature to messages that differ only by numbers and quoted values', function (): void {
    $classifier = new ImportFailureClassifier;

    $first = $classifier->signature(new RuntimeException('Story 74 has no section "Esteri"'), ImportFailureStage::Map, 'stories');
    $second = $classifier->signature(new RuntimeException('Story 1092 has no section "Interni"'), ImportFailureStage::Map, 'stories');

    expect($first)->toBe($second);
});

it('never puts the sql or a bound value in the signature or the readable message', function (): void {
    $classifier = new ImportFailureClassifier;
    $exception = classifierQueryException('23000', 1062, "Duplicate entry 'secret-slug-value' for key 'cms_contents_slug_unique'");

    $signature = $classifier->signature($exception, ImportFailureStage::Save, 'stories');
    $message = $classifier->message($exception);

    expect($signature)->not->toContain('insert into')
        ->and($signature)->not->toContain('secret-slug-value')
        ->and($message)->not->toContain('insert into')
        ->and($message)->not->toContain('secret-slug-value')
        ->and($message)->toContain('Duplicate entry');
});

it('drops quoted payload values from a readable message, but keeps a quoted field name', function (): void {
    $classifier = new ImportFailureClassifier;

    expect($classifier->message(new RuntimeException("Could not parse 'some payload text' at \"12:99\"")))->toBe('Could not parse ? at ?')
        ->and($classifier->message(new RuntimeException('Undefined array key "title"')))->toBe('Undefined array key "title"');
});

it('cuts a readable message to its first line', function (): void {
    expect((new ImportFailureClassifier)->message(new RuntimeException("First line\nSecond line with payload")))
        ->toBe('First line');
});

it('names the status of an http failure without its url', function (): void {
    expect((new ImportFailureClassifier)->message(classifierHttpException(404)))->toBe('HTTP 404');
});

it('builds a failure carrying resource, id, stage, kind, class, message and signature', function (): void {
    $failure = (new ImportFailureClassifier)->failure('stories', '74', ImportFailureStage::Map, new RuntimeException('Story 74 has no title'));

    expect($failure->resource)->toBe('stories')
        ->and($failure->externalId)->toBe('74')
        ->and($failure->stage)->toBe(ImportFailureStage::Map)
        ->and($failure->kind)->toBe(ImportFailureKind::Record)
        ->and($failure->exceptionClass)->toBe(RuntimeException::class)
        ->and($failure->message)->toBe('Story 74 has no title')
        ->and($failure->signature)->toBe((new ImportFailureClassifier)->signature(new RuntimeException('Story 74 has no title'), ImportFailureStage::Map, 'stories'));
});

it('keeps the paths and the addresses of a readable message for the operator of the console', function (string $message): void {
    expect((new ImportFailureClassifier)->message(new RuntimeException($message)))->toBe($message);
})->with([
    'a file' => ['Could not open /srv/app/storage/x.ods for reading!'],
    'an address of the site' => ['Story /it/news/hello has no title'],
]);
