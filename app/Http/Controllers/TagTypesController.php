<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laraplate\Core\Helpers\ResponseBuilder;
use Laraplate\Core\Services\TagTypeDefinition;
use Laraplate\Core\Services\TagTypeRegistry;

/**
 * Read-only endpoint listing the registered tag types with their translated label and icons.
 */
final class TagTypesController extends Controller
{
    public function __construct(
        private readonly TagTypeRegistry $registry,
    ) {
        parent::__construct();
    }

    public function index(Request $request): JsonResponse
    {
        $response = new ResponseBuilder($request);
        $response->setData(array_map(
            static fn (TagTypeDefinition $definition): array => [
                'type' => $definition->type,
                'label' => __($definition->labelKey),
                'heroicon' => $definition->heroicon,
                'lucide' => $definition->lucide,
            ],
            $this->registry->all(),
        ));

        return $response->json();
    }
}
