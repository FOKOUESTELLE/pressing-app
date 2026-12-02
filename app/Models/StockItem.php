<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockItem extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'quantity_available',
        'minimum_quantity',
        'unit',
        'establishment_id',
    ];

    protected $casts = [
        'quantity_available' => 'decimal:2',
        'minimum_quantity' => 'decimal:2',
    ];

    public function establishment()
    {
        return $this->belongsTo(Establishment::class);
    }

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }
}