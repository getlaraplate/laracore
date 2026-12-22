<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\PlannedWrite;
use Laraplate\Core\Install\Steps\Concerns\WritesPlannedFiles;
use Override;
use RuntimeException;
use stdClass;

/**
 * Adds the two Composer scripts the Filament assets need, each only when it is missing, after a shown diff and a yes.
 *
 * A command is appended to its existing list in the text of `composer.json`, so nothing else of the file changes.
 * When that is not possible, because the list is missing, empty or a single string, the file is rewritten whole.
 */
final class ComposerScriptsStep implements InstallStep
{
    use WritesPlannedFiles;

    /**
     * The command each script event must run.
     */
    public const array SCRIPTS = [
        'post-autoload-dump' => '@php artisan filament:upgrade',
        'post-update-cmd' => '@php artisan vendor:publish --tag=laravel-assets --ansi --force',
    ];

    /**
     * Printed before the diff of a whole rewrite.
     */
    public const string REWRITE_NOTICE = 'composer.json is rewritten whole: it is encoded again with four-space indentation, every array on its own lines, and slashes and Unicode written as they are.';

    private ?PlannedWrite $change = null;

    private bool $whole = false;

    public function __construct(
        private readonly InstallConsole $console,
        private readonly string $basePath,
    ) {}

    #[Override]
    public function plan(InstallReport $report): void
    {
        $this->change = null;
        $this->whole = false;
        $file = $this->basePath . '/composer.json';
        $before = is_file($file) ? (string) file_get_contents($file) : '';
        $composer = json_decode($before, false);

        if (! $composer instanceof stdClass) {
            $report->instruct('composer.json is missing or is not a JSON object: add these scripts yourself: ' . json_encode(self::SCRIPTS, JSON_UNESCAPED_SLASHES));

            return;
        }

        $missing = [];

        foreach (self::SCRIPTS as $event => $command) {
            $current = $composer->scripts->{$event} ?? [];

            if (! in_array($command, is_array($current) ? $current : [$current], true)) {
                $missing[$event] = $command;
            }
        }

        if ($missing === []) {
            return;
        }

        $rewritten = self::rewritten($composer, $missing);
        $after = self::appended($before, $missing, $rewritten);

        if ($after === null) {
            $after = $rewritten;
            $this->whole = true;
            $report->describe(self::REWRITE_NOTICE);
        }

        $this->change = $report->planFile('composer.json', $before, $after);
    }

    /**
     * @throws RuntimeException when the file cannot be written
     */
    #[Override]
    public function apply(): void
    {
        if (! $this->change instanceof PlannedWrite) {
            return;
        }

        if ($this->whole) {
            $this->console->warn(self::REWRITE_NOTICE);
        }

        $this->changeAfterYes($this->change, 'Add the scripts above yourself, or run php artisan laraplate:install again in a terminal.');
    }

    /**
     * The file encoded again with the commands appended, Composer's way. The decoded file is changed in place.
     *
     * @param  array<string, string>  $missing
     */
    private static function rewritten(stdClass $composer, array $missing): string
    {
        $scripts = $composer->scripts ?? null;
        $scripts = $scripts instanceof stdClass ? $scripts : new stdClass;

        foreach ($missing as $event => $command) {
            $current = $scripts->{$event} ?? [];
            $scripts->{$event} = [...(is_array($current) ? $current : [$current]), $command];
        }

        $composer->scripts = $scripts;

        return json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * The text with each command appended to its list in place, or null when a list cannot be found unambiguously
     * or the result would not decode to the rewritten file. Offsets are in bytes, as `preg_match_all` gives them.
     *
     * @param  array<string, string>  $missing
     */
    private static function appended(string $text, array $missing, string $rewritten): ?string
    {
        foreach ($missing as $event => $command) {
            if (preg_match_all('/"' . preg_quote($event, '/') . '"\s*:\s*\[/', $text, $matches, PREG_OFFSET_CAPTURE) !== 1) {
                return null;
            }

            $open = $matches[0][0][1] + mb_strlen($matches[0][0][0], '8bit') - 1;
            $close = self::closingBracket($text, $open);

            if ($close === null || mb_trim(mb_substr($text, $open + 1, $close - $open - 1, '8bit')) === '') {
                return null;
            }

            $last = $close - 1;

            while (ctype_space($text[$last])) {
                $last--;
            }

            $encoded = json_encode($command, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            if (str_contains(mb_substr($text, $open, $close - $open, '8bit'), "\n")) {
                $newline = mb_strrpos(mb_substr($text, 0, $last, '8bit'), "\n", 0, '8bit');
                $lineStart = $newline === false ? 0 : $newline + 1;
                preg_match('/^[ \t]*/', mb_substr($text, $lineStart, null, '8bit'), $indent);
                $insert = ",\n" . ($indent[0] ?? '') . $encoded;
            } else {
                $insert = ', ' . $encoded;
            }

            $text = substr_replace($text, $insert, $last + 1, 0);
        }

        return json_decode($text, true) === json_decode($rewritten, true) ? $text : null;
    }

    /**
     * The offset of the bracket that closes the one at `$open`, skipping JSON strings.
     */
    private static function closingBracket(string $text, int $open): ?int
    {
        $depth = 0;
        $inString = false;

        for ($index = $open, $length = mb_strlen($text, '8bit'); $index < $length; $index++) {
            $char = $text[$index];

            if ($inString) {
                if ($char === '\\') {
                    $index++;
                } elseif ($char === '"') {
                    $inString = false;
                }
            } elseif ($char === '"') {
                $inString = true;
            } elseif ($char === '[' || $char === '{') {
                $depth++;
            } elseif (($char === ']' || $char === '}') && --$depth === 0) {
                return $index;
            }
        }

        return null;
    }
}
