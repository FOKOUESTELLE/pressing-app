
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_items', function (Blueprint $table) {
            $table->decimal('quantity_available', 10, 2)
                ->unsigned()
                ->default(0)
                ->change();

            $table->decimal('minimum_quantity', 10, 2)
                ->unsigned()
                ->default(0)
                ->change();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('quantity', 10, 2)
                ->unsigned()
                ->change();
        });
    }

    public function down(): void
    {
        // Éviter de perdre les décimales lors d'un retour
        // vers les anciens champs entiers.
        $hasDecimals = DB::table('stock_items')
            ->whereRaw('quantity_available != FLOOR(quantity_available)')
            ->orWhereRaw('minimum_quantity != FLOOR(minimum_quantity)')
            ->exists();

        $hasMovementDecimals = DB::table('stock_movements')
            ->whereRaw('quantity != FLOOR(quantity)')
            ->exists();

        if ($hasDecimals || $hasMovementDecimals) {
            throw new RuntimeException(
                'Rollback impossible : des quantités décimales existent.'
            );
        }

        Schema::table('stock_items', function (Blueprint $table) {
            $table->unsignedInteger('quantity_available')
                ->default(0)
                ->change();

            $table->unsignedInteger('minimum_quantity')
                ->default(0)
                ->change();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->change();
        });
    }
};
