<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Models\StaffAssignment;
use App\Notifications\PressingProNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    private const STATUSES = [
        'PENDING',
        'PICKED_UP',
        'IN_PROGRESS',
        'READY',
        'DELIVERED',
        'CANCELLED',
    ];

    /**
     * Vérifie si un membre du personnel possède une affectation
     * active dans un établissement.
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
            ->exists();
    }

    /**
     * Liste les commandes selon le rôle et les établissements accessibles.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Order::with([
            'manager:id,name',
            'orderItems.category',
        ])->latest('order_date');

        // Administrateur : accès à toutes les commandes.
        if ($user->role === 'ADMIN') {
            $query->with([
                'customer:id,name,phone',
                'payments.receipt',
                'missions.coursier',
            ]);
        }

        // Client : uniquement ses propres commandes.
        elseif ($user->role === 'CLIENT') {
            $query->where('customer_id', $user->id)
                ->with([
                    'customer:id,name,phone',
                    'payments.receipt',
                ]);
        }

        // Personnel : commandes des établissements auxquels il est affecté.
        elseif (in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'AGENT_ACCUEIL',
            'AGENT_PRODUCTION',
            'CAISSIER',
        ])) {
            $establishmentIds = StaffAssignment::where('user_id', $user->id)
                ->where('is_active', true)
                ->whereDate('start_date', '<=', today())
                ->where(function ($query) {
                    $query->whereNull('end_date')
                        ->orWhereDate('end_date', '>=', today());
                })
                ->pluck('establishment_id');

            $query->whereIn('establishment_id', $establishmentIds);

            // Le caissier et le responsable peuvent consulter les paiements.
            if (in_array($user->role, [
                'CAISSIER',
                'RESPONSABLE_ETABLISSEMENT',
            ])) {
                $query->with('payments.receipt');
            }

            // Le responsable supervise également les missions.
            if ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
                $query->with('missions.coursier');
            }
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à consulter les commandes.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate(20),
        ]);
    }

    /**
     * Crée une commande.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $isClient = $user->role === 'CLIENT';

        $isStaff = in_array($user->role, [
            'AGENT_ACCUEIL',
            'RESPONSABLE_ETABLISSEMENT',
        ]);

        if (! $isClient && ! $isStaff) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à créer une commande.',
            ], 403);
        }

        $rules = [
            'recovery_mode' => 'required|in:ON_SITE,DELIVERY',

            'pickup_address' => 'nullable|string|max:255',

            'delivery_address' => 'required_if:recovery_mode,DELIVERY|nullable|string|max:255',

            'establishment_id' => [
                'required',
                'integer',
                Rule::exists('establishments', 'id')
                    ->where(function ($query) {
                        $query->where('is_active', true)
                            ->whereNull('deleted_at');
                    }),
            ],
        ];

        // Le personnel doit sélectionner un client existant.
        if ($isStaff) {
            $rules['customer_id'] = [
                'required',
                'integer',
                Rule::exists('users', 'id')
                    ->where('role', 'CLIENT')
                    ->whereNull('deleted_at'),
            ];
        } else {
            // Un client ne peut pas créer une commande pour un autre client.
            $rules['customer_id'] = 'prohibited';
        }

        $validated = $request->validate($rules);

        $establishmentId = (int) $validated['establishment_id'];

        // Vérifier l'affectation du personnel.
        if (
            $isStaff &&
            ! $this->hasActiveAssignment($user->id, $establishmentId)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas affecté à cet établissement.',
            ], 403);
        }

        $customerId = $isClient
            ? $user->id
            : (int) $validated['customer_id'];

        // Création de la commande.
        $order = DB::transaction(function () use (
            $validated,
            $establishmentId,
            $customerId
        ) {
            $order = new Order();

            $order->customer_id = $customerId;
            $order->establishment_id = $establishmentId;
            $order->order_number = Order::nextOrderNumber($establishmentId);
            $order->order_date = now();
            $order->recovery_mode = $validated['recovery_mode'];
            $order->pickup_address = $validated['pickup_address'] ?? null;
            $order->delivery_address = $validated['delivery_address'] ?? null;
            $order->status = 'PENDING';
            $order->recap_status = 'DRAFT';

            $order->save();
            $order->updateTotal();

            return $order;
        });

        // Notifier les responsables actifs de cet établissement.
        $responsables = StaffAssignment::with('user')
            ->where('establishment_id', $establishmentId)
            ->where('is_active', true)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->whereHas('user', function ($query) {
                $query->where('role', 'RESPONSABLE_ETABLISSEMENT');
            })
            ->get()
            ->unique('user_id');

        foreach ($responsables as $assignment) {
            if ($assignment->user) {
                $assignment->user->notify(new PressingProNotification(
                    'Nouvelle commande',
                    'Une nouvelle commande vient d’être passée.',
                    'NEW_ORDER',
                    [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                    ]
                ));
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Commande créée avec succès.',
            'data' => $order,
        ], 201);
    }

    /**
     * Prise en charge d'une commande par un responsable.
     */
    public function takeCharge(Request $request, Order $order)
    {
        $user = $request->user();

        if ($user->role !== 'RESPONSABLE_ETABLISSEMENT') {
            return response()->json([
                'success' => false,
                'message' => 'Seul le responsable de l’établissement peut prendre en charge une commande.',
            ], 403);
        }

        if (! $this->hasActiveAssignment($user->id, $order->establishment_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas affecté à cet établissement.',
            ], 403);
        }

        $updatedOrder = DB::transaction(function () use ($user, $order) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Revérifier l'affectation pendant l'opération.
            if (! $this->hasActiveAssignment($user->id, $lockedOrder->establishment_id)) {
                throw ValidationException::withMessages([
                    'establishment' => 'Vous n’êtes plus affecté à cet établissement.',
                ]);
            }

            if ($lockedOrder->manager_id !== null) {
                throw ValidationException::withMessages([
                    'order' => 'Cette commande est déjà attribuée à un responsable.',
                ]);
            }

            if ($lockedOrder->status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'order' => 'Seule une commande en attente peut être prise en charge.',
                ]);
            }

            $lockedOrder->manager_id = $user->id;
            $lockedOrder->status = 'IN_PROGRESS';
            $lockedOrder->save();

            return $lockedOrder;
        });

        $updatedOrder->load([
            'manager:id,name',
            'orderItems.category',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Commande prise en charge avec succès.',
            'data' => $updatedOrder,
        ]);
    }

    /**
     * Envoie le récapitulatif au client pour confirmation.
     */
    public function sendRecap(Request $request, Order $order)
    {
        $user = $request->user();

        if ($user->role !== 'RESPONSABLE_ETABLISSEMENT') {
            return response()->json([
                'success' => false,
                'message' => 'Seul le responsable d’établissement peut envoyer le récapitulatif.',
            ], 403);
        }

        if (! $this->hasActiveAssignment($user->id, $order->establishment_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas affecté à cet établissement.',
            ], 403);
        }

        $updatedOrder = DB::transaction(function () use ($user, $order) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->hasActiveAssignment($user->id, $lockedOrder->establishment_id)) {
                throw ValidationException::withMessages([
                    'establishment' => 'Vous n’êtes plus affecté à cet établissement.',
                ]);
            }

            if ((int) $lockedOrder->manager_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'order' => 'Cette commande ne vous est pas attribuée.',
                ]);
            }

            if ($lockedOrder->status !== 'IN_PROGRESS') {
                throw ValidationException::withMessages([
                    'order' => 'La commande doit être en cours de traitement.',
                ]);
            }

            if ($lockedOrder->orderItems()->doesntExist()) {
                throw ValidationException::withMessages([
                    'orderItems' => 'Ajoutez au moins un article avant d’envoyer le récapitulatif.',
                ]);
            }

            if (! in_array($lockedOrder->recap_status, [
                'DRAFT',
                'CORRECTION_REQUESTED',
            ])) {
                throw ValidationException::withMessages([
                    'recap_status' => 'Le récapitulatif ne peut pas être envoyé dans son état actuel.',
                ]);
            }

            $lockedOrder->recap_status = 'AWAITING_CONFIRMATION';
            $lockedOrder->save();

            return $lockedOrder;
        });

        // Notifier le client après la transaction.
        $client = User::find($updatedOrder->customer_id);

        if ($client) {
            $client->notify(new PressingProNotification(
                'Récapitulatif disponible',
                'Le récapitulatif de votre commande est prêt. Veuillez le consulter et le confirmer.',
                'RECAP_SENT',
                [
                    'order_id' => $updatedOrder->id,
                    'order_number' => $updatedOrder->order_number,
                ]
            ));
        }

        $updatedOrder->load([
            'orderItems.category',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Le récapitulatif a été envoyé au client pour confirmation.',
            'data' => $updatedOrder,
        ]);
    }

    /**
     * Confirmation du récapitulatif par le client.
     */
    public function confirmRecap(Request $request, Order $order)
    {
        $user = $request->user();

        if ($user->role !== 'CLIENT') {
            return response()->json([
                'success' => false,
                'message' => 'Seul le client peut confirmer ce récapitulatif.',
            ], 403);
        }

        $updatedOrder = DB::transaction(function () use ($user, $order) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedOrder->customer_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'order' => 'Vous n’êtes pas autorisé à confirmer ce récapitulatif.',
                ]);
            }

            if ($lockedOrder->recap_status !== 'AWAITING_CONFIRMATION') {
                throw ValidationException::withMessages([
                    'recap_status' => 'Ce récapitulatif ne peut pas être confirmé actuellement.',
                ]);
            }

            $lockedOrder->recap_status = 'CONFIRMED';
            $lockedOrder->save();

            return $lockedOrder;
        });

        // Notifier le responsable.
        $responsable = User::find($updatedOrder->manager_id);

        if ($responsable) {
            $responsable->notify(new PressingProNotification(
                'Récapitulatif confirmé',
                'Le client a confirmé le récapitulatif de sa commande.',
                'RECAP_CONFIRMED',
                [
                    'order_id' => $updatedOrder->id,
                    'order_number' => $updatedOrder->order_number,
                ]
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Récapitulatif confirmé avec succès.',
            'data' => $updatedOrder,
        ]);
    }

    /**
     * Demande de correction du récapitulatif par le client.
     */
    public function requestRecapCorrection(Request $request, Order $order)
    {
        $user = $request->user();

        if ($user->role !== 'CLIENT') {
            return response()->json([
                'success' => false,
                'message' => 'Seul le client peut demander une correction.',
            ], 403);
        }

        $validated = $request->validate([
            'correction_message' => 'required|string|min:5|max:1000',
        ]);

        $updatedOrder = DB::transaction(function () use ($user, $order, $validated) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedOrder->customer_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'order' => 'Vous n’êtes pas autorisé à demander cette correction.',
                ]);
            }

            if ($lockedOrder->recap_status !== 'AWAITING_CONFIRMATION') {
                throw ValidationException::withMessages([
                    'recap_status' => 'Ce récapitulatif ne peut pas être corrigé actuellement.',
                ]);
            }

            $lockedOrder->correction_message = $validated['correction_message'];
            $lockedOrder->recap_status = 'CORRECTION_REQUESTED';
            $lockedOrder->save();

            return $lockedOrder;
        });

        // Notifier le responsable.
        $responsable = User::find($updatedOrder->manager_id);

        if ($responsable) {
            $responsable->notify(new PressingProNotification(
                'Correction demandée',
                'Le client demande une correction du récapitulatif de sa commande.',
                'RECAP_CORRECTION_REQUESTED',
                [
                    'order_id' => $updatedOrder->id,
                    'order_number' => $updatedOrder->order_number,
                    'correction_message' => $updatedOrder->correction_message,
                ]
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Votre demande de correction a été envoyée au responsable.',
            'data' => $updatedOrder,
        ]);
    }

    /**
     * Renvoie le récapitulatif après correction.
     */
    public function resendRecap(Request $request, Order $order)
    {
        $user = $request->user();

        if ($user->role !== 'RESPONSABLE_ETABLISSEMENT') {
            return response()->json([
                'success' => false,
                'message' => 'Seul le responsable d’établissement peut renvoyer le récapitulatif.',
            ], 403);
        }

        if (! $this->hasActiveAssignment($user->id, $order->establishment_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas affecté à cet établissement.',
            ], 403);
        }

        $updatedOrder = DB::transaction(function () use ($user, $order) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->hasActiveAssignment($user->id, $lockedOrder->establishment_id)) {
                throw ValidationException::withMessages([
                    'establishment' => 'Vous n’êtes plus affecté à cet établissement.',
                ]);
            }

            if ((int) $lockedOrder->manager_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'order' => 'Cette commande ne vous est pas attribuée.',
                ]);
            }

            if ($lockedOrder->status !== 'IN_PROGRESS') {
                throw ValidationException::withMessages([
                    'order' => 'La commande doit être en cours de traitement.',
                ]);
            }

            if ($lockedOrder->recap_status !== 'CORRECTION_REQUESTED') {
                throw ValidationException::withMessages([
                    'recap_status' => 'Aucune correction n’est en attente.',
                ]);
            }

            $lockedOrder->recap_status = 'AWAITING_CONFIRMATION';
            $lockedOrder->correction_message = null;
            $lockedOrder->save();

            return $lockedOrder;
        });

        // Notifier le client.
        $client = User::find($updatedOrder->customer_id);

        if ($client) {
            $client->notify(new PressingProNotification(
                'Récapitulatif corrigé',
                'Le responsable a corrigé votre récapitulatif. Vous pouvez maintenant le consulter.',
                'RECAP_RESENT',
                [
                    'order_id' => $updatedOrder->id,
                    'order_number' => $updatedOrder->order_number,
                ]
            ));
        }

        return response()->json([
            'success' => true,
            'message' => 'Récapitulatif envoyé avec succès.',
            'data' => $updatedOrder,
        ]);
    }

    /**
     * Affiche une commande selon les autorisations de l'utilisateur.
     */
    public function show(Request $request, Order $order)
    {
        $user = $request->user();

        // Administrateur : accès complet.
        if ($user->role === 'ADMIN') {
            $order->load([
                'customer:id,name,phone',
                'manager:id,name',
                'orderItems.category',
                'payments.receipt',
                'missions.coursier',
            ]);
        }

        // Client : accès à ses propres commandes uniquement.
        elseif ($user->role === 'CLIENT') {
            if ((int) $order->customer_id !== (int) $user->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n’êtes pas autorisé à consulter cette commande.',
                ], 403);
            }

            $order->load([
                'customer:id,name,phone',
                'manager:id,name',
                'orderItems.category',
                'payments.receipt',
            ]);
        }

        // Personnel : accès limité à son établissement.
        elseif (in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'AGENT_ACCUEIL',
            'AGENT_PRODUCTION',
            'CAISSIER',
        ])) {
            if (! $this->hasActiveAssignment($user->id, $order->establishment_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vous n’êtes pas affecté à cet établissement.',
                ], 403);
            }

            $relations = [
                'manager:id,name',
                'orderItems.category',
            ];

            // Paiements accessibles au caissier et au responsable.
            if (in_array($user->role, [
                'CAISSIER',
                'RESPONSABLE_ETABLISSEMENT',
            ])) {
                $relations[] = 'payments.receipt';
            }

            // Missions accessibles au responsable.
            if ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
                $relations[] = 'missions.coursier';
            }

            $order->load($relations);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à consulter cette commande.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }

    /**
     * Modifie les informations d'une commande ou l'annule.
     */
    public function update(Request $request, Order $order)
    {
        $user = $request->user();

        $isClient = $user->role === 'CLIENT';

        $isStaff = in_array($user->role, [
            'AGENT_ACCUEIL',
            'RESPONSABLE_ETABLISSEMENT',
        ]);

        $isResponsible = $user->role === 'RESPONSABLE_ETABLISSEMENT';

        if (! $isClient && ! $isStaff) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à modifier cette commande.',
            ], 403);
        }

        if ($isClient && (int) $order->customer_id !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à modifier cette commande.',
            ], 403);
        }

        if (
            $isStaff &&
            ! $this->hasActiveAssignment($user->id, $order->establishment_id)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas affecté à cet établissement.',
            ], 403);
        }

        $rules = [
            'recovery_mode' => 'sometimes|in:ON_SITE,DELIVERY',
            'pickup_address' => 'sometimes|nullable|string|max:255',
            'delivery_address' => 'sometimes|nullable|string|max:255',
        ];

        // Seul le responsable peut demander l'annulation.
        $rules['status'] = $isResponsible
            ? 'sometimes|in:CANCELLED'
            : 'prohibited';

        $validated = $request->validate($rules);

        if (empty($validated)) {
            throw ValidationException::withMessages([
                'order' => 'Aucune modification n’a été fournie.',
            ]);
        }

        // L'annulation doit être une opération distincte.
        if (isset($validated['status']) && count($validated) > 1) {
            throw ValidationException::withMessages([
                'status' => 'L’annulation doit être effectuée séparément des autres modifications.',
            ]);
        }

        $updatedOrder = DB::transaction(function () use (
            $order,
            $user,
            $validated,
            $isClient,
            $isStaff,
            $isResponsible
        ) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Revérifier le propriétaire du client.
            if (
                $isClient &&
                (int) $lockedOrder->customer_id !== (int) $user->id
            ) {
                throw ValidationException::withMessages([
                    'order' => 'Vous n’êtes pas autorisé à modifier cette commande.',
                ]);
            }

            // Revérifier l'affectation du personnel.
            if (
                $isStaff &&
                ! $this->hasActiveAssignment($user->id, $lockedOrder->establishment_id)
            ) {
                throw ValidationException::withMessages([
                    'establishment' => 'Vous n’êtes plus affecté à cet établissement.',
                ]);
            }

            // Traitement de l'annulation.
            if (($validated['status'] ?? null) === 'CANCELLED') {
                if (! $isResponsible) {
                    throw ValidationException::withMessages([
                        'status' => 'Seul le responsable peut annuler une commande.',
                    ]);
                }

                // Un responsable ne peut pas annuler la commande attribuée
                // à un autre responsable.
                if (
                    $lockedOrder->manager_id !== null &&
                    (int) $lockedOrder->manager_id !== (int) $user->id
                ) {
                    throw ValidationException::withMessages([
                        'order' => 'Cette commande est attribuée à un autre responsable.',
                    ]);
                }

                if (in_array($lockedOrder->status, ['DELIVERED', 'CANCELLED'])) {
                    throw ValidationException::withMessages([
                        'status' => 'Cette commande ne peut plus être annulée.',
                    ]);
                }

                // Pas d'annulation automatique lorsqu'un paiement existe.
                if ($lockedOrder->payments()->exists()) {
                    throw ValidationException::withMessages([
                        'order' => 'Cette commande comporte déjà un paiement. Une vérification est nécessaire avant son annulation.',
                    ]);
                }

                $lockedOrder->status = 'CANCELLED';
                $lockedOrder->save();

                return $lockedOrder;
            }

            // Modification des informations uniquement avant prise en charge.
            if (
                $lockedOrder->status !== 'PENDING' ||
                $lockedOrder->manager_id !== null ||
                $lockedOrder->payments()->exists()
            ) {
                throw ValidationException::withMessages([
                    'order' => 'Cette commande ne peut plus être modifiée.',
                ]);
            }

            // Distinguer une adresse non fournie d'une adresse explicitement
            // mise à null.
            $recoveryMode = array_key_exists('recovery_mode', $validated)
                ? $validated['recovery_mode']
                : $lockedOrder->recovery_mode;

            $deliveryAddress = array_key_exists('delivery_address', $validated)
                ? $validated['delivery_address']
                : $lockedOrder->delivery_address;

            if ($recoveryMode === 'DELIVERY' && empty($deliveryAddress)) {
                throw ValidationException::withMessages([
                    'delivery_address' => 'Une adresse de livraison est obligatoire en mode DELIVERY.',
                ]);
            }

            $lockedOrder->fill([
                'recovery_mode' => $recoveryMode,
                'pickup_address' => array_key_exists('pickup_address', $validated) ? $validated['pickup_address'] : $lockedOrder->pickup_address,
                'delivery_address' => $deliveryAddress,
            ]);

            $lockedOrder->save();

            return $lockedOrder;
        });

        $updatedOrder->load([
            'manager:id,name',
            'orderItems.category',
        ]);

        return response()->json([
            'success' => true,
            'message' => $updatedOrder->status === 'CANCELLED'
                ? 'Commande annulée avec succès.'
                : 'Commande modifiée avec succès.',
            'data' => $updatedOrder,
        ]);
    }

    /**
     * Suppression logique d'une commande par son client.
     */
    public function destroy(Request $request, Order $order)
    {
        $user = $request->user();

        if ($user->role !== 'CLIENT') {
            return response()->json([
                'success' => false,
                'message' => 'Seul le client peut supprimer sa commande.',
            ], 403);
        }

        if ((int) $order->customer_id !== (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à supprimer cette commande.',
            ], 403);
        }

        $result = DB::transaction(function () use ($order, $user) {
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Revérifier le propriétaire.
            if ((int) $lockedOrder->customer_id !== (int) $user->id) {
                return 'UNAUTHORIZED';
            }

            // La commande doit être en attente et non attribuée.
            if (
                $lockedOrder->status !== 'PENDING' ||
                $lockedOrder->manager_id !== null
            ) {
                return 'NOT_DELETABLE';
            }

            // Aucun paiement ne doit avoir été effectué.
            if ($lockedOrder->payments()->exists()) {
                return 'HAS_PAYMENT';
            }

            // Suppression logique : les données restent conservées.
            $lockedOrder->delete();

            return 'DELETED';
        });

        if ($result === 'UNAUTHORIZED') {
            return response()->json([
                'success' => false,
                'message' => 'Vous n’êtes pas autorisé à supprimer cette commande.',
            ], 403);
        }

        if ($result === 'NOT_DELETABLE') {
            return response()->json([
                'success' => false,
                'message' => 'Cette commande ne peut plus être supprimée.',
            ], 403);
        }

        if ($result === 'HAS_PAYMENT') {
            return response()->json([
                'success' => false,
                'message' => 'Cette commande ne peut pas être supprimée car un paiement a déjà été effectué.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Commande supprimée avec succès.',
        ]);
    }
}
