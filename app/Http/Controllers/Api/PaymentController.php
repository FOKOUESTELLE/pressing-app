<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Order;
use App\Models\User;
use App\Notifications\PressingProNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    /**
     * Vérifier si un utilisateur possède une affectation
     * actuellement valide dans un établissement.
     */
    private function hasActiveEstablishmentAssignment(
        User $user,
        int $establishmentId
    ): bool {
        return $user->staffAssignments()
            ->where('is_active', true)
            ->where('establishment_id', $establishmentId)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->exists();
    }

    /**
     * Récupérer les établissements actuellement accessibles
     * à un utilisateur.
     */
    private function getActiveEstablishmentIds(User $user)
    {
        return $user->staffAssignments()
            ->where('is_active', true)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->pluck('establishment_id');
    }

    /**
     * Afficher la liste des paiements.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Payment::with([
            'order.customer',
            'order.payments',
            'receipt',
        ])->latest('payment_date');

        // Le client consulte uniquement ses propres paiements.
        if ($user->role === 'CLIENT') {
            $query->whereHas('order', function ($q) use ($user) {
                $q->where('customer_id', $user->id);
            });
        }

        // L'administrateur consulte tous les paiements.
        elseif ($user->role === 'ADMIN') {
            // Aucun filtre supplémentaire.
        }

        // Le responsable et le caissier consultent
        // uniquement les paiements de leurs établissements actifs.
        elseif (in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'CAISSIER',
        ])) {
            $establishmentIds = $this->getActiveEstablishmentIds($user);

            $query->whereHas('order', function ($q) use ($establishmentIds) {
                $q->whereIn('establishment_id', $establishmentIds);
            });
        }

        // Les autres rôles ne peuvent consulter aucun paiement.
        else {
            $query->whereRaw('1 = 0');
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
     */
    public function store(Request $request)
    {
        $user = $request->user();

        // Seuls le responsable, le caissier et l'administrateur
        // peuvent enregistrer un paiement.
        if (!in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'CAISSIER',
            'ADMIN',
        ])) {
            return response()->json([
                'success' => false,
                'message' => "Vous n'êtes pas autorisé à enregistrer un paiement.",
            ], 403);
        }

        $validated = $request->validate([
            'amount' => 'required|integer|min:1',
            'payment_method' => 'required|in:CASH,MOBILE_MONEY,CARD',
            'order_id' => 'required|exists:orders,id',
        ]);

        // Garantir que le montant est un entier.
        $validated['amount'] = (int) $validated['amount'];

        $payment = DB::transaction(function () use ($validated, $user) {

            // Verrouiller la commande pendant le paiement.
            $order = Order::whereKey($validated['order_id'])
                ->lockForUpdate()
                ->firstOrFail();

            // Vérifier l'affectation du responsable ou du caissier.
            if (in_array($user->role, [
                'RESPONSABLE_ETABLISSEMENT',
                'CAISSIER',
            ])) {
                if (!$this->hasActiveEstablishmentAssignment(
                    $user,
                    (int) $order->establishment_id
                )) {
                    throw ValidationException::withMessages([
                        'order_id' => "Vous n'avez pas d'affectation active dans l'établissement de cette commande.",
                    ]);
                }
            }

            // Le responsable doit également être affecté à la commande.
            if (
                $user->role === 'RESPONSABLE_ETABLISSEMENT' &&
                (int) $order->manager_id !== (int) $user->id
            ) {
                throw ValidationException::withMessages([
                    'order_id' => "Cette commande ne vous est pas attribuée.",
                ]);
            }

            // Refuser les commandes annulées.
            if ($order->status === 'CANCELLED') {
                throw ValidationException::withMessages([
                    'order_id' => 'Cette commande est annulée.',
                ]);
            }

            // Vérifier que la commande possède un montant à payer.
            if ($order->total <= 0) {
                throw ValidationException::withMessages([
                    'order_id' => "Cette commande n'a aucun montant à payer.",
                ]);
            }

            // Calculer le montant déjà payé.
            $alreadyPaid = (int) $order->payments()->sum('amount');

            // Calculer le reste à payer.
            $remaining = (int) $order->total - $alreadyPaid;

            if ($remaining <= 0) {
                throw ValidationException::withMessages([
                    'order_id' => 'Cette commande est déjà entièrement payée.',
                ]);
            }

            // Empêcher un paiement supérieur au reste dû.
            if ($validated['amount'] > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => "Le montant dépasse le reste à payer ($remaining FCFA).",
                ]);
            }

            // Créer le paiement.
            $payment = $order->payments()->create([
                'amount' => $validated['amount'],
                'payment_method' => $validated['payment_method'],
                'payment_date' => now(),
                'status' => $validated['amount'] === $remaining
                    ? 'PAID'
                    : 'PARTIAL',
            ]);

            // Si la commande est entièrement payée,
            // mettre à jour le statut de tous ses paiements.
            if ($validated['amount'] === $remaining) {
                $order->payments()->update([
                    'status' => 'PAID',
                ]);
            }

            // Générer un seul reçu pour ce paiement.
            $payment->receipt()->create([
                'receipt_number' => 'REC-' . now()->format('Ymd') . '-' .
                    str_pad($payment->id, 6, '0', STR_PAD_LEFT),
                'issued_at' => now(),
                'amount' => $payment->amount,
            ]);

            return $payment;
        });

        // Récupérer la commande et son client.
        $order = Order::findOrFail($validated['order_id']);

        $client = User::find($order->customer_id);

        // Notifier le client du paiement enregistré.
        if ($client) {
            $client->notify(new PressingProNotification(
                'Paiement enregistré',
                'Un paiement de ' . number_format($payment->amount, 0, ',', ' ') .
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

        return response()->json([
            'success' => true,
            'message' => 'Paiement enregistré avec succès.',
            'data' => $payment->load(['order', 'receipt']),
        ], 201);
    }

    /**
     * Afficher un paiement précis.
     */
    public function show(Request $request, Payment $payment)
    {
        $user = $request->user();

        $payment->load(['order', 'receipt']);

        $order = $payment->order;

        // Le client consulte uniquement ses propres paiements.
        if ($user->role === 'CLIENT') {
            if ((int) $order?->customer_id !== (int) $user->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n’êtes pas autorisé à consulter ce paiement.',
                ], 403);
            }
        }

        // L'administrateur consulte tous les paiements.
        elseif ($user->role === 'ADMIN') {
            // Aucun contrôle supplémentaire.
        }

        // Le responsable et le caissier doivent avoir
        // une affectation actuellement valide dans l'établissement.
        elseif (in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'CAISSIER',
        ])) {
            $hasAccess = $order && $this->hasActiveEstablishmentAssignment(
                $user,
                (int) $order->establishment_id
            );

            if (!$hasAccess) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n’êtes pas autorisé à consulter ce paiement.',
                ], 403);
            }
        }

        // Tous les autres rôles sont interdits.
        else {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à consulter ce paiement.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $payment,
        ]);
    }
}
