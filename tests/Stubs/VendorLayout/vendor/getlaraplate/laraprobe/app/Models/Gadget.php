<?php

declare(strict_types=1);

namespace Laraplate\Probe\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A model of the vendor-layout fixture module: its own methods are Laraplate code although its file sits under a
 * vendor directory, while the methods it takes from the framework are not.
 */
final class Gadget extends Model
{
    use SoftDeletes;

    protected $table = 'probe_gadgets';

    /**
     * A computed value declared by the module itself.
     */
    public function label(): string
    {
        return 'gadget';
    }
}
