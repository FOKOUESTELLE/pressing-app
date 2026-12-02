<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrderItem;
use App\Models\Category;
use App\Models\Order;
use App\Models\EstablishmentTariff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrderItemController extends Controller
{
    /**
     * Liste des articles accessibles à l'utilisateur.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = OrderItem::with([
            'order',
            'category',
            'tariff',
        ]);

        if ($user->role === 'CLIENT') {
            $query->whereHas('order', function ($q) use ($user) {
                $q->where('customer_id', $user->id);
            });
        } elseif ($user->role !== 'ADMIN') {
            if (!in_array($user->role, [
                'RESPONSABLE_ETABLISSEMENT',
                'AGENT_ACCUEIL',
                'CAISSIER',
            ])) {
                return $this->forbidden();
            }

            $establishmentIds = $this->getActiveEstablishmentIds($user);

            $query->whereHas('order', function ($q) use ($establishmentIds) {
                $q->whereIn('establishment_id', $establishmentIds);
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->get(),
        ]);
    }

    /**
     * Ajouter un article à une commande.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'quantity' => 'required|numeric|gt:0|max:99999999.99',
            'description' => 'required|string|max:500',
            'order_id' => 'required|exists:orders,id',
            'category_id' => 'required|exists:categories,id',
            'clothing_type' => [
                'nullable',
                Rule::in(['LIGHT', 'HEAVY', 'NOT_APPLICABLE']),
            ],
            'processing_type' => [
                'nullable',
                Rule::in(['NORMAL', 'EXPRESS']),
            ],
        ]);

        $user = $request->user();
        $order = Order::findOrFail($validated['order_id']);

        if (!$this->canEditItems($order, $user)) {
            return $this->locked();
        }

        $category = Category::findOrFail($validated['category_id']);

        if (!$category->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Cette catégorie est inactive.',
            ], 422);
        }

        $clothingType = $validated['clothing_type'] ?? 'NOT_APPLICABLE';
        $processingType = $validated['processing_type'] ?? 'NORMAL';

        if ($category->billing_type === 'KG') {
            if (!in_array($clothingType, ['LIGHT', 'HEAVY'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pour une facturation au kilogramme, choisissez un type de vêtement léger ou lourd.',
                ], 422);
            }
        } elseif ($category->billing_type === 'ITEM') {
            $clothingType = 'NOT_APPLICABLE';

            if ((float) $validated['quantity'] != (int) $validated['quantity']) {
                return response()->json([
                    'success' => false,
                    'message' => 'La quantité doit être un nombre entier pour cette catégorie.',
                ], 422);
            }
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Le mode de facturation de cette catégorie est invalide.',
            ], 422);
        }

        $tariff = $this->findActiveTariff(
            $order,
            $category,
            $clothingType,
            $processingType
        );

        if (!$tariff) {
            return response()->json([
                'success' => false,
                'message' => 'Aucun tarif actif ne correspond à cet article dans cet établissement.',
            ], 422);
        }

        $orderItem = DB::transaction(function () use (
            $validated,
            $order,
            $category,
            $tariff,
            $clothingType,
            $processingType
        ) {
            $quantity = (float) $validated['quantity'];
            $unitPrice = $tariff->unit_price;

            $item = OrderItem::create([
                'quantity' => $quantity,
                'description' => $validated['description'],
                'order_id' => $order->id,
                'category_id' => $category->id,
                'tariff_id' => $tariff->id,
                'clothing_type' => $clothingType,
                'processing_type' => $processingType,
                'unit_price' => $unitPrice,
                'subtotal' => (int) round($quantity * $unitPrice),
            ]);

            $order->updateTotal();

            return $item;
        });

        $orderItem->load(['order', 'category', 'tariff']);

        return response()->json([
            'success' => true,
            'message' => 'Article ajouté à la commande avec succès.',
            'data' => $orderItem,
        ], 201);
    }

    /**
     * Consulter un article.
     */
    public function show(Request $request, OrderItem $orderItem)
    {
        if (!$this->canViewOrder($orderItem->order, $request->user())) {
            return $this->forbidden();
        }

        $orderItem->load(['order', 'category', 'tariff']);

        return response()->json([
            'success' => true,
            'data' => $orderItem,
        ]);
    }

    /**
     * Modifier un article.
     */
    public function update(Request $request, OrderItem $orderItem)
    {
        $user = $request->user();
        $order = $orderItem->order;

        if (!$this->canEditItems($order, $user)) {
            return $this->locked();
        }

        $validated = $request->validate([
            'quantity' => 'sometimes|required|numeric|gt:0|max:99999999.99',
            'description' => 'sometimes|required|string|max:500',
            'category_id' => 'sometimes|required|exists:categories,id',
            'clothing_type' => [
                'sometimes',
                'required',
                Rule::in(['LIGHT', 'HEAVY', 'NOT_APPLICABLE']),
            ],
            'processing_type' => [
                'sometimes',
                'required',
                Rule::in(['NORMAL', 'EXPRESS']),
            ],
        ]);

        $category = isset($validated['category_id'])
            ? Category::findOrFail($validated['category_id'])
            : $orderItem->category;

        if (!$category->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Cette catégorie est inactive.',
            ], 422);
        }

        $clothingType = $validated['clothing_type']
            ?? $orderItem->clothing_type;

        $processingType = $validated['processing_type']
            ?? $orderItem->processing_type;

        if ($category->billing_type === 'KG') {
            if (!in_array($clothingType, ['LIGHT', 'HEAVY'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Choisissez un type de vêtement léger ou lourd.',
                ], 422);
            }
        } elseif ($category->billing_type === 'ITEM') {
            $clothingType = 'NOT_APPLICABLE';

            $quantity = $validated['quantity'] ?? $orderItem->quantity;

            if ((float) $quantity != (int) $quantity) {
                return response()->json([
                    'success' => false,
                    'message' => 'La quantité doit être un nombre entier pour cette catégorie.',
                ], 422);
            }
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Le mode de facturation de cette catégorie est invalide.',
            ], 422);
        }

        $tariff = $this->findActiveTariff(
            $order,
            $category,
            $clothingType,
            $processingType
        );

        if (!$tariff) {
            return response()->json([
                'success' => false,
                'message' => 'Aucun tarif actif ne correspond à cet article dans cet établissement.',
            ], 422);
        }

        DB::transaction(function () use (
            $orderItem,
            $order,
            $validated,
            $category,
            $tariff,
            $clothingType,
            $processingType
        ) {
            $quantity = (float) (
                $validated['quantity'] ?? $orderItem->quantity
            );

            $orderItem->update([
                'quantity' => $quantity,
                'description' => $validated['description']
                    ?? $orderItem->description,
                'category_id' => $category->id,
                'tariff_id' => $tariff->id,
                'clothing_type' => $clothingType,
                'processing_type' => $processingType,
                'unit_price' => $tariff->unit_price,
                'subtotal' => (int) round(
                    $quantity * $tariff->unit_price
                ),
            ]);

            $order->updateTotal();
        });

        $orderItem->load(['order', 'category', 'tariff']);

        return response()->json([
            'success' => true,
            'message' => 'Article modifié avec succès.',
            'data' => $orderItem,
        ]);
    }

    /**
     * Supprimer un article.
     */
    public function destroy(Request $request, OrderItem $orderItem)
    {
        $user = $request->user();
        $order = $orderItem->order;

        if (!$this->canEditItems($order, $user)) {
            return $this->locked();
        }

        DB::transaction(function () use ($orderItem, $order) {
            $orderItem->delete();
            $order->updateTotal();
        });

        return response()->json([
            'success' => true,
            'message' => 'Article supprimé de la commande avec succès.',
        ]);
    }

    /**
     * Vérifier si l'utilisateur peut consulter la commande.
     */
    private function canViewOrder(Order $order, $user): bool
    {
        if ($user->role === 'ADMIN') {
            return true;
        }

        if ($user->role === 'CLIENT') {
            return $order->customer_id === $user->id;
        }

        if (!in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'AGENT_ACCUEIL',
            'CAISSIER',
        ])) {
            return false;
        }

        return $this->hasActiveEstablishmentAssignment(
            $user,
            $order->establishment_id
        );
    }

    /**
     * Vérifier si l'utilisateur peut ajouter, modifier ou supprimer
     * les articles d'une commande.
     */
    private function canEditItems(Order $order, $user): bool
    {
        if (!in_array($user->role, [
            'RESPONSABLE_ETABLISSEMENT',
            'AGENT_ACCUEIL',
        ])) {
            return false;
        }

        if (!$this->hasActiveEstablishmentAssignment(
            $user,
            $order->establishment_id
        )) {
            return false;
        }

        if ($order->payments()->exists()) {
            return false;
        }

        if (in_array($order->status, ['DELIVERED', 'CANCELLED'])) {
            return false;
        }

        if (!in_array($order->recap_status, [
            'DRAFT',
            'CORRECTION_REQUESTED',
        ])) {
            return false;
        }

        return true;
    }

    /**
     * Récupérer un tarif actif correspondant à la commande.
     */
    private function findActiveTariff(
        Order $order,
        Category $category,
        string $clothingType,
        string $processingType
    ): ?EstablishmentTariff {
        return EstablishmentTariff::where(
            'establishment_id',
            $order->establishment_id
        )
            ->where('category_id', $category->id)
            ->where('clothing_type', $clothingType)
            ->where('processing_type', $processingType)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Vérifier l'affectation active dans un établissement.
     */
    private function hasActiveEstablishmentAssignment(
        $user,
        int $establishmentId
    ): bool {
        return $user->staffAssignments()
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
     * Récupérer les établissements auxquels l'utilisateur
     * est actuellement affecté.
     */
    private function getActiveEstablishmentIds($user): array
    {
        return $user->staffAssignments()
            ->where('is_active', true)
            ->whereDate('start_date', '<=', today())
            ->where(function ($query) {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', today());
            })
            ->pluck('establishment_id')
            ->toArray();
    }

    private function locked()
    {
        return response()->json([
            'success' => false,
            'message' => 'Les articles de cette commande ne peuvent plus être modifiés.',
        ], 403);
    }

    private function forbidden()
    {
        return response()->json([
            'success' => false,
            'message' => 'Vous n\'êtes pas autorisé à effectuer cette opération.',
        ], 403);
    }
}
