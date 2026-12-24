<?php

declare(strict_types=1);

namespace Laraplate\Core\Actions\Settings;

use Illuminate\Support\Facades\App;
use Laraplate\Core\Services\Translation\TranslationCatalogService;

final readonly class GetTranslationsAction
{
    public function __construct(private TranslationCatalogService $translationService) {}

    public function __invoke(?string $lang = null): array
    {
        $defaultLocale = App::getLocale();

        return $this->translationService->buildTranslations($lang, $defaultLocale);
    }
}
