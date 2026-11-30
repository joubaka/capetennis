<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_withdrawal_acknowledgements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 16);
            $table->unsignedBigInteger('entry_id');
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('acknowledged_at');
            $table->unique(['event_id', 'user_id', 'source', 'entry_id'], 'withdrawal_ack_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_withdrawal_acknowledgements');
    }
};
