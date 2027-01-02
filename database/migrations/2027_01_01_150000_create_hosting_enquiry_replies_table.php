<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_enquiry_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hosting_enquiry_id')->constrained();
            $table->unsignedBigInteger('admin_id');
            $table->string('recipient', 254);
            $table->text('body');
            $table->string('status', 16)->default('queued');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['hosting_enquiry_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_enquiry_replies');
    }
};
