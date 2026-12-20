<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CalendarRegion extends Model
{
    protected $fillable = ['slug', 'name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return array<string, string> */
    public static function activeOptions(): array
    {
        return static::query()->where('is_active', true)->orderBy('id')->pluck('name', 'slug')->all();
    }
}
