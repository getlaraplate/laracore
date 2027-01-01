<?php

declare(strict_types=1);

namespace Laraplate\Core\Helpers;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laraplate\Core\Services\Crud\DTOs\PaginationMode;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use UnexpectedValueException;

class ResponseBuilder
{
    private int $status = Response::HTTP_OK;

    private mixed $error = null;

    private ?int $totalRecords = null;

    private ?int $currentRecords = null;

    private ?int $currentPage = null;

    private ?int $totalPages = null;

    private ?int $pagination = null;

    private ?int $from = null;

    private ?int $to = null;

    private ?bool $hasMore = null;

    private ?bool $truncated = null;

    private ?PaginationMode $mode = null;

    private ?string $class = null;

    private ?string $table = null;

    private bool $preview = false;

    /**
     * @var array<string, string>
     */
    private array $headers = [];

    private ?Carbon $cachedAt = null;

    /**
     * @var array<string, array{hidden: int}>
     */
    private array $relationsMeta = [];

    /**
     * @var list<string>
     */
    private array $abilitiesMeta = [];

    /**
     * @var array{mode_requested: string, mode_applied: string, degraded_reason: string|null, retries_used: int}|array{}
     */
    private array $searchMeta = [];

    private ResourceCollection|JsonResource|null $resourceResponse = null;

    public function __construct(private ?Request $request, private readonly ?Carbon $startedAt = new Carbon())
    {
        $this->preview = preview();
    }

    public function getHttpErrorStatus(int|string $errorCode): int
    {
        $http_statuses = array_flip(self::getHttpStatuses());

        return $errorCode !== 0 && is_int($errorCode) && isset($http_statuses[$errorCode]) ? $errorCode : Response::HTTP_INTERNAL_SERVER_ERROR;
    }

    public function getResourceResponse(): ResourceCollection|JsonResource|null
    {
        return $this->resourceResponse ?? null;
    }

    /**
     * Set the value of data.
     */
    public function setData(mixed $data): self
    {
        if ($data instanceof JsonResource) {
            $this->resourceResponse = $data;
            $realData = $this->resourceResponse->resource;

            if ($realData && ($realData instanceof Collection || (is_array($realData) && Arr::isList($realData)))) {
                $this->setClass($data instanceof Collection ? $data->first() : $data[0]);
            } elseif (is_object($data)) {
                $this->setClass($data);
            }
        } elseif ($data instanceof Collection || (is_array($data) && Arr::isList($data))) {
            // Wrap items as JsonResource so ResourceCollection resolves via
            // map->resolve($request), not map->toArray($request). Models that
            // override toArray(?array $parsed) (HasPlace, HasTranslations, …)
            // reject the HTTP Request as $parsed under PHP typed signatures.
            $this->resourceResponse = JsonResource::collection(
                $data instanceof Collection ? $data : collect($data),
            );

            if (count($data) > 0) {
                $first = $data instanceof Collection ? $data->first() : $data[0];

                if (is_object($first)) {
                    $this->setClass($first);
                }
            }
        } elseif ($data instanceof Throwable) {
            report($data);
            $this->resourceResponse = new JsonResource(null);
            $this->setError($data);
            $this->setClass($data);
            $this->setStatus(self::getHttpErrorStatus($data->getCode()));
        } else {
            $this->resourceResponse = new JsonResource($data ?? []);

            if (is_object($data)) {
                $this->setClass($data);
            }
        }

        return $this;
    }

    public function isOk(): bool
    {
        return ! $this->error && $this->status < 400;
    }

    public function isError(): bool
    {
        return ! $this->isOk();
    }

    public function isEmpty(): bool
    {
        return ! $this->resourceResponse instanceof JsonResource || $this->resourceResponse->resource === null;
    }

    public function isNotEmpty(): bool
    {
        return ! $this->isEmpty();
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * Set the value of status.
     */
    public function setStatus(int $status): self
    {
        throw_unless(in_array($status, self::getHttpStatuses(), true), UnexpectedValueException::class, $status . ' is not a valid status');
        $this->status = $status;

        return $this;
    }

    public function getError(): mixed
    {
        return $this->error;
    }

    /**
     * Set the value of error.
     *
     * @param  string|array<int,string>|Throwable|null  $error
     */
    public function setError(string|array|Throwable|null $error): self
    {
        $this->error = $error;

        if (! $this->error) {
            $this->setStatus(Response::HTTP_OK);
        } elseif ($this->error instanceof Throwable) {
            $this->setStatus(self::getHttpErrorStatus($this->error->getCode()));
        } elseif (is_array($this->error)) {
            $this->setStatus(Response::HTTP_INTERNAL_SERVER_ERROR);
        } else {
            $this->setStatus(self::getHttpErrorStatus($this->error));
        }

        return $this;
    }

    public function getTotalRecords(): ?int
    {
        return $this->totalRecords;
    }

    /**
     * Set the value of totalRecords.
     */
    public function setTotalRecords(?int $totalRecords): self
    {
        $this->totalRecords = $totalRecords;

        return $this;
    }

    public function getCurrentRecords(): ?int
    {
        return $this->currentRecords;
    }

    /**
     * Set the value of pageRecords.
     */
    public function setCurrentRecords(?int $currentRecords): self
    {
        $this->currentRecords = $currentRecords;

        return $this;
    }

    public function getCurrentPage(): ?int
    {
        return $this->currentPage;
    }

    /**
     * Set the value of currentPage.
     */
    public function setCurrentPage(?int $currentPage): self
    {
        $this->currentPage = $currentPage;

        return $this;
    }

    public function getTotalPages(): ?int
    {
        return $this->totalPages;
    }

    /**
     * Set the value of totalPages.
     */
    public function setTotalPages(?int $totalPages): self
    {
        $this->totalPages = $totalPages;

        return $this;
    }

    public function getPagination(): ?int
    {
        return $this->pagination;
    }

    /**
     * Set the value of pagination.
     */
    public function setPagination(?int $pagination): self
    {
        $this->pagination = $pagination;

        return $this;
    }

    public function getFrom(): ?int
    {
        return $this->from;
    }

    /**
     * Set the value of from.
     */
    public function setFrom(?int $from): self
    {
        $this->from = $from;

        return $this;
    }

    public function getTo(): ?int
    {
        return $this->to;
    }

    /**
     * Set the value of to.
     */
    public function setTo(?int $to): self
    {
        $this->to = $to;

        return $this;
    }

    /**
     * Set whether a further page exists (look-ahead pagination, `totals=false`).
     */
    public function setHasMore(?bool $hasMore): self
    {
        $this->hasMore = $hasMore;

        return $this;
    }

    /**
     * Set whether the answer was cut at a cap (a tree read without a key).
     */
    public function setTruncated(?bool $truncated): self
    {
        $this->truncated = $truncated;

        return $this;
    }

    /**
     * Set the pagination counting mode advertised to the client.
     */
    public function setMode(?PaginationMode $mode): self
    {
        $this->mode = $mode;

        return $this;
    }

    public function getClass(): ?string
    {
        return $this->class;
    }

    /**
     * Set the value of class.
     *
     * @param  object|class-string|null  $class
     */
    public function setClass(object|string|null $class): self
    {
        $this->class = is_object($class) ? $class::class : $class;

        if ($class instanceof Model) {
            $this->table = $class->getTable();
        }

        return $this;
    }

    public function getTable(): ?string
    {
        return $this->table;
    }

    /**
     * Set the value of table.
     */
    public function setTable(?string $table): self
    {
        $this->table = $table;

        return $this;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Set the value of headers.
     *
     * @param  array<string, string>  $headers
     */
    public function setHeaders(array $headers): self
    {
        $this->headers = $headers;

        return $this;
    }

    public function setHeader(string $header, ?string $value): self
    {
        if ($value !== null) {
            $this->headers[$header] = $value;
        } else {
            unset($this->headers[$header]);
        }

        return $this;
    }

    public function getCachedAt(): ?Carbon
    {
        return $this->cachedAt;
    }

    /**
     * Set the value of cachedAt.
     */
    public function setCachedAt(?Carbon $cachedAt = null): self
    {
        $this->cachedAt = $cachedAt ?? new Carbon();

        return $this;
    }

    /**
     * Names the operations a list evaluated per row, as `meta.abilities`.
     *
     * @param  list<string>  $operations
     */
    public function setAbilitiesMeta(array $operations): self
    {
        $this->abilitiesMeta = $operations;

        return $this;
    }

    /**
     * Declares the relations of the returned record that the related ACL left partial, as
     * `meta.relations.{name}.hidden`, so that a client can warn before editing them.
     *
     * @param  array<string, array{hidden: int}>  $relations
     */
    public function setRelationsMeta(array $relations): self
    {
        $this->relationsMeta = $relations;

        return $this;
    }

    /**
     * Declares what a search was asked to spend and what it did spend, as `meta.search`, so that a client
     * reads `mode_applied` instead of assuming it got the depth it asked for.
     *
     * @param  array{mode_requested: string, mode_applied: string, degraded_reason: string|null, retries_used: int}  $search
     */
    public function setSearchMeta(array $search): self
    {
        $this->searchMeta = $search;

        return $this;
    }

    public function getPreview(): bool
    {
        return $this->preview;
    }

    public function getRequest(): Request
    {
        return $this->request;
    }

    public function data(): mixed
    {
        return $this->resourceResponse->resource;
    }

    public function getResponse(): JsonResponse
    {
        $data = $this->getResponseData();

        $response = $data['payload']->toResponse($this->request);
        $response->setStatusCode($data['statusCode']);

        foreach ($data['headers'] ?? [] as $key => $value) {
            $response->headers->set($key, $value);
        }

        return $response;
    }

    public function json(): JsonResponse
    {
        return $this->getResponse();
    }

    public function serialize(): string
    {
        // Request object is not serializable
        // Temporarily unset the request object before serialization
        $request = $this->request;
        $this->request = null;

        $serialized = serialize($this->getResponseData());

        // Restore the request object
        $this->request = $request;

        return $serialized;
    }

    public function unserialize(string $serializedResponse): JsonResponse
    {
        $responseProperties = unserialize($serializedResponse);

        return $this->buildResponse($responseProperties);
    }

    /**
     * @return array<int|string>
     *
     * @psalm-return array<array-key>
     */
    private function getHttpStatuses(): array
    {
        $https_statuses = Response::$statusTexts;
        $https_statuses[419] = 'Session expired';

        return array_flip($https_statuses);
    }

    private function getResponseData(): array
    {
        $endedAt = \Illuminate\Support\Facades\Date::now();
        $duration = $this->startedAt->diffInMilliseconds($endedAt);

        $duration = $duration > 1000 ? round($duration / 1000, 2) . 's' : $duration . 'ms';

        $payload = [
            'meta' => [
                'status' => $this->status,
                'locale' => app()->getLocale(),
                'preview' => $this->preview,
                'startedAt' => $this->startedAt,
                'endedAt' => $endedAt,
                'duration' => $duration,
            ],
        ];

        if ($this->error !== null && $this->status >= Response::HTTP_INTERNAL_SERVER_ERROR && config('app.debug') !== true) {
            // A server error carries what went wrong inside: the SQL and bindings of a failed query, a path, a
            // class. It is reported where it was caught; the client receives the status text only.
            $payload['error'] = Response::$statusTexts[$this->status] ?? 'Server Error';
        } elseif ($this->error !== null) {
            if ($this->error instanceof Exception) {
                $payload['error'] = $this->error->getMessage();

                if (config('app.debug') === true) {
                    $payload['exception'] = [
                        'code' => $this->error->getCode(),
                        'file' => $this->error->getFile(),
                        'line' => $this->error->getLine(),
                        // Without the arguments, as Laravel does: an uploaded file is an open stream, which no JSON
                        // encoder takes, and the others may hold what nobody should read back.
                        'trace' => array_map(static fn (array $call): array => Arr::except($call, ['args']), $this->error->getTrace()),
                    ];
                }
            } else {
                $payload['error'] = $this->error;
            }
        }

        if (! $this->resourceResponse instanceof JsonResource) {
            $this->resourceResponse = new JsonResource(null);
        } elseif ($this->resourceResponse instanceof ResourceCollection) {
            if ($this->totalRecords !== null) {
                $payload['meta']['totalRecords'] = $this->totalRecords;
            }

            if ($this->currentRecords !== null) {
                $payload['meta']['currentRecords'] = $this->currentRecords;
            }

            if ($this->currentPage !== null) {
                $payload['meta']['currentPage'] = $this->currentPage;
            }

            if ($this->totalPages !== null) {
                $payload['meta']['totalPages'] = $this->totalPages;
            }

            if ($this->pagination !== null) {
                $payload['meta']['pagination'] = $this->pagination;
            }

            if ($this->from !== null) {
                $payload['meta']['from'] = $this->from;

                if ($this->to !== null) {
                    $count = $this->resourceResponse->resource->count();
                    $payload['meta']['to'] = $count < $this->to - $this->from + 1 ? $this->from + $count - 1 : $this->to;
                }
            }

            if ($this->hasMore !== null) {
                $payload['meta']['hasMore'] = $this->hasMore;
            }

            if ($this->mode instanceof PaginationMode) {
                $payload['meta']['mode'] = $this->mode->value;
            }
        }

        if ($this->truncated !== null) {
            $payload['meta']['truncated'] = $this->truncated;
        }

        if ($this->cachedAt instanceof Carbon) {
            $payload['meta']['cachedAt'] = $this->cachedAt;
        }

        if ($this->relationsMeta !== []) {
            $payload['meta']['relations'] = $this->relationsMeta;
        }

        if ($this->abilitiesMeta !== []) {
            $payload['meta']['abilities'] = $this->abilitiesMeta;
        }

        if ($this->searchMeta !== []) {
            $payload['meta']['search'] = $this->searchMeta;
        }

        if (config('app.debug')) {
            if ($this->class !== null) {
                $payload['meta']['class'] = $this->class;
            }

            if ($this->table !== null) {
                $payload['meta']['table'] = $this->table;
            }

            $route = request()->route();

            if ($route !== null) {
                $payload['meta']['controller'] = $route->getControllerClass();
                $payload['meta']['action'] = $route->getActionMethod();
            }
        }

        $this->resourceResponse->with = $payload;

        return [
            'payload' => $this->resourceResponse,
            'statusCode' => $this->status,
            'headers' => $this->headers,
        ];
    }

    private function buildResponse(array $responseProperties): JsonResponse
    {
        return new JsonResponse($responseProperties['content'], $responseProperties['statusCode'], $responseProperties['headers']);
    }
}
