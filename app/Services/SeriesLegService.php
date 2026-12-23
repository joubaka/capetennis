<?php

namespace App\Services;

use App\Models\CategoryEvent;
use App\Models\Event;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Creates a private leg from setup only, never competition or financial history. */
final class SeriesLegService
{
    public function copy(Series $series, Event $source, User $actor): Event
    {
        return DB::transaction(function () use ($series, $source, $actor) {
            $series = Series::lockForUpdate()->findOrFail($series->id);
            $source = Event::lockForUpdate()->findOrFail($source->id);
            Gate::forUser($actor)->authorize('manageEvents', $series);
            Gate::forUser($actor)->authorize('event.create');
            Gate::forUser($actor)->authorize('event.settings.manage', $source);
            abort_unless((int) $source->series_id === (int) $series->id, 404);

            $setup = $source->only([
                'information', 'email', 'organizer', 'entryFee', 'deadline',
                'eventType', 'venue_notes', 'pathway_level', 'logo',
            ]);
            $event = new Event(array_merge($setup, [
                'name' => $source->name.' (Next leg)', 'series_id' => $series->id,
                'start_date' => null, 'end_date' => null, 'withdrawal_deadline' => null,
                'status' => 'draft', 'published' => false, 'signUp' => false,
                'results_published' => false, 'result_notifications_enabled' => false,
            ]));
            // Optional saved setup must survive without requiring the calendar
            // module's fillable changes or resolving its active-region list.
            if (array_key_exists('calendar_region', $source->getAttributes())) {
                $event->setAttribute('calendar_region', $source->getRawOriginal('calendar_region'));
            }
            $event->save();
            $event->admins()->sync([$actor->id]);
            foreach ($source->categoryEvents()->orderBy('id')->get() as $category) {
                CategoryEvent::create(array_merge($category->only([
                    'category_id', 'entry_fee', 'ordering', 'entry_limit', 'pathway_level',
                ]), ['event_id' => $event->id, 'nominations_published' => false]));
            }
            activity('series')->performedOn($series)->causedBy($actor)
                ->withProperties(['source_event_id' => $source->id, 'new_event_id' => $event->id])
                ->log('Created private next series leg from setup');

            return $event;
        });
    }
}
