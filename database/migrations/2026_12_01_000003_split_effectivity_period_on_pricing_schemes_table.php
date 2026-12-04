<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('pricing_schemes', function (Blueprint $table) {
            $table->dateTime('effectivity_start')->nullable()->after('description');
            $table->dateTime('effectivity_end')->nullable()->after('effectivity_start');
        });

        DB::table('pricing_schemes')->update([
            'effectivity_start' => DB::raw('effectivity'),
        ]);

        Schema::table('pricing_schemes', function (Blueprint $table) {
            $table->dropColumn('effectivity');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pricing_schemes', function (Blueprint $table) {
            $table->dateTime('effectivity')->nullable()->after('description');
        });

        DB::table('pricing_schemes')->update([
            'effectivity' => DB::raw('effectivity_start'),
        ]);

        Schema::table('pricing_schemes', function (Blueprint $table) {
            $table->dropColumn(['effectivity_start', 'effectivity_end']);
        });
    }
};
