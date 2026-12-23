<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('player_number_sequences', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->unsignedTinyInteger('prefix')->primary();
            $table->unsignedInteger('next_sequence');
        });

        Schema::create('player_numbers', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->string('number', 10)->primary();
            $table->unsignedSmallInteger('birth_year');
            $table->unsignedBigInteger('player_id')->nullable()->index();
            $table->unsignedBigInteger('active_player_id')->nullable()->unique();
            $table->unsignedBigInteger('issued_by');
            $table->timestamp('issued_at');
        });

        Schema::create('player_number_distinct_decisions', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->unsignedBigInteger('first_player_id');
            $table->unsignedBigInteger('second_player_id')->index();
            $table->string('snapshot', 64);
            $table->primary(['first_player_id', 'second_player_id']);
        });

        Schema::create('player_number_reviews', function (Blueprint $table) {
            $table->engine('InnoDB');
            $table->unsignedBigInteger('player_id')->primary();
            $table->unsignedBigInteger('requested_by');
            $table->string('reason', 30);
            $table->timestamp('requested_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('player_number_reviews');
        Schema::dropIfExists('player_number_distinct_decisions');
        Schema::dropIfExists('player_numbers');
        Schema::dropIfExists('player_number_sequences');
    }
};
