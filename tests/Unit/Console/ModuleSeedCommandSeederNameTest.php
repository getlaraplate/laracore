<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Laraplate\Core\Console\ModuleSeedCommand;
use Laraplate\Core\Tests\Stubs\FakeModuleTree;

beforeEach(function (): void {
    $this->previousSeederConfig = config('modules.paths.generator.seeder');
    $this->previousNamespace = config('modules.namespace');
    config()->set('modules.namespace', 'Modules');
    config()->set('modules.paths.generator.seeder', ['path' => 'database/seeders', 'generate' => true]);

    $this->tree = new FakeModuleTree(Container::getInstance())
        ->module('Blog', 'blog', 'Acme\\Blog')
        ->install();

    $this->command = new ModuleSeedCommand();
    $this->command->setLaravel(Container::getInstance());
});

afterEach(function (): void {
    $this->tree->cleanUp();
    config()->set('modules.paths.generator.seeder', $this->previousSeederConfig);
    config()->set('modules.namespace', $this->previousNamespace);
});

it('names the seeder of a module under the root the module declares', function (): void {
    expect($this->command->getSeederName('Blog'))->toBe('Acme\\Blog\\Database\\Seeders\\BlogDatabaseSeeder')
        ->and($this->command->getSeederNames('Blog'))->toBe(['Acme\\Blog\\Database\\Seeders\\BlogDatabaseSeeder']);
});

it('names the development seeder of a module under the same root', function (): void {
    $dev_seeder = new ReflectionMethod(ModuleSeedCommand::class, 'devSeederClass')->invoke($this->command, 'Blog');

    expect($dev_seeder)->toBe('Acme\\Blog\\Database\\Seeders\\DevBlogDatabaseSeeder');
});
