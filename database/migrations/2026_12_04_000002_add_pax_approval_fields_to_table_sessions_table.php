<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->foreignId('pax_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('pax_approved_by_name')->nullable();
            $table->dateTime('pax_approved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pax_approved_by');
            $table->dropColumn(['pax_approved_by_name', 'pax_approved_at']);
        });
    }
};
