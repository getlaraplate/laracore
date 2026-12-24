<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Search\Engines\DatabaseEngine;
use Laravel\Scout\Searchable;

final class DatabaseEngineSQLiteVectorSearchUser extends Model
{
    use Searchable;

    protected $table = 'users';

    protected $guarded = [];

    public function searchableUsing(): DatabaseEngine
    {
        return new DatabaseEngine();
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => (string) $this->getKey(),
            'username' => (string) $this->getAttribute('username'),
            'email' => (string) $this->getAttribute('email'),
        ];
    }
}
