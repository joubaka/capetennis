<?php

namespace App\Services\Performance;

use App\Models\{Category, CategoryEvent, Draw};

/** Request-scoped, private name-display lookup. No profile-history queries. */
class PlayerRatingBadgeService
{
    private ?array $snapshot = null;
    private array $contexts = [];
    private array $regionalSnapshots = [];
    private array $regionalPlayers = [];
    private ?bool $allAge = null;

    public static function visible(Draw|CategoryEvent|Category|null $context = null): bool
    {
        return ((bool) auth()->user()?->hasRole('super-user')
            || ($context instanceof Draw && app(PlusDrawRatingAccess::class)->scope($context)['players'] !== [])
            || app(RegionalRatingAccess::class)->visible()) && !request()->routeIs(
            'event.draw.get.pdf', 'headoffice.printDrawsPdf', 'headoffice.printDrawsData', 'headoffice.drawPack'
        );
    }

    public function forPlayer(int $playerId, Draw|CategoryEvent|Category|null $context = null): ?array
    {
        if (!self::visible($context) || $playerId < 1) { return null; }
        if (!auth()->user()?->hasRole('super-user') && $context instanceof Draw) return $this->plusDrawRating($playerId, $context);
        $regional = !auth()->user()?->hasRole('super-user');
        if ($regional) {
            if (!$context instanceof CategoryEvent) return null;
            $scopeKey = auth()->id().':'.$context->id;
            $allowed = $this->regionalPlayers[$scopeKey] ??= app(RegionalRatingAccess::class)->playerIds($context);
            if (!in_array($playerId, $allowed, true)) return null;
        }
        if (array_key_exists('ball_ratings', app(PlayerAbilitySnapshotStore::class)->current())) {
            $contextKey = 'ball-context:'.($context ? get_class($context).':'.$context->id : 'standard');
            if (!array_key_exists($contextKey, $this->contexts)) $this->contexts[$contextKey] = app(BallRatingContext::class)->stage($context);
            $stage = $this->contexts[$contextKey];
            if ($stage === null) return null;
            $key = 'ball:'.$stage.':'.($regional ? $scopeKey : 'all');
            $ratings = $this->regionalSnapshots[$key] ??= app(PlayerSharedAbilityService::class)->ballBadgeSnapshot($stage, $regional ? $context : null);
            $rating = $ratings[$playerId] ?? null;
            if (!$rating || !is_numeric($rating['score'] ?? null)) return null;
            $rating = AbilityConfidenceDisplay::normalize($rating);
            return $this->present($rating + ['label' => number_format($rating['score'], 1),
                'display_label' => number_format($rating['score'], 1).' | '.$rating['confidence_label'].(!empty($rating['historical_connection']) ? ' · old link' : ''),
                'title' => BallRatingModel::LABELS[$stage].' singles rating: '.number_format($rating['score'], 1).'/100. Only results in this ball level contribute; compare across ages within this ball level and comparison group '.$rating['component'].'. Evidence confidence: '.$rating['confidence_label'].'. '.($rating['reason'] ?? '')
                    .(!empty($rating['historical_connection']) ? ' Historical connection: '.($rating['connection_age_days'] ?? '?').' days old.' : '')]);
        }
        if (array_key_exists('all_age', app(PlayerAbilitySnapshotStore::class)->current())) return null;
        $cohort = $context ? $this->contextCohort($context) : null;
        if ($context && $cohort === null) { return null; }
        $allAge = $this->allAge ??= array_key_exists('all_age', app(PlayerAbilitySnapshotStore::class)->current());
        $load = fn () => $allAge
            ? app(PlayerSharedAbilityService::class)->allAgeBadgeSnapshot($regional ? $context : null)
            : app(PlayerSharedAbilityService::class)->badgeSnapshot($regional ? $context : null);
        $snapshot = $regional
            ? ($this->regionalSnapshots[$scopeKey] ??= $load())
            : ($this->snapshot ??= $load());
        $ratings = $allAge ? (isset($snapshot[$playerId]) ? [$snapshot[$playerId]] : []) : ($snapshot[$playerId] ?? []);
        if ($context && !$allAge) { $ratings = array_filter($ratings, fn ($rating) => $rating['cohort'] === $cohort); }
        usort($ratings, fn ($a, $b) => strcmp($b['last_played'], $a['last_played']) ?: strcmp($a['cohort'], $b['cohort']));
        $rating = $ratings[0] ?? null;
        if (!$rating || !is_numeric($rating['score'] ?? null)) { return null; }
        if ($allAge) {
            $rating = AbilityConfidenceDisplay::normalize($rating);
            return $this->present($rating + ['label' => number_format($rating['score'], 1),
                'display_label' => number_format($rating['score'], 1).' | '.$rating['confidence_label'].(($rating['comparable'] ?? true) === false ? ' · provisional' : (!empty($rating['historical_connection']) ? ' · old link' : '')),
                'title' => 'Cape Tennis all-age singles rating: '.number_format($rating['score'], 1).'/100. Provisional; compare across ages within singles comparison group '.$rating['component']
                    .'. Evidence confidence: '.$rating['confidence_label'].'. '.($rating['confidence_explanation'] ?? '')
                    .' Recorded matches: '.($rating['played'] ?? 0).'. '.($rating['reason'] ?? '')
                    .(!empty($rating['snapshot_stale']) ? ' Saved update is stale; awaiting the background refresh.' : '')]);
        }
        $reference = $rating['baseline_status'] ?? 'No connected main-trial baseline';
        if ($rating['baseline_source'] ?? null) { $reference .= ': '.$rating['baseline_source']['event_name'].' ('.$rating['baseline_source']['date'].'). Model-derived trial-match reference, not a published finish.'; }
        else { $reference .= '. Local comparison only; not trial-calibrated.'; }
        $rating = AbilityConfidenceDisplay::normalize($rating);
        $confidenceLabel = $rating['confidence_label'];
        return $this->present($rating + ['confidence_label' => $confidenceLabel, 'label' => number_format($rating['score'], 1),
            'display_label' => number_format($rating['score'], 1).' | '.$confidenceLabel,
            'title' => 'Provisional singles ability: '.number_format($rating['score'], 1).'/100 · '.$rating['cohort'].' · comparison group '.$rating['component'].'. Recorded played matches: '.($rating['played'] ?? 'unknown').'; distinct opponents: '.($rating['direct_opponents'] ?? 'unknown').'. Evidence confidence: '.$confidenceLabel.' (strength and freshness of recorded evidence), as of '.($rating['confidence_as_of'] ?? 'unknown').'; not an accuracy percentage. '.$rating['confidence_explanation'].' Last direct match: '.($rating['last_direct_match'] ?? 'unknown').'. Last own eligible activity: '.($rating['last_eligible_activity'] ?? 'unknown').'. '.$reference.' Only compare players in this cohort and group.'.(!empty($rating['snapshot_stale']) ? ' Saved update is stale; awaiting the background refresh.' : '')]);
    }

    private function present(array $rating): array
    {
        $rating['score'] = (float) $rating['score'];
        $rating['suggested'] = SuggestedCtrPresentation::isSuggested($rating,
            !in_array($rating['rating_scope'] ?? null, ['all_age', 'ball'], true));
        if ($rating['suggested']) {
            $rating['display_label'] = 'Suggested CTR '.$rating['display_label'];
            $rating['title'] .= ' '.SuggestedCtrPresentation::EXPLANATION;
        }

        return $rating;
    }

    private function plusDrawRating(int $playerId, Draw $draw): ?array
    {
        if (!in_array($playerId, app(PlusDrawRatingAccess::class)->scope($draw)['players'], true)) return null;
        $stage = app(PlusDrawRatingAccess::class)->scope($draw)['stage'];
        if ($stage === null) return null;
        $snapshot = app(PlayerAbilitySnapshotStore::class)->current();
        if (!array_key_exists('reason', $snapshot) || $snapshot['reason'] !== null) return null;
        $raw = $snapshot['ball_ratings'][$stage]['ratings'][$playerId] ?? null;
        if (!$raw || !is_numeric($raw['score'] ?? null) || !is_finite((float) $raw['score']) || $raw['score'] < 0 || $raw['score'] > 100) return null;
        $rating = AbilityConfidenceDisplay::normalize($raw + ['rating_scope' => 'ball', 'comparable' => false]);
        $score = round((float) $raw['score'], 1);
        $suggested = SuggestedCtrPresentation::isSuggested($rating);
        $title = (app(PlusDrawRatingAccess::class)->scope($draw)['names'][$playerId] ?? 'Player').' · '.BallRatingModel::LABELS[$stage].' singles rating: '.number_format($score, 1).'/100. Only results in this ball level contribute. Evidence confidence: '.$rating['confidence_label'].'.';
        if ($suggested) $title .= ' '.SuggestedCtrPresentation::EXPLANATION;
        if (!$rating['comparable']) $title .= ' Within its comparison group only; not calibrated across groups.';
        if (!empty($snapshot['snapshot_stale'])) $title .= ' Saved update is stale; awaiting the background refresh.';
        // Explicit display-only projection: never send baseline/source/private history from the saved artifact.
        return ['score' => $score, 'label' => number_format($score, 1), 'display_label' => ($suggested ? 'Suggested CTR ' : '').number_format($score, 1),
            'title' => $title, 'rating_scope' => 'ball', 'ball_type' => $stage, 'comparable' => (bool) $rating['comparable'],
            'confidence_label' => $rating['confidence_label'], 'confidence_band' => $rating['confidence_label'],
            'historical_connection' => !empty($raw['historical_connection']), 'evidence_basis' => ($raw['evidence_basis'] ?? null) === 'finish_only' ? 'finish_only' : null,
            'snapshot_stale' => !empty($snapshot['snapshot_stale']), 'suggested' => $suggested];
    }

    private function contextCohort(Draw|CategoryEvent|Category $context): ?string
    {
        $key = get_class($context).':'.$context->id;
        if (array_key_exists($key, $this->contexts)) { return $this->contexts[$key]; }
        $field = $context instanceof Category ? null : ($context instanceof Draw ? $context->categoryEvent : $context);
        if ($context instanceof Draw && $field && (int) $field->event_id !== (int) $context->event_id) { $field = null; }
        // Legacy draws may have no foreign key: use their canonical age/category label,
        // while identities always come from actual registration/player IDs.
        $label = $field?->category?->name ?? ($context instanceof Draw ? $context->drawName : ($context instanceof Category ? $context->name : null));
        if (!$label) { return $this->contexts[$key] = null; }
        $division = app(PlayerPerformancePilotService::class)->division($label);
        if ($division['reason'] && $division['reason'] !== 'No explicit A/B division in category name') { return $this->contexts[$key] = null; }
        $label = $division['cohort'];
        $event = $context instanceof Draw ? $context->event : $field?->event;
        if ($event?->frontend_type_view === 'masters') { $label = 'masters · '.$label; }
        return $this->contexts[$key] = app(PlayerSharedAbilityService::class)->cohort($label);
    }
}
