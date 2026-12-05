<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('player_rating_builds', function (Blueprint $table) {
            $table->id();
            $table->char('build_key', 64)->unique();
            $table->date('captured_on');
            $table->date('as_of');
            $table->dateTime('built_at');
            $table->unsignedInteger('model_version');
            $table->char('policy_hash', 64);
            $table->string('source_fingerprint', 128);
            $table->char('publication_fingerprint', 64);
            $table->longText('publication_guard');
            $table->unsignedInteger('rating_count');
            $table->index(['captured_on', 'built_at', 'id'], 'rating_build_date_index');
        });
        Schema::create('player_rating_build_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('build_id')->constrained('player_rating_builds')->cascadeOnDelete();
            $table->unsignedBigInteger('player_id');
            $table->string('ball_pool', 12);
            $table->decimal('score', 7, 4)->nullable();
            $table->boolean('comparable');
            $table->string('comparison_group', 64)->nullable();
            $table->string('reference_group', 64)->nullable();
            $table->string('confidence_label', 20);
            $table->unsignedSmallInteger('confidence_index')->nullable();
            $table->boolean('suggested');
            $table->unique(['build_id', 'ball_pool', 'player_id'], 'rating_build_player_pool_unique');
            $table->index(['ball_pool', 'player_id', 'build_id'], 'rating_score_player_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('player_rating_build_scores');
        Schema::dropIfExists('player_rating_builds');
    }
};
