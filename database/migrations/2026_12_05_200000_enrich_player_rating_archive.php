<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_rating_builds', function (Blueprint $table) {
            $table->unsignedSmallInteger('archive_version')->nullable();
            $table->longText('scale_context')->nullable();
        });
        Schema::table('player_rating_build_scores', function (Blueprint $table) {
            $table->double('strength')->nullable();
            $table->text('activity_context')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('player_rating_build_scores', fn (Blueprint $table) => $table->dropColumn(['strength', 'activity_context']));
        Schema::table('player_rating_builds', fn (Blueprint $table) => $table->dropColumn(['archive_version', 'scale_context']));
    }
};
