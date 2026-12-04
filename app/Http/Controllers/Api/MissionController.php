<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Mission;
use App\Models\Order;
use App\Models\StaffAssignment;
use App\Models\User;
use App\Notifications\PressingProNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MissionController extends Controller
{
    private const STATUSES = [
        'PENDING',
        'IN_PROGRESS',
        'AWAITING_CONFIRMATION',
        'COMPLETED',
        'CANCELLED',
    ];

    private const TRANSITIONS = [
        'PENDING' => ['IN_PROGRESS', 'CANCELLED'],
        'IN_PROGRESS' => ['AWAITING_CONFIRMATION', 'CANCELLED'],
        'AWAITING_CONFIRMATION' => [],
        'COMPLETED' => [],
        'CANCELLED' => [],
    ];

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
     * Récupère les établissements actifs d'un responsable.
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
            ->pluck('establishment_id')
            ->unique();
    }

    /**
     * Vérifie si un responsable peut accéder à une mission.
     */
    private function responsableCanAccessMission($user, Mission $mission): bool
    {
        if ($user->role === 'ADMIN') {
            return true;
        }

        if ($user->role !== 'RESPONSABLE_ETABLISSEMENT') {
            return false;
        }

        $order = Order::find($mission->order_id);

        if (!$order) {
            return false;
        }

        return $this->hasActiveAssignment(
            (int) $user->id,
            (int) $order->establishment_id
        );
    }

    /**
     * Vérifie que le coursier est affecté à l'établissement
     * de la commande.
     */
    private function validateCourierAssignment(int $coursierId, int $establishmentId): void
    {
        $coursier = User::whereKey($coursierId)
            ->where('role', 'COURSIER')
            ->whereNull('deleted_at')
            ->exists();

        if (!$coursier) {
            throw ValidationException::withMessages([
                'coursier_id' => 'Le coursier sélectionné est introuvable ou invalide.',
            ]);
        }

        if (!$this->hasActiveAssignment($coursierId, $establishmentId)) {
            throw ValidationException::withMessages([
                'coursier_id' => 'Ce coursier ne possède pas d’affectation active dans cet établissement.',
            ]);
        }
    }

    /**
     * Notifie les responsables actifs d'un établissement.
     */
    private function notifyEstablishmentManagers(
        int $establishmentId,
        string $title,
        string $message,
        string $type,
        array $metadata
    ): void {
        $managerIds = StaffAssignment::where('establishment_id', $establishmentId)
            ->where('is_active', true)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->whereHas('establishment', function ($query) {
                $query->where('is_active', true);
            })
            ->pluck('user_id')
            ->unique();

        $managers = User::whereIn('id', $managerIds)
            ->where('role', 'RESPONSABLE_ETABLISSEMENT')
            ->get();

        foreach ($managers as $manager) {
            $manager->notify(new PressingProNotification(
                $title,
                $message,
                $type,
                $metadata
            ));
        }
    }

    /**
     * Liste les missions accessibles à l'utilisateur.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Mission::with([
            'order',
            'order.customer',
            'coursier:id,name,phone',
        ])->latest();

        if ($user->role === 'ADMIN') {
            // L'administrateur consulte toutes les missions.
        } elseif ($user->role === 'COURSIER') {
            $query->where('coursier_id', $user->id);

        } elseif ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
            $establishmentIds = $this->getActiveEstablishmentIds($user->id);

            $query->whereHas('order', function ($q) use ($establishmentIds) {
                $q->whereIn('establishment_id', $establishmentIds);
            });

        } elseif ($user->role === 'CLIENT') {
            $query->whereHas('order', function ($q) use ($user) {
                $q->where('customer_id', $user->id);
            });

        } else {
            return response()->json([
                'success' => false,
                'message' => 'Accès non autorisé.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate(20),
        ]);
    }

    /**
     * Crée une mission et l'attribue à un coursier.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if (!in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'ADMIN',
        ])) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à créer une mission.',
            ], 403);
        }

        $validated = $request->validate([
            'type' => [
                'required',
                Rule::in(['PICKUP', 'DELIVERY']),
            ],
            'address' => [
                'required',
                'string',
                'max:255',
            ],
            'order_id' => [
                'required',
                'integer',
                'exists:orders,id',
            ],
            'coursier_id' => [
                'required',
                'integer',
                'exists:users,id',
            ],
        ]);

        $mission = DB::transaction(function () use ($validated, $user) {

            $order = Order::whereKey($validated['order_id'])
                ->lockForUpdate()
                ->firstOrFail();

            // Vérifier le périmètre du responsable.
            if (
                $user->role === 'RESPONSABLE_ETABLISSEMENT' &&
                !$this->hasActiveAssignment(
                    (int) $user->id,
                    (int) $order->establishment_id
                )
            ) {
                throw ValidationException::withMessages([
                    'order_id' => 'Cette commande ne concerne pas votre établissement.',
                ]);
            }

            if (in_array($order->status, ['DELIVERED', 'CANCELLED'])) {
                throw ValidationException::withMessages([
                    'order_id' => 'Cette commande est terminée ou annulée.',
                ]);
            }

            if (
                $validated['type'] === 'DELIVERY' &&
                $order->recovery_mode !== 'DELIVERY'
            ) {
                throw ValidationException::withMessages([
                    'type' => 'Cette commande n’est pas en mode livraison.',
                ]);
            }

            // Vérifier l'affectation du coursier.
            $this->validateCourierAssignment(
                (int) $validated['coursier_id'],
                (int) $order->establishment_id
            );

            // Empêcher deux missions actives du même type
            // pour une même commande.
            $alreadyActive = Mission::where('order_id', $order->id)
                ->where('type', $validated['type'])
                ->whereIn('status', [
                    'PENDING',
                    'IN_PROGRESS',
                    'AWAITING_CONFIRMATION',
                ])
                ->exists();

            if ($alreadyActive) {
                throw ValidationException::withMessages([
                    'type' => 'Une mission de ce type est déjà active pour cette commande.',
                ]);
            }

            $mission = new Mission();
            $mission->type = $validated['type'];
            $mission->address = $validated['address'];
            $mission->order_id = $order->id;
            $mission->coursier_id = $validated['coursier_id'];
            $mission->status = 'PENDING';
            $mission->assigned_at = now();
            $mission->save();

            return $mission;
        });

        $order = Order::find($mission->order_id);

        // Notifier le coursier.
        $coursier = User::find($mission->coursier_id);

        if ($coursier) {
            $coursier->notify(new PressingProNotification(
                'Nouvelle mission attribuée',
                'Une nouvelle mission vous a été attribuée pour une commande.',
                'NEW_MISSION',
                [
                    'mission_id' => $mission->id,
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'mission_type' => $mission->type,
                ]
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Mission créée avec succès.',
            'data' => $mission->load([
                'order',
                'coursier:id,name,phone',
            ]),
        ], 201);
    }

    /**
     * Consulte une mission précise.
     */
    public function show(Request $request, Mission $mission)
    {
        $user = $request->user();

        if ($user->role === 'COURSIER') {
            if ((int) $mission->coursier_id !== (int) $user->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n’êtes pas autorisé à consulter cette mission.',
                ], 403);
            }

        } elseif ($user->role === 'CLIENT') {
            $ownsMission = Order::whereKey($mission->order_id)
                ->where('customer_id', $user->id)
                ->exists();

            if (!$ownsMission) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cette mission ne concerne pas votre commande.',
                ], 403);
            }

        } elseif (in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'ADMIN',
        ])) {
            if (!$this->responsableCanAccessMission($user, $mission)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cette mission ne concerne pas votre établissement.',
                ], 403);
            }

        } else {
            return response()->json([
                'success' => false,
                'message' => 'Accès non autorisé.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $mission->load([
                'order',
                'order.customer',
                'coursier:id,name,phone',
            ]),
        ]);
    }

    /**
     * Modifie une mission ou son statut.
     */
    public function update(Request $request, Mission $mission)
    {
        $user = $request->user();

        $isCourier = $user->role === 'COURSIER';
        $isManager = in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'ADMIN',
        ]);

        if (!$isCourier && !$isManager) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à modifier cette mission.',
            ], 403);
        }

        if ($isCourier && (int) $mission->coursier_id !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Cette mission ne vous est pas attribuée.',
            ], 403);
        }

        if (
            $isManager &&
            !$this->responsableCanAccessMission($user, $mission)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Cette mission ne concerne pas votre établissement.',
            ], 403);
        }

        if (empty(self::TRANSITIONS[$mission->status])) {
            return response()->json([
                'success' => false,
                'message' => 'Cette mission est terminée ou annulée et ne peut plus être modifiée.',
            ], 409);
        }

        $rules = [
            'status' => [
                'sometimes',
                Rule::in(self::STATUSES),
            ],
        ];

        if ($isManager) {
            $rules['address'] = [
                'sometimes',
                'string',
                'max:255',
            ];

            $rules['coursier_id'] = [
                'sometimes',
                'integer',
                'exists:users,id',
            ];
        }

        $validated = $request->validate($rules);

        $ancienCoursierId = $mission->coursier_id;
        $ancienStatut = $mission->status;

        $mission = DB::transaction(function () use (
            $mission,
            $validated,
            $user,
            $isCourier
        ) {
            $mission = Mission::whereKey($mission->id)
                ->lockForUpdate()
                ->firstOrFail();

            $order = Order::whereKey($mission->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (empty(self::TRANSITIONS[$mission->status])) {
                throw ValidationException::withMessages([
                    'status' => 'Cette mission ne peut plus être modifiée.',
                ]);
            }

            if (
                $isCourier &&
                (int) $mission->coursier_id !== (int) $user->id
            ) {
                throw ValidationException::withMessages([
                    'mission' => 'Cette mission ne vous est plus attribuée.',
                ]);
            }

            if (
                $user->role === 'RESPONSABLE_ETABLISSEMENT' &&
                !$this->hasActiveAssignment(
                    (int) $user->id,
                    (int) $order->establishment_id
                )
            ) {
                throw ValidationException::withMessages([
                    'mission' => 'Vous ne possédez plus d’affectation active dans cet établissement.',
                ]);
            }

            if (isset($validated['address'])) {
                $mission->address = $validated['address'];
            }

            if (isset($validated['coursier_id'])) {
                $this->validateCourierAssignment(
                    (int) $validated['coursier_id'],
                    (int) $order->establishment_id
                );

                $mission->coursier_id = $validated['coursier_id'];
            }

            if (isset($validated['status'])) {
                $allowed = self::TRANSITIONS[$mission->status];

                if ($isCourier) {
                    $allowed = array_intersect(
                        $allowed,
                        ['IN_PROGRESS', 'AWAITING_CONFIRMATION']
                    );
                } else {
                    $allowed = array_intersect($allowed, ['CANCELLED']);
                }

                if (
                    $validated['status'] !== $mission->status &&
                    !in_array($validated['status'], $allowed)
                ) {
                    throw ValidationException::withMessages([
                        'status' => 'Ce changement de statut n’est pas autorisé.',
                    ]);
                }

                $mission->status = $validated['status'];
            }

            $mission->save();

            return $mission;
        });

        $order = Order::find($mission->order_id);

        $metadata = [
            'mission_id' => $mission->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'mission_type' => $mission->type,
        ];

        // Le coursier déclare avoir effectué la mission.
        if (
            $ancienStatut !== $mission->status &&
            $mission->status === 'AWAITING_CONFIRMATION'
        ) {
            $client = User::find($order->customer_id);

            if ($client) {
                $client->notify(new PressingProNotification(
                    'Confirmation de mission requise',
                    'Le coursier déclare avoir effectué sa mission. Veuillez confirmer sa réalisation.',
                    'MISSION_AWAITING_CONFIRMATION',
                    $metadata
                ));
            }
        }

        // Notification en cas de réattribution.
        if (
            (int) $mission->coursier_id !== (int) $ancienCoursierId
        ) {
            $nouveauCoursier = User::find($mission->coursier_id);

            if ($nouveauCoursier) {
                $nouveauCoursier->notify(new PressingProNotification(
                    'Mission réattribuée',
                    'Une mission vous a été attribuée.',
                    'MISSION_REASSIGNED',
                    $metadata
                ));
            }
        }

        // Notification en cas d'annulation.
        if (
            $ancienStatut !== $mission->status &&
            $mission->status === 'CANCELLED'
        ) {
            $coursier = User::find($ancienCoursierId);

            if ($coursier) {
                $coursier->notify(new PressingProNotification(
                    'Mission annulée',
                    'La mission de la commande ' . $order->order_number . ' a été annulée.',
                    'MISSION_CANCELLED',
                    $metadata
                ));
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Mission modifiée avec succès.',
            'data' => $mission->fresh()->load([
                'order',
                'coursier:id,name,phone',
            ]),
        ]);
    }

    /**
     * Le client confirme la réalisation d'une mission.
     */
    public function confirmCompletion(Request $request, Mission $mission)
    {
        $user = $request->user();

        if ($user->role !== 'CLIENT') {
            return response()->json([
                'success' => false,
                'message' => 'Seul le client concerné peut confirmer cette mission.',
            ], 403);
        }

        $result = DB::transaction(function () use ($mission, $user) {

            $mission = Mission::whereKey($mission->id)
                ->lockForUpdate()
                ->firstOrFail();

            $order = Order::whereKey($mission->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $order->customer_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'mission' => 'Cette mission ne concerne pas votre commande.',
                ]);
            }

            if ($mission->status !== 'AWAITING_CONFIRMATION') {
                throw ValidationException::withMessages([
                    'mission' => 'Cette mission ne nécessite pas de confirmation.',
                ]);
            }

            if ($mission->type === 'DELIVERY') {

                if ($order->status !== 'READY') {
                    throw ValidationException::withMessages([
                        'mission' => 'La commande n’est pas prête à être livrée.',
                    ]);
                }

                $order->status = 'DELIVERED';
                $order->save();

            } elseif ($mission->type === 'PICKUP') {

                if ($order->status === 'PENDING') {
                    $order->status = 'PICKED_UP';
                    $order->save();
                }
            }

            $mission->status = 'COMPLETED';
            $mission->completed_at = now();
            $mission->save();

            return [
                'mission' => $mission,
                'order' => $order,
            ];
        });

        $mission = $result['mission'];
        $order = $result['order'];

        $metadata = [
            'mission_id' => $mission->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'mission_type' => $mission->type,
        ];

        // Informer les responsables actifs de l'établissement.
        $this->notifyEstablishmentManagers(
            (int) $order->establishment_id,
            'Mission confirmée',
            'Le client a confirmé la réalisation de la mission de la commande ' . $order->order_number . '.',
            'MISSION_COMPLETED',
            $metadata
        );

        // Informer le coursier.
        $coursier = User::find($mission->coursier_id);

        if ($coursier) {
            $coursier->notify(new PressingProNotification(
                'Mission confirmée par le client',
                'Le client a confirmé que votre mission a bien été effectuée.',
                'MISSION_CONFIRMED',
                $metadata
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Mission confirmée avec succès.',
            'data' => $mission->load([
                'order',
                'coursier:id,name,phone',
            ]),
        ]);
    }

    /**
     * Supprime une mission qui n'a pas encore commencé.
     */
    public function destroy(Request $request, Mission $mission)
    {
        $user = $request->user();

        if (!in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'ADMIN',
        ])) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à supprimer une mission.',
            ], 403);
        }

        if (!$this->responsableCanAccessMission($user, $mission)) {
            return response()->json([
                'success' => false,
                'message' => 'Cette mission ne concerne pas votre établissement.',
            ], 403);
        }

        if ($mission->status !== 'PENDING') {
            return response()->json([
                'success' => false,
                'message' => 'Seule une mission non démarrée peut être supprimée ; annulez-la plutôt.',
            ], 409);
        }

        $mission->delete();

        return response()->json([
            'success' => true,
            'message' => 'Mission supprimée avec succès.',
        ]);
    }
}
