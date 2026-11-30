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
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('tariff_id')
                ->nullable()
                ->after('category_id')
                ->constrained('establishment_tariffs')
                ->restrictOnDelete();

            $table->string('clothing_type', 20)
                ->default('NOT_APPLICABLE')
                ->after('tariff_id');

            $table->string('processing_type', 20)
                ->default('NORMAL')
                ->after('clothing_type');

            $table->decimal('quantity', 10, 2)->default(1)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropForeign(['tariff_id']);
            $table->dropColumn(['tariff_id', 'clothing_type', 'processing_type']);
            $table->unsignedInteger('quantity')->default(1)->change();
        });
    }
};
