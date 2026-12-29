<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ctr_public_approvals', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('event_id')->primary();
            $table->boolean('approved');
            $table->unsignedBigInteger('updated_by');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ctr_public_approvals');
    }
};
