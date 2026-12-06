<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fixtures', fn (Blueprint $table) => $table->string('walkover_reason', 20)->nullable());
        Schema::table('event_competition_absences', fn (Blueprint $table) => $table->string('walkover_reason', 20)->nullable());
    }

    public function down(): void
    {
        Schema::table('event_competition_absences', fn (Blueprint $table) => $table->dropColumn('walkover_reason'));
        Schema::table('fixtures', fn (Blueprint $table) => $table->dropColumn('walkover_reason'));
    }
};
