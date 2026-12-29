<?php

namespace App\Services\Marketing;

use App\Models\Event;
use App\Models\InstagramEventWrap;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class InstagramEventWrapReviews
{
    public function __construct(
        private InstagramIndividualEventResults $individual,
        private InstagramTeamEventResults $team,
    ) {}

    public function enqueueRecent(): void
    {
        $today = CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE);
        $from = $today->subDays(3)->toDateString();
        $to = $today->subDays(2)->toDateString();
        Event::query()->where('published', true)
            ->where(fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereDate('end_date', '>=', $from)->whereDate('end_date', '<=', $to))
                ->orWhere(fn (Builder $query) => $query->whereNull('end_date')->whereDate('start_date', '>=', $from)->whereDate('start_date', '<=', $to)))
            ->with('eventTypeModel')->lazyById(100)
            ->each(function (Event $event) {
                if ($this->canQueue($event)) {
                    InstagramEventWrap::firstOrCreate(['event_id' => $event->id]);
                }
            });

        InstagramEventWrap::query()->whereNull('content')
            ->where(fn (Builder $query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', $today))
            ->with('event.eventTypeModel')->orderBy('checked_at')->orderBy('id')->limit(30)->get()
            ->each(fn (InstagramEventWrap $wrap) => $this->check($wrap));
    }

    public function canQueue(Event $event): bool
    {
        $end = $event->end_date ?? $event->start_date;

        return $event->published && $end
            && ! in_array(strtolower((string) $event->status), ['cancelled', 'canceled', 'postponed', 'archived', 'archive'], true)
            && ($event->isIndividual() || $event->isTeam())
            && $end->toDateString() <= CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE)->subDays(2)->toDateString();
    }

    public function check(InstagramEventWrap $wrap): void
    {
        $content = $this->publishedContent($wrap->event);
        $wrap->update(['content' => $content, 'checked_at' => now()]);
    }

    public function publishedContent(Event $event): ?array
    {
        if (! $this->canQueue($event)) {
            return null;
        }

        $team = $event->isTeam();
        $divisions = $team ? $this->team->divisions($event) : $this->individual->divisions($event);
        if ($divisions === []) {
            return null;
        }

        return [
            'name' => $event->name,
            'type' => $team ? 'Team' : 'Individual',
            'date' => ($event->end_date ?? $event->start_date)->toDateString(),
            'results_url' => route($team ? 'frontend.events.standings' : 'events.results', $event),
            'divisions' => $divisions,
        ];
    }
}
