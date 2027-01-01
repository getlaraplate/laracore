<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laraplate\Core\Helpers\ResponseBuilder;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

it('builds a basic ok response from array data', function (): void {
    config(['app.debug' => false]);

    $request = Request::create('/test', 'GET');
    $builder = new ResponseBuilder($request, Carbon::now());

    $builder->setData(['foo' => 'bar']);

    expect($builder->isOk())->toBeTrue()
        ->and($builder->isError())->toBeFalse()
        ->and($builder->isEmpty())->toBeFalse()
        ->and($builder->getStatus())->toBe(SymfonyResponse::HTTP_OK);

    $response = $builder->getResponse();
    expect($response)->toBeInstanceOf(JsonResponse::class)
        ->and($response->getStatusCode())->toBe(SymfonyResponse::HTTP_OK);

    $payload = json_decode($response->getContent(), true);

    expect($payload['meta']['status'])->toBe(SymfonyResponse::HTTP_OK)
        ->and($payload['meta']['locale'])->toBe(app()->getLocale());
});

it('exposes the current effective locale in the meta', function (): void {
    app()->setLocale('it');

    $request = Request::create('/test', 'GET');
    $builder = new ResponseBuilder($request, Carbon::now());
    $builder->setData(['foo' => 'bar']);

    $payload = json_decode($builder->getResponse()->getContent(), true);

    expect($payload['meta']['locale'])->toBe('it');
});

it('sets status based on exception error and includes error message when debug is on', function (): void {
    config(['app.debug' => true]);

    $request = Request::create('/test', 'GET');
    $builder = new ResponseBuilder($request, Carbon::now());

    $exception = new Exception('Failure', 0);

    $builder->setData(null);
    $builder->setError($exception);

    expect($builder->isError())->toBeTrue()
        ->and($builder->getStatus())->toBe(SymfonyResponse::HTTP_INTERNAL_SERVER_ERROR);

    $response = $builder->getResponse();
    $payload = json_decode($response->getContent(), true);

    expect($payload['error'])->toBe('Failure')
        ->and($payload['meta']['status'])->toBe(SymfonyResponse::HTTP_INTERNAL_SERVER_ERROR);
});

it('answers an exception with its trace when debug is on, without the arguments of the calls', function (): void {
    config(['app.debug' => true]);
    $ignore_args = ini_set('zend.exception_ignore_args', '0');

    try {
        // An uploaded file is an open stream in the arguments of the calls, and no JSON encoder takes a resource.
        $exception = (static fn (mixed $stream, string $secret): Exception => new Exception('Not found', SymfonyResponse::HTTP_NOT_FOUND))(fopen('php://memory', 'rb'), 'secret argument');
    } finally {
        ini_set('zend.exception_ignore_args', (string) $ignore_args);
    }

    expect($exception->getTrace()[0]['args'] ?? [])->toHaveCount(2);

    $response = new ResponseBuilder(Request::create('/test', 'GET'), Carbon::now())->setData($exception)->json();
    $trace = $response->getData(true)['exception']['trace'];

    expect($response->getStatusCode())->toBe(SymfonyResponse::HTTP_NOT_FOUND)
        ->and($trace[0])->toHaveKeys(['file', 'line', 'function'])->not->toHaveKey('args')
        ->and($response->getContent())->not->toContain('secret argument');
});

it('replaces the message of a server error with the status text when debug is off', function (string|Exception $error): void {
    config(['app.debug' => false]);

    $builder = new ResponseBuilder(Request::create('/test', 'GET'), Carbon::now());
    $builder->setData(null);
    $builder->setError($error);
    $builder->setStatus(SymfonyResponse::HTTP_INTERNAL_SERVER_ERROR);

    $payload = json_decode($builder->getResponse()->getContent(), true);

    expect($payload['error'])->toBe('Internal Server Error')
        ->and($payload)->not->toHaveKey('exception');
})->with([
    'a message' => 'SQLSTATE[HY000]: no such column: secret (select * from users)',
    'an exception' => fn (): Exception => new Exception('SQLSTATE[HY000]: no such column: secret'),
]);

it('keeps the message of a client error when debug is off', function (): void {
    config(['app.debug' => false]);

    $builder = new ResponseBuilder(Request::create('/test', 'GET'), Carbon::now());
    $builder->setData(null);
    $builder->setError('"user_id" cannot be read');
    $builder->setStatus(SymfonyResponse::HTTP_BAD_REQUEST);

    expect(json_decode($builder->getResponse()->getContent(), true)['error'])->toBe('"user_id" cannot be read');
});

it('throws when setting an invalid HTTP status code', function (): void {
    $request = Request::create('/test', 'GET');
    $builder = new ResponseBuilder($request, Carbon::now());

    expect(fn () => $builder->setStatus(99999))
        ->toThrow(UnexpectedValueException::class);
});

it('can handle collection and resource data and exposes resourceResponse', function (): void {
    $request = Request::create('/test', 'GET');
    $builder = new ResponseBuilder($request, Carbon::now());

    $items = collect([(object) ['id' => 1], (object) ['id' => 2]]);

    $builder->setData($items);

    $resource = $builder->getResourceResponse();

    expect($resource)->not->toBeNull()
        ->and($resource->resource)->toBeInstanceOf(Collection::class);

    $resourceData = new class($items) extends JsonResource {};

    $builder->setData($resourceData);

    expect($builder->getResourceResponse())->toBeInstanceOf(JsonResource::class);
});

it('serializes models with toArray(?array) without passing the HTTP request', function (): void {
    config(['app.debug' => false]);

    $item = new class
    {
        /**
         * @param  array<string, mixed>|null  $parsed
         * @return array<string, mixed>
         */
        public function toArray(?array $parsed = null): array
        {
            return $parsed ?? ['id' => 1, 'name' => 'place'];
        }
    };

    $request = Request::create('/app/crud/select/cms/locations', 'GET');
    $builder = new ResponseBuilder($request, Carbon::now());
    $builder->setData(collect([$item]));

    $response = $builder->getResponse();
    $payload = json_decode($response->getContent(), true);

    expect($response->getStatusCode())->toBe(SymfonyResponse::HTTP_OK)
        ->and($payload['data'])->toBeArray()
        ->and($payload['data'][0]['name'])->toBe('place');
});

it('serializes and unserializes response data', function (): void {
    config(['app.debug' => false]);

    $request = Request::create('/test', 'GET');
    $builder = new ResponseBuilder($request, Carbon::now());

    $builder->setData(['foo' => 'bar']);
    $builder->setStatus(SymfonyResponse::HTTP_CREATED);

    expect(fn () => $builder->serialize())
        ->not->toThrow(Throwable::class);
});
