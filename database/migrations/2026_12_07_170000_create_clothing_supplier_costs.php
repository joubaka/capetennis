<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('clothing_supplier_invoices', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignId('event_region_id')->constrained('event_regions')->restrictOnDelete();
            $table->string('supplier', 150);
            $table->string('reference', 150);
            $table->string('description', 255)->nullable();
            $table->bigInteger('amount_cents');
            $table->date('invoice_on');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained('clothing_supplier_invoices')->restrictOnDelete();
            $table->string('reversal_reason', 255)->nullable();
            $table->char('invoice_identity', 64)->nullable()->index();
            $table->uuid('request_token')->unique();
            $table->char('request_fingerprint', 64);
            $table->timestamps();
            $table->index(['event_id', 'event_region_id']);
        });
        Schema::create('clothing_supplier_payments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('invoice_id')->unique()->constrained('clothing_supplier_invoices')->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->date('paid_on');
            $table->string('reference', 150);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_token')->unique();
            $table->char('request_fingerprint', 64);
            $table->timestamps();
        });
    }
    public function down(): void
    {
        if (DB::table('clothing_supplier_invoices')->exists()) throw new RuntimeException('Preserve immutable clothing supplier evidence.');
        Schema::dropIfExists('clothing_supplier_payments');
        Schema::dropIfExists('clothing_supplier_invoices');
    }
};
