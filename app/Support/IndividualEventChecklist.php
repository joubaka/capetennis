<?php

namespace App\Support;

use App\Models\Event;
use Illuminate\Support\Facades\DB;

/** Read-only review prompts, never an alternative publication or completion gate. */
final class IndividualEventChecklist
{
    public function forEvent(Event $event): array
    {
        $categories = $event->eventCategories()->with('category:id,name')
            ->withCount(['allCategoryEventRegistrations as confirmed_entries' => fn ($query) => $query->activeAndPaid()])
            ->orderBy('id')->limit(100)->get();
        $saved = DB::table('category_results')->where('event_id', $event->id)
            ->select('category_id')->selectRaw('COUNT(*) as positions')->groupBy('category_id')->pluck('positions', 'category_id');

        return [
            'dates_saved' => $event->start_date !== null && $event->end_date !== null,
            'published' => (bool) $event->published,
            'registration_open' => (bool) $event->registrationIsOpen(),
            'category_count' => $event->eventCategories()->count(),
            'categories' => $categories->map(fn ($category) => [
                'name' => $category->category?->name ?? 'Division',
                'cancelled' => $category->isCancelled(),
                'entries' => (int) $category->confirmed_entries,
                'positions' => (int) ($saved[$category->category_id] ?? 0),
            ])->all(),
        ];
    }
}
