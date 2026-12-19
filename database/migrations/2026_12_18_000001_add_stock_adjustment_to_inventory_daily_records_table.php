<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * stock_adjustment = actual_final_count - computed Final Count PM for the
     * record's date. It has been applied to inventory_items.current_quantity so
     * the next day's opening count equals the physical count.
     */
    public function up(): void
    {
        Schema::table('inventory_daily_records', function (Blueprint $table) {
            $table->decimal('stock_adjustment', 15, 2)->default(0)->after('actual_final_count');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_daily_records', function (Blueprint $table) {
            $table->dropColumn('stock_adjustment');
        });
    }
};
