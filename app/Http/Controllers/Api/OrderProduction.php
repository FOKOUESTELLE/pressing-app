<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderProduction;
use App\Models\StaffAssignment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrderProductionController extends Controller
{
    private const TASK_TYPES = [
        'WASHING',
        'DRYING',
        'IRONING',
        'OTHER',
    ];

    private const STATUSES = [
        'PENDING',
        'IN_PROGRESS',
        'COMPLETED',
    ];

    /**
     * Vérifie si l'utilisateur possède une affectation active
     * dans l'établissement indiqué à la date actuelle.
     */
    private function activeAssignment(
        int $userId,
        int $establishmentId
    ): ?StaffAssignment {
        $today = now()->toDateString();

        return StaffAssignment::where('user_id', $userId)
            ->where('establishment_id', $establishmentId)
            ->where('is_active', true)
            ->whereDate('start_date', '<=', $today)
            ->where(function ($query) use ($today) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $today);
            })
            ->first();
    }

    /**
     * Établissements auxquels le responsable est actuellement affecté.
     */
    private function managerEstablishmentIds(User $user): array
    {
        $today = now()->toDateString();

        return StaffAssignment::where('user_id', $user->id)
            ->where('is_active', true)
            ->whereDate('start_date', '<=', $today)
            ->where(function ($query) use ($today) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $today);
            })
            ->whereHas('establishment', function ($query) {
                $query->where('is_active', true);
            })
            ->pluck('establishment_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Vérifie que le responsable peut gérer la commande.
     */
    private function managerCanAccessOrder(
        User $user,
        Order $order
    ): bool {
        return in_array(
            $order->establishment_id,
            $this->managerEstablishmentIds($user),
            true
        );
    }

    /**
     * Vérifie que l'agent appartient à la bonne équipe
     * dans le même établissement que la commande.
     */
    private function validateProductionAgent(
        int $userId,
        int $establishmentId,
        string $taskType
    ): ?StaffAssignment {
        $user = User::find($userId);

        if (!$user || $user->role !== 'AGENT_PRODUCTION') {
            return null;
        }

        $assignment = $this->activeAssignment(
            $userId,
            $establishmentId
        );

        if (!$assignment || $assignment->department !== $taskType) {
            return null;
        }

        return $assignment;
    }

    /**
     * Liste des tâches de production.
     *
     * ADMIN : toutes les tâches.
     * RESPONSABLE_ETABLISSEMENT : tâches de ses établissements.
     * AGENT_PRODUCTION : uniquement ses propres tâches.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'order_id' => [
                'sometimes',
                'integer',
                'exists:orders,id',
            ],
            'status' => [
                'sometimes',
                Rule::in(self::STATUSES),
            ],
            'task_type' => [
                'sometimes',
                Rule::in(self::TASK_TYPES),
            ],
            'establishment_id' => [
                'sometimes',
                'integer',
                'exists:establishments,id',
            ],
        ]);

        $query = OrderProduction::with([
            'order:id,order_number,status,establishment_id,customer_id',
            'user:id,name,email,role',
        ]);

        if ($user->role === 'AGENT_PRODUCTION') {
            $query->where('user_id', $user->id);
        } elseif ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
            $establishmentIds = $this->managerEstablishmentIds($user);

            $query->whereHas('order', function ($orderQuery) use ($establishmentIds) {
                $orderQuery->whereIn('establishment_id', $establishmentIds);
            });
        } elseif ($user->role !== 'ADMIN') {
            abort(403, 'Accès non autorisé.');
        }

        if (isset($validated['order_id'])) {
            $query->where('order_id', $validated['order_id']);
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (isset($validated['task_type'])) {
            $query->where('task_type', $validated['task_type']);
        }

        if (
            isset($validated['establishment_id'])
            && $user->role !== 'ADMIN'
        ) {
            if ($user->role === 'AGENT_PRODUCTION') {
                $assignment = $this->activeAssignment(
                    $user->id,
                    (int) $validated['establishment_id']
                );

                abort_unless($assignment, 403, 'Accès à cet établissement non autorisé.');
            } else {
                abort_unless(
                    in_array(
                        (int) $validated['establishment_id'],
                        $this->managerEstablishmentIds($user),
                        true
                    ),
                    403,
                    'Accès à cet établissement non autorisé.'
                );
            }
        }

        if (isset($validated['establishment_id'])) {
            $query->whereHas('order', function ($orderQuery) use ($validated) {
                $orderQuery->where(
                    'establishment_id',
                    $validated['establishment_id']
                );
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->orderByDesc('created_at')->paginate(15),
        ]);
    }

    /**
     * Créer une tâche et l'attribuer à un agent.
     * Seul le responsable de l'établissement peut le faire.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        abort_unless(
            $user->role === 'RESPONSABLE_ETABLISSEMENT',
            403,
            'Seul le responsable de l’établissement peut attribuer une tâche.'
        );

        $validated = $request->validate([
            'order_id' => [
                'required',
                'integer',
                'exists:orders,id',
            ],
            'user_id' => [
                'required',
                'integer',
                'exists:users,id',
            ],
            'task_type' => [
                'required',
                Rule::in(self::TASK_TYPES),
            ],
        ]);

        $order = Order::findOrFail($validated['order_id']);

        abort_unless(
            $this->managerCanAccessOrder($user, $order),
            403,
            'Cette commande ne dépend pas de votre établissement.'
        );

        if (in_array($order->status, ['DELIVERED', 'CANCELLED'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d’ajouter une tâche à une commande terminée ou annulée.',
            ], 422);
        }

        if ($order->recap_status !== 'CONFIRMED') {
            return response()->json([
                'success' => false,
                'message' => 'Le récapitulatif de la commande doit être confirmé avant le lancement de la production.',
            ], 422);
        }

        $assignment = $this->validateProductionAgent(
            $validated['user_id'],
            $order->establishment_id,
            $validated['task_type']
        );

        if (!$assignment) {
            return response()->json([
                'success' => false,
                'message' => 'Cet agent ne possède pas une affectation active dans l’équipe correspondante de cet établissement.',
            ], 422);
        }

        $production = DB::transaction(function () use ($validated, $order) {
            return OrderProduction::create([
                'order_id' => $order->id,
                'user_id' => $validated['user_id'],
                'task_type' => $validated['task_type'],
                'status' => 'PENDING',
                'start_date' => null,
                'end_date' => null,
            ]);
        });

        $production->load([
            'order:id,order_number,status,establishment_id',
            'user:id,name,email,role',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Tâche de production attribuée avec succès.',
            'data' => $production,
        ], 201);
    }

    /**
     * Consulter une tâche.
     */
    public function show(Request $request, OrderProduction $orderProduction)
    {
        $user = $request->user();

        $orderProduction->load([
            'order:id,order_number,status,establishment_id,customer_id',
            'user:id,name,email,role',
        ]);

        if ($user->role === 'ADMIN') {
            return response()->json([
                'success' => true,
                'data' => $orderProduction,
            ]);
        }

        if ($user->role === 'AGENT_PRODUCTION') {
            abort_unless(
                $orderProduction->user_id === $user->id,
                403,
                'Vous ne pouvez consulter que vos propres tâches.'
            );
        } elseif ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
            abort_unless(
                $this->managerCanAccessOrder($user, $orderProduction->order),
                403,
                'Cette tâche ne dépend pas de votre établissement.'
            );
        } else {
            abort(403, 'Accès non autorisé.');
        }

        return response()->json([
            'success' => true,
            'data' => $orderProduction,
        ]);
    }

    /**
     * Mettre à jour une tâche.
     *
     * Le responsable peut réattribuer une tâche encore en attente.
     * L'agent peut uniquement démarrer ou terminer sa propre tâche.
     */
    public function update(
        Request $request,
        OrderProduction $orderProduction
    ) {
        $user = $request->user();

        $validated = $request->validate([
            'status' => [
                'sometimes',
                'required',
                Rule::in(self::STATUSES),
            ],
            'user_id' => [
                'sometimes',
                'required',
                'integer',
                'exists:users,id',
            ],
        ]);

        $order = $orderProduction->order;

        if ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
            abort_unless(
                $this->managerCanAccessOrder($user, $order),
                403,
                'Cette tâche ne dépend pas de votre établissement.'
            );

            if ($orderProduction->status !== 'PENDING') {
                return response()->json([
                    'success' => false,
                    'message' => 'Une tâche déjà commencée ne peut plus être réattribuée.',
                ], 422);
            }

            if (isset($validated['user_id'])) {
                $assignment = $this->validateProductionAgent(
                    $validated['user_id'],
                    $order->establishment_id,
                    $orderProduction->task_type
                );

                if (!$assignment) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Le nouvel agent ne possède pas une affectation active dans l’équipe correspondante.',
                    ], 422);
                }

                $orderProduction->user_id = $validated['user_id'];
            }

            if (isset($validated['status'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Le responsable ne modifie pas directement l’avancement d’une tâche : cette action appartient à l’agent affecté.',
                ], 422);
            }
        } elseif ($user->role === 'AGENT_PRODUCTION') {
            abort_unless(
                $orderProduction->user_id === $user->id,
                403,
                'Vous ne pouvez modifier que vos propres tâches.'
            );

            if (isset($validated['user_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Un agent ne peut pas réattribuer une tâche.',
                ], 403);
            }

            if (!isset($validated['status'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Veuillez préciser le nouveau statut de la tâche.',
                ], 422);
            }

            if ($orderProduction->status === 'COMPLETED') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cette tâche est déjà terminée.',
                ], 422);
            }

            $assignment = $this->activeAssignment(
                $user->id,
                $order->establishment_id
            );

            if (
                !$assignment
                || $assignment->department !== $orderProduction->task_type
            ) {
                abort(403, 'Votre affectation ne permet pas cette intervention.');
            }

            if (
                $validated['status'] === 'COMPLETED'
                && $orderProduction->status !== 'IN_PROGRESS'
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Une tâche doit être commencée avant de pouvoir être terminée.',
                ], 422);
            }

            if (
                $validated['status'] === 'IN_PROGRESS'
                && $orderProduction->status !== 'PENDING'
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cette tâche ne peut pas être démarrée dans son état actuel.',
                ], 422);
            }

            if ($validated['status'] === 'IN_PROGRESS') {
                $orderProduction->start_date = now();
            }

            if ($validated['status'] === 'COMPLETED') {
                $orderProduction->end_date = now();
            }

            $orderProduction->status = $validated['status'];
        } else {
            abort(403, 'Accès non autorisé.');
        }

        $orderProduction->save();

        $orderProduction->load([
            'order:id,order_number,status,establishment_id',
            'user:id,name,email,role',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Tâche de production mise à jour avec succès.',
            'data' => $orderProduction,
        ]);
    }

    /**
     * Supprimer logiquement une tâche encore en attente.
     */
    public function destroy(
        Request $request,
        OrderProduction $orderProduction
    ) {
        $user = $request->user();

        abort_unless(
            $user->role === 'RESPONSABLE_ETABLISSEMENT',
            403,
            'Seul le responsable peut supprimer une tâche.'
        );

        abort_unless(
            $this->managerCanAccessOrder($user, $orderProduction->order),
            403,
            'Cette tâche ne dépend pas de votre établissement.'
        );

        if ($orderProduction->status !== 'PENDING') {
            return response()->json([
                'success' => false,
                'message' => 'Seules les tâches en attente peuvent être supprimées.',
            ], 422);
        }

        $orderProduction->delete();

        return response()->json([
            'success' => true,
            'message' => 'Tâche de production supprimée avec succès.',
        ]);
    }
}
