<?php

namespace App\Services\Marketing;

use App\Models\Event;
use App\Models\InstagramWeeklyWrap;
use App\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class WeeklyInstagramWrap
{
    public const TIMEZONE = 'Africa/Johannesburg';

    private const INACTIVE = ['cancelled', 'canceled', 'archived', 'archive', 'postponed'];

    public function week(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfWeek(CarbonImmutable::MONDAY);
    }

    public function generate(): InstagramWeeklyWrap
    {
        $week = $this->week();

        return InstagramWeeklyWrap::firstOrCreate(
            ['week_of' => $week->toDateString()],
            fn () => ['content' => $this->content($week)],
        );
    }

    public function results(CarbonImmutable $week): array
    {
        return Event::query()->where('published', true)
            ->where(fn (Builder $query) => $query->where('results_published', true)->orWhere('standings_published', true))
            ->whereRaw('coalesce(end_date, start_date) >= ?', [$week->subDays(7)->toDateString()])
            ->whereRaw('coalesce(end_date, start_date) < ?', [$week->toDateString()])
            ->where(fn (Builder $query) => $query->whereNull('status')->orWhereNotIn('status', self::INACTIVE))
            ->with('eventTypeModel')->orderByRaw('coalesce(end_date, start_date) desc')->orderBy('id')->lazy(100)
            ->filter(fn (Event $event) => $event->isTeam() ? $event->standings_published : $event->results_published)
            ->take(4)->map(fn (Event $event) => $this->eventSummary($event) + [
                'route' => $event->isTeam() ? 'frontend.events.standings' : 'events.results',
            ])->values()->all();
    }

    public function content(CarbonImmutable $week): array
    {
        $results = $this->results($week);
        return [
            'results' => $results,
            'ratings' => app(InstagramRatingHighlights::class)->sections($week, $results !== []),
            'entries' => $this->openEntries()->take(4)->map(fn (Event $event) => $this->eventSummary($event) + [
                'closes' => $event->registrationClosesAt()?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function openEntries(int $limit = 24): Collection
    {
        if (SiteSetting::get('registration_open', '1') !== '1') {
            return collect();
        }

        $now = Carbon::now(self::TIMEZONE);

        return Event::query()->where('published', true)->where('signUp', true)
            ->whereDate('start_date', '>=', $now->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('status')->orWhereNotIn('status', [...self::INACTIVE, 'completed', 'complete']))
            ->where(fn (Builder $query) => $query->whereNull('results_published')->orWhere('results_published', false))
            ->with(['eventTypeModel', 'campConfiguration'])->orderBy('start_date')->orderBy('id')->lazy(100)
            ->filter(fn (Event $event) => ($event->isIndividual() || $event->isCamp())
                && ! $event->isMasters() && ! $event->isInterprovincialTrials()
                && (! $event->isCamp() || in_array($event->campConfiguration?->method, ['open', 'open_with_invitations'], true))
                && $event->registrationIsOpen($now))
            ->take($limit)->collect()->sortBy(fn (Event $event) => $event->registrationClosesAt()?->timestamp ?? PHP_INT_MAX)->values();
    }

    public function caption(InstagramWeeklyWrap $wrap): string
    {
        $week = CarbonImmutable::parse($wrap->week_of, self::TIMEZONE);
        $parts = ['Cape Tennis Weekly Wrap', $week->subDays(7)->format('j M').' – '.$week->subDay()->format('j M Y')];
        foreach (['results' => 'Published results', 'ratings' => 'Ratings update', 'entries' => 'Entries open'] as $key => $title) {
            if ($wrap->content[$key] === []) {
                continue;
            }
            $lines = collect($wrap->content[$key])->map(function (array $row) use ($key) {
                if ($key === 'ratings') {
                    return $row['label'];
                }
                $closing = isset($row['closes']) ? ' · closes '.CarbonImmutable::parse($row['closes'])->format('j M H:i') : '';

                return $row['name'].$closing;
            });

            $parts[] = $title."\n".$lines->map(fn (string $line) => '• '.$line)->implode("\n");
            if ($key === 'ratings' && collect($wrap->content['ratings'])->contains(fn (array $section) => ! empty($section['estimates']))) {
                $parts[] = 'Low-confidence estimates on the Red and Orange slides are unranked.';
            }
        }
        $parts[] = 'Find results and enter upcoming events via the link in bio.';

        return implode("\n\n", $parts);
    }

    private function eventSummary(Event $event): array
    {
        return ['id' => $event->id, 'name' => Str::limit(Str::squish($event->name), 100)];
    }

}
