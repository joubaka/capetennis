<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instagram_growth_snapshots', function (Blueprint $table) {
            $table->string('username', 30);
            $table->date('snapshot_date');
            $table->unsignedBigInteger('followers');
            $table->unsignedBigInteger('media_count')->nullable();
            $table->json('posts')->nullable();
            $table->timestamps();
            $table->primary(['username', 'snapshot_date']);
        });

        Schema::create('instagram_growth_clicks', function (Blueprint $table) {
            $table->date('click_date')->primary();
            $table->unsignedBigInteger('clicks')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_growth_clicks');
        Schema::dropIfExists('instagram_growth_snapshots');
    }
};
