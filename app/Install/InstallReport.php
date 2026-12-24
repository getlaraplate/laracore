<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

/**
 * Collects what the install command plans to write, as a path, a unified diff and the new content, what else it
 * would do, and the instructions for the user. Under `--pretend` the command prints the report and writes nothing;
 * on a real run it prints each step's instructions after the step has applied, and the descriptions not at all.
 */
final class InstallReport
{
    /**
     * The unchanged lines a hunk shows around each change.
     */
    public const int CONTEXT = 3;

    /**
     * Above this many line pairs the changed middle of two files is shown removed and added whole.
     */
    private const int MAX_COMPARISONS = 250_000;

    /**
     * @var array<string, PlannedWrite>
     */
    private array $writes = [];

    /**
     * The instructions and the descriptions, in the order they were recorded.
     *
     * @var list<array{text: string, snippet: list<string>, instruction: bool}>
     */
    private array $entries = [];

    /**
     * A unified diff: one hunk per group of changes, with `CONTEXT` unchanged lines around each, and the
     * `\ No newline at end of file` marker where a last line lacks one. Equal contents give an empty string.
     */
    public static function diff(string $path, string $before, string $after): string
    {
        $operations = self::operations(self::split($before), self::split($after));
        $changed = array_keys(array_filter($operations, static fn (array $operation): bool => $operation[0] !== ' '));

        if ($changed === []) {
            return '';
        }

        $lines = [$before === '' ? '--- /dev/null' : '--- a/' . $path, '+++ b/' . $path];

        foreach (self::hunks($changed, count($operations)) as [$from, $to]) {
            array_push($lines, ...self::hunk($operations, $from, $to));
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Record a planned write from the old and the new content of the file. An empty old content is a new file.
     * A path planned twice keeps the last plan.
     */
    public function planFile(string $path, string $before, string $after): PlannedWrite
    {
        return $this->writes[$path] = new PlannedWrite($path, self::diff($path, $before, $after), $after);
    }

    /**
     * Record a message for the user to act on, with the lines of code or configuration that go with it.
     * It is printed on every run.
     *
     * @param  list<string>  $snippet
     */
    public function instruct(string $instruction, array $snippet = []): void
    {
        $this->entries[] = ['text' => $instruction, 'snippet' => $snippet, 'instruction' => true];
    }

    /**
     * Record something a step would do besides writing a planned file, such as running a command. It is printed
     * only under `--pretend`: on a real run the step says what it did.
     */
    public function describe(string $action): void
    {
        $this->entries[] = ['text' => $action, 'snippet' => [], 'instruction' => false];
    }

    /**
     * A mark of what has been recorded so far, for `instructionsSince()`.
     */
    public function mark(): int
    {
        return count($this->entries);
    }

    /**
     * The instructions recorded after the mark, with their snippets: what a step asks of the user.
     *
     * @return list<array{message: string, snippet: list<string>}>
     */
    public function instructionsSince(int $mark): array
    {
        $instructions = [];

        foreach (array_slice($this->entries, $mark) as $entry) {
            if ($entry['instruction']) {
                $instructions[] = ['message' => $entry['text'], 'snippet' => $entry['snippet']];
            }
        }

        return $instructions;
    }

    /**
     * The diffs of the planned writes, keyed by path.
     *
     * @return array<string, string>
     */
    public function writes(): array
    {
        return array_map(static fn (PlannedWrite $write): string => $write->diff, $this->writes);
    }

    /**
     * The recorded instructions and descriptions as lines, in order, each snippet after its instruction.
     *
     * @return list<string>
     */
    public function instructions(): array
    {
        $lines = [];

        foreach ($this->entries as $entry) {
            array_push($lines, $entry['text'], ...$entry['snippet']);
        }

        return $lines;
    }

    /**
     * Whether nothing was planned and nothing was recorded.
     */
    public function isEmpty(): bool
    {
        return $this->writes === [] && $this->entries === [];
    }

    /**
     * The report as printable lines: each diff, then each instruction and description.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ($this->writes as $write) {
            array_push($lines, ...explode("\n", mb_rtrim($write->diff, "\n")));
        }

        return [...$lines, ...$this->instructions()];
    }

    /**
     * The lines of a text, each with its line feed; the last one lacks it when the text does not end with one.
     *
     * @return list<string>
     */
    private static function split(string $text): array
    {
        return $text === '' ? [] : (preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * The edit script from the old lines to the new: a longest common subsequence of the lines between the common
     * head and tail. In each run of changes the removed lines come before the added ones.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{0: string, 1: string}>
     */
    private static function operations(array $old, array $new): array
    {
        $head = 0;

        while ($head < count($old) && $head < count($new) && $old[$head] === $new[$head]) {
            $head++;
        }

        $tail = 0;

        while ($tail < count($old) - $head && $tail < count($new) - $head && $old[count($old) - 1 - $tail] === $new[count($new) - 1 - $tail]) {
            $tail++;
        }

        $oldMiddle = array_slice($old, $head, count($old) - $head - $tail);
        $newMiddle = array_slice($new, $head, count($new) - $head - $tail);
        $operations = array_map(static fn (string $line): array => [' ', $line], array_slice($old, 0, $head));

        array_push($operations, ...self::grouped(self::middle($oldMiddle, $newMiddle)));

        foreach (array_slice($old, count($old) - $tail) as $line) {
            $operations[] = [' ', $line];
        }

        return $operations;
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{0: string, 1: string}>
     */
    private static function middle(array $old, array $new): array
    {
        $rows = count($old);
        $columns = count($new);

        if ($rows * $columns > self::MAX_COMPARISONS) {
            return [
                ...array_map(static fn (string $line): array => ['-', $line], $old),
                ...array_map(static fn (string $line): array => ['+', $line], $new),
            ];
        }

        $common = array_fill(0, $rows + 1, array_fill(0, $columns + 1, 0));

        for ($i = $rows - 1; $i >= 0; $i--) {
            for ($j = $columns - 1; $j >= 0; $j--) {
                $common[$i][$j] = $old[$i] === $new[$j] ? $common[$i + 1][$j + 1] + 1 : max($common[$i + 1][$j], $common[$i][$j + 1]);
            }
        }

        $operations = [];
        $i = 0;
        $j = 0;

        while ($i < $rows || $j < $columns) {
            if ($i < $rows && $j < $columns && $old[$i] === $new[$j]) {
                $operations[] = [' ', $old[$i++]];
                $j++;
            } elseif ($i < $rows && ($j === $columns || $common[$i + 1][$j] >= $common[$i][$j + 1])) {
                $operations[] = ['-', $old[$i++]];
            } else {
                $operations[] = ['+', $new[$j++]];
            }
        }

        return $operations;
    }

    /**
     * Reorder each run of changes so that its removed lines come first.
     *
     * @param  list<array{0: string, 1: string}>  $operations
     * @return list<array{0: string, 1: string}>
     */
    private static function grouped(array $operations): array
    {
        $result = [];
        $removed = [];
        $added = [];

        foreach ([...$operations, null] as $operation) {
            if ($operation !== null && $operation[0] === '-') {
                $removed[] = $operation;
            } elseif ($operation !== null && $operation[0] === '+') {
                $added[] = $operation;
            } else {
                array_push($result, ...$removed, ...$added);
                $removed = [];
                $added = [];

                if ($operation !== null) {
                    $result[] = $operation;
                }
            }
        }

        return $result;
    }

    /**
     * The operation ranges of the hunks: changes closer than twice the context share a hunk.
     *
     * @param  list<int>  $changed
     * @return list<array{0: int, 1: int}>
     */
    private static function hunks(array $changed, int $total): array
    {
        $hunks = [];
        $first = $changed[0];
        $last = $changed[0];

        foreach (array_slice($changed, 1) as $index) {
            if ($index - $last - 1 > 2 * self::CONTEXT) {
                $hunks[] = [max(0, $first - self::CONTEXT), min($total - 1, $last + self::CONTEXT)];
                $first = $index;
            }

            $last = $index;
        }

        $hunks[] = [max(0, $first - self::CONTEXT), min($total - 1, $last + self::CONTEXT)];

        return $hunks;
    }

    /**
     * The header and lines of the hunk covering the operations from `$from` to `$to`, both included.
     *
     * @param  list<array{0: string, 1: string}>  $operations
     * @return list<string>
     */
    private static function hunk(array $operations, int $from, int $to): array
    {
        $oldBefore = count(array_filter(array_slice($operations, 0, $from), static fn (array $operation): bool => $operation[0] !== '+'));
        $newBefore = count(array_filter(array_slice($operations, 0, $from), static fn (array $operation): bool => $operation[0] !== '-'));
        $range = array_slice($operations, $from, $to - $from + 1);
        $oldCount = count(array_filter($range, static fn (array $operation): bool => $operation[0] !== '+'));
        $newCount = count(array_filter($range, static fn (array $operation): bool => $operation[0] !== '-'));

        $lines = [sprintf('@@ -%d,%d +%d,%d @@', $oldCount === 0 ? $oldBefore : $oldBefore + 1, $oldCount, $newCount === 0 ? $newBefore : $newBefore + 1, $newCount)];

        foreach ($range as [$kind, $line]) {
            $lines[] = $kind . mb_rtrim($line, "\n");

            if (! str_ends_with($line, "\n")) {
                $lines[] = '\\ No newline at end of file';
            }
        }

        return $lines;
    }
}
