<?php

declare(strict_types=1);

namespace Laraplate\Core\ApplicationContent\Data;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class AnalysisPerspective
{
    public string $key;

    public string $label;

    public string $description;

    public function __construct(string $key, string $label, string $description)
    {
        $this->key = Str::slug(mb_trim($key));
        $this->label = mb_trim($label);
        $this->description = mb_trim($description);

        if ($this->key === '' || $this->label === '') {
            throw new InvalidArgumentException('Analysis perspective is invalid.');
        }
    }
}
