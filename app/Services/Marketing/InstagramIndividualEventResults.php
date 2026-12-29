<?php

namespace App\Services\Marketing;

use App\Models\CategoryResult;
use App\Models\Event;
use Illuminate\Support\Str;

final class InstagramIndividualEventResults
{
    public function divisions(Event $event): array
    {
        if (! $event->published || ! $event->results_published || ! $event->isIndividual()) {
            return [];
        }

        $categories = $event->eventCategories()->with('category')->get()
            ->filter(fn ($division) => filled($division->category?->name))
            ->sortBy([fn ($a, $b) => strcasecmp($a->category->name, $b->category->name), ['category_id', 'asc']])
            ->keyBy('category_id');

        if ($categories->isEmpty()) {
            return [];
        }

        $results = CategoryResult::query()
            ->where('event_id', $event->getKey())
            ->whereIn('category_id', $categories->keys())
            ->whereBetween('position', [1, 3])
            ->whereHas('registration.categoryEventRegistrations.categoryEvent', fn ($category) => $category
                ->whereColumn('category_events.event_id', 'category_results.event_id')
                ->whereColumn('category_events.category_id', 'category_results.category_id'))
            ->whereNotExists(fn ($conflict) => $conflict->selectRaw('1')
                ->from('category_results as other_result')
                ->whereColumn('other_result.event_id', 'category_results.event_id')
                ->whereColumn('other_result.category_id', 'category_results.category_id')
                ->whereColumn('other_result.registration_id', 'category_results.registration_id')
                ->whereColumn('other_result.position', '<>', 'category_results.position'))
            ->with(['registration.players' => fn ($players) => $players->orderBy('players.id')])
            ->orderBy('position')->orderBy('registration_id')
            ->get()->groupBy('category_id');

        $divisions = [];
        foreach ($categories as $categoryId => $division) {
            $rows = [];
            foreach ($results->get($categoryId, collect())->unique('registration_id') as $result) {
                $names = $result->registration->players->map(fn ($player) => Str::squish($player->full_name));
                if ($names->isEmpty() || $names->contains('')) {
                    continue;
                }
                $rows[] = ['place' => (int) $result->position, 'name' => $names->implode(' / ')];
            }

            if ($rows !== []) {
                $divisions[] = ['name' => $division->category->name, 'rows' => $rows];
            }
        }

        return $divisions;
    }
}
