<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->decimal('unit_price', 15, 2)->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        DB::table('inventory_items')
            ->whereNull('unit_price')
            ->update(['unit_price' => 0]);

        Schema::table('inventory_items', function (Blueprint $table) {
            $table->decimal('unit_price', 15, 2)->nullable(false)->default(0)->change();
        });
    }
};
