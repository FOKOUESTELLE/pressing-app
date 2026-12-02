<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;


class Order extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'pickup_address',
        'delivery_address',
        'recovery_mode',
        'status',
        'establishment_id',
    ];

    public const RECAP_STATUSES = [
        'DRAFT',
        'AWAITING_CONFIRMATION',
        'CORRECTION_REQUESTED',
        'CONFIRMED',
    ];

    // protected $casts = [
    //     'order_date' => 'datetime',
    //     'delivery_fee' => 'integer',
    //     'total' => 'integer',
    // ];

    public function customer()
    {
        return $this->belongsTo(User::class, 'customer_id')->withTrashed();
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id')->withTrashed();
    }

    public function establishment()
    {
        return $this->belongsTo(Establishment::class);
    }

     public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }  
    
    public function payments()
    {
       return $this->hasMany(Payment::class);
    }

    public function missions()
    {
         return $this->hasMany(Mission::class);
    }

    public function receipts()
    {
        return $this->hasManyThrough(Receipt::class, Payment::class);
    }

    public function orderProductions()
    {
        return $this->hasMany(OrderProduction::class);
    }

    public function depositReceipt()
    {
        return $this->hasOne(DepositReceipt::class);
    }

    public function complaints()
    {
        return $this->hasMany(Complaint::class);
    }

    public function updateTotal()
    {
        $this->delivery_fee = $this->recovery_mode === 'DELIVERY'
            ? config('pressing.delivery_fee')
            : 0;

        $this->total = (int) $this->orderItems()->sum('subtotal') + $this->delivery_fee;

        $this->save();
    }

    public static function nextOrderNumber(int $establishmentId): string
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException(
                'nextOrderNumber() doit être appelée dans une transaction.'
            );
        }

        $establishment = DB::table('establishments')
            ->where('id', $establishmentId)
            ->first();

        if (!$establishment) {
            throw new \InvalidArgumentException('Établissement introuvable.');
        }

        $year = now()->year;

        DB::table('order_counters')->insertOrIgnore([
            'establishment_id' => $establishmentId,
            'year' => $year,
            'last_number' => 0,
        ]);

        $last = DB::table('order_counters')
            ->where('establishment_id', $establishmentId)
            ->where('year', $year)
            ->lockForUpdate()
            ->value('last_number');

        $next = $last + 1;

        DB::table('order_counters')
            ->where('establishment_id', $establishmentId)
            ->where('year', $year)
            ->update(['last_number' => $next]);

        return sprintf(
            'CMD-%s-%s-%06d',
            $establishment->code,
            now()->format('Ymd'),
            $next
        );
    }

    public function isRecapAwaitingConfirmation(): bool
    {
        return $this->recap_status === 'AWAITING_CONFIRMATION';
    }

    public function getPaymentSummaryAttribute(): array
        {
            $montantPaye = (int) $this->payments()->sum('amount');

            $montantTotal = (int) $this->total;

            $resteAPayer = max(0, $montantTotal - $montantPaye);

            if ($montantPaye <= 0) {
                $statut = 'UNPAID';
            } elseif ($montantPaye < $montantTotal) {
                $statut = 'PARTIAL';
            } else {
                $statut = 'PAID';
            }

            return [
                'total' => $montantTotal,
                'montant_paye' => $montantPaye,
                'reste_a_payer' => $resteAPayer,
                'statut' => $statut,
            ];
        }
}
