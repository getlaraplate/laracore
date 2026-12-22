<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use function Laravel\Prompts\confirm;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * What the install steps may do with the terminal: print, and ask only when the run is interactive.
 * A pretend run is not interactive: it asks nothing and takes every default.
 */
final readonly class InstallConsole
{
    private Factory $components;

    public function __construct(private OutputStyle $output, private bool $interactive)
    {
        $this->components = new Factory($output);
    }

    /**
     * Whether the steps may ask.
     */
    public function interactive(): bool
    {
        return $this->interactive;
    }

    /**
     * Ask a yes or no question. Without interaction the default is the answer.
     */
    public function confirm(string $question, bool $default): bool
    {
        return $this->interactive ? confirm($question, default: $default) : $default;
    }

    /**
     * Print text as it is, with no console markup.
     */
    public function line(string $text): void
    {
        $this->output->writeln(OutputFormatter::escape($text));
    }

    /**
     * Print a chunk of a child process's output as it arrives, with no console markup.
     */
    public function write(string $chunk): void
    {
        $this->output->write(OutputFormatter::escape($chunk));
    }

    /**
     * Print every line of a diff or a snippet as it is.
     *
     * @param  list<string>  $lines
     */
    public function lines(array $lines): void
    {
        foreach ($lines as $line) {
            $this->line($line);
        }
    }

    /**
     * Print a line in the style of Laravel's info component.
     */
    public function info(string $message): void
    {
        $this->components->info(OutputFormatter::escape($message));
    }

    /**
     * Print a line in the style of Laravel's warning component.
     */
    public function warn(string $message): void
    {
        $this->components->warn(OutputFormatter::escape($message));
    }
}
