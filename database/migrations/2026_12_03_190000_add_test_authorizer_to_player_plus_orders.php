<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_plus_orders', fn (Blueprint $table) => $table->unsignedBigInteger('test_authorized_by')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('player_plus_orders', fn (Blueprint $table) => $table->dropColumn('test_authorized_by'));
    }
};
