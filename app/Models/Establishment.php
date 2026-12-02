<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Establishment extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'code',
        'phone',
        'email',
        'address',
        'city',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function tariffs()
    {
        return $this->hasMany(EstablishmentTariff::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function staffAssignments()
    {
        return $this->hasMany(StaffAssignment::class);
    }

    public function cashSessions()
    {
        return $this->hasMany(CashSession::class);
    }

    public function stockItems()
    {
        return $this->hasMany(StockItem::class);
    }
}