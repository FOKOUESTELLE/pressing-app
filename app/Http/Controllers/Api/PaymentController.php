<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Order;
use App\Models\User;
use App\Models\CashSession;
use App\Models\CashTransaction;
use App\Models\StaffAssignment;
use App\Notifications\PressingProNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    /**
     * Vérifier si un utilisateur possède une affectation
     * active dans un établissement actif.
     */
    private function hasActiveEstablishmentAssignment(
        User $user,
        int $establishmentId
    ): bool {
        return StaffAssignment::where('user_id', $user->id)
            ->where('establishment_id', $establishmentId)
            ->where('is_active', true)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->whereHas('establishment', function ($query) {
                $query->where('is_active', true);
            })
            ->exists();
    }

    /**
     * Récupérer les établissements actuellement accessibles
     * à un utilisateur grâce à ses affectations actives.
     */
    private function getActiveEstablishmentIds(User $user)
    {
        return StaffAssignment::where('user_id', $user->id)
            ->where('is_active', true)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->whereHas('establishment', function ($query) {
                $query->where('is_active', true);
            })
            ->pluck('establishment_id')
            ->unique()
            ->values();
    }

    /**
     * Afficher la liste des paiements.
     *
     * CLIENT : uniquement ses paiements.
     * CAISSIER : paiements de ses établissements actifs.
     * RESPONSABLE : paiements de ses établissements actifs.
     * ADMIN : tous les paiements.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Payment::with([
            'order.customer',
            'order.payments',
            'receipt',
        ])->latest('payment_date');

        if ($user->role === 'CLIENT') {

            $query->whereHas('order', function ($q) use ($user) {
                $q->where('customer_id', $user->id);
            });

        } elseif ($user->role === 'ADMIN') {

            // L'administrateur consulte tous les paiements.

        } elseif (in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'CAISSIER',
        ], true)) {

            $establishmentIds = $this->getActiveEstablishmentIds($user);

            $query->whereHas('order', function ($q) use ($establishmentIds) {
                $q->whereIn('establishment_id', $establishmentIds);
            });

        } else {

            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à consulter les paiements.',
            ], 403);
        }

        $payments = $query->paginate(20);

        $payments->getCollection()->transform(function ($payment) {
            if ($payment->order) {
                $payment->order->append('payment_summary');
            }

            return $payment;
        });

        return response()->json([
            'success' => true,
            'data' => $payments,
        ]);
    }

    /**
     * Enregistrer un nouveau paiement.
     *
     * RÈGLES :
     * 1. Seul le CAISSIER peut enregistrer un paiement.
     * 2. Il doit avoir une affectation active dans l'établissement.
     * 3. Il doit posséder une session OPEN dans cet établissement.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        // Règle 1 : seul le caissier peut enregistrer un paiement.
        if ($user->role !== 'CAISSIER') {
            return response()->json([
                'success' => false,
                'message' => 'Seul le caissier peut enregistrer un paiement.',
            ], 403);
        }

        $validated = $request->validate([
            'amount' => [
                'required',
                'integer',
                'min:1',
            ],

            'payment_method' => [
                'required',
                'in:CASH,MOBILE_MONEY,CARD',
            ],

            'order_id' => [
                'required',
                'integer',
                'exists:orders,id',
            ],
        ]);

        $validated['amount'] = (int) $validated['amount'];

        /*
         * Le paiement, le mouvement de caisse et le reçu
         * sont enregistrés dans une seule transaction SQL.
         */
        $payment = DB::transaction(function () use ($validated, $user) {

            // Verrouiller la commande pendant le paiement.
            $order = Order::whereKey($validated['order_id'])
                ->lockForUpdate()
                ->firstOrFail();

            /*
             * Règle 2 : vérifier l'affectation active du caissier
             * dans l'établissement de la commande.
             */
            if (!$this->hasActiveEstablishmentAssignment(
                $user,
                (int) $order->establishment_id
            )) {
                throw ValidationException::withMessages([
                    'order_id' => [
                        'Vous ne possédez pas d’affectation active dans l’établissement de cette commande.',
                    ],
                ]);
            }

            /*
             * Règle 3 : rechercher et verrouiller la session OPEN
             * appartenant à ce caissier dans le même établissement.
             */
            $cashSession = CashSession::where('user_id', $user->id)
                ->where('establishment_id', $order->establishment_id)
                ->where('status', 'OPEN')
                ->lockForUpdate()
                ->first();

            if (!$cashSession) {
                throw ValidationException::withMessages([
                    'cash_session' => [
                        'Vous devez posséder une session de caisse ouverte dans cet établissement avant d’enregistrer un paiement.',
                    ],
                ]);
            }

            // Refuser les commandes annulées.
            if ($order->status === 'CANCELLED') {
                throw ValidationException::withMessages([
                    'order_id' => [
                        'Cette commande est annulée.',
                    ],
                ]);
            }

            // Vérifier le montant total de la commande.
            $total = (int) $order->total;

            if ($total <= 0) {
                throw ValidationException::withMessages([
                    'order_id' => [
                        'Cette commande n’a aucun montant à payer.',
                    ],
                ]);
            }

            // Calculer le montant déjà payé.
           $alreadyPaid = (int) $order->payments()->whereIn('status', ['PAID', 'PARTIAL'])->sum('amount');

            // Calculer le reste à payer.
            $remaining = $total - $alreadyPaid;

            if ($remaining <= 0) {
                throw ValidationException::withMessages([
                    'order_id' => [
                        'Cette commande est déjà entièrement payée.',
                    ],
                ]);
            }

            // Empêcher un paiement supérieur au reste dû.
            if ($validated['amount'] > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => [
                        "Le montant dépasse le reste à payer ($remaining FCFA).",
                    ],
                ]);
            }

            // Utiliser une seule date pour les enregistrements liés.
            $paymentDate = now();

            // Créer le paiement.
            $payment = $order->payments()->create([
                'amount' => $validated['amount'],
                'payment_method' => $validated['payment_method'],
                'payment_date' => $paymentDate,
                'status' => $validated['amount'] === $remaining
                    ? 'PAID'
                    : 'PARTIAL',
            ]);

            /*
             * Lorsque la commande est entièrement payée,
             * tous ses paiements passent au statut PAID.
             */
            if ($validated['amount'] === $remaining) {
                $order->payments()->update([
                    'status' => 'PAID',
                ]);
            }

            /*
             * Créer automatiquement le mouvement de caisse.
             *
             * Le mode de paiement est conservé dans une colonne
             * distincte pour permettre les calculs comptables.
             */
            CashTransaction::create([
                'type' => 'PAYMENT',
                'payment_method' => $payment->payment_method,
                'amount' => $payment->amount,
                'description' =>
                    'Paiement de la commande ' .
                    $order->order_number .
                    ' - Paiement #' .
                    $payment->id,
                'transaction_date' => $paymentDate,
                'cash_session_id' => $cashSession->id,
                'user_id' => $user->id,
            ]);

            // Générer le reçu du paiement.
            $payment->receipt()->create([
                'receipt_number' => 'REC-' .
                    $paymentDate->format('Ymd') . '-' .
                    str_pad($payment->id, 6, '0', STR_PAD_LEFT),
                'issued_at' => $paymentDate,
                'amount' => $payment->amount,
            ]);

            return $payment;
        });

        // Récupérer la commande et son client.
        $order = Order::with('customer')
            ->findOrFail($validated['order_id']);

        $client = $order->customer;

        // Notifier le client du paiement enregistré.
        if ($client) {
            $client->notify(new PressingProNotification(
                'Paiement enregistré',
                'Un paiement de ' .
                    number_format($payment->amount, 0, ',', ' ') .
                    ' FCFA a été enregistré pour votre commande.',
                'PAYMENT_RECEIVED',
                [
                    'payment_id' => $payment->id,
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'amount' => $payment->amount,
                    'payment_method' => $payment->payment_method,
                    'payment_status' => $payment->status,
                ]
            ));
        }

        // Recharger le paiement avec ses relations.
        $payment->load([
            'order.customer',
            'order.payments',
            'receipt',
        ]);

        if ($payment->order) {
            $payment->order->append('payment_summary');
        }

        return response()->json([
            'success' => true,
            'message' => 'Paiement enregistré avec succès.',
            'data' => $payment,
        ], 201);
    }

    /**
     * Afficher un paiement précis.
     */
    public function show(Request $request, Payment $payment)
    {
        $user = $request->user();

        $payment->load([
            'order.customer',
            'order.payments',
            'receipt',
        ]);

        $order = $payment->order;

        // CLIENT : uniquement ses propres paiements.
        if ($user->role === 'CLIENT') {

            if (
                !$order ||
                (int) $order->customer_id !== (int) $user->id
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n’êtes pas autorisé à consulter ce paiement.',
                ], 403);
            }

        } elseif ($user->role === 'ADMIN') {

            // L'administrateur peut consulter tous les paiements.

        } elseif (in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'CAISSIER',
        ], true)) {

            if (
                !$order ||
                !$this->hasActiveEstablishmentAssignment(
                    $user,
                    (int) $order->establishment_id
                )
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n’êtes pas autorisé à consulter ce paiement.',
                ], 403);
            }

        } else {

            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à consulter ce paiement.',
            ], 403);
        }

        if ($order) {
            $order->append('payment_summary');
        }

        return response()->json([
            'success' => true,
            'data' => $payment,
        ]);
    }
}
