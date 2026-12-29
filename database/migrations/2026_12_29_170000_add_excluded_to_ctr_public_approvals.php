<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ctr_public_approvals', function (Blueprint $table) {
            // Historical approved=false rows mean a manual approval was removed.
            $table->boolean('excluded')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('ctr_public_approvals', function (Blueprint $table) {
            $table->dropColumn('excluded');
        });
    }
};
