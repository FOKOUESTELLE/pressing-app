
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajouter les clés étrangères.
     */
    public function up(): void
    {
        // Tarifs par établissement
        Schema::table('establishment_tariffs', function (Blueprint $table) {
            $table->foreign('establishment_id')
                ->references('id')->on('establishments')
                ->restrictOnDelete();

            $table->foreign('category_id')
                ->references('id')->on('categories')
                ->restrictOnDelete();
        });

        // Affectations du personnel
        Schema::table('staff_assignments', function (Blueprint $table) {
            $table->foreign('user_id')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('establishment_id')
                ->references('id')->on('establishments')
                ->restrictOnDelete();
        });

        // Commandes
        Schema::table('orders', function (Blueprint $table) {
            $table->foreign('customer_id')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('manager_id')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('establishment_id')
                ->references('id')->on('establishments')
                ->restrictOnDelete();
        });

        // Lignes de commande
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreign('order_id')
                ->references('id')->on('orders')
                ->cascadeOnDelete();

            $table->foreign('category_id')
                ->references('id')->on('categories')
                ->restrictOnDelete();

            $table->foreign('tariff_id')
                ->references('id')->on('establishment_tariffs')
                ->restrictOnDelete();
        });

        // Missions
        Schema::table('missions', function (Blueprint $table) {
            $table->foreign('order_id')
                ->references('id')->on('orders')
                ->cascadeOnDelete();

            $table->foreign('coursier_id')
                ->references('id')->on('users')
                ->restrictOnDelete();
        });

        // Paiements
        Schema::table('payments', function (Blueprint $table) {
            $table->foreign('order_id')
                ->references('id')->on('orders')
                ->restrictOnDelete();
        });

        // Reçus de paiement
        Schema::table('receipts', function (Blueprint $table) {
            $table->foreign('payment_id')
                ->references('id')->on('payments')
                ->restrictOnDelete();
        });

        // Compteurs de commandes
        Schema::table('order_counters', function (Blueprint $table) {
            $table->foreign('establishment_id')
                ->references('id')->on('establishments')
                ->restrictOnDelete();
        });

        // Opérations de production
        Schema::table('oder_productions', function (Blueprint $table) {
            $table->foreign('order_id')
                ->references('id')->on('orders')
                ->restrictOnDelete();

            $table->foreign('user_id')
                ->references('id')->on('users')
                ->restrictOnDelete();
        });

        // Sessions de caisse
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->foreign('user_id')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('establishment_id')
                ->references('id')->on('establishments')
                ->restrictOnDelete();
        });

        // Transactions de caisse
        Schema::table('cash_transactions', function (Blueprint $table) {
            $table->foreign('cash_session_id')
                ->references('id')->on('cash_sessions')
                ->restrictOnDelete();

            $table->foreign('user_id')
                ->references('id')->on('users')
                ->restrictOnDelete();
        });

        // Articles de stock
        Schema::table('stock_items', function (Blueprint $table) {
            $table->foreign('establishment_id')
                ->references('id')->on('establishments')
                ->restrictOnDelete();
        });

        // Mouvements de stock
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreign('stock_item_id')
                ->references('id')->on('stock_items')
                ->restrictOnDelete();

            $table->foreign('user_id')
                ->references('id')->on('users')
                ->restrictOnDelete();
        });

        // Reçus d'acompte
        Schema::table('deposit_receipts', function (Blueprint $table) {
            $table->foreign('order_id')
                ->references('id')->on('orders')
                ->restrictOnDelete();
        });

        // Réclamations
        Schema::table('complaints', function (Blueprint $table) {
            $table->foreign('user_id')
                ->references('id')->on('users')
                ->restrictOnDelete();

            $table->foreign('order_id')
                ->references('id')->on('orders')
                ->restrictOnDelete();
        });
    }

    /**
     * Supprimer les clés étrangères en cas de rollback.
     */
    public function down(): void
    {
        Schema::table('complaints', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['order_id']);
        });

        Schema::table('deposit_receipts', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropForeign(['stock_item_id']);
            $table->dropForeign(['user_id']);
        });

        Schema::table('stock_items', function (Blueprint $table) {
            $table->dropForeign(['establishment_id']);
        });

        Schema::table('cash_transactions', function (Blueprint $table) {
            $table->dropForeign(['cash_session_id']);
            $table->dropForeign(['user_id']);
        });

        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['establishment_id']);
        });

        Schema::table('oder_productions', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
            $table->dropForeign(['user_id']);
        });

        Schema::table('order_counters', function (Blueprint $table) {
            $table->dropForeign(['establishment_id']);
        });

        Schema::table('receipts', function (Blueprint $table) {
            $table->dropForeign(['payment_id']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('missions', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
            $table->dropForeign(['coursier_id']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
            $table->dropForeign(['category_id']);
            $table->dropForeign(['tariff_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
            $table->dropForeign(['manager_id']);
            $table->dropForeign(['establishment_id']);
        });

        Schema::table('staff_assignments', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['establishment_id']);
        });

        Schema::table('establishment_tariffs', function (Blueprint $table) {
            $table->dropForeign(['establishment_id']);
            $table->dropForeign(['category_id']);
        });
    }
};
