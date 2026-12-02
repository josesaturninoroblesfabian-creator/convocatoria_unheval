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
        Schema::table('recruitment_calls', function (Blueprint $table) {
            $table->dateTime('disclosure_starts_at')->nullable();
            $table->dateTime('disclosure_ends_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('recruitment_calls', function (Blueprint $table) {
            $table->dropColumn(['disclosure_starts_at', 'disclosure_ends_at']);
        });
    }
};
