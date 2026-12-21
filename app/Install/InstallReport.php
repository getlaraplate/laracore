<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

/**
 * Collects what the install command plans to write, as a path and a unified diff, and the instructions it
 * prints. Under `--pretend` the command prints the report and writes nothing.
 */
final class InstallReport
{
    /**
     * @var array<string, string>
     */
    private array $writes = [];

    /**
     * @var list<string>
     */
    private array $instructions = [];

    /**
     * A unified diff with a single hunk covering the lines that differ, with no context lines.
     */
    public static function diff(string $path, string $before, string $after): string
    {
        $old = $before === '' ? [] : explode("\n", mb_rtrim($before, "\n"));
        $new = $after === '' ? [] : explode("\n", mb_rtrim($after, "\n"));

        $start = 0;

        while ($start < count($old) && $start < count($new) && $old[$start] === $new[$start]) {
            $start++;
        }

        $oldEnd = count($old);
        $newEnd = count($new);

        while ($oldEnd > $start && $newEnd > $start && $old[$oldEnd - 1] === $new[$newEnd - 1]) {
            $oldEnd--;
            $newEnd--;
        }

        $removed = array_slice($old, $start, $oldEnd - $start);
        $added = array_slice($new, $start, $newEnd - $start);

        $lines = [
            $before === '' ? '--- /dev/null' : '--- a/' . $path,
            '+++ b/' . $path,
            sprintf('@@ -%d,%d +%d,%d @@', $removed === [] ? $start : $start + 1, count($removed), $added === [] ? $start : $start + 1, count($added)),
        ];

        foreach ($removed as $line) {
            $lines[] = '-' . $line;
        }

        foreach ($added as $line) {
            $lines[] = '+' . $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Record a planned write with its diff. A path planned twice keeps the last diff.
     */
    public function plan(string $path, string $diff): void
    {
        $this->writes[$path] = $diff;
    }

    /**
     * Record a planned write from the old and the new content of the file. An empty old content is a new file.
     */
    public function planFile(string $path, string $before, string $after): void
    {
        $this->plan($path, self::diff($path, $before, $after));
    }

    /**
     * Record a line the command prints for the user to act on.
     */
    public function instruct(string $instruction): void
    {
        $this->instructions[] = $instruction;
    }

    /**
     * The planned writes, keyed by path.
     *
     * @return array<string, string>
     */
    public function writes(): array
    {
        return $this->writes;
    }

    /**
     * The recorded instructions, in order.
     *
     * @return list<string>
     */
    public function instructions(): array
    {
        return $this->instructions;
    }

    /**
     * Whether nothing was planned and nothing was recorded.
     */
    public function isEmpty(): bool
    {
        return $this->writes === [] && $this->instructions === [];
    }

    /**
     * The report as printable lines: each diff, then each instruction.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ($this->writes as $diff) {
            array_push($lines, ...explode("\n", mb_rtrim($diff, "\n")));
        }

        return [...$lines, ...$this->instructions];
    }
}
