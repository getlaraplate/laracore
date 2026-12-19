<?php

declare(strict_types=1);

namespace Laraplate\Core\Actions\Settings;

use Laraplate\Core\Services\Docs\VersionService;

final readonly class GetVersionInfoAction
{
    public function __construct(private VersionService $versionService) {}

    public function __invoke(): array
    {
        $hash = $this->versionService->getCurrentCommitHash();

        return [
            'version' => $this->versionService->getCurrentPackageVersion(),
            'commit' => $hash,
            'date' => $this->versionService->getCommitDate($hash),
        ];
    }
}
