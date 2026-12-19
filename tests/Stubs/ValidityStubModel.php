<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasValidity;

class ValidityStubModel extends Model
{
    use HasValidity;

    protected $table = 'validity_stub';

    protected $fillable = ['name', 'valid_from', 'valid_to'];

    protected $casts = [
        'valid_from' => 'datetime',
        'valid_to' => 'datetime',
    ];
}
