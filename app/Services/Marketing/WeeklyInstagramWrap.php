<?php

namespace App\Services\Marketing;

use App\Models\Event;
use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use App\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

class WeeklyInstagramWrap
{
    public const TIMEZONE = 'Africa/Johannesburg';

    public const LOW_CONFIDENCE_EXPLANATION = 'Low confidence means limited recorded results. Ratings may change with more matches.';

    public const GREEN_YELLOW_RANKINGS_ELIGIBILITY = 'The Green/Yellow CTR rankings in the Weekly Wrap include players with a comparable rating backed by enough recorded singles evidence. There’s no fixed number of events to play. More recent, recorded singles results can help players qualify.';

    private const INACTIVE = ['cancelled', 'canceled', 'archived', 'archive', 'postponed'];

    private const FRIDAY_ENTRIES_LIMIT = 6;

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
        $ratings = app(InstagramRatingHighlights::class)->sections($week, movers: true);
        if ($ratings === [] && $week->toDateString() === InstagramRecalculatedRatings::WEEK_OF) {
            $ratings = app(InstagramRecalculatedRatings::class)->sections();
        }

        return [
            'results' => $results,
            'ratings' => $ratings,
            'entries' => $this->openEntries()->take(4)->map(fn (Event $event) => $this->eventSummary($event) + [
                'closes' => $event->registrationClosesAt()?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function historicalContent(InstagramWeeklyWrap $wrap): ?array
    {
        if ($wrap->week_of !== InstagramRecalculatedRatings::WEEK_OF
            || $wrap->week_of >= $this->week()->toDateString()) {
            return null;
        }

        $ratings = app(InstagramRecalculatedRatings::class)->sections();
        if ($ratings === []) {
            return null;
        }

        return [
            'results' => $this->results(CarbonImmutable::parse($wrap->week_of, self::TIMEZONE)),
            'ratings' => $ratings,
            'entries' => [],
        ];
    }

    public function approvalContent(InstagramWeeklyWrap $wrap): ?array
    {
        if ($wrap instanceof InstagramFridayEntriesPost) {
            $today = CarbonImmutable::today(self::TIMEZONE);
            $nextWeek = $today->startOfWeek(CarbonImmutable::MONDAY)->addWeek();

            return $today->isFriday() && $wrap->week_of === $nextWeek->toDateString() ? $this->fridayContent($nextWeek) : null;
        }
        if ($wrap instanceof InstagramMonthlyMoversPost) {
            $today = CarbonImmutable::today(self::TIMEZONE);
            $month = $today->startOfMonth()->subMonthNoOverflow();

            return $today->day === 1 && $wrap->month_of === $month->toDateString() ? $this->monthlyContent($month) : null;
        }
        $week = $this->week();
        if (! empty($wrap->content['automatic'])) {
            return $wrap->week_of === $week->toDateString() ? $this->automaticContent($week) : null;
        }

        return $wrap->week_of === $week->toDateString() ? $this->content($week) : $this->historicalContent($wrap);
    }

    public function fridayContent(CarbonImmutable $week): ?array
    {
        $start = $week->setTimezone(self::TIMEZONE)->startOfDay();
        $end = $start->addWeek();
        $entries = $this->openEntryCandidates()->map(function (Event $event) use ($start, $end): ?array {
            $closes = $event->registrationClosesAt()?->setTimezone(self::TIMEZONE);
            if ($closes === null || $closes->lt($start) || $closes->gte($end)) {
                return null;
            }

            return $this->eventSummary($event) + ['closes' => $closes->toIso8601String()];
        })->filter()->chunk(100)->reduce(
            fn (Collection $soonest, LazyCollection $chunk): Collection => $soonest->concat($chunk)
                ->sortBy([['closes', 'asc'], ['id', 'asc']])->take(self::FRIDAY_ENTRIES_LIMIT + 1)->values(),
            collect(),
        );

        if ($entries->isEmpty()) {
            return null;
        }

        return [
            'automatic' => true,
            'ratings' => [],
            'entries' => $entries->take(self::FRIDAY_ENTRIES_LIMIT)->all(),
            'more_entries' => $entries->count() > self::FRIDAY_ENTRIES_LIMIT,
        ];
    }

    public function monthlyContent(CarbonImmutable $month): ?array
    {
        $batch = app(InstagramReconstructedMovers::class)->pair($month);
        $ratings = $batch === null
            ? app(InstagramRatingHighlights::class)->calendarMonthMovers($month)
            : app(InstagramReconstructedMovers::class)->sections($month, $batch);
        $ratings = array_values(array_filter($ratings, fn (array $section) => ! empty($section['players'])));

        return $ratings === [] ? null : [
            'automatic' => true,
            ...($batch !== null ? ['monthly_layout' => 'paired-v1'] : []),
            'ratings' => $ratings,
        ];
    }

    public function automaticContent(CarbonImmutable $week): ?array
    {
        $sections = app(InstagramRatingHighlights::class)->automaticSections($week);
        if ($sections === []) {
            return null;
        }

        return $sections + [
            'automatic' => true,
            'results' => $this->results($week),
            'entries' => $this->openEntries()->take(4)->map(fn (Event $event) => $this->eventSummary($event) + [
                'closes' => $event->registrationClosesAt()?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function recalculatedGraphicsEligible(InstagramWeeklyWrap $wrap): bool
    {
        $ratings = $wrap->content['ratings'];

        return ! isset($ratings[0]['recalculated'])
            || ($wrap->week_of === InstagramRecalculatedRatings::WEEK_OF
                && $this->orderedJsonObjects($ratings) === $this->orderedJsonObjects(app(InstagramRecalculatedRatings::class)->sections()));
    }

    private function orderedJsonObjects(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => is_array($item) ? $this->orderedJsonObjects($item) : $item, $value);
    }

    public function openEntries(int $limit = 24): Collection
    {
        return $this->openEntryCandidates()->take($limit)->collect()
            ->sortBy(fn (Event $event) => $event->registrationClosesAt()?->timestamp ?? PHP_INT_MAX)->values();
    }

    private function openEntryCandidates(): LazyCollection
    {
        if (SiteSetting::get('registration_open', '1') !== '1') {
            return LazyCollection::empty();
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
                && $event->registrationIsOpen($now));
    }

    public function caption(InstagramWeeklyWrap $wrap, bool $numberedReviewEstimates = false): string
    {
        if ($wrap instanceof InstagramFridayEntriesPost) {
            $week = CarbonImmutable::parse($wrap->week_of, self::TIMEZONE);
            $dateRange = $week->format('j M Y').' – '.$week->addDays(6)->format('j M Y');
            $entries = collect($wrap->content['entries'])->map(fn (array $entry): string => '• '.$entry['name'].' · closes '
                .CarbonImmutable::parse($entry['closes'])->format('D j M, H:i'))->implode("\n");
            $link = $wrap->content['more_entries'] ? 'See more open events and enter via the link in bio.' : 'Enter via the link in bio.';

            return "Cape Tennis · Entries closing next week\n{$dateRange} (SAST)\n\n{$entries}\n\n{$link}";
        }
        if ($wrap instanceof InstagramMonthlyMoversPost) {
            $month = CarbonImmutable::parse($wrap->month_of, self::TIMEZONE);
            $dates = $wrap->content['ratings'][0];
            $from = CarbonImmutable::parse($dates['comparison_start'], self::TIMEZONE)->format('j M Y');
            $to = CarbonImmutable::parse($dates['date'], self::TIMEZONE)->format('j M Y');

            $pools = collect($wrap->content['ratings'])->pluck('label')->join(', ', ' and ');
            $adjusted = collect($wrap->content['ratings'])->whereStrict('reference_adjusted', true)->pluck('label')->join(', ', ' and ');
            $period = isset($dates['baseline'])
                ? 'Recalculated CTR gains from '.$from.' to '.$to
                : (isset($dates['recalculated']) ? 'Recalculated' : 'Saved').' ratings compared '.$from.' to '.$to;

            return 'Cape Tennis Biggest Movers · '.$month->format('F Y')."\n\n"
                .$period."\n\n"
                .'Up to five boys and five girls with the biggest gains in '.$pools.'. '
                .(isset($dates['baseline'])
                    ? 'Players must have comparable ratings at the close of '.CarbonImmutable::parse($dates['baseline'], self::TIMEZONE)->format('j M Y').' and '.$to.'.'
                    : 'Players must have comparable ratings on both dates.')
                .($adjusted !== '' ? "\n\nFor ".$adjusted.', we measured gains against the same group of players on both dates. These adjusted gains can differ from changes shown on individual profiles.' : '');
        }
        $week = CarbonImmutable::parse($wrap->week_of, self::TIMEZONE);
        $parts = ['Cape Tennis Weekly Wrap', $week->subDays(7)->format('j M').' – '.$week->subDay()->format('j M Y')];
        foreach (['results' => 'Published results', 'ratings' => 'Ratings update', 'entries' => 'Entries open'] as $key => $title) {
            if ($wrap->content[$key] === []) {
                continue;
            }
            if ($key === 'ratings') {
                $firstSection = $wrap->content['ratings'][0];
                $title = $firstSection['recalculated'] ?? $title;
                if (isset($firstSection['comparison_start'])) {
                    $from = CarbonImmutable::parse($firstSection['comparison_start'], self::TIMEZONE);
                    $to = CarbonImmutable::parse($firstSection['date'], self::TIMEZONE);
                    $title = 'Monthly rating movers ('.$from->format($from->year === $to->year ? 'j M' : 'j M Y').' – '.$to->format('j M Y').')';
                }
            }
            $lines = collect($wrap->content[$key])->map(function (array $row) use ($key) {
                if ($key === 'ratings') {
                    return $row['label'];
                }
                $closing = isset($row['closes']) ? ' · closes '.CarbonImmutable::parse($row['closes'])->format('j M H:i') : '';

                return $row['name'].$closing;
            });

            $parts[] = $title."\n".$lines->map(fn (string $line) => '• '.$line)->implode("\n");
            if ($key === 'ratings') {
                $sections = collect($wrap->content['ratings']);
                if ($sections->contains(fn (array $section) => empty($section['recalculated'])
                    && preg_match('/\AGreen\/Yellow CTR U(?:9|1[0-3])\z/', $section['label']) === 1)) {
                    $parts[] = self::GREEN_YELLOW_RANKINGS_ELIGIBILITY;
                }
                $hasEstimates = $sections->contains(fn (array $section) => ! empty($section['estimates']));
                $hasLowConfidence = $sections->contains(
                    fn (array $section) => in_array(true, array_column($section['players'], 'low_confidence'), true)
                );

                if ($hasEstimates) {
                    $parts[] = 'Low-confidence estimates on the Red and Orange slides are unranked.';
                }
                if ($numberedReviewEstimates) {
                    $parts[] = 'Numbered Low Confidence Estimates are shown separately below the ranked ratings.';
                } elseif ($hasLowConfidence) {
                    $parts[] = 'Rows marked (low confidence) are suggested ratings.';
                }
                if ($numberedReviewEstimates || $hasEstimates || $hasLowConfidence) {
                    $parts[] = self::LOW_CONFIDENCE_EXPLANATION;
                }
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
