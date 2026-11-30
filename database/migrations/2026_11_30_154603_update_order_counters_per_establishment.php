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
        Schema::table('order_counters', function (Blueprint $table) {
        $table->unsignedBigInteger('establishment_id')->nullable();
        });

        // Rattacher les anciens compteurs à PressingPro
        DB::table('order_counters')
            ->whereNull('establishment_id')
            ->update(['establishment_id' => 1]);

        Schema::table('order_counters', function (Blueprint $table) {
            $table->unsignedBigInteger('establishment_id')
                ->nullable(false)
                ->change();

            $table->dropPrimary();

            $table->primary(['establishment_id', 'year']);

            $table->foreign('establishment_id')
                ->references('id')
                ->on('establishments')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_counters', function (Blueprint $table) {
            $table->dropForeign(['establishment_id']);
            $table->dropPrimary();
            $table->primary('year');
            $table->dropColumn('establishment_id');
        });
    }
};
