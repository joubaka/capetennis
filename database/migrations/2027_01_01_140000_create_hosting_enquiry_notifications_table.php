<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_enquiry_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosting_enquiry_id')->constrained()->cascadeOnDelete();
            // Null denotes the submitter. Never null out a deleted admin's ID.
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('status', 16)->default('queued');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['hosting_enquiry_id', 'admin_id'], 'hosting_enquiry_admin_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_enquiry_notifications');
    }
};
