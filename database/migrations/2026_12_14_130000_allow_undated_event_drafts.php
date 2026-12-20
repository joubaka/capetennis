<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Legacy installations retained NOT NULL dates although current setup
        // forms and the canonical events schema allow private undated drafts.
        Schema::table('events', function (Blueprint $table) {
            $table->date('start_date')->nullable()->change();
            $table->date('end_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Canonical installations were already nullable. The original per-host
        // constraints are not recorded, so tightening them would not reliably
        // reverse up() and could invalidate legitimate private drafts.
        throw new RuntimeException('This date-schema compatibility migration is forward-only. Original constraints were not recorded; any reversal requires a reviewed manual schema change. Existing dates and nullability will not be changed automatically.');
    }
};
