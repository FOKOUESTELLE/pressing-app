<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\StaffAssignment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockController extends Controller
{
    /**
     * Vérifie si l'utilisateur possède une affectation active
     * dans l'établissement concerné.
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
     * Retourne les établissements auxquels l'utilisateur
     * est actuellement affecté.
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
     * Vérifie les droits de consultation d'un article.
     */
    private function authorizeStockAccess(StockItem $stockItem): void
    {
        $user = auth()->user();

        if ($user->role === 'ADMIN') {
            return;
        }

        abort_unless(
            in_array($user->role, [
                'RESPONSABLE_ETABLISSEMENT',
                'AGENT_PRODUCTION',
            ]),
            403,
            'Vous n êtes pas autorisé à accéder au stock.'
        );

        abort_unless(
            $this->hasActiveAssignment($user->id, $stockItem->establishment_id),
            403,
            'Vous n avez pas accès au stock de cet établissement.'
        );
    }

    /**
     * Vérifie les droits de gestion des articles.
     */
    private function authorizeItemManagement(StockItem $stockItem = null): void
    {
        $user = auth()->user();

        abort_unless(
            in_array($user->role, [
                'ADMIN',
                'RESPONSABLE_ETABLISSEMENT',
            ]),
            403,
            'Seul le responsable ou l administrateur peut gérer les articles.'
        );

        if ($user->role === 'ADMIN' || $stockItem === null) {
            return;
        }

        abort_unless(
            $this->hasActiveAssignment($user->id, $stockItem->establishment_id),
            403,
            'Vous n avez pas accès à cet établissement.'
        );
    }

    /**
     * Liste les articles de stock accessibles.
     */
    public function index(Request $request)
    {
        $user = auth()->user();

        abort_unless(
            in_array($user->role, [
                'ADMIN',
                'RESPONSABLE_ETABLISSEMENT',
                'AGENT_PRODUCTION',
            ]),
            403,
            'Accès non autorisé.'
        );

        $request->validate([
            'establishment_id' => ['nullable', 'integer', 'exists:establishments,id'],
            'low_stock' => ['nullable', 'boolean'],
        ]);

        $query = StockItem::with('establishment');

        if ($user->role !== 'ADMIN') {
            $establishmentIds = $this->getActiveEstablishmentIds($user->id);

            $query->whereIn('establishment_id', $establishmentIds);
        }

        if ($request->filled('establishment_id')) {
            $establishmentId = (int) $request->establishment_id;

            if ($user->role !== 'ADMIN') {
                abort_unless(
                    $this->hasActiveAssignment($user->id, $establishmentId),
                    403,
                    'Vous n avez pas accès à cet établissement.'
                );
            }

            $query->where('establishment_id', $establishmentId);
        }

        if ($request->boolean('low_stock')) {
            $query->whereColumn(
                'quantity_available',
                '<=',
                'minimum_quantity'
            );
        }

        return response()->json(
            $query->orderBy('name')->paginate(20)
        );
    }

    /**
     * Crée un article de stock.
     * La quantité initiale est toujours à zéro.
     */
    public function store(Request $request)
    {
        $this->authorizeItemManagement();

        $user = auth()->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'minimum_quantity' => [
                'required',
                'numeric',
                'min:0',
                'max:99999999.99',
            ],
            'unit' => ['required', 'string', 'max:30'],
            'establishment_id' => [
                'required',
                'integer',
                'exists:establishments,id',
            ],
        ]);

        if ($user->role !== 'ADMIN') {
            abort_unless(
                $this->hasActiveAssignment(
                    $user->id,
                    (int) $validated['establishment_id']
                ),
                403,
                'Vous n avez pas accès à cet établissement.'
            );
        }

        $item = StockItem::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'quantity_available' => 0,
            'minimum_quantity' => $validated['minimum_quantity'],
            'unit' => $validated['unit'],
            'establishment_id' => $validated['establishment_id'],
        ]);

        return response()->json([
            'message' => 'Article de stock créé avec succès.',
            'stock_item' => $item->load('establishment'),
        ], 201);
    }

    /**
     * Affiche un article de stock.
     */
    public function show(StockItem $stockItem)
    {
        $this->authorizeStockAccess($stockItem);

        return response()->json([
            'stock_item' => $stockItem->load('establishment'),
        ]);
    }

    /**
     * Modifie les informations d'un article.
     * La quantité disponible ne peut pas être modifiée ici.
     */
    public function update(Request $request, StockItem $stockItem)
    {
        $this->authorizeItemManagement($stockItem);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'minimum_quantity' => [
                'sometimes',
                'required',
                'numeric',
                'min:0',
                'max:99999999.99',
            ],
            'unit' => ['sometimes', 'required', 'string', 'max:30'],
        ]);

        $stockItem->update($validated);

        return response()->json([
            'message' => 'Article de stock modifié avec succès.',
            'stock_item' => $stockItem->fresh()->load('establishment'),
        ]);
    }

    /**
     * Supprime logiquement un article sans mouvement.
     */
    public function destroy(StockItem $stockItem)
    {
        $this->authorizeItemManagement($stockItem);

        if ($stockItem->movements()->exists()) {
            return response()->json([
                'message' => 'Impossible de supprimer cet article : il possède déjà des mouvements de stock.',
            ], 422);
        }

        $stockItem->delete();

        return response()->json([
            'message' => 'Article de stock supprimé avec succès.',
        ]);
    }

    /**
     * Enregistre une entrée ou une sortie de stock.
     */
    public function storeMovement(Request $request, StockItem $stockItem)
    {
        $this->authorizeStockAccess($stockItem);

        $validated = $request->validate([
            'movement_type' => [
                'required',
                Rule::in(['IN', 'OUT']),
            ],
            'quantity' => [
                'required',
                'numeric',
                'gt:0',
                'max:99999999.99',
            ],
            'description' => ['nullable', 'string'],
        ]);

        $movement = DB::transaction(function () use (
            $stockItem,
            $validated,
            $request
        ) {
            // Verrouillage de l'article pour éviter
            // les modifications simultanées du stock.
            $item = StockItem::whereKey($stockItem->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentQuantity = (int) round(
                (float) $item->quantity_available * 100
            );

            $movementQuantity = (int) round(
                (float) $validated['quantity'] * 100
            );

            if ($validated['movement_type'] === 'IN') {
                $newQuantity = $currentQuantity + $movementQuantity;
            } else {
                if ($movementQuantity > $currentQuantity) {
                    throw ValidationException::withMessages([
                        'quantity' => [
                            'La quantité demandée dépasse le stock disponible.',
                        ],
                    ]);
                }

                $newQuantity = $currentQuantity - $movementQuantity;
            }

            if ($newQuantity > 9999999999) {
                throw ValidationException::withMessages([
                    'quantity' => [
                        'La quantité finale dépasse la capacité autorisée.',
                    ],
                ]);
            }

            $item->quantity_available = $newQuantity / 100;
            $item->save();

            return StockMovement::create([
                'movement_type' => $validated['movement_type'],
                'description' => $validated['description'] ?? null,
                'quantity' => $validated['quantity'],
                'movement_date' => now(),
                'stock_item_id' => $item->id,
                'user_id' => $request->user()->id,
            ]);
        });

        return response()->json([
            'message' => $validated['movement_type'] === 'IN'
                ? 'Entrée de stock enregistrée avec succès.'
                : 'Sortie de stock enregistrée avec succès.',
            'movement' => $movement->load('user'),
            'stock_item' => $stockItem->fresh(),
        ], 201);
    }

    /**
     * Consulte l'historique des mouvements d'un article.
     */
    public function movements(StockItem $stockItem)
    {
        $this->authorizeStockAccess($stockItem);

        $movements = $stockItem->movements()
            ->with('user')
            ->orderByDesc('movement_date')
            ->paginate(20);

        return response()->json($movements);
    }
}
