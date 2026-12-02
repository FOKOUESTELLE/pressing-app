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
        Schema::create('stock_items', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();

            $table->unsignedInteger('quantity_available')->default(0);
            $table->unsignedInteger('minimum_quantity')->default(0);

            $table->string('unit', 30);

            $table->foreignId('establishment_id')
                ->constrained('establishments')
                ->restrictOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['establishment_id', 'name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_items');
    }
};
