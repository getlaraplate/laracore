<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Laraplate\Core\Tests\Stubs\FakeModuleTree;
use Laraplate\Core\Tests\Stubs\Overrides\BlogModuleServiceProvider;

beforeEach(function (): void {
    $this->previousModulesConfig = config('modules');
    config()->set('modules.paths.app_folder', 'app/');
    config()->set('modules.paths.generator.provider.path', 'app/Providers');
    config()->set('modules.paths.generator.component-class.path', 'app/View/Components');
    config()->set('modules.paths.generator.command.path', 'app/Console');

    $this->tree = new FakeModuleTree(Container::getInstance())
        ->module('Blog', 'blog', 'Acme\\Blog')
        ->classFile('Blog', 'app/Console/BlogPingCommand.php', 'Acme\\Blog\\Console\\BlogPingCommand', Command::class)
        ->classFile('Blog', 'app/Console/BlogConsoleHelper.php', 'Acme\\Blog\\Console\\BlogConsoleHelper')
        ->install();

    $this->provider = new BlogModuleServiceProvider(Container::getInstance());
});

afterEach(function (): void {
    $this->tree->cleanUp();
    config()->set('modules', $this->previousModulesConfig);
});

it('places the providers of a module under the root the module declares', function (): void {
    expect($this->provider->publicProviderNamespace())->toBe('Acme\\Blog\\Providers');
});

it('places the class components of a module under the root the module declares', function (): void {
    expect($this->provider->publicComponentNamespace())->toBe('Acme\\Blog\\View\\Components');
});

it('follows the generator paths of the modules configuration', function (): void {
    config()->set('modules.paths.generator.provider.path', 'app/Boot/Providers');

    expect($this->provider->publicProviderNamespace())->toBe('Acme\\Blog\\Boot\\Providers');
});

it('builds the command classes of a folder from the root the module declares', function (): void {
    expect($this->provider->publicCommandClassesIn('app/Console'))->toBe(['Acme\\Blog\\Console\\BlogPingCommand']);
});
