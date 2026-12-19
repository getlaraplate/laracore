<?php

declare(strict_types=1);

namespace Laraplate\Core\Casts;

use Laraplate\Core\Http\Requests\HistoryRequest;

final class HistoryRequestData extends DetailRequestData
{
    public readonly ?int $limit;

    /**
     * @param  string|array<string>  $primaryKey
     */
    public function __construct(HistoryRequest $request, string $mainEntity, array $validated, string|array $primaryKey, ?string $module = null)
    {
        parent::__construct($request, $mainEntity, $validated, $primaryKey, $module);
        $this->limit = isset($validated['limit']) ? (int) $validated['limit'] : null;
    }
}
