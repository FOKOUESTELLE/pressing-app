<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class EstablishmentTariff extends Model
{
    use SoftDeletes;
    
    protected $fillable = [
        'establishment_id',
        'category_id',
        'clothing_type',
        'processing_type',
        'unit_price',
        'is_active',
    ];

    protected $casts = [
        'unit_price' => 'integer',
        'is_active' => 'boolean',
    ];

    public function establishment()
    {
        return $this->belongsTo(Establishment::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class, 'tariff_id');
    }
}

