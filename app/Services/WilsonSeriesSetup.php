<?php

namespace App\Services;

use App\Models\Category;
use App\Models\CategoryEvent;
use App\Models\Event;
use App\Models\EventType;
use App\Models\MastersInvitationBatch;
use App\Models\Series;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class WilsonSeriesSetup
{
    public function dashboard(Series $series, Collection $events, User $actor): array
    {
        // A coordinator can see the programme without access to private event operations.
        $managed = $events->filter(fn (Event $event) => $actor->can('event.settings.manage', $event));
        $managed->loadCount('draws')->load([
            'categoryEvents' => fn ($q) => $q->whereNull('cancelled_at')->orderBy('ordering')
                ->with('category:id,name')->withCount([
                    'categoryEventRegistrations as confirmed' => fn ($entries) => $entries->activeAndPaid(),
                ]),
        ]);
        $masters = $managed->filter(fn (Event $event) => $event->isMasters());
        $batches = MastersInvitationBatch::where('series_id', $series->id)
            ->whereIn('event_id', $masters->modelKeys())
            ->whereIn('id', MastersInvitationBatch::selectRaw('MAX(id)')->where('series_id', $series->id)->groupBy('event_id'))
            ->withCount('invitations')->get()->keyBy('event_id');

        $sources = $managed->filter(fn (Event $event) => $this->regular($event) && $event->categoryEvents->isNotEmpty())
            ->reverse()->values();
        $overrides = $sources->mapWithKeys(fn (Event $source) => [$source->id => $source->categoryEvents
            ->filter(fn (CategoryEvent $division) => $this->hasOverride($division, $source))
            ->map(fn (CategoryEvent $division) => $division->category?->name.' · R'.$division->entry_fee)->values()]);

        return compact('managed', 'sources', 'overrides', 'batches');
    }

    private function regular(Event $event): bool
    {
        return in_array((int) $event->eventType, [1, 6], true)
            && (int) $event->eventTypeModel?->type === EventType::INDIVIDUAL
            && ! $event->isMasters() && ! $event->isInterprovincialTrials();
    }

    private function hasOverride(CategoryEvent $division, Event $source): bool
    {
        return $division->entry_fee !== null && (float) $division->entry_fee !== (float) $source->entryFee;
    }

    public function create(Series $series, User $actor, array $data): Event
    {
        return DB::transaction(function () use ($series, $actor, $data) {
            $series = Series::lockForUpdate()->findOrFail($series->id);
            $gate = Gate::forUser($actor);
            $gate->authorize('manageEvents', $series);
            $gate->authorize('event.create');
            abort_unless($series->isWilsonSeries(), 404);

            $masters = ($data['kind'] ?? 'leg') === 'masters';
            $year = substr($data['start_date'], 0, 4);
            if ($series->year && $series->year !== (int) $year) {
                throw ValidationException::withMessages(['start_date' => "Choose a date in {$series->year}."]);
            }
            $name = $masters ? "Wilson Masters {$year}" : "Wilson Series {$year} – ".str($data['town'])->squish();
            if ($series->events()->where('name', $name)->whereDate('start_date', $data['start_date'])->exists()) {
                throw ValidationException::withMessages(['start_date' => 'This tournament already exists on that date.']);
            }

            $type = $masters
                ? EventType::where('code', EventType::MASTERS_CODE)->first()
                : EventType::find(1);
            $event = new Event([
                'name' => $name, 'series_id' => $series->id, 'eventType' => $type?->id,
                'start_date' => $data['start_date'], 'end_date' => $data['start_date'],
                'entryFee' => $data['entryFee'], 'deadline' => $data['deadline'], 'venue_notes' => $data['venue_notes'],
                'status' => 'draft', 'published' => false, 'signUp' => false, 'logo' => '',
                'results_published' => false, 'result_notifications_enabled' => false,
            ]);
            $event->setRelation('eventTypeModel', $type);
            if (! $type || ! ($masters ? $event->isMasters() : $this->regular($event))) {
                throw ValidationException::withMessages(['kind' => 'This tournament type is unavailable. Review the event types.']);
            }

            $divisions = [];
            if (! empty($data['source_event_id'])) {
                $source = $series->events()->lockForUpdate()->findOrFail($data['source_event_id']);
                $gate->authorize('event.settings.manage', $source);
                if ($masters || ! $this->regular($source)) {
                    throw ValidationException::withMessages(['source_event_id' => 'Choose a regular individual leg in this series.']);
                }
                $event->fill($source->only(['email', 'organizer', 'logo', 'pathway_level']));
                $categories = $source->categoryEvents()->whereNull('cancelled_at')->lockForUpdate()->get();
                if ($categories->isEmpty()) {
                    throw ValidationException::withMessages(['source_event_id' => 'Choose a leg with active divisions.']);
                }
                foreach ($categories as $division) {
                    $override = $this->hasOverride($division, $source);
                    if ($override && empty($data['fee_policy'])) {
                        throw ValidationException::withMessages(['fee_policy' => 'Choose how to apply the division fee exceptions.']);
                    }
                    $divisions[] = $division->only(['category_id', 'ordering', 'entry_limit', 'pathway_level']) + [
                        // Null keeps later changes to the tournament fee effective.
                        'entry_fee' => $override && $data['fee_policy'] === 'preserve' ? $division->entry_fee : null,
                    ];
                }
            } elseif (! $masters) {
                $divisions = $this->standardDivisions();
            }

            $event->save();
            $event->admins()->sync([$actor->id]);
            // Masters uses its own reviewed ranking-category links, never the open divisions.
            $event->categoryEvents()->createMany($divisions);
            activity('series')->performedOn($series)->causedBy($actor)
                ->withProperties(['source_event_id' => $data['source_event_id'] ?? null, 'new_event_id' => $event->id,
                    'fee_policy' => $data['fee_policy'] ?? null, 'divisions' => count($divisions)])
                ->log('Created private Wilson tournament');

            return $event;
        });
    }

    private function standardDivisions(): array
    {
        // Resolve existing identities only. Historic labels vary in spacing and punctuation.
        $matches = [];
        foreach (Category::select('id', 'name')->cursor() as $category) {
            $label = preg_replace('/[\s-]+/u', '', strtolower($category->name));
            if (preg_match('~^u/?(9|10|11|12|13|14|18)(boys|girls)(a|b)(?:division)?$~', $label, $parts)) {
                $matches[$parts[1].$parts[2].$parts[3]][] = $category->id;
            }
        }

        $divisions = [];
        foreach ([9, 10, 11, 12, 13, 14, 18] as $age) {
            foreach (['boys', 'girls'] as $gender) {
                foreach (['a', 'b'] as $level) {
                    $ids = $matches[$age.$gender.$level] ?? [];
                    if (count($ids) !== 1) {
                        $label = "U{$age} ".ucfirst($gender).' '.strtoupper($level);
                        throw ValidationException::withMessages(['source_event_id' =>
                            "{$label} is missing or ambiguous. Choose an existing leg or set up divisions in Advanced."]);
                    }
                    $divisions[] = ['category_id' => $ids[0], 'ordering' => count($divisions) + 1, 'entry_fee' => null];
                }
            }
        }

        return $divisions;
    }
}
