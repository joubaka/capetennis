<?php

namespace App\Services\Draw;

use App\Models\Event;
use App\Models\RankType;
use App\Support\EventTypePresentation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Shared rating and badge eligibility. Planner certification remains independent. */
class CtrCertificationStatus
{
    private ?bool $available = null;
    private ?bool $publicApprovalsAvailable = null;
    private ?bool $plannerAvailable = null;
    private ?bool $hostApplicationsAvailable = null;
    private ?bool $seriesAvailable = null;
    private ?bool $rankTypesAvailable = null;

    public function available(): bool
    {
        return $this->available ??= Schema::hasTable('ctr_event_certifications');
    }

    public function certified(Event $event): bool
    {
        return $this->available() && (bool) $event->ctrCertification?->certified;
    }

    public function publicApprovalsAvailable(): bool
    {
        return $this->publicApprovalsAvailable ??= Schema::hasTable('ctr_public_approvals');
    }

    public function explicitlyApproved(Event $event): bool
    {
        return $this->mode($event) === 'approved';
    }

    public function mode(Event $event): string
    {
        $approval = $this->publicApprovalsAvailable() ? $event->ctrPublicApproval : null;

        return $approval?->excluded ? 'excluded' : ($approval?->approved ? 'approved' : 'automatic');
    }

    /** @return list<int> */
    public function approvedEventIds(?array $eventIds = null): array
    {
        if ($eventIds === []) {
            return [];
        }

        $query = Event::query()->select(['id', 'name', 'eventType', 'published'])
            ->with('eventTypeModel')->where('published', true);
        if ($eventIds !== null) {
            $query->whereIntegerInRaw('id', $eventIds);
        }
        $this->preparePublicQuery($query);

        return $query->lazyById(250)
            ->filter(fn (Event $event) => $this->approvedForPublic($event))
            ->map(fn (Event $event) => (int) $event->id)
            ->values()->all();
    }

    public function preparePublicQuery(Builder $query): void
    {
        if ($this->publicApprovalsAvailable()) {
            $query->with('ctrPublicApproval');
        }
        if ($this->available()) {
            $query->with('ctrCertification');
        }
        if ($this->hostApplicationsAvailable()) {
            $query->withExists('hostEventApplication');
        }
        if ($this->seriesAvailable()) {
            $query->addSelect('series_id')->with($this->rankTypesAvailable() ? 'series.rankType' : 'series');
        }
    }

    public function approvedForPublic(Event $event): bool
    {
        if (! $event->published) {
            return false;
        }
        $mode = $this->mode($event);
        if ($mode !== 'automatic') {
            return $mode === 'approved';
        }
        if ($this->certified($event)) {
            return true;
        }

        $type = $event->eventTypeModel;
        $typeLabels = [Str::slug((string) $type?->code), Str::slug((string) $type?->name)];
        $hostApplication = $this->hostApplicationsAvailable()
            && ($event->host_event_application_exists ?? $event->hostEventApplication()->exists());
        if ($hostApplication || preg_match('/\b(?:academy|academies|akademie)\b/i', implode(' ', [$event->name, ...$typeLabels]))) {
            return false;
        }

        $template = EventTypePresentation::template($event);
        if (in_array($template, ['interprovincial-trials', 'cavaliers_trials'], true)) {
            return true;
        }
        if ($event->isMasters() || $event->isCamp()) {
            return false;
        }

        foreach ($typeLabels as $label) {
            if (preg_match('/\b(?:trials?|proewe)\b/i', $label)
                || in_array($label, ['wilson', 'wilson-series', 'wilson-tournament', 'wilson-tournaments'], true)) {
                return true;
            }
        }

        $series = $this->seriesAvailable() && $event->series_id ? $event->series : null;
        if ($series && (($this->rankTypesAvailable() && $series->rankType?->type === RankType::WILSON_SERIES)
            || preg_match('/\bwilson\s+series\b/i', (string) $series->name))) {
            return true;
        }

        // Legacy regional and school trials often share the ordinary event type.
        return ($event->isIndividual() || $event->isTeam() || in_array($template, ['individual', 'team'], true))
            && preg_match('/\b(?:trials?|proewe)\b/i', (string) $event->name) === 1;
    }

    private function hostApplicationsAvailable(): bool
    {
        return $this->hostApplicationsAvailable ??= Schema::hasTable('host_event_applications');
    }

    private function seriesAvailable(): bool
    {
        return $this->seriesAvailable ??= Schema::hasColumn('events', 'series_id') && Schema::hasTable('series');
    }

    private function rankTypesAvailable(): bool
    {
        return $this->rankTypesAvailable ??= Schema::hasTable('rank_types') && Schema::hasColumn('series', 'rank_type');
    }

    public function plannerAvailable(): bool
    {
        return $this->plannerAvailable ??= $this->available() && Schema::hasTable('ctr_draw_plans');
    }
}
