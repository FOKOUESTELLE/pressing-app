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
        Schema::create('establishment_tariffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('establishment_id')
                ->constrained('establishments')
                ->restrictOnDelete();

            $table->foreignId('category_id')
                ->constrained('categories')
                ->restrictOnDelete();

            $table->string('clothing_type', 20)
                ->default('NOT_APPLICABLE');

            $table->string('processing_type', 20)
                ->default('NORMAL');

            $table->unsignedInteger('unit_price');

            $table->boolean('is_active')->default(true);

            $table->timestamps();
            $table->softDeletes();
            $table->unique(
                [
                    'establishment_id',
                    'category_id',
                    'clothing_type',
                    'processing_type'
                ],
                'unique_establishment_tariff'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('establishment_tariffs');
    }
};
