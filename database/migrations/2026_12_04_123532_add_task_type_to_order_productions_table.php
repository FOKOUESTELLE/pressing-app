
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('order_productions', 'task_type')) {
            Schema::table('order_productions', function (Blueprint $table) {
                $table->string('task_type', 30)
                    ->default('OTHER')
                    ->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_productions', 'task_type')) {
            Schema::table('order_productions', function (Blueprint $table) {
                $table->dropColumn('task_type');
            });
        }
    }
};
