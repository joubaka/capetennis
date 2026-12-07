<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payfast_onsite_attempts', function (Blueprint $table) {
            $table->id();
            $table->char('handoff_key', 64)->unique();
            $table->text('result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payfast_onsite_attempts');
    }
};
