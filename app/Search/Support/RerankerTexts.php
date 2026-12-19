<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Support;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Search\Contracts\IProvidesRerankerText;

/**
 * The text a reranker (or an anchor scorer) reads for each hit: what the model provides in the language of
 * the search, else the title or name and body, content or description the hit itself carries.
 */
final class RerankerTexts
{
    /**
     * @param  list<array{id: int|string, source: array<string, mixed>, ...}>  $hits
     * @return array<string, string> the trimmed texts keyed by hit id; a hit with no text is left out
     */
    public static function forHits(Model $model, array $hits, string $locale): array
    {
        $provided = [];

        if ($model instanceof IProvidesRerankerText) {
            foreach ($model::rerankerTexts(array_column($hits, 'id'), $locale) as $key => $text) {
                $provided[(string) $key] = mb_trim($text);
            }
        }

        $texts = [];

        foreach ($hits as $hit) {
            $id = (string) $hit['id'];
            $text = $provided[$id] ?? '';

            if ($text === '') {
                $text = self::fromSource($hit['source']);
            }

            if ($text !== '') {
                $texts[$id] = $text;
            }
        }

        return $texts;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private static function fromSource(array $source): string
    {
        $title = self::scalar($source, 'title') ?: self::scalar($source, 'name');
        $body = self::scalar($source, 'body') ?: self::scalar($source, 'content') ?: self::scalar($source, 'description');

        return mb_trim($title . ' ' . $body);
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private static function scalar(array $source, string $key): string
    {
        if (! isset($source[$key]) || ! is_scalar($source[$key])) {
            return '';
        }

        return (string) $source[$key];
    }
}
