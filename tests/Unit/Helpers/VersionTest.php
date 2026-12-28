<?php

declare(strict_types=1);

it('answers the version of Core, which is the version of Laraplate, whatever application hosts it', function (): void {
    $core = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true);

    expect($core['name'])->toBe('getlaraplate/laracore')
        ->and($core['version'])->toMatch('/^v\d+\.\d+\.\d+$/')
        ->and(version())->toBe($core['version']);
});
