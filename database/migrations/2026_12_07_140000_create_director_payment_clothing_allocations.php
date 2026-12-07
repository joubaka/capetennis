<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('director_payment_clothing_allocations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('event_id')->constrained('events', 'id', 'dpca_event_fk')->restrictOnDelete();
            $table->foreignId('source_payout_id')->constrained('event_payouts', 'id', 'dpca_source_fk')->restrictOnDelete();
            $table->foreignId('registration_adjustment_id')->unique('dpca_adjustment_unique')->constrained('event_payouts', 'id', 'dpca_adjustment_fk')->restrictOnDelete();
            $table->foreignId('clothing_settlement_id')->unique('dpca_clothing_unique')->constrained('regional_clothing_settlements', 'id', 'dpca_clothing_fk')->restrictOnDelete();
            $table->foreignId('event_region_id')->constrained('event_regions', 'id', 'dpca_region_fk')->restrictOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users', 'id', 'dpca_recipient_fk')->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users', 'id', 'dpca_actor_fk')->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->date('actual_paid_on');
            $table->boolean('source_date_was_unknown');
            $table->uuid('request_token')->unique();
            $table->char('request_fingerprint', 64);
            $table->char('source_fingerprint', 64);
            $table->timestamps();
            $table->index(['source_payout_id', 'id'], 'director_clothing_allocation_source');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('director_payment_clothing_allocations')->exists()) {
            throw new RuntimeException('Preserve immutable director clothing allocations before removing their schema.');
        }
        Schema::dropIfExists('director_payment_clothing_allocations');
    }
};
