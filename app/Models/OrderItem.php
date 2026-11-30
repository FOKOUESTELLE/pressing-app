<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OrderItem extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'quantity',
        'unit_price',
        'subtotal',
        'description',
        'order_id',
        'category_id',
        'tariff_id',
        'clothing_type',
        'processing_type',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'integer',
        'subtotal' => 'integer',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function tariff()
    {
        return $this->belongsTo(EstablishmentTariff::class, 'tariff_id');
    }
}