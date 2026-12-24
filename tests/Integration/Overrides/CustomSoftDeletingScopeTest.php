<?php

declare(strict_types=1);

use Laraplate\Core\Models\Setting;
use Laraplate\Core\Overrides\CustomSoftDeletingScope;

it('applies scope with is_deleted false', function (): void {
    $scope = new CustomSoftDeletingScope();
    $model = new Setting();
    $builder = Setting::query();

    $scope->apply($builder, $model);

    $sql = $builder->toSql();
    expect($sql)->toContain('is_deleted');
    expect($builder->getBindings())->toContain(false);
});

it('adds withoutTrashed macro when extend is invoked', function (): void {
    $scope = new CustomSoftDeletingScope();
    $builder = Setting::query();
    $ref = new ReflectionClass($scope);
    $method = $ref->getMethod('addWithoutTrashed');
    $method->invoke($scope, $builder);

    expect($builder->getMacro('withoutTrashed'))->not->toBeNull();
});

it('adds onlyTrashed macro when extend is invoked', function (): void {
    $scope = new CustomSoftDeletingScope();
    $builder = Setting::query();
    $ref = new ReflectionClass($scope);
    $method = $ref->getMethod('addOnlyTrashed');
    $method->invoke($scope, $builder);

    expect($builder->getMacro('onlyTrashed'))->not->toBeNull();
});

it('withoutTrashed macro adds is_deleted false condition', function (): void {
    $scope = new CustomSoftDeletingScope();
    $builder = Setting::query();

    $ref = new ReflectionClass($scope);
    $method = $ref->getMethod('addWithoutTrashed');
    $method->invoke($scope, $builder);

    $result = $builder->withoutTrashed();

    $sql = $result->toSql();
    expect($sql)->toContain('is_deleted')
        ->and($result->getBindings())->toContain(false);
});

it('onlyTrashed macro adds is_deleted true condition', function (): void {
    $scope = new CustomSoftDeletingScope();
    $builder = Setting::query();

    $ref = new ReflectionClass($scope);
    $method = $ref->getMethod('addOnlyTrashed');
    $method->invoke($scope, $builder);

    $result = $builder->onlyTrashed();

    $sql = $result->toSql();
    expect($sql)->toContain('is_deleted')
        ->and($result->getBindings())->toContain(true);
});
