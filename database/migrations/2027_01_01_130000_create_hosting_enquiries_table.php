<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_enquiries', function (Blueprint $table) {
            $table->id();
            $table->uuid('submission_token')->unique();
            $table->string('contact_name', 120);
            $table->string('email', 254);
            $table->string('phone', 40)->nullable();
            $table->string('region', 120);
            $table->string('town', 120);
            $table->string('event_type', 16);
            $table->string('timing', 160)->nullable();
            $table->text('details');
            $table->string('status', 16)->default('new')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_enquiries');
    }
};
