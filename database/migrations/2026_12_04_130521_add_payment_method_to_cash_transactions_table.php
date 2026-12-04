<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('cash_transactions', 'payment_method')) {
            Schema::table('cash_transactions', function (Blueprint $table) {
                $table->string('payment_method', 30)
                    ->nullable()
                    ->after('type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cash_transactions', 'payment_method')) {
            Schema::table('cash_transactions', function (Blueprint $table) {
                $table->dropColumn('payment_method');
            });
        }
    }
};