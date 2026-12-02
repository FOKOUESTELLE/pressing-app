<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CashSession extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'opening_balance',
        'closing_balance',
        'opened_at',
        'closed_at',
        'status',
        'user_id',
        'establishment_id',
    ];

    protected $casts = [
        'opening_balance' => 'integer',
        'closing_balance' => 'integer',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function establishment()
    {
        return $this->belongsTo(Establishment::class);
    }

    public function transactions()
    {
        return $this->hasMany(CashTransaction::class);
    }
}
