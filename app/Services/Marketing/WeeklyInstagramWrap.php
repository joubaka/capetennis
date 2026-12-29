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

    public const LOW_CONFIDENCE_EXPLANATION = 'Low confidence means limited recorded results. Ratings may change with more matches.';

    public const GREEN_YELLOW_RANKINGS_ELIGIBILITY = 'The Green/Yellow CTR rankings in the Weekly Wrap include players with a comparable rating backed by enough recorded singles evidence. There’s no fixed number of events to play. More recent, recorded singles results can help players qualify.';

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
        $week = $this->week();

        return $wrap->week_of === $week->toDateString() ? $this->content($week) : $this->historicalContent($wrap);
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

    public function caption(InstagramWeeklyWrap $wrap, bool $numberedReviewEstimates = false): string
    {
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
