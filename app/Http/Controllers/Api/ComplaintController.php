<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\StaffAssignment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ComplaintController extends Controller
{
    /**
     * Vérifie si un utilisateur possède une affectation active
     * dans un établissement.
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
     * Retourne les établissements actifs auxquels
     * le responsable est affecté.
     */
    private function getActiveEstablishmentIds(int $userId): array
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
            ->values()
            ->toArray();
    }

    /**
     * Liste les réclamations accessibles à l'utilisateur.
     *
     * CLIENT : ses propres réclamations.
     * RESPONSABLE_ETABLISSEMENT : celles de ses établissements.
     * ADMIN : toutes les réclamations.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless(
            in_array($user->role, [
                'CLIENT',
                'RESPONSABLE_ETABLISSEMENT',
                'ADMIN',
            ]),
            403,
            'Vous n êtes pas autorisé à consulter les réclamations.'
        );

        $validated = $request->validate([
            'status' => [
                'nullable',
                Rule::in(['OPEN', 'IN_PROGRESS', 'RESOLVED']),
            ],
            'establishment_id' => [
                'nullable',
                'integer',
                'exists:establishments,id',
            ],
        ]);

        $query = Complaint::query()
            ->with([
                'order:id,establishment_id',
            ]);

        if ($user->role === 'CLIENT') {
            $query->where('user_id', $user->id);
        }

        if ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
            $establishmentIds = $this->getActiveEstablishmentIds(
                $user->id
            );

            $query->whereHas('order', function ($orderQuery) use (
                $establishmentIds
            ) {
                $orderQuery->whereIn(
                    'establishment_id',
                    $establishmentIds
                );
            });
        }

        if (!empty($validated['establishment_id'])) {
            $establishmentId = (int) $validated['establishment_id'];

            if ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
                abort_unless(
                    $this->hasActiveAssignment(
                        $user->id,
                        $establishmentId
                    ),
                    403,
                    'Vous n avez pas accès à cet établissement.'
                );
            }

            if ($user->role === 'CLIENT') {
                abort(403, 'Ce filtre est réservé à la gestion des établissements.');
            }

            $query->whereHas('order', function ($orderQuery) use (
                $establishmentId
            ) {
                $orderQuery->where(
                    'establishment_id',
                    $establishmentId
                );
            });
        }

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return response()->json(
            $query->orderByDesc('created_at')->paginate(20)
        );
    }

    /**
     * Crée une réclamation pour une commande appartenant au client.
     */
    public function store(Request $request)
    {
        abort_unless(
            $request->user()->role === 'CLIENT',
            403,
            'Seul un client peut créer une réclamation.'
        );

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'order_id' => ['required', 'integer', 'exists:orders,id'],
        ]);

        // Vérifier que la commande appartient bien au client connecté.
        $order = Order::where('customer_id', $request->user()->id)
            ->findOrFail($validated['order_id']);

        $complaint = Complaint::create([
            'subject' => $validated['subject'],
            'description' => $validated['description'],
            'status' => 'OPEN',
            'resolution_message' => null,
            'user_id' => $request->user()->id,
            'order_id' => $order->id,
        ]);

        return response()->json([
            'message' => 'Votre réclamation a été enregistrée.',
            'complaint' => $complaint->load('order:id,establishment_id'),
        ], 201);
    }

    /**
     * Affiche une réclamation.
     */
    public function show(Request $request, Complaint $complaint)
    {
        $user = $request->user();

        if ($user->role === 'CLIENT') {
            abort_unless(
                $complaint->user_id === $user->id,
                403,
                'Vous ne pouvez pas consulter cette réclamation.'
            );
        } elseif ($user->role === 'RESPONSABLE_ETABLISSEMENT') {
            $order = $complaint->order;

            abort_unless(
                $order && $this->hasActiveAssignment(
                    $user->id,
                    $order->establishment_id
                ),
                403,
                'Vous n avez pas accès à cette réclamation.'
            );
        } elseif ($user->role !== 'ADMIN') {
            abort(403, 'Accès non autorisé.');
        }

        return response()->json([
            'complaint' => $complaint->load('order:id,establishment_id'),
        ]);
    }

    /**
     * Met à jour le traitement d'une réclamation.
     *
     * Seul le responsable de l'établissement concerné
     * peut changer son statut.
     */
    public function update(Request $request, Complaint $complaint)
    {
        $user = $request->user();

        abort_unless(
            $user->role === 'RESPONSABLE_ETABLISSEMENT',
            403,
            'Seul le responsable de l établissement peut traiter une réclamation.'
        );

        $order = $complaint->order;

        abort_unless(
            $order && $this->hasActiveAssignment(
                $user->id,
                $order->establishment_id
            ),
            403,
            'Vous n avez pas accès à cette réclamation.'
        );

        $validated = $request->validate([
            'status' => [
                'required',
                Rule::in(['IN_PROGRESS', 'RESOLVED']),
            ],
            'resolution_message' => [
                'required_if:status,RESOLVED',
                'nullable',
                'string',
            ],
        ]);

        DB::transaction(function () use (
            $complaint,
            $validated
        ) {
            $lockedComplaint = Complaint::whereKey($complaint->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Une réclamation résolue est définitive.
            if ($lockedComplaint->status === 'RESOLVED') {
                throw ValidationException::withMessages([
                    'status' => [
                        'Cette réclamation est déjà résolue.',
                    ],
                ]);
            }

            // Respecter le cycle OPEN -> IN_PROGRESS -> RESOLVED.
            if (
                $lockedComplaint->status === 'OPEN'
                && $validated['status'] !== 'IN_PROGRESS'
            ) {
                throw ValidationException::withMessages([
                    'status' => [
                        'La réclamation doit d abord être prise en charge.',
                    ],
                ]);
            }

            if (
                $lockedComplaint->status === 'IN_PROGRESS'
                && $validated['status'] !== 'RESOLVED'
            ) {
                throw ValidationException::withMessages([
                    'status' => [
                        'La réclamation est déjà en cours de traitement.',
                    ],
                ]);
            }

            $lockedComplaint->status = $validated['status'];

            if ($validated['status'] === 'RESOLVED') {
                $lockedComplaint->resolution_message =
                    $validated['resolution_message'];
            }

            $lockedComplaint->save();
        });

        return response()->json([
            'message' => $validated['status'] === 'IN_PROGRESS'
                ? 'La réclamation a été prise en charge.'
                : 'La réclamation a été résolue.',
            'complaint' => $complaint->fresh()->load(
                'order:id,establishment_id'
            ),
        ]);
    }
}
