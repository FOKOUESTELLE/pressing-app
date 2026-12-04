<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashSession;
use App\Models\CashTransaction;
use App\Models\StaffAssignment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashTransactionController extends Controller
{
    /**
     * Vérifie si un utilisateur possède une affectation active
     * dans un établissement.
     */
    private function hasActiveAssignment(int $userId, int $establishmentId): bool
    {
        return StaffAssignment::where('user_id', $userId)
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
     * Récupère les établissements actifs auxquels
     * un utilisateur est affecté.
     */
    private function getActiveEstablishmentIds(int $userId)
    {
        return StaffAssignment::where('user_id', $userId)
            ->where('is_active', true)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->whereHas('establishment', function ($query) {
                $query->where('is_active', true);
            })
            ->pluck('establishment_id');
    }

    /**
     * Liste les mouvements de caisse accessibles.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'cash_session_id' => [
                'sometimes',
                'integer',
                'min:1',
            ],
            'type' => [
                'sometimes',
                'in:PAYMENT,INCOME,EXPENSE',
            ],
            'establishment_id' => [
                'sometimes',
                'integer',
                'exists:establishments,id',
            ],
        ]);

        $query = CashTransaction::with([
            'cashSession:id,establishment_id,user_id,status,opened_at',
        ])->latest('transaction_date');

        if ($user->role === 'ADMIN') {
            // L'administrateur consulte tous les mouvements.
        } elseif ($user->role === 'CAISSIER') {

            $query->where('user_id', $user->id)
                ->whereHas('cashSession', function ($q) use ($user) {
                    $q->where('user_id', $user->id);
                });

        } elseif ($user->role === 'RESPONSABLE_ETABLISSEMENT') {

            $establishmentIds = $this->getActiveEstablishmentIds($user->id);

            $query->whereHas('cashSession', function ($q) use ($establishmentIds) {
                $q->whereIn('establishment_id', $establishmentIds);
            });

        } else {
            return response()->json([
                'message' => 'Accès non autorisé.',
            ], 403);
        }

        if (isset($validated['cash_session_id'])) {
            $query->where(
                'cash_session_id',
                $validated['cash_session_id']
            );
        }

        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        if (isset($validated['establishment_id'])) {
            $query->whereHas('cashSession', function ($q) use ($validated) {
                $q->where('establishment_id', $validated['establishment_id']);
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate(20),
        ]);
    }

    /**
     * Enregistre une entrée ou une sortie manuelle.
     *
     * PAYMENT est réservé à PaymentController.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if ($user->role !== 'CAISSIER') {
            return response()->json([
                'message' => 'Seul un caissier peut enregistrer un mouvement de caisse.',
            ], 403);
        }

        $validated = $request->validate([
            'cash_session_id' => [
                'required',
                'integer',
                'exists:cash_sessions,id',
            ],
            'type' => [
                'required',
                'in:INCOME,EXPENSE',
            ],
            'amount' => [
                'required',
                'integer',
                'min:1',
            ],
            'description' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        $transaction = DB::transaction(function () use ($validated, $user) {

            // Verrouille la session pour éviter un mouvement
            // simultané à sa clôture.
            $session = CashSession::whereKey($validated['cash_session_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $session->user_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'cash_session_id' => [
                        'Cette session ne vous appartient pas.',
                    ],
                ]);
            }

            if ($session->status !== 'OPEN') {
                throw ValidationException::withMessages([
                    'cash_session_id' => [
                        'Impossible d’enregistrer un mouvement dans une session clôturée.',
                    ],
                ]);
            }

            if (!$this->hasActiveAssignment(
                (int) $user->id,
                (int) $session->establishment_id
            )) {
                throw ValidationException::withMessages([
                    'cash_session_id' => [
                        'Votre affectation dans cet établissement n’est plus active.',
                    ],
                ]);
            }

            return CashTransaction::create([
                'type' => $validated['type'],
                'amount' => $validated['amount'],
                'description' => $validated['description'] ?? null,
                'transaction_date' => now(),
                'cash_session_id' => $session->id,
                'user_id' => $user->id,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Mouvement de caisse enregistré avec succès.',
            'data' => $transaction->load('cashSession'),
        ], 201);
    }

    /**
     * Consulte un mouvement précis.
     */
    public function show(Request $request, CashTransaction $cashTransaction)
    {
        $user = $request->user();

        $session = $cashTransaction->cashSession;

        if (!$session) {
            return response()->json([
                'message' => 'La session de caisse associée est introuvable.',
            ], 404);
        }

        if ($user->role === 'ADMIN') {
            // Accès à tous les mouvements.
        } elseif ($user->role === 'CAISSIER') {

            if (
                (int) $cashTransaction->user_id !== (int) $user->id ||
                (int) $session->user_id !== (int) $user->id
            ) {
                return response()->json([
                    'message' => 'Accès non autorisé à ce mouvement.',
                ], 403);
            }

        } elseif ($user->role === 'RESPONSABLE_ETABLISSEMENT') {

            $establishmentIds = $this->getActiveEstablishmentIds($user->id);

            if (!$establishmentIds->contains($session->establishment_id)) {
                return response()->json([
                    'message' => 'Ce mouvement ne concerne pas votre établissement.',
                ], 403);
            }

        } else {
            return response()->json([
                'message' => 'Accès non autorisé.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $cashTransaction->load([
                'cashSession:id,establishment_id,user_id,status,opened_at',
            ]),
        ]);
    }
}
