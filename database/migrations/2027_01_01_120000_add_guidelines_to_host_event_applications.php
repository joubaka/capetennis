<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('host_event_applications', function (Blueprint $table) {
            $table->string('guidelines_version', 64)->nullable();
            $table->timestamp('guidelines_accepted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('host_event_applications', function (Blueprint $table) {
            $table->dropColumn(['guidelines_version', 'guidelines_accepted_at']);
        });
    }
};
