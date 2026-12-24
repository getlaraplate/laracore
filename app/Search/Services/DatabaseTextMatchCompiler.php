<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Services;

use Laraplate\Core\Search\DTOs\TextMatchOptions;
use Laraplate\Core\Support\Db2Drivers;

final readonly class DatabaseTextMatchCompiler
{
    /**
     * Oracle Text's FUZZY score range: 1 to 80.
     */
    private const int ORACLE_FUZZY_MAX_SCORE = 80;

    /**
     * How many expansions Oracle Text may try for one fuzzy term.
     */
    private const int ORACLE_FUZZY_EXPANSIONS = 100;

    /**
     * @param  bool  $oracleTextIndexed  Whether the column carries an Oracle Text CONTEXT index; CONTAINS() needs one.
     * @return array{sql: string, bindings: list<float|string>, degraded: bool}
     */
    public function compile(string $driver, string $column, string $query, TextMatchOptions $options, bool $oracleTextIndexed = false): array
    {
        $portable = $this->like($driver, $column, $options->prefix ? $query . '%' : '%' . $query . '%');
        $typo_requested = $options->typoTolerance && $options->maxEdits > 0 && $options->minimumTermLength <= mb_strlen($query);

        if ($typo_requested && $driver === 'oracle' && $oracleTextIndexed) {
            $text_query = $this->oracleTextQuery($query, $options);

            if ($text_query !== '') {
                return [
                    'sql' => sprintf('(%s OR CONTAINS(%s, ?) > 0)', $portable['sql'], $column),
                    'bindings' => [...$portable['bindings'], $text_query],
                    'degraded' => false,
                ];
            }
        }

        if ($driver !== 'pgsql' || ! $typo_requested) {
            return [
                'sql' => $portable['sql'],
                'bindings' => $portable['bindings'],
                'degraded' => $options->typoTolerance && $options->maxEdits > 0,
            ];
        }

        return [
            'sql' => sprintf('(%s OR strict_word_similarity(LOWER(?), LOWER(CAST(%s AS TEXT))) >= ?)', $portable['sql'], $column),
            'bindings' => [...$portable['bindings'], $query, $options->similarityThreshold],
            'degraded' => false,
        ];
    }

    /**
     * A case-insensitive LIKE of the wrapped column against the pattern.
     *
     * Db2 refuses an untyped parameter marker as the argument of a function (SQL0418), so on Db2 the pattern is
     * lower-cased in PHP and bound bare. Every other driver keeps `LOWER(?)`: the database folds the pattern as it
     * folds the column (ASCII only on SQLite and on a PostgreSQL with the C locale), so the matches do not change.
     *
     * @return array{sql: string, bindings: list<string>}
     */
    public function like(string $driver, string $column, string $pattern): array
    {
        if (Db2Drivers::is($driver)) {
            return ['sql' => sprintf('LOWER(%s) LIKE ?', $column), 'bindings' => [mb_strtolower($pattern)]];
        }

        return ['sql' => sprintf('LOWER(%s) LIKE LOWER(?)', $column), 'bindings' => [$pattern]];
    }

    /**
     * An Oracle Text query: one term per word, FUZZY for words long enough to carry a typo, joined by
     * the options' operator. Words keep letters and digits only and go inside braces, so reserved words
     * (NEAR, AND, ...) and special characters are taken literally. Empty when no word is left.
     */
    private function oracleTextQuery(string $query, TextMatchOptions $options): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY);

        if ($words === false || $words === []) {
            return '';
        }

        $score = max(1, min(self::ORACLE_FUZZY_MAX_SCORE, (int) round($options->similarityThreshold * 100)));
        $terms = array_map(
            fn (string $word): string => $options->minimumTermLength <= mb_strlen($word)
                ? sprintf('fuzzy({%s}, %d, %d, weight)', $word, $score, self::ORACLE_FUZZY_EXPANSIONS)
                : sprintf('{%s}', $word),
            $words,
        );

        return implode($options->operator === 'or' ? ' or ' : ' and ', $terms);
    }
}
