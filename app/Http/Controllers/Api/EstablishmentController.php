<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Establishment;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EstablishmentController extends Controller
{
    /**
     * Lister les établissements.
     */
    public function index()
    {
        $establishments = Establishment::query()
            ->orderBy('name')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'message' => 'Liste des établissements récupérée avec succès.',
            'data' => $establishments,
        ]);
    }

    /**
     * Créer un établissement.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
        ]);

        // Générer automatiquement un code unique.
        $baseCode = Str::upper(Str::slug($validated['name'], ''));

        if ($baseCode === '') {
            $baseCode = 'ETABLISSEMENT';
        }

        $baseCode = substr($baseCode, 0, 30);
        $code = $baseCode;
        $counter = 1;

        // Vérifier aussi les établissements supprimés
        // car leur code reste soumis à la contrainte UNIQUE.
        while (Establishment::withTrashed()->where('code', $code)->exists()) {
            $suffix = '-' . $counter;
            $code = substr($baseCode, 0, 30 - strlen($suffix)) . $suffix;
            $counter++;
        }

        $validated['code'] = $code;
        $validated['is_active'] = true;

        $establishment = Establishment::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Établissement créé avec succès.',
            'data' => $establishment,
        ], 201);
    }

    /**
     * Afficher un établissement.
     */
    public function show($id)
    {
        $establishment = Establishment::findOrFail($id);

        return response()->json([
            'success' => true,
            'message' => 'Établissement récupéré avec succès.',
            'data' => $establishment,
        ]);
    }

    /**
     * Modifier les informations d'un établissement.
     */
    public function update(Request $request, $id)
    {
        $establishment = Establishment::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:150',
            'phone' => 'sometimes|nullable|string|max:30',
            'email' => 'sometimes|nullable|email|max:150',
            'address' => 'sometimes|nullable|string',
            'city' => 'sometimes|nullable|string|max:100',
        ]);

        // Le code et le statut ne sont pas modifiables ici.
        $establishment->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Établissement modifié avec succès.',
            'data' => $establishment->fresh(),
        ]);
    }

    /**
     * Activer un établissement.
     */
    public function activate($id)
    {
        $establishment = Establishment::findOrFail($id);

        $establishment->update([
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Établissement activé avec succès.',
            'data' => $establishment,
        ]);
    }

    /**
     * Désactiver un établissement.
     */
    public function deactivate($id)
    {
        $establishment = Establishment::findOrFail($id);

        $establishment->update([
            'is_active' => false,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Établissement désactivé avec succès.',
            'data' => $establishment,
        ]);
    }
}
