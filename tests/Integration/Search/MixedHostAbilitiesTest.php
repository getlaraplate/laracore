<?php

declare(strict_types=1);

use Laraplate\Core\Casts\ListRequestData;
use Laraplate\Core\Services\Crud\CrudService;
use Laraplate\Core\Tests\Stubs\Extensions\ExtensionHostStub;
use Laraplate\Core\Tests\Stubs\Extensions\FirstExtenderStub;
use Laraplate\Core\Tests\Support\DefaultFilteredSearchFixture;
use Laraplate\Core\Tests\Support\ExtensionFixture;
use Laraplate\Core\Tests\Support\FakeVectorProfile;

/*
 * A host list that includes its extended rows returns each of them as its extender: the key of such a row is the
 * extender's own, so evaluating it against the host would flag a different row. The abilities are not evaluated there.
 */

beforeEach(function (): void {
    FakeVectorProfile::none();
    config()->set('permission.roles.superadmin', 'superadmin');
    ExtensionFixture::setUp();
});

afterEach(function (): void {
    ExtensionFixture::tearDown();
});

/**
 * @param  array<string, mixed>  $properties
 */
function mixedHostAbilitiesList(array $properties): Laraplate\Core\Services\Crud\DTOs\CrudResult
{
    $data = DefaultFilteredSearchFixture::requestData(ListRequestData::class, new ExtensionHostStub, null, ['abilities' => ['update'], ...$properties]);

    return app(CrudService::class)->list($data);
}

it('leaves the abilities out of a host list that includes extended rows', function (): void {
    ExtensionFixture::row('needle plain');
    ExtensionFixture::row('needle first gold', FirstExtenderStub::ALIAS, 'gold');

    $result = mixedHostAbilitiesList(['with_extended' => true]);

    expect($result->data)->toHaveCount(2)
        ->and($result->meta->abilities)->toBe([]);

    foreach ($result->data as $row) {
        expect($row->getAttributes())->not->toHaveKey('_abilities');
    }
});

it('still answers the abilities of a host list without the extended rows', function (): void {
    ExtensionFixture::row('needle plain');
    ExtensionFixture::row('needle first gold', FirstExtenderStub::ALIAS, 'gold');

    $result = mixedHostAbilitiesList(['with_extended' => false]);

    expect($result->data)->toHaveCount(1)
        ->and($result->meta->abilities)->toBe(['update'])
        ->and($result->data->first()->getAttribute('_abilities'))->toBe(['update' => true]);
});
