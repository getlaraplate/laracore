<?php

declare(strict_types=1);

use Laraplate\Core\Authorization\RetrievedSelectGuard;

it('suppresses only within the callback scope', function (): void {
    expect(RetrievedSelectGuard::isSuppressed('Acme\\Foo'))->toBeFalse();

    $inside = RetrievedSelectGuard::without('Acme\\Foo', function (): bool {
        return RetrievedSelectGuard::isSuppressed('Acme\\Foo');
    });

    expect($inside)->toBeTrue()
        ->and(RetrievedSelectGuard::isSuppressed('Acme\\Foo'))->toBeFalse();
});

it('restores the suppression state even when the callback throws', function (): void {
    expect(fn () => RetrievedSelectGuard::without('Acme\\Bar', function (): void {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class);

    expect(RetrievedSelectGuard::isSuppressed('Acme\\Bar'))->toBeFalse();
});

it('keeps suppression until the outermost nested scope exits', function (): void {
    RetrievedSelectGuard::without('Acme\\Baz', function (): void {
        RetrievedSelectGuard::without('Acme\\Baz', function (): void {
            expect(RetrievedSelectGuard::isSuppressed('Acme\\Baz'))->toBeTrue();
        });

        // Still suppressed: the outer scope has not exited yet.
        expect(RetrievedSelectGuard::isSuppressed('Acme\\Baz'))->toBeTrue();
    });

    expect(RetrievedSelectGuard::isSuppressed('Acme\\Baz'))->toBeFalse();
});

it('scopes suppression to the exact class, not siblings', function (): void {
    RetrievedSelectGuard::without('Acme\\Main', function (): void {
        expect(RetrievedSelectGuard::isSuppressed('Acme\\Main'))->toBeTrue()
            ->and(RetrievedSelectGuard::isSuppressed('Acme\\Relation'))->toBeFalse();
    });
});

it('suppresses every class within a system read, and nothing after it, even when it throws', function (): void {
    $inside = RetrievedSelectGuard::forSystemRead(fn (): array => [
        RetrievedSelectGuard::isSuppressed('Acme\\Main'),
        RetrievedSelectGuard::isSuppressed('Acme\\Relation'),
    ]);

    expect($inside)->toBe([true, true])
        ->and(RetrievedSelectGuard::isSuppressed('Acme\\Main'))->toBeFalse();

    expect(fn () => RetrievedSelectGuard::forSystemRead(function (): void {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class);

    expect(RetrievedSelectGuard::isSuppressed('Acme\\Main'))->toBeFalse();
});

it('suppresses every class but the searched one while a search runs, and nothing after it, even when it throws', function (): void {
    $suppressed = static fn (): array => [
        RetrievedSelectGuard::isSuppressed('Acme\\Main'),
        RetrievedSelectGuard::isSuppressed('Acme\\Relation'),
    ];

    expect(RetrievedSelectGuard::forSearchedRows('Acme\\Main', $suppressed))->toBe([false, true])
        ->and($suppressed())->toBe([false, false]);

    // A search inside a search keeps the check on both classes, and a class whose check was lifted stays lifted.
    expect(RetrievedSelectGuard::forSearchedRows('Acme\\Relation', static fn (): array => RetrievedSelectGuard::forSearchedRows('Acme\\Main', $suppressed)))->toBe([false, false])
        ->and(RetrievedSelectGuard::without('Acme\\Main', static fn (): array => RetrievedSelectGuard::forSearchedRows('Acme\\Main', $suppressed)))->toBe([true, true]);

    expect(static fn (): mixed => RetrievedSelectGuard::forSearchedRows('Acme\\Main', static function (): never {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    expect($suppressed())->toBe([false, false]);
});
