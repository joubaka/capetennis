<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('series', fn (Blueprint $table) => $table->timestamp('ownership_configured_at')->nullable());
        Schema::create('series_coordinators', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('series_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->unique(['series_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('series_coordinators');
        Schema::table('series', fn (Blueprint $table) => $table->dropColumn('ownership_configured_at'));
    }
};
