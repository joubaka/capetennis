<?php

namespace App\Models;

class InstagramMonthlyMoversPost extends InstagramWeeklyWrap
{
    protected $fillable = ['month_of', 'content', 'status', 'approved_by', 'approved_at', 'container_id', 'media_id'];
}
