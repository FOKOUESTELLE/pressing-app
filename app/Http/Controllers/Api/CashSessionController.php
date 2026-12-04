<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashSession;
use App\Models\Establishment;
use App\Models\StaffAssignment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashSessionController extends Controller
{
    /**
     * Vérifier si un membre du personnel possède
     * une affectation active dans un établissement actif.
     */
    private function hasActiveAssignment(
        int $userId,
        int $establishmentId
    ): bool {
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
     * Récupérer les établissements actifs
     * auxquels un responsable est affecté.
     */
    private function getManagerEstablishmentIds(int $userId)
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
            ->pluck('establishment_id')
            ->unique()
            ->values();
    }

    /**
     * Ajouter les totaux des mouvements à la requête.
     *
     * Seuls les paiements CASH entrent dans le solde physique.
     * Les entrées et sorties représentent des mouvements de caisse.
     */
    private function withCashTotals($query)
    {
        return $query->withSum([
            'transactions as cash_payments_total' => function ($q) {
                $q->where('type', 'PAYMENT')
                    ->where('payment_method', 'CASH');
            },
        ], 'amount')
        ->withSum([
            'transactions as income_total' => function ($q) {
                $q->where('type', 'INCOME');
            },
        ], 'amount')
        ->withSum([
            'transactions as expense_total' => function ($q) {
                $q->where('type', 'EXPENSE');
            },
        ], 'amount');
    }

    /**
     * Calculer et ajouter le solde attendu et l'écart.
     */
    private function appendCashSummary(CashSession $session): CashSession
    {
        $cashPayments = (int) ($session->cash_payments_total ?? 0);
        $income = (int) ($session->income_total ?? 0);
        $expenses = (int) ($session->expense_total ?? 0);

        $expectedBalance = (int) $session->opening_balance
            + $cashPayments
            + $income
            - $expenses;

        $session->setAttribute(
            'cash_payments_total',
            $cashPayments
        );

        $session->setAttribute('income_total', $income);
        $session->setAttribute('expense_total', $expenses);

        $session->setAttribute(
            'expected_balance',
            $expectedBalance
        );

        // L'écart est calculé uniquement après la clôture.
        $session->setAttribute(
            'discrepancy',
            $session->status === 'CLOSED'
                ? (int) $session->closing_balance - $expectedBalance
                : null
        );

        return $session;
    }

    /**
     * Liste des sessions de caisse accessibles.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = CashSession::query()->latest('opened_at');

        if ($user->role === 'ADMIN') {

            // L'administrateur consulte toutes les sessions.

        } elseif ($user->role === 'CAISSIER') {

            // Le caissier consulte uniquement ses propres sessions.
            $query->where('user_id', $user->id);

            $establishmentIds = $this->getManagerEstablishmentIds($user->id);

            // Le caissier doit avoir une affectation active.
            $query->whereIn('establishment_id', $establishmentIds);

        } elseif ($user->role === 'RESPONSABLE_ETABLISSEMENT') {

            $establishmentIds = $this->getManagerEstablishmentIds($user->id);

            $query->whereIn('establishment_id', $establishmentIds);

        } else {

            return response()->json([
                'success' => false,
                'message' => 'Accès non autorisé.',
            ], 403);
        }

        if ($request->filled('establishment_id')) {
            $query->where(
                'establishment_id',
                $request->integer('establishment_id')
            );
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $this->withCashTotals($query);

        $sessions = $query->paginate(20);

        $sessions->getCollection()->transform(function ($session) {
            return $this->appendCashSummary($session);
        });

        return response()->json([
            'success' => true,
            'data' => $sessions,
        ]);
    }

    /**
     * Ouvrir une nouvelle session de caisse.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        // Seul le caissier peut ouvrir une session.
        if ($user->role !== 'CAISSIER') {
            return response()->json([
                'success' => false,
                'message' => 'Seul un caissier peut ouvrir une session de caisse.',
            ], 403);
        }

        $validated = $request->validate([
            'establishment_id' => [
                'required',
                'integer',
                'exists:establishments,id',
            ],
            'opening_balance' => [
                'required',
                'integer',
                'min:0',
            ],
        ]);

        $establishment = Establishment::findOrFail(
            $validated['establishment_id']
        );

        if (!$establishment->is_active) {
            throw ValidationException::withMessages([
                'establishment_id' => [
                    'Cet établissement est désactivé.',
                ],
            ]);
        }

        if (!$this->hasActiveAssignment(
            $user->id,
            $establishment->id
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Vous ne possédez pas d’affectation active dans cet établissement.',
            ], 403);
        }

        $session = DB::transaction(function () use ($user, $validated) {

            // Empêcher une deuxième session ouverte
            // pour le même caissier et le même établissement.
            $existingSession = CashSession::where('user_id', $user->id)
                ->where('establishment_id', $validated['establishment_id'])
                ->where('status', 'OPEN')
                ->lockForUpdate()
                ->exists();

            if ($existingSession) {
                throw ValidationException::withMessages([
                    'session' => [
                        'Vous avez déjà une session de caisse ouverte dans cet établissement.',
                    ],
                ]);
            }

            return CashSession::create([
                'opening_balance' => $validated['opening_balance'],
                'closing_balance' => null,
                'opened_at' => now(),
                'closed_at' => null,
                'status' => 'OPEN',
                'user_id' => $user->id,
                'establishment_id' => $validated['establishment_id'],
            ]);
        });

        $this->withCashTotals(
            CashSession::whereKey($session->id)
        );

        $session = $this->appendCashSummary(
            $this->withCashTotals(
                CashSession::whereKey($session->id)
            )->firstOrFail()
        );

        return response()->json([
            'success' => true,
            'message' => 'Session de caisse ouverte avec succès.',
            'data' => $session,
        ], 201);
    }

    /**
     * Consulter une session précise.
     */
    public function show(Request $request, CashSession $cashSession)
    {
        $user = $request->user();

        if ($user->role === 'ADMIN') {

            // L'administrateur consulte toutes les sessions.

        } elseif ($user->role === 'CAISSIER') {

            if (
                (int) $cashSession->user_id !== (int) $user->id ||
                !$this->hasActiveAssignment(
                    $user->id,
                    (int) $cashSession->establishment_id
                )
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Accès non autorisé à cette session.',
                ], 403);
            }

        } elseif ($user->role === 'RESPONSABLE_ETABLISSEMENT') {

            $establishmentIds = $this->getManagerEstablishmentIds(
                $user->id
            );

            if (!$establishmentIds->contains(
                (int) $cashSession->establishment_id
            )) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cette session ne concerne pas votre établissement.',
                ], 403);
            }

        } else {

            return response()->json([
                'success' => false,
                'message' => 'Accès non autorisé.',
            ], 403);
        }

        $this->withCashTotals(
            CashSession::whereKey($cashSession->id)
        );

        $cashSession = $this->withCashTotals(
            CashSession::whereKey($cashSession->id)
        )->with([
            'transactions.user',
        ])->firstOrFail();

        $this->appendCashSummary($cashSession);

        return response()->json([
            'success' => true,
            'data' => $cashSession,
        ]);
    }

    /**
     * Clôturer une session de caisse.
     */
    public function close(Request $request, CashSession $cashSession)
    {
        $user = $request->user();

        // Seul le caissier propriétaire peut clôturer sa session.
        if (
            $user->role !== 'CAISSIER' ||
            (int) $cashSession->user_id !== (int) $user->id
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Vous ne pouvez pas clôturer cette session.',
            ], 403);
        }

        if (!$this->hasActiveAssignment(
            $user->id,
            (int) $cashSession->establishment_id
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Votre affectation dans cet établissement n’est plus active.',
            ], 403);
        }

        $validated = $request->validate([
            'closing_balance' => [
                'required',
                'integer',
                'min:0',
            ],
        ]);

        $session = DB::transaction(function () use (
            $cashSession,
            $validated
        ) {
            // Verrouiller la session pour empêcher une double clôture
            // ou une modification simultanée pendant la clôture.
            $lockedSession = CashSession::whereKey($cashSession->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->status !== 'OPEN') {
                throw ValidationException::withMessages([
                    'session' => [
                        'Cette session est déjà clôturée.',
                    ],
                ]);
            }

            // Calculer les mouvements de caisse.
            $cashPayments = (int) $lockedSession->transactions()
                ->where('type', 'PAYMENT')
                ->where('payment_method', 'CASH')
                ->sum('amount');

            $income = (int) $lockedSession->transactions()
                ->where('type', 'INCOME')
                ->sum('amount');

            $expenses = (int) $lockedSession->transactions()
                ->where('type', 'EXPENSE')
                ->sum('amount');

            // Calculer le solde théorique attendu.
            $expectedBalance = (int) $lockedSession->opening_balance
                + $cashPayments
                + $income
                - $expenses;

            // Calculer l'écart entre le comptage réel et le solde attendu.
            $closingBalance = (int) $validated['closing_balance'];

            $discrepancy = $closingBalance - $expectedBalance;

            // Enregistrer la clôture.
            $lockedSession->update([
                'closing_balance' => $closingBalance,
                'closed_at' => now(),
                'status' => 'CLOSED',
            ]);

            // Ajouter les informations calculées à la réponse.
            $lockedSession->setAttribute(
                'cash_payments_total',
                $cashPayments
            );

            $lockedSession->setAttribute('income_total', $income);
            $lockedSession->setAttribute('expense_total', $expenses);

            $lockedSession->setAttribute(
                'expected_balance',
                $expectedBalance
            );

            $lockedSession->setAttribute(
                'discrepancy',
                $discrepancy
            );

            return $lockedSession;
        });

        return response()->json([
            'success' => true,
            'message' => 'Session de caisse clôturée avec succès.',
            'data' => $session,
        ]);
    }
}
