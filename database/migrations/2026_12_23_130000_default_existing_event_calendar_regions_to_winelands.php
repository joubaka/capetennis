<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('events')
            ->whereNull('calendar_region')
            ->update(['calendar_region' => 'winelands']);
    }

    public function down(): void
    {
        // Clearing Winelands would also erase independently chosen assignments.
    }
};
