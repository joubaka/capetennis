<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instagram_placement_clicks', function (Blueprint $table) {
            $table->date('click_date');
            $table->string('placement', 32);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->primary(['click_date', 'placement']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_placement_clicks');
    }
};
