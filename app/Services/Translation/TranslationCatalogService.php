<?php

declare(strict_types=1);

namespace Laraplate\Core\Services\Translation;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

final readonly class TranslationCatalogService
{
    public function __construct(
        private ?Closure $languagesProvider = null,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function buildTranslations(?string $lang, string $defaultLocale): array
    {
        $languages = $this->getLanguages($defaultLocale);
        $translations = [];

        // Every module ships its own lang/{locale} directory: merge them all per locale
        // (app.php from Core, mes.php from MES, …) instead of letting the last one win.
        foreach ($languages as $language) {
            $shortName = explode(DIRECTORY_SEPARATOR, $language);
            $shortName = array_pop($shortName);

            if ($lang && $shortName !== $lang && $shortName !== $defaultLocale) {
                continue;
            }

            $translations[$shortName] = array_merge($translations[$shortName] ?? [], $this->mergeLanguageFiles($language));
        }

        // Non-default locales fall back to the default locale leaf by leaf.
        if (array_key_exists($defaultLocale, $translations)) {
            foreach (array_keys($translations) as $shortName) {
                if ($shortName !== $defaultLocale) {
                    $translations[$shortName] = array_merge($translations[$defaultLocale], $translations[$shortName]);
                }
            }
        }

        if ($lang) {
            $translations = array_intersect_key($translations, [$lang => true]);
        }

        if (! in_array($lang, [null, '', '0'], true)) {
            return head($translations);
        }

        return $translations;
    }

    /**
     * @return array<int,string>
     */
    public function getLanguages(string $defaultLocale): array
    {
        $languages = $this->languagesProvider instanceof Closure ? ($this->languagesProvider)() : translations(true, true);

        usort($languages, function (string $a, string $b) use ($defaultLocale): int {
            if (Str::endsWith($a, DIRECTORY_SEPARATOR . $defaultLocale)) {
                return -1;
            }

            if (Str::endsWith($b, DIRECTORY_SEPARATOR . $defaultLocale)) {
                return 1;
            }

            return $a <=> $b;
        });

        return $languages;
    }

    /**
     * @return array<string,mixed>
     */
    public function mergeLanguageFiles(string $language): array
    {
        $translations = [];

        /** @var array<int,string> $files */
        $files = glob($language . '/*.php');

        foreach ($files as $file) {
            $contents = include $file;
            $translations[basename($file, '.php')] = $contents;
        }

        return Arr::dot($translations);
    }
}
