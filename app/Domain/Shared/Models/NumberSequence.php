<?php

namespace App\Domain\Shared\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The last issued value of a named counter, e.g. "stock_doc:2026".
 */
class NumberSequence extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_value' => 'integer',
        ];
    }
}
