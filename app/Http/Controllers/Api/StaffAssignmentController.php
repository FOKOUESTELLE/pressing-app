<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StaffAssignment;
use App\Models\User;
use App\Models\Establishment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffAssignmentController extends Controller
{
    /**
     * Rôles autorisés à être affectés à un établissement.
     */
    private const ALLOWED_ROLES = [
        'COURSIER',
        'RESPONSABLE_ETABLISSEMENT',
        'CAISSIER',
        'AGENT_ACCUEIL',
        'AGENT_PRODUCTION',
    ];

    /**
     * Départements de production disponibles.
     */
    private const DEPARTMENTS = [
        'WASHING',
        'DRYING',
        'IRONING',
        'OTHER',
    ];

    /**
     * Liste des affectations.
     *
     * Filtres possibles :
     * - user_id
     * - establishment_id
     * - is_active
     * - department
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'user_id' => [
                'sometimes',
                'integer',
                'exists:users,id',
            ],

            'establishment_id' => [
                'sometimes',
                'integer',
                'exists:establishments,id',
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],

            'department' => [
                'sometimes',
                Rule::in(self::DEPARTMENTS),
            ],
        ]);

        $query = StaffAssignment::with([
            'user:id,name,email,role',
            'establishment:id,name,code',
        ]);

        if (isset($validated['user_id'])) {
            $query->where('user_id', $validated['user_id']);
        }

        if (isset($validated['establishment_id'])) {
            $query->where(
                'establishment_id',
                $validated['establishment_id']
            );
        }

        if (isset($validated['is_active'])) {
            $query->where('is_active', $validated['is_active']);
        }

        if (isset($validated['department'])) {
            $query->where('department', $validated['department']);
        }

        $assignments = $query
            ->orderByDesc('created_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $assignments,
        ]);
    }

    /**
     * Créer une affectation.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'user_id' => [
                'required',
                'integer',
                'exists:users,id',
            ],

            'establishment_id' => [
                'required',
                'integer',
                'exists:establishments,id',
            ],

            'department' => [
                'sometimes',
                'required',
                Rule::in(self::DEPARTMENTS),
            ],

            'start_date' => [
                'required',
                'date',
            ],

            'end_date' => [
                'nullable',
                'date',
                'after_or_equal:start_date',
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        $user = User::findOrFail($validated['user_id']);

        // Vérifier que l'utilisateur possède un rôle autorisé.
        if (!in_array($user->role, self::ALLOWED_ROLES, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Cet utilisateur ne possède pas un rôle autorisé pour une affectation.',
            ], 422);
        }

        // Vérifier que l'établissement existe et est actif.
        $establishment = Establishment::findOrFail(
            $validated['establishment_id']
        );

        if (!$establishment->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d’affecter un employé à un établissement inactif.',
            ], 422);
        }

        // Un agent de production doit avoir une équipe.
        if ($user->role === 'AGENT_PRODUCTION') {
            if (empty($validated['department'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Veuillez préciser l’équipe de production de cet agent.',
                ], 422);
            }
        } else {
            // Les autres rôles ne possèdent pas de département de production.
            $validated['department'] = 'OTHER';
        }

        $isActive = $validated['is_active'] ?? true;

        // Vérifier les chevauchements uniquement pour une affectation active.
        if ($isActive && $this->hasOverlappingAssignment(
            $validated['user_id'],
            $validated['establishment_id'],
            $validated['start_date'],
            $validated['end_date']
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Cet employé possède déjà une affectation active sur cette période dans cet établissement.',
            ], 422);
        }

        $assignment = StaffAssignment::create([
            'user_id' => $validated['user_id'],
            'establishment_id' => $validated['establishment_id'],
            'department' => $validated['department'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'] ?? null,
            'is_active' => $isActive,
        ]);

        $assignment->load([
            'user:id,name,email,role',
            'establishment:id,name,code',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Affectation créée avec succès.',
            'data' => $assignment,
        ], 201);
    }

    /**
     * Afficher une affectation.
     */
    public function show(StaffAssignment $staffAssignment)
    {
        $staffAssignment->load([
            'user:id,name,email,role',
            'establishment:id,name,code',
        ]);

        return response()->json([
            'success' => true,
            'data' => $staffAssignment,
        ]);
    }

    /**
     * Modifier une affectation.
     */
    public function update(
        Request $request,
        StaffAssignment $staffAssignment
    ) {
        $validated = $request->validate([
            'user_id' => [
                'sometimes',
                'required',
                'integer',
                'exists:users,id',
            ],

            'establishment_id' => [
                'sometimes',
                'required',
                'integer',
                'exists:establishments,id',
            ],

            'department' => [
                'sometimes',
                'required',
                Rule::in(self::DEPARTMENTS),
            ],

            'start_date' => [
                'sometimes',
                'required',
                'date',
            ],

            'end_date' => [
                'sometimes',
                'nullable',
                'date',
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        // Reconstituer les valeurs finales de l'affectation.
        $userId = $validated['user_id']
            ?? $staffAssignment->user_id;

        $establishmentId = $validated['establishment_id']
            ?? $staffAssignment->establishment_id;

        $startDate = $validated['start_date']
            ?? $staffAssignment->start_date->format('Y-m-d');

        $endDate = array_key_exists('end_date', $validated)
            ? $validated['end_date']
            : $staffAssignment->end_date?->format('Y-m-d');

        $isActive = $validated['is_active']
            ?? $staffAssignment->is_active;

        // Vérifier la cohérence des dates.
        if ($endDate !== null && $endDate < $startDate) {
            return response()->json([
                'success' => false,
                'message' => 'La date de fin doit être supérieure ou égale à la date de début.',
            ], 422);
        }

        $user = User::findOrFail($userId);

        if (!in_array($user->role, self::ALLOWED_ROLES, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Cet utilisateur ne possède pas un rôle autorisé pour une affectation.',
            ], 422);
        }

        $establishment = Establishment::findOrFail($establishmentId);

        if ($isActive && !$establishment->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d’activer une affectation dans un établissement inactif.',
            ], 422);
        }

        // Déterminer le département final.
        if ($user->role === 'AGENT_PRODUCTION') {
            if (array_key_exists('department', $validated)) {
                $department = $validated['department'];
            } elseif ($userId === $staffAssignment->user_id) {
                $department = $staffAssignment->department;
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Veuillez préciser l’équipe du nouvel agent de production.',
                ], 422);
            }
        } else {
            $department = 'OTHER';
        }

        // Vérifier les chevauchements avec les autres affectations.
        if ($isActive && $this->hasOverlappingAssignment(
            $userId,
            $establishmentId,
            $startDate,
            $endDate,
            $staffAssignment->id
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Cet employé possède déjà une autre affectation active sur cette période dans cet établissement.',
            ], 422);
        }

        $staffAssignment->update([
            'user_id' => $userId,
            'establishment_id' => $establishmentId,
            'department' => $department,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'is_active' => $isActive,
        ]);

        $staffAssignment->load([
            'user:id,name,email,role',
            'establishment:id,name,code',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Affectation mise à jour avec succès.',
            'data' => $staffAssignment,
        ]);
    }

    /**
     * Activer une affectation.
     */
    public function activate(StaffAssignment $staffAssignment)
    {
        $establishment = Establishment::findOrFail(
            $staffAssignment->establishment_id
        );

        if (!$establishment->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d’activer une affectation dans un établissement inactif.',
            ], 422);
        }

        if ($this->hasOverlappingAssignment(
            $staffAssignment->user_id,
            $staffAssignment->establishment_id,
            $staffAssignment->start_date->format('Y-m-d'),
            $staffAssignment->end_date?->format('Y-m-d'),
            $staffAssignment->id
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Une autre affectation active existe déjà pour cet employé sur cette période.',
            ], 422);
        }

        $staffAssignment->update([
            'is_active' => true,
        ]);

        $staffAssignment->load([
            'user:id,name,email,role',
            'establishment:id,name,code',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Affectation activée avec succès.',
            'data' => $staffAssignment,
        ]);
    }

    /**
     * Désactiver une affectation.
     */
    public function deactivate(StaffAssignment $staffAssignment)
    {
        $staffAssignment->update([
            'is_active' => false,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Affectation désactivée avec succès.',
            'data' => $staffAssignment,
        ]);
    }

    /**
     * Supprimer logiquement une affectation.
     *
     * L'historique reste conservé grâce à SoftDeletes.
     */
    public function destroy(StaffAssignment $staffAssignment)
    {
        $staffAssignment->delete();

        return response()->json([
            'success' => true,
            'message' => 'Affectation supprimée avec succès.',
        ]);
    }

    /**
     * Vérifier si une affectation active chevauche une autre période.
     */
    private function hasOverlappingAssignment(
        int $userId,
        int $establishmentId,
        string $startDate,
        ?string $endDate,
        ?int $excludeId = null
    ): bool {
        $query = StaffAssignment::where('user_id', $userId)
            ->where('establishment_id', $establishmentId)
            ->where('is_active', true);

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        // Une affectation existante doit commencer avant la fin
        // de la nouvelle période.
        $query->whereDate(
            'start_date',
            '<=',
            $endDate ?? '9999-12-31'
        );

        // Elle doit également se terminer après le début
        // de la nouvelle période, ou ne pas avoir de date de fin.
        $query->where(function ($subQuery) use ($startDate) {
            $subQuery->whereNull('end_date')
                ->orWhereDate('end_date', '>=', $startDate);
        });

        return $query->exists();
    }
}
