<?php

declare(strict_types=1);

use Laraplate\Core\Import\Enums\ImportFailureKind;
use Laraplate\Core\Import\Enums\ImportFailureStage;
use Laraplate\Core\Import\Exceptions\ImportRunStoppedException;
use Laraplate\Core\Import\Support\ImportFailureReport;
use Laraplate\Core\Import\ValueObjects\ImportFailure;
use Symfony\Component\Console\Output\BufferedOutput;

function reportFailure(
    string $id,
    string $signature = 'save|integrity',
    ImportFailureKind $kind = ImportFailureKind::Record,
    string $message = 'Integrity constraint violation',
): ImportFailure {
    return new ImportFailure(
        resource: 'stories',
        externalId: $id,
        stage: ImportFailureStage::Save,
        kind: $kind,
        exceptionClass: RuntimeException::class,
        message: $message,
        signature: $signature,
    );
}

it('counts failures and counts them per signature', function (): void {
    $report = new ImportFailureReport;
    $report->start();

    $report->add(reportFailure('1'));
    $report->add(reportFailure('2'));
    $report->add(reportFailure('3', 'fetch|http|404'));

    expect($report->failureCount())->toBe(3)
        ->and($report->countsBySignature())->toBe(['save|integrity' => 2, 'fetch|http|404' => 1])
        ->and($report->counts()['failed'])->toBe(3);
});

it('prints one readable line per failure as it happens', function (): void {
    $output = new BufferedOutput;
    $report = new ImportFailureReport;
    $report->start(output: $output);

    $report->add(reportFailure('74'));

    expect($output->fetch())->toContain('stories 74 [save] record error: Integrity constraint violation');
});

it('stops the run when one signature reaches the threshold, counted over the whole run', function (): void {
    $report = new ImportFailureReport;
    $report->start(maxSameError: 3);

    $report->add(reportFailure('1'));
    $report->created();
    $report->add(reportFailure('2'));
    $report->created();

    expect(fn () => $report->add(reportFailure('3')))
        ->toThrow(ImportRunStoppedException::class, 'Stopped: 3 failures with the same error, stories [save] Integrity constraint violation');

    expect($report->stopReason())->toBe('Stopped: 3 failures with the same error, stories [save] Integrity constraint violation');
});

it('does not add up different errors', function (): void {
    $report = new ImportFailureReport;
    $report->start(maxSameError: 3);

    foreach (range(1, 10) as $index) {
        $report->add(reportFailure((string) $index, "save|error-{$index}"));
    }

    expect($report->failureCount())->toBe(10)
        ->and($report->stopReason())->toBeNull();
});

it('stops at once on a systemic error', function (): void {
    $report = new ImportFailureReport;
    $report->start();

    expect(fn () => $report->add(reportFailure('1', 'save|unknown', ImportFailureKind::Systemic, 'CMS preset not found')))
        ->toThrow(ImportRunStoppedException::class, 'Stopped: systemic error, stories 1 [save] CMS preset not found');
});

it('keeps the error that stopped the run as the cause of the stop', function (): void {
    $report = new ImportFailureReport;
    $report->start();
    $cause = new LogicException('CMS preset not found');

    try {
        $report->add(reportFailure('1', 'save|unknown', ImportFailureKind::Systemic, 'CMS preset not found'), $cause);
    } catch (ImportRunStoppedException $stop) {
    }

    expect($stop->getPrevious())->toBe($cause);
});

it('stops on the first failure with fail-fast', function (): void {
    $report = new ImportFailureReport;
    $report->start(failFast: true);

    expect(fn () => $report->add(reportFailure('1')))
        ->toThrow(ImportRunStoppedException::class, 'Stopped: --fail-fast, stories 1 [save] Integrity constraint violation');
});

it('starts every run from zero', function (): void {
    $report = new ImportFailureReport;
    $report->start();
    $report->add(reportFailure('1'));
    $report->created();
    $report->keptLocally('stories', '9');

    $report->start();

    expect($report->failureCount())->toBe(0)
        ->and($report->counts())->toBe(['created' => 0, 'updated' => 0, 'unchanged' => 0, 'kept_locally' => 0, 'skipped' => 0, 'failed' => 0])
        ->and($report->keptLocallyRecords())->toBe([])
        ->and($report->hasEntries())->toBeFalse();
});

it('counts every outcome and lists the records kept because edited locally', function (): void {
    $report = new ImportFailureReport;
    $report->start();

    $report->created();
    $report->created();
    $report->updated();
    $report->unchanged();
    $report->skipped();
    $report->keptLocally('stories', '9');

    expect($report->counts())->toBe(['created' => 2, 'updated' => 1, 'unchanged' => 1, 'kept_locally' => 1, 'skipped' => 1, 'failed' => 0])
        ->and($report->keptLocallyRecords())->toBe([['resource' => 'stories', 'external_id' => '9']])
        ->and($report->hasEntries())->toBeTrue();
});

it('writes the json report with counts, kept records, failures and the stop reason', function (): void {
    $report = new ImportFailureReport;
    $report->start(maxSameError: 1);
    $report->created();
    $report->keptLocally('stories', '9');

    try {
        $report->add(reportFailure('74'));
    } catch (ImportRunStoppedException) {
        // The threshold of one stops the run on the first failure.
    }

    $path = tempnam(sys_get_temp_dir(), 'import-report-');
    $report->writeJson($path);
    $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    unlink($path);

    expect($json)->toBe([
        'stopped' => 'Stopped: 1 failures with the same error, stories [save] Integrity constraint violation',
        'counts' => ['created' => 1, 'updated' => 0, 'unchanged' => 0, 'kept_locally' => 1, 'skipped' => 0, 'failed' => 1],
        'kept_locally' => [['resource' => 'stories', 'external_id' => '9']],
        'failures' => [[
            'resource' => 'stories',
            'external_id' => '74',
            'stage' => 'save',
            'kind' => 'record',
            'exception' => RuntimeException::class,
            'message' => 'Integrity constraint violation',
            'signature' => 'save|integrity',
        ]],
    ]);
});
