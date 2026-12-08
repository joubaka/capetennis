<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('camp_configurations', function (Blueprint $table) {
            $table->json('participation_fees')->nullable();
            $table->json('programme')->nullable();
        });
        Schema::table('registration_order_items', function (Blueprint $table) {
            $table->json('camp_participation')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('registration_order_items', fn (Blueprint $table) => $table->dropColumn('camp_participation'));
        Schema::table('camp_configurations', fn (Blueprint $table) => $table->dropColumn(['participation_fees', 'programme']));
    }
};
