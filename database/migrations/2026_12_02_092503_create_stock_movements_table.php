<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
             // IN ou OUT : entrée ou sortie de stock
            $table->string('movement_type', 20);

            $table->text('description')->nullable();
            $table->unsignedInteger('quantity');

            $table->timestamp('movement_date');

            $table->foreignId('stock_item_id')
                ->constrained('stock_items')
                ->restrictOnDelete();

            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            $table->index(['stock_item_id', 'movement_date']);
            $table->index('movement_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
