<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
        ];
    }

    /**
     * The positions of this order.
     * Only includes positions with variant that are tracked by this system.
     */
    public function positions(): HasMany
    {
        return $this->hasMany(OrderPosition::class);
    }
}
