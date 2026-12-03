<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('player_family_relationships', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('player_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('kind', 20);
            $table->unsignedBigInteger('verified_by');
            $table->string('basis', 30);
            $table->timestamp('guardian_until')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['player_id', 'user_id']);
        });
        Schema::create('player_access_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->unsignedBigInteger('player_id')->index();
            $table->unsignedBigInteger('created_by')->index();
            $table->unsignedBigInteger('target_user_id')->nullable()->index();
            $table->string('email');
            $table->string('type', 15);
            $table->string('status', 20)->default('pending')->index();
            $table->string('token_hash', 64);
            $table->timestamp('email_confirmed_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('player_access_requests');
        Schema::dropIfExists('player_family_relationships');
    }
};
