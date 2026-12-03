<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_plus_orders', fn (Blueprint $table) => $table->boolean('super_user_test')->default(false));
    }

    public function down(): void
    {
        Schema::table('player_plus_orders', fn (Blueprint $table) => $table->dropColumn('super_user_test'));
    }
};
