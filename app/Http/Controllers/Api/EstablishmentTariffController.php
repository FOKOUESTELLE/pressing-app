<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Establishment;
use App\Models\EstablishmentTariff;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;


class EstablishmentTariffController extends Controller
{
    /**
     * Récupérer les établissements accessibles à l'utilisateur.
     * ADMIN : tous les établissements.
     * RESPONSABLE : uniquement ses affectations actives et valides.
     */
    private function accessibleEstablishmentIds()
    {
        $user = auth()->user();

        if ($user->role === 'ADMIN') {
            return null;
        }

        return $user->staffAssignments()
            ->where('is_active', true)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->pluck('establishment_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Vérifier si l'utilisateur peut gérer un établissement.
     */
    private function canManageEstablishment($establishmentId)
    {
        $ids = $this->accessibleEstablishmentIds();

        return $ids === null || in_array(
            (int) $establishmentId,
            array_map('intval', $ids),
            true
        );
    }

    /**
     * Vérifier la correspondance entre facturation et type de vêtement.
     */
    private function validClothingType($billingType, $clothingType)
    {
        $billingType = strtoupper($billingType);

        if ($billingType === 'KG') {
            return in_array($clothingType, ['LIGHT', 'HEAVY'], true);
        }

        if ($billingType === 'ITEM') {
            return $clothingType === 'NOT_APPLICABLE';
        }

        return false;
    }

    /**
     * Liste des tarifs avec filtres.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'establishment_id' => 'sometimes|integer|exists:establishments,id',
            'category_id' => 'sometimes|integer|exists:categories,id',
            'clothing_type' => [
                'sometimes',
                Rule::in(['LIGHT', 'HEAVY', 'NOT_APPLICABLE'])
            ],
            'processing_type' => [
                'sometimes',
                Rule::in(['NORMAL', 'EXPRESS'])
            ],
            'is_active' => 'sometimes|boolean',
        ]);

        $query = EstablishmentTariff::with([
            'establishment:id,name,code',
            'category:id,name,billing_type'
        ]);

        $accessibleIds = $this->accessibleEstablishmentIds();

        if ($accessibleIds !== null) {
            $query->whereIn('establishment_id', $accessibleIds);
        }

        foreach ([
            'establishment_id',
            'category_id',
            'clothing_type',
            'processing_type',
            'is_active'
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $query->where($field, $validated[$field]);
            }
        }

        $tariffs = $query
            ->orderBy('establishment_id')
            ->orderBy('category_id')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'message' => 'Liste des tarifs récupérée avec succès.',
            'data' => $tariffs
        ]);
    }

    /**
     * Créer un tarif.
     * Si le même tarif a été supprimé logiquement, le restaurer.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'establishment_id' => 'required|integer|exists:establishments,id',
            'category_id' => 'required|integer|exists:categories,id',
            'clothing_type' => [
                'required',
                Rule::in(['LIGHT', 'HEAVY', 'NOT_APPLICABLE'])
            ],
            'processing_type' => [
                'required',
                Rule::in(['NORMAL', 'EXPRESS'])
            ],
            'unit_price' => 'required|integer|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        abort_unless(
            $this->canManageEstablishment($validated['establishment_id']),
            403,
            'Vous ne pouvez pas gérer les tarifs de cet établissement.'
        );

        $establishment = Establishment::findOrFail(
            $validated['establishment_id']
        );

        if (!$establishment->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de créer un tarif pour un établissement désactivé.'
            ], 422);
        }

        $category = Category::findOrFail($validated['category_id']);

        if (!$category->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de créer un tarif pour une catégorie désactivée.'
            ], 422);
        }

        if (!$this->validClothingType(
            $category->billing_type,
            $validated['clothing_type']
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Le type de vêtement ne correspond pas au mode de facturation de la catégorie.'
            ], 422);
        }

        $validated['is_active'] = $validated['is_active'] ?? true;

        $existingTariff = EstablishmentTariff::withTrashed()
            ->where('establishment_id', $validated['establishment_id'])
            ->where('category_id', $validated['category_id'])
            ->where('clothing_type', $validated['clothing_type'])
            ->where('processing_type', $validated['processing_type'])
            ->first();

        if ($existingTariff) {
            if (!$existingTariff->trashed()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Un tarif existe déjà pour cette combinaison dans cet établissement.'
                ], 409);
            }

            $existingTariff->restore();

            $existingTariff->update([
                'unit_price' => $validated['unit_price'],
                'is_active' => $validated['is_active'],
            ]);

            $existingTariff->load([
                'establishment:id,name,code',
                'category:id,name,billing_type'
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Ancien tarif restauré et mis à jour avec succès.',
                'data' => $existingTariff
            ]);
        }

        $tariff = EstablishmentTariff::create($validated);

        $tariff->load([
            'establishment:id,name,code',
            'category:id,name,billing_type'
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Tarif créé avec succès.',
            'data' => $tariff
        ], 201);
    }

    /**
     * Consulter un tarif.
     */
    public function show($id)
    {
        $tariff = EstablishmentTariff::with([
            'establishment:id,name,code',
            'category:id,name,billing_type'
        ])->findOrFail($id);

        abort_unless(
            $this->canManageEstablishment($tariff->establishment_id),
            403,
            'Vous ne pouvez pas consulter ce tarif.'
        );

        return response()->json([
            'success' => true,
            'message' => 'Tarif récupéré avec succès.',
            'data' => $tariff
        ]);
    }

    /**
     * Modifier un tarif.
     */
    public function update(Request $request, $id)
    {
        $tariff = EstablishmentTariff::findOrFail($id);

        abort_unless(
            $this->canManageEstablishment($tariff->establishment_id),
            403,
            'Vous ne pouvez pas modifier ce tarif.'
        );

        $validated = $request->validate([
            'establishment_id' => 'sometimes|required|integer|exists:establishments,id',
            'category_id' => 'sometimes|required|integer|exists:categories,id',
            'clothing_type' => [
                'sometimes',
                'required',
                Rule::in(['LIGHT', 'HEAVY', 'NOT_APPLICABLE'])
            ],
            'processing_type' => [
                'sometimes',
                'required',
                Rule::in(['NORMAL', 'EXPRESS'])
            ],
            'unit_price' => 'sometimes|required|integer|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        $establishmentId = $validated['establishment_id']
            ?? $tariff->establishment_id;

        $categoryId = $validated['category_id']
            ?? $tariff->category_id;

        $clothingType = $validated['clothing_type']
            ?? $tariff->clothing_type;

        $processingType = $validated['processing_type']
            ?? $tariff->processing_type;

        abort_unless(
            $this->canManageEstablishment($establishmentId),
            403,
            'Vous ne pouvez pas gérer les tarifs de cet établissement.'
        );

        $establishment = Establishment::findOrFail($establishmentId);
        $category = Category::findOrFail($categoryId);

        $isActive = $validated['is_active'] ?? $tariff->is_active;

        if ($isActive && !$establishment->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d’activer un tarif dans un établissement désactivé.'
            ], 422);
        }

        if ($isActive && !$category->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d’activer un tarif d’une catégorie désactivée.'
            ], 422);
        }

        if (!$this->validClothingType(
            $category->billing_type,
            $clothingType
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Le type de vêtement ne correspond pas au mode de facturation de la catégorie.'
            ], 422);
        }

        $duplicate = EstablishmentTariff::withTrashed()
            ->where('establishment_id', $establishmentId)
            ->where('category_id', $categoryId)
            ->where('clothing_type', $clothingType)
            ->where('processing_type', $processingType)
            ->where('id', '!=', $tariff->id)
            ->exists();

        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => 'Un tarif existe déjà, éventuellement dans la corbeille, pour cette combinaison. Restaurez-le plutôt que d’en créer un autre.'
            ], 409);
        }

        $tariff->update($validated);

        $tariff->load([
            'establishment:id,name,code',
            'category:id,name,billing_type'
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Tarif modifié avec succès.',
            'data' => $tariff
        ]);
    }

    /**
     * Activer un tarif.
     */
    public function activate($id)
    {
        $tariff = EstablishmentTariff::findOrFail($id);

        abort_unless(
            $this->canManageEstablishment($tariff->establishment_id),
            403,
            'Vous ne pouvez pas gérer ce tarif.'
        );

        if (!$tariff->establishment->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d’activer un tarif d’un établissement désactivé.'
            ], 422);
        }

        if (!$tariff->category->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d’activer un tarif d’une catégorie désactivée.'
            ], 422);
        }

        $tariff->update(['is_active' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Tarif activé avec succès.',
            'data' => $tariff->fresh()
        ]);
    }

    /**
     * Désactiver un tarif.
     */
    public function deactivate($id)
    {
        $tariff = EstablishmentTariff::findOrFail($id);

        abort_unless(
            $this->canManageEstablishment($tariff->establishment_id),
            403,
            'Vous ne pouvez pas gérer ce tarif.'
        );

        $tariff->update(['is_active' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Tarif désactivé avec succès.',
            'data' => $tariff->fresh()
        ]);
    }

    /**
     * Suppression logique d'un tarif.
     */
    public function destroy($id)
    {
        $tariff = EstablishmentTariff::findOrFail($id);

        abort_unless(
            $this->canManageEstablishment($tariff->establishment_id),
            403,
            'Vous ne pouvez pas supprimer ce tarif.'
        );

        $tariff->delete();

        return response()->json([
            'success' => true,
            'message' => 'Tarif supprimé avec succès.'
        ]);
    }
}
