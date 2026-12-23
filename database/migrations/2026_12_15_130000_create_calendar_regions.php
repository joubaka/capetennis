<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_regions', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 32)->unique();
            $table->string('name', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $timestamp = now();

        DB::table('calendar_regions')->insert([
            ['slug' => 'winelands', 'name' => 'Winelands', 'created_at' => $timestamp, 'updated_at' => $timestamp],
            ['slug' => 'metropole', 'name' => 'Metropole', 'created_at' => $timestamp, 'updated_at' => $timestamp],
            ['slug' => 'northern-cape', 'name' => 'Northern Cape', 'created_at' => $timestamp, 'updated_at' => $timestamp],
            ['slug' => 'eden', 'name' => 'Eden', 'created_at' => $timestamp, 'updated_at' => $timestamp],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_regions');
    }
};
