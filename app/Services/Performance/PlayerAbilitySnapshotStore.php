<?php

namespace App\Services\Performance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};

/** Derived private materialization, never a canonical player or ranking record. */
class PlayerAbilitySnapshotStore
{
    public const POLICY_VERSION = 4;
    private const PUBLICATION_CHECK_CHUNK = 2000;
    private ?array $loaded = null;

    public function rules(): array
    {
        return ['model' => PlayerSharedAbilityService::VERSION, 'confidence' => SharedAbilityConfidencePolicy::VERSION,
            'ball_ratings' => ['version' => BallRatingModel::VERSION, 'buckets' => array_keys(BallRatingModel::LABELS), 'unstated' => 'standard', 'independent' => true,
                'finishes' => 'validated published completed singles fields covering all active nonwithdrawn memberships; weak ordinal evidence; played-covered fields excluded; no A/B cross-field links',
                'ordinal_solver_iterations' => 2000],
            'all_age' => ['version' => AllAgeRatingModel::VERSION, 'regularization' => AllAgeRatingModel::REGULARIZATION, 'window_days' => AllAgeRatingModel::WINDOW_DAYS, 'recent_window_days' => AllAgeRatingModel::RECENT_WINDOW_DAYS,
                'evidence' => 'compatibility alias of Green/Yellow standard graph; independent validated matches and finishing fields',
                'reference' => 'historical component containing the largest recent connected backbone; no reference without recent matches',
                'disconnected' => 'provisional numeric estimate within its played component; confidence capped Low; not calibrated across components',
                'historical_connection' => 'minimax played-link age from the recent backbone; edge age is freshest actual result between opponents',
                'historical_connection_confidence_cap' => AllAgeRatingModel::HISTORICAL_CONFIDENCE_CAP,
                'format' => 'Green/Yellow only; Red and Orange remain separate; no cross-pool fallback'],
            'all_age_team_reader' => ['version' => 1, 'demographics' => 'labels do not establish identity or restrict shared singles',
                'cross_context_format' => 'playing conditions do not restrict verified singles', 'source_gates' => 'independent pre-cohort identity, event-side, roster, singles, score, date and publication checks'],
            'policy' => self::POLICY_VERSION, 'played_event_incident_budget' => 1, 'played_half_life_days' => 180,
            'unanchored_prior' => 0.5, 'ordinal_weight' => SharedAbilityModel::ORDINAL_WEIGHT,
            'played_margin_policy' => PlayedMatchMarginPolicy::VERSION, 'played_margin_floor' => 0.75,
            'imported_match_identity_policy' => ImportedMatchIdentityResolver::VERSION,
            'ordinal_target_span' => SharedAbilityModel::ORDINAL_TARGET_SPAN,
            'main_trial_event_type' => TrialBaselinePolicy::MAIN_TRIAL_EVENT_TYPE,
            'main_trial_type_name' => 'Cavaliers Trials', 'anchor_weight' => TrialBaselinePolicy::ANCHOR_WEIGHT,
            'anchor_target_limit' => TrialBaselinePolicy::TARGET_LIMIT, 'anchor_half_life_days' => 180,
            'confidence_half_life_days' => 90, 'confidence_finish_only_ceiling' => 15,
            'confidence_terms' => ['matches' => [50, 12], 'opponents' => [25, 6], 'events' => [25, 3]],
            'confidence_sparse_caps' => ['under_3' => 25, 'under_5' => 45, 'narrow_diversity' => 65, 'inferred_or_bridge' => 75],
            'confidence_bands' => ['very_low_under' => 20, 'low_under' => 40, 'moderate_under' => 70],
            'timezone' => 'Africa/Johannesburg'];
    }

    public function policyHash(): string { return hash('sha256', json_encode($this->rules(), JSON_THROW_ON_ERROR)); }

    public function matches(CarbonImmutable $asOf, string $fingerprint): bool
    {
        return DB::table('player_ability_snapshots')->where('snapshot_key', 'current')
            ->where('as_of', $asOf->toDateString())->where('source_fingerprint', $fingerprint)
            ->where('model_version', PlayerSharedAbilityService::VERSION)->where('policy_hash', $this->policyHash())->exists();
    }

    /** Explicit writer revalidation; the request-scoped reader may hold an earlier baseline. */
    public function freshCurrent(): array
    {
        $this->loaded = null;
        return $this->readCurrent(true);
    }

    public function current(): array
    {
        return $this->readCurrent();
    }

    private function readCurrent(bool $strict = false): array
    {
        if ($this->loaded !== null) { return $this->loaded; }
        $pending = ['cohorts' => [], 'names' => [], 'reason' => 'Ability update pending. A saved snapshot is not yet available.',
            'built_at' => 'Not yet updated', 'snapshot_as_of' => null, 'snapshot_stale' => true, 'snapshot_version' => null];
        if (!Schema::hasTable('player_ability_snapshots')) { return $this->loaded = $pending; }
        if (! app(PlayerRatingReadBudget::class)->ensure()) {
            $pending['reason'] = 'Player ratings are temporarily unavailable. Please try again later or contact Cape Tennis.';
            return $this->loaded = $pending;
        }
        $row = DB::table('player_ability_snapshots')->where('snapshot_key', 'current')->first();
        if (!$row) { return $this->loaded = $pending; }
        $pending['built_at'] = $row->built_at;
        $pending['snapshot_version'] = hash('sha256', json_encode([$row->built_at, $row->as_of, $row->source_fingerprint,
            $row->publication_fingerprint, $row->policy_hash, $row->model_version], JSON_THROW_ON_ERROR));
        if ((int) $row->model_version !== PlayerSharedAbilityService::VERSION || $row->policy_hash !== $this->policyHash()) {
            $pending['reason'] = 'Ability update pending: the saved calculation uses an earlier policy.';
            return $this->loaded = $pending;
        }
        $today = CarbonImmutable::today('Africa/Johannesburg')->toDateString();
        try {
            $manifest = json_decode($row->publication_manifest, true, 512, JSON_THROW_ON_ERROR);
            $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($manifest) || !is_array($payload) || !isset($payload['cohorts'], $payload['names'], $payload['built_at'])
                || !array_key_exists('reason', $payload) || !is_array($payload['cohorts']) || !is_array($payload['names'])) {
                throw new \UnexpectedValueException('Invalid saved snapshot shape.');
            }
            foreach ($payload['cohorts'] as $data) {
                if (!is_array($data) || !isset($data['ratings'], $data['components'], $data['players'], $data['baseline'])
                    || !is_array($data['ratings']) || !is_array($data['components']) || !is_array($data['players']) || !is_array($data['baseline'])) {
                    throw new \UnexpectedValueException('Invalid saved cohort.');
                }
                foreach ($data['ratings'] as $id => $rating) {
                    if (!is_array($rating) || !isset($rating['component'], $rating['strength'])
                        || !isset($data['components'][$rating['component']], $data['players'][$id])) {
                        throw new \UnexpectedValueException('Invalid saved player estimate.');
                    }
                }
            }
            if (!isset($payload['all_age'], $payload['ball_ratings']) || $payload['cohorts'] !== []) throw new \UnexpectedValueException('Independent ball pools are required.');
            if (array_key_exists('all_age', $payload)) {
                $this->assertAllAgeGraph($payload['all_age'], $row->as_of, ballFinishes: true);
                $this->assertBallGraphs($payload['ball_ratings'] ?? null, $row->as_of);
                if ($payload['all_age'] !== $payload['ball_ratings']['standard']) throw new \UnexpectedValueException('CTR must equal the Green/Yellow graph.');
            }
            if (isset($payload['badge_players']) && !is_array($payload['badge_players'])) { throw new \UnexpectedValueException('Invalid saved badges.'); }
        } catch (\Throwable) {
            $pending['reason'] = 'Ability update pending: the saved snapshot is unreadable.';
            return $this->loaded = $pending;
        }
        try { $validPublication = $strict ? $this->published($manifest) : $this->displayPublished($manifest); } catch (\Throwable) { $validPublication = false; }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $row->as_of) || $row->as_of > $today || !$validPublication) {
            $pending['reason'] = 'Saved ability estimates are withheld because their source publication or context changed.';
            return $this->loaded = $pending;
        }
        return $this->loaded = $payload + ['snapshot_as_of' => $row->as_of, 'snapshot_stale' => $row->as_of < $today,
            'snapshot_version' => $pending['snapshot_version']];
    }

    /** Capture positive gates only. New sources/publications wait until the next refresh. */
    public function manifest(array $payload): array
    {
        $events = array_values(array_filter($payload['source_events'] ?? [], fn ($id) => is_int($id) && $id > 0));
        $individual = []; $team = [];
        foreach ($payload['source_matches'] ?? [] as $source) {
            [$kind, $id] = explode(':', $source, 2);
            if ($kind === 'match') { $individual[] = (int) $id; } elseif ($kind === 'team-match') { $team[] = (int) $id; }
        }
        $manifest = [];
        if (collect($payload['source_matches'] ?? [])->contains(fn ($source) => str_starts_with($source, 'teamsheet:'))) {
            $manifest['teamsheet_context'] = app(TeamSheetTennisEvidence::class)->fingerprint();
        }
        $capture = function (string $table, array $columns, $query) use (&$manifest): array {
            $rows = $query->select($columns)->limit(50001)->get()->map(fn ($r) => (array) $r)->all();
            if (count($rows) > 50000) { throw new \OverflowException('Snapshot context exceeds its bounded publication check.'); }
            $manifest[$table] = $rows;
            return array_column($rows, 'id');
        };
        $capture('events', ['id', 'name', 'published', 'results_published', 'eventType', 'start_date', 'end_date'], DB::table('events')->whereIn('id', $events));
        $draws = $capture('draws', ['id', 'published', 'event_id', 'category_event_id', 'team_scoring_rules', 'drawName', 'team_draw_selection'], DB::table('draws')->whereIn('event_id', $events)->where('published', true));
        $capture('team_ties', ['id', 'published_at', 'status', 'draw_id', 'home_team_id', 'away_team_id'], DB::table('team_ties')->whereIn('draw_id', $draws));
        $capture('eventtypes', ['id', 'name', 'code', 'type'], DB::table('eventtypes')->whereIn('id', array_merge([TrialBaselinePolicy::MAIN_TRIAL_EVENT_TYPE], array_column($manifest['events'], 'eventType'))));
        $fields = $capture('category_events', ['id', 'event_id', 'category_id'], DB::table('category_events')->whereIn('event_id', $events));
        $capture('categories', ['id', 'name'], DB::table('categories')->whereIn('id', array_column($manifest['category_events'], 'category_id')));
        $capture('event_regions', ['id', 'event_id', 'region_id'], DB::table('event_regions')->whereIn('event_id', $events));
        $regionIds = array_column($manifest['event_regions'], 'region_id');
        $capture('team_regions', ['id', 'region_name'], DB::table('team_regions')->whereIn('id', $regionIds));
        $teams = $capture('teams', ['id', 'name', 'year', 'region_id', 'category_event_id'], DB::table('teams')->where(fn ($q) => $q->whereIn('category_event_id', $fields)->orWhere(fn ($q) => $q->whereNull('category_event_id')->whereIn('region_id', $regionIds))));
        $capture('team_players', ['id', 'team_id', 'player_id', 'rank'], DB::table('team_players')->whereIn('team_id', $teams));
        $capture('no_profile_team_players', ['id', 'team_id', 'player_profile', 'rank'], DB::table('no_profile_team_players')->whereIn('team_id', $teams));
        $capture('team_fixture_players', ['id', 'team_fixture_id', 'team1_id', 'team2_id', 'team1_no_profile_id', 'team2_no_profile_id', 'participant_snapshot'], DB::table('team_fixture_players')->whereIn('team_fixture_id', $team));
        $capture('team_fixtures', ['id', 'draw_id', 'team_tie_id', 'region1', 'region2', 'fixture_type', 'rubber_code', 'age', 'numSets', 'scheduled_at', 'venue_id', 'court_label'], DB::table('team_fixtures')->whereIn('id', $team));
        if (Schema::hasTable('historical_identity_recoveries')) {
            $recoveries = DB::table('historical_identity_recoveries')->whereIn('fixture_player_id', array_column($manifest['team_fixture_players'], 'id'));
            $capture('historical_identity_recoveries', ['*'], $recoveries);
            $manifest['historical_recovery_sources'] = app(HistoricalIdentityRecoveryService::class)->context($manifest['historical_identity_recoveries']);
        }
        $capture('fixtures', ['id', 'draw_id', 'registration1_id', 'registration2_id'], DB::table('fixtures')->whereIn('id', $individual));
        $capture('category_event_registrations', ['id', 'category_event_id', 'registration_id', 'status', 'withdrawn_at', 'deleted_at'], DB::table('category_event_registrations')->whereIn('category_event_id', $fields));
        $registrationIds = array_merge(array_column($manifest['category_event_registrations'], 'registration_id'), array_column($manifest['fixtures'], 'registration1_id'), array_column($manifest['fixtures'], 'registration2_id'));
        $manifest['player_registrations'] = DB::table('player_registrations')->whereIn('registration_id', array_unique($registrationIds))->limit(50001)->get(['registration_id', 'player_id'])->map(fn ($r) => (array) $r)->all();
        if (count($manifest['player_registrations']) > 50000) { throw new \OverflowException('Snapshot registrations exceed the context limit.'); }
        if (isset($payload['all_age'])) { $manifest['all_age_format_context'] = $this->formatContext($events, $draws, $individual); }
        $manifest['finish_context'] = $this->finishContext($events);
        return $manifest;
    }

    private function finishContext(array $events): array
    {
        sort($events);
        $read = function (string $table, string $column, array $ids): array {
            $rows = DB::table($table)->whereIn($column, $ids)->orderBy('id')->limit(50001)->get($table === 'registrations' ? ['id'] : ['id', 'event_id', 'category_id', 'registration_id', 'position'])->map(fn ($row) => (array) $row)->all();
            if (count($rows) > 50000) throw new \OverflowException('Finishing evidence exceeds its publication context limit.');
            return $rows;
        };
        $results = $read('category_results', 'event_id', $events);
        $ids = array_values(array_unique(array_column($results, 'registration_id')));
        $draws = DB::table('draws')->whereIn('event_id', $events)->orderBy('id')->limit(50001)->get(['id', 'event_id', 'category_event_id'])->map(fn ($row) => (array) $row)->all();
        if (count($draws) > 50000) throw new \OverflowException('Finishing draw context exceeds its safe limit.');
        return ['event_ids' => $events, 'results' => $results, 'registrations' => $read('registrations', 'id', $ids),
            'draws' => $draws, 'ball_context' => $this->formatContext($events, array_column($draws, 'id'), [])];
    }

    /** Recapture whole scoped groups, including empty groups, so newly declared ball types invalidate assumptions. */
    private function formatContext(array $events, array $draws, array $individual): array
    {
        $read = function (string $table, string $column, array $ids): array {
            if (!Schema::hasTable($table)) { return []; }
            $rows = DB::table($table)->whereIn($column, $ids)->orderBy('id')->limit(50001)->get()->map(fn ($row) => (array) $row)->all();
            if (count($rows) > 50000) { throw new \OverflowException('All-age format context exceeds its safe limit.'); }
            return $rows;
        };
        sort($events); sort($draws); sort($individual);
        return ['event_ids' => $events, 'draw_ids' => $draws, 'fixture_ids' => $individual,
            'courts' => $read('event_venue_courts', 'event_id', $events),
            'allocations' => $read('draw_venue_court_allocations', 'draw_id', $draws),
            'schedules' => $read('order_of_plays', 'fixture_id', $individual)];
    }

    public function published(array $manifest): bool
    {
        // The same saved manifest is used by rating, pathway and record readers.
        // Share its exact validation only inside this authorised GET response.
        return app(PlayerRatingReadScope::class)->remember('published-manifest:'.static::class.':'.hash('sha256', serialize($manifest)),
            fn () => $this->publishedFresh($manifest));
    }

    protected function publishedFresh(array $manifest): bool
    {
        return $this->validatePublication($manifest);
    }

    /** Saved daytime estimates may lag results, never publication, identity or playing pool. */
    public function displayPublished(array $manifest): bool
    {
        return app(PlayerRatingReadScope::class)->remember('display-manifest:'.static::class.':'.hash('sha256', serialize($manifest)),
            fn () => $this->validatePublication($manifest, true));
    }

    /** Minimal historical visibility guard: no mutable entry/finishing lifecycle or raw score evidence. */
    public function archiveManifest(array $manifest, array $sourceMatches = []): array
    {
        $keep = ['events', 'draws', 'eventtypes', 'category_events', 'categories', 'fixtures', 'player_registrations',
            'team_ties', 'team_fixtures', 'team_fixture_players', 'team_players', 'no_profile_team_players', 'teams', 'event_regions', 'team_regions',
            'historical_identity_recoveries', 'historical_recovery_sources'];
        $guard = array_intersect_key($manifest, array_flip($keep));
        foreach ($guard['teams'] ?? [] as $index => $row) unset($guard['teams'][$index]['name']);
        foreach ($guard['team_regions'] ?? [] as $index => $row) unset($guard['team_regions'][$index]['region_name']);
        if (isset($manifest['teamsheet_context'])) $guard['archived_teamsheet_context'] = app(TeamSheetTennisEvidence::class)->archiveContext($sourceMatches);
        foreach ($guard['team_players'] ?? [] as $index => $row) unset($guard['team_players'][$index]['rank']);
        foreach ($guard['no_profile_team_players'] ?? [] as $index => $row) unset($guard['no_profile_team_players'][$index]['rank']);
        $drawIds = array_column($guard['draws'] ?? [], 'id');
        foreach ($manifest['finish_context']['draws'] ?? [] as $draw) {
            if (!in_array($draw['id'], $drawIds, true)) { $guard['draws'][] = $draw; $drawIds[] = $draw['id']; }
        }
        $guard['archived_format_contexts'] = [];
        foreach ([$manifest['all_age_format_context'] ?? null, $manifest['finish_context']['ball_context'] ?? null] as $context) {
            if (!$context) continue;
            $guard['archived_format_contexts'][] = array_intersect_key($context, array_flip(['event_ids', 'draw_ids', 'fixture_ids']))
                + ['pools' => $this->displayPools($context, $manifest)];
        }
        return $guard;
    }

    public function archivePublished(array $guard): bool
    {
        if (!isset($guard['events'], $guard['draws'], $guard['archived_format_contexts'])) return false;
        return app(PlayerRatingReadScope::class)->remember('archive-manifest:'.static::class.':'.hash('sha256', serialize($guard)),
            fn () => $this->validatePublication($guard, true, true));
    }

    private function validatePublication(array $manifest, bool $display = false, bool $historical = false): bool
    {
        if (!empty($manifest['historical_identity_recoveries']) && !is_array($manifest['historical_recovery_sources'] ?? null)) { return false; }
        foreach ($manifest as $table => $captured) {
            if ($table === 'archived_teamsheet_context') {
                if (!$historical || !app(TeamSheetTennisEvidence::class)->archivePublished($captured)) return false;
                continue;
            }
            if ($table === 'archived_format_contexts') {
                if (!$historical || !is_array($captured)) return false;
                foreach ($captured as $context) {
                    if (!is_array($context) || !isset($context['event_ids'], $context['draw_ids'], $context['fixture_ids'], $context['pools'])) return false;
                    $now = $this->formatContext($context['event_ids'], $context['draw_ids'], $context['fixture_ids']);
                    $now['_team_schedules'] = DB::table('team_fixtures')->whereIn('id', array_column($manifest['team_fixtures'] ?? [], 'id'))->limit(50001)->get()->keyBy('id')->map(fn ($row) => (array) $row)->all();
                    if ($context['pools'] !== $this->displayPools($now, $manifest)) return false;
                }
                continue;
            }
            if ($table === 'finish_context') {
                if ($display) {
                    if (!$this->displayFinishContext($captured, $manifest)) return false;
                    continue;
                }
                if (!is_array($captured) || !is_array($captured['event_ids'] ?? null)
                    || $this->canonicalRecoveryContext($captured) !== $this->canonicalRecoveryContext($this->finishContext($captured['event_ids']))) return false;
                continue;
            }
            if ($table === 'teamsheet_context') {
                if (!app(TeamSheetTennisEvidence::class)->published($captured)) return false;
                continue;
            }
            if ($table === 'all_age_format_context') {
                if ($display) {
                    if (!$this->displayFormatContext($captured, $manifest)) return false;
                    continue;
                }
                if (!is_array($captured) || !isset($captured['event_ids'], $captured['draw_ids'], $captured['fixture_ids'])
                    || $this->canonicalRecoveryContext($captured) !== $this->canonicalRecoveryContext($this->formatContext($captured['event_ids'], $captured['draw_ids'], $captured['fixture_ids']))) { return false; }
                continue;
            }
            if ($table === 'historical_recovery_sources') {
                // Recapture complete scoped groups, including previously empty rosters.
                // Normalize object key order only; preserve scalar types and list order.
                if ($this->canonicalRecoveryContext($captured) !== $this->canonicalRecoveryContext(app(HistoricalIdentityRecoveryService::class)->context($manifest['historical_identity_recoveries'] ?? []))) { return false; }
                continue;
            }
            if (!in_array($table, ['events', 'draws', 'team_ties', 'eventtypes', 'category_events', 'categories', 'teams', 'team_regions', 'event_regions', 'team_players', 'no_profile_team_players', 'team_fixture_players', 'fixtures', 'team_fixtures', 'category_event_registrations', 'player_registrations', 'historical_identity_recoveries'], true)) { return false; }
            if ($table === 'historical_identity_recoveries') {
                if (!Schema::hasTable($table)) { return false; }
            }
            $groupColumn = match ($table) {
                'team_fixture_players' => 'team_fixture_id', 'category_event_registrations' => 'category_event_id',
                'category_events' => 'event_id', 'team_players', 'no_profile_team_players' => 'team_id', default => null,
            };
            if ($groupColumn && (!$historical || $table === 'team_fixture_players')) {
                $oldGroups = collect($captured)->groupBy($groupColumn);
                foreach (array_chunk(array_unique(array_column($captured, $groupColumn)), self::PUBLICATION_CHECK_CHUNK) as $groups) {
                    $rows = DB::table($table)->whereIn($groupColumn, $groups)->limit(50001)->get(['id', $groupColumn, ...($table === 'category_events' ? ['category_id'] : [])]);
                    if ($rows->count() > 50000) { return false; }
                    $currentGroups = $rows->groupBy($groupColumn);
                    foreach ($groups as $group) {
                        $old = $oldGroups[$group];
                        $new = $currentGroups->get($group, collect());
                        if ($table === 'category_events') {
                            $new = $new->whereIn('category_id', $old->pluck('category_id')->all());
                        }
                        $oldIds = $old->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
                        $newIds = $new->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
                        if ($display && $table === 'category_event_registrations' ? array_diff($oldIds, $newIds) !== [] : $oldIds !== $newIds) { return false; }
                    }
                }
            }
            if ($table === 'player_registrations') {
                $groups = collect($captured)->groupBy('registration_id');
                foreach (array_chunk($groups->keys()->all(), self::PUBLICATION_CHECK_CHUNK) as $ids) {
                    $rows = DB::table($table)->whereIn('registration_id', $ids)->limit(50001)->get(['registration_id', 'player_id'])->groupBy('registration_id');
                    if ($rows->sum(fn ($group) => $group->count()) > 50000) { return false; }
                    foreach ($ids as $id) {
                        $oldPlayers = $groups[$id]->pluck('player_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
                        $newPlayers = ($rows[$id] ?? collect())->pluck('player_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
                        if ($oldPlayers !== $newPlayers) { return false; }
                    }
                }
                continue;
            }
            foreach (array_chunk($captured, self::PUBLICATION_CHECK_CHUNK) as $chunk) {
                $rows = DB::table($table)->whereIn('id', array_column($chunk, 'id'))->get(array_keys($chunk[0]))->keyBy('id');
                foreach ($chunk as $old) {
                    $current = isset($rows[$old['id']]) ? (array) $rows[$old['id']] : null;
                    if (!$current) { return false; }
                    foreach ($old as $key => $value) {
                        if ($display && $table === 'team_ties' && $key === 'status'
                            && in_array($value, ['published', 'completed'], true) && in_array($current[$key], ['published', 'completed'], true)) continue;
                        if ($display && $table === 'team_fixtures' && in_array($key, ['scheduled_at', 'venue_id', 'court_label'], true)) continue;
                        if ($table === 'team_ties' && $key === 'published_at' && !$value) { continue; }
                        // Adding a publication is allowed; revoking a captured positive gate is not.
                        if ($table === 'events' && in_array($key, ['published', 'results_published'], true) && !$value) { continue; }
                        if ((string) $current[$key] !== (string) $value) { return false; }
                    }
                }
            }
        }
        return true;
    }

    private function displayFinishContext(mixed $captured, array $manifest): bool
    {
        if (!is_array($captured) || !is_array($captured['event_ids'] ?? null)
            || !is_array($captured['draws'] ?? null) || !is_array($captured['registrations'] ?? null)
            || !is_array($captured['results'] ?? null)) return false;
        $current = $this->finishContext($captured['event_ids']);
        foreach (['draws', 'registrations'] as $group) {
            $rows = array_column($current[$group], null, 'id');
            foreach ($captured[$group] as $row) {
                if (!isset($row['id']) || !isset($rows[$row['id']]) || $row != $rows[$row['id']]) return false;
            }
        }
        // New finishing rows and changed positions wait for the overnight fit.
        // Captured identities remain bound to their exact event and division.
        $resultIdentity = fn ($row) => json_encode([(int) $row['event_id'], (int) $row['category_id'], (int) $row['registration_id']], JSON_THROW_ON_ERROR);
        $results = array_count_values(array_map($resultIdentity, $current['results']));
        foreach (array_count_values(array_map($resultIdentity, $captured['results'])) as $identity => $count)
            if (($results[$identity] ?? 0) !== $count) return false;
        if (!$this->displayFormatContext($captured['ball_context'] ?? null, $manifest)) return false;
        // A newly added draw may change the playing pool of finishing evidence in
        // its division, even when that draw is not itself published yet.
        return $this->displayFinishPools($captured, $manifest) === $this->displayFinishPools($current, $manifest);
    }

    private function displayFinishPools(array $context, array $manifest): array
    {
        $manifest['finish_context']['draws'] = $context['draws'];
        $pools = $this->displayPools($context['ball_context'], $manifest);
        $categories = array_column($manifest['categories'] ?? [], null, 'id');
        $events = array_column($manifest['events'] ?? [], null, 'id');
        $byField = [];
        foreach ($context['draws'] as $draw) {
            $field = (int) ($draw['category_event_id'] ?? 0);
            $byField[$field] = array_merge($byField[$field] ?? [], $pools['draw:'.$draw['id']] ?? []);
        }
        foreach ($manifest['category_events'] ?? [] as $field) {
            if (!isset($byField[$field['id']])) {
                $category = $categories[$field['category_id']] ?? null;
                $event = $events[$field['event_id']] ?? null;
                $byField[$field['id']] = [BallRatingModel::forMatch(['category' => $category['name'] ?? '', 'event_name' => $event['name'] ?? null])];
            }
        }
        foreach ($byField as &$stages) { $stages = array_values(array_unique($stages, SORT_REGULAR)); sort($stages); } unset($stages);
        ksort($byField);
        return $byField;
    }

    private function displayFormatContext(mixed $captured, array $manifest): bool
    {
        if (!is_array($captured) || !is_array($captured['event_ids'] ?? null)
            || !is_array($captured['draw_ids'] ?? null) || !is_array($captured['fixture_ids'] ?? null)
            || !is_array($captured['courts'] ?? null) || !is_array($captured['allocations'] ?? null)
            || !is_array($captured['schedules'] ?? null)) return false;
        $current = $this->formatContext($captured['event_ids'], $captured['draw_ids'], $captured['fixture_ids']);
        $current['_team_schedules'] = DB::table('team_fixtures')->whereIn('id', array_column($manifest['team_fixtures'] ?? [], 'id'))->limit(50001)->get()->keyBy('id')->map(fn ($row) => (array) $row)->all();
        return $this->displayPools($captured, $manifest) === $this->displayPools($current, $manifest);
    }

    /** Interpret only saved/captured metadata; never calculate ratings on a page request. */
    private function displayPools(array $context, array $manifest): array
    {
        $events = array_column($manifest['events'] ?? [], null, 'id');
        $fields = array_column($manifest['category_events'] ?? [], null, 'id');
        $categories = array_column($manifest['categories'] ?? [], null, 'id');
        $draws = array_column($manifest['draws'] ?? [], null, 'id');
        foreach ($manifest['finish_context']['draws'] ?? [] as $draw) $draws[$draw['id']] ??= $draw;
        $courts = [];
        foreach ($context['courts'] as $court) $courts[$court['event_id'].'|'.$court['venue_id'].'|'.$court['label']] = $court['ball_type'];
        $allocations = []; $schedules = [];
        foreach ($context['allocations'] as $row) $allocations[$row['draw_id']][] = $row;
        foreach ($context['schedules'] as $row) $schedules[$row['fixture_id']][] = $row;
        $pool = function (array $draw, mixed $ball = null) use ($events, $fields, $categories): ?string {
            $field = $fields[$draw['category_event_id'] ?? 0] ?? null;
            if ($field && (int) $field['event_id'] !== (int) $draw['event_id']) throw new \UnexpectedValueException('Foreign rating field.');
            $category = $categories[$field['category_id'] ?? 0]['name'] ?? $draw['drawName'] ?? '';
            $event = $events[$draw['event_id']]['name'] ?? null;
            return $ball === null ? BallRatingModel::forMatch(['category' => $category, 'event_name' => $event])
                : BallRatingModel::forCourt((string) $ball, $category, $event);
        };
        $pools = [];
        foreach ($context['draw_ids'] as $id) {
            if (!isset($draws[$id])) throw new \UnexpectedValueException('Missing captured draw.');
            $draw = $draws[$id]; $assigned = [];
            foreach ($allocations[$id] ?? [] as $allocation) {
                $assigned[] = $pool($draw, $courts[$draw['event_id'].'|'.$allocation['venue_id'].'|'.$allocation['court_label']] ?? null);
            }
            $assigned = array_values(array_unique($assigned ?: [$pool($draw)], SORT_REGULAR)); sort($assigned);
            $pools['draw:'.$id] = $assigned;
        }
        $fixtures = array_column($manifest['fixtures'] ?? [], null, 'id');
        foreach ($context['fixture_ids'] as $id) {
            $fixture = $fixtures[$id] ?? null;
            if (!$fixture || !isset($draws[$fixture['draw_id']])) throw new \UnexpectedValueException('Missing captured fixture.');
            $draw = $draws[$fixture['draw_id']]; $scheduled = []; $contexts = [];
            foreach ($schedules[$id] ?? [] as $schedule) {
                if ((int) $schedule['draw_id'] !== (int) $draw['id']) throw new \UnexpectedValueException('Foreign match schedule.');
                $contexts[json_encode([$schedule['draw_id'], $schedule['venue_id'], $schedule['court'], $schedule['time']], JSON_THROW_ON_ERROR)] = true;
                if (count($contexts) > 1) throw new \UnexpectedValueException('Conflicting match schedules.');
                $ball = $courts[$draw['event_id'].'|'.$schedule['venue_id'].'|'.$schedule['court']] ?? null;
                $scheduled = array_merge($scheduled, $ball === null ? $pools['draw:'.$draw['id']] : [$pool($draw, $ball)]);
            }
            $scheduled = array_values(array_unique($scheduled ?: $pools['draw:'.$draw['id']], SORT_REGULAR)); sort($scheduled);
            $pools['fixture:'.$id] = $scheduled;
        }
        // Team sources carry their venue directly rather than through order_of_plays.
        foreach ($manifest['team_fixtures'] ?? [] as $team) {
            if (!isset($draws[$team['draw_id']])) throw new \UnexpectedValueException('Missing captured team draw.');
            $draw = $draws[$team['draw_id']];
            // Context court declarations are evaluated at the same venue for each side of the comparison.
            $schedule = array_key_exists('_team_schedules', $context) ? ($context['_team_schedules'][$team['id']] ?? null) : $team;
            if (!$schedule) throw new \UnexpectedValueException('Missing captured team fixture.');
            $venue = $schedule['venue_id']; $court = $schedule['court_label'];
            $ball = $courts[$draw['event_id'].'|'.$venue.'|'.$court] ?? null;
            $pools['team:'.$team['id']] = $ball === null ? $pools['draw:'.$draw['id']] : [$pool($draw, $ball)];
        }
        ksort($pools);
        return $pools;
    }

    private function canonicalRecoveryContext(mixed $value): mixed
    {
        if (!is_array($value)) { return $value; }
        foreach ($value as $key => $item) { $value[$key] = $this->canonicalRecoveryContext($item); }
        if (!array_is_list($value)) { ksort($value, SORT_STRING); }
        return $value;
    }

    /** Validate the shared projection on both read and replacement; malformed data fails closed. */
    public function assertAllAgeGraph(mixed $shared, ?string $asOf = null, bool $ballFinishes = false): void
    {
        if (!is_array($shared) || !is_array($shared['ratings'] ?? null) || !is_array($shared['components'] ?? null) || !is_array($shared['players'] ?? null)
            || !array_key_exists('reference_component', $shared)) { throw new \UnexpectedValueException('Invalid all-age snapshot.'); }
        $reference = $shared['reference_component'];
        if ($shared['components'] === []) {
            if ($reference !== null || $shared['ratings'] !== [] || $shared['players'] !== []) { throw new \UnexpectedValueException('Invalid empty all-age graph.'); }
            return;
        }
        $policy = $shared['policy'] ?? [];
        if (($policy['version'] ?? null) !== AllAgeRatingModel::VERSION || ($policy['regularization'] ?? null) !== AllAgeRatingModel::REGULARIZATION || ($policy['window_days'] ?? null) !== AllAgeRatingModel::WINDOW_DAYS
            || ($policy['recent_window_days'] ?? null) !== AllAgeRatingModel::RECENT_WINDOW_DAYS || !is_string($policy['as_of'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $policy['as_of']) || ($asOf !== null && $policy['as_of'] !== $asOf)) { throw new \UnexpectedValueException('Invalid saved all-age connection policy.'); }
        $policyDate = CarbonImmutable::createFromFormat('!Y-m-d', $policy['as_of']);
        if ($policyDate->toDateString() !== $policy['as_of'] || !array_key_exists('recent_backbone', $shared)) { throw new \UnexpectedValueException('Invalid all-age connection date or backbone.'); }
        $backbone = $shared['recent_backbone'];
        if ($reference === null) {
            if ($backbone !== null) { throw new \UnexpectedValueException('A recent backbone requires a shared reference.'); }
        } elseif (!is_string($reference) || !isset($shared['components'][$reference]) || !is_array($backbone)
            || !is_array($backbone['members'] ?? null) || !array_is_list($backbone['members']) || count($backbone['members']) < 2
            || ($backbone['window_days'] ?? null) !== AllAgeRatingModel::RECENT_WINDOW_DAYS || ($backbone['as_of'] ?? null) !== $policy['as_of']) { throw new \UnexpectedValueException('Invalid shared reference component or recent backbone.'); }
        $members = [];
        foreach ($shared['components'] as $componentId => $component) {
            if (!is_array($component) || ($component['converged'] ?? null) !== true || !is_array($component['members'] ?? null)
                || !array_is_list($component['members']) || count($component['members']) < 2) { throw new \UnexpectedValueException('Incomplete or invalid all-age component.'); }
            foreach ($component['members'] as $id) {
                if (!is_int($id) || $id < 1 || isset($members[$id]) || !isset($shared['ratings'][$id], $shared['players'][$id]) || !is_array($shared['players'][$id])) { throw new \UnexpectedValueException('Invalid all-age component membership.'); }
                $members[$id] = $componentId;
            }
        }
        if (count($members) !== count($shared['ratings']) || count($members) !== count($shared['players'])) { throw new \UnexpectedValueException('All-age graph membership is inconsistent.'); }
        $backboneMembers = array_fill_keys($backbone['members'] ?? [], true);
        if ($backbone) {
            if (count($backboneMembers) !== count($backbone['members']) || ($backbone['component'] ?? null) !== substr(hash('sha256', AllAgeRatingModel::COHORT.'|'.implode(',', $backbone['members'])), 0, 12)) { throw new \UnexpectedValueException('Invalid recent backbone membership.'); }
            foreach ($backbone['members'] as $id) {
                if (!is_int($id) || ($members[$id] ?? null) !== $reference) { throw new \UnexpectedValueException('The recent backbone is outside the shared reference.'); }
            }
        }
        foreach ($shared['ratings'] as $id => $rating) {
            $component = $members[$id] ?? null;
            $comparable = $component === $reference && (!$ballFinishes || ($rating['connection_age_days'] ?? null) !== null);
            if (!is_array($rating) || ($rating['rating_scope'] ?? null) !== 'all_age' || ($rating['cohort'] ?? null) !== AllAgeRatingModel::COHORT
                || ($rating['component'] ?? null) !== $component || ($rating['comparison_group'] ?? null) !== $component
                || ($rating['comparable'] ?? null) !== $comparable || ($rating['rating_status'] ?? null) !== ($comparable ? 'provisional' : 'provisional_local')
                || !is_numeric($rating['strength'] ?? null) || !is_finite((float) $rating['strength'])
                || !is_numeric($rating['score'] ?? null) || (!$comparable && ($rating['score'] !== ($rating['local_score'] ?? null)))
                || ($rating['score'] !== null && (!is_numeric($rating['score']) || !is_finite((float) $rating['score']) || $rating['score'] < 0 || $rating['score'] > 100))) { throw new \UnexpectedValueException('Invalid all-age estimate.'); }
            $age = $rating['connection_age_days'] ?? null;
            $historical = $comparable && !isset($backboneMembers[$id]);
            if ($ballFinishes && ($rating['played'] ?? 0) === 0 && (($rating['evidence_basis'] ?? null) !== 'finish_only'
                || ($rating['finish_events'] ?? 0) < 1 || ($rating['confidence_index'] ?? 100) > 15 || $comparable)) {
                throw new \UnexpectedValueException('Invalid finish-only ball estimate.');
            }
            if (($rating['historical_connection'] ?? null) !== $historical
                || ($rating['connection_status'] ?? null) !== (!$comparable ? 'disconnected' : ($historical ? 'historical' : 'recent'))
                || ($comparable && (!is_int($age) || ($historical ? $age <= AllAgeRatingModel::RECENT_WINDOW_DAYS || $age > AllAgeRatingModel::WINDOW_DAYS : $age !== 0)))
                || (!$comparable && ($age !== null || ($rating['connection_reference_date'] ?? null) !== null))
                || ($comparable && ($rating['connection_reference_date'] ?? null) !== $policyDate->subDays($age)->toDateString())
                || (($historical || !$comparable) && (!is_int($rating['confidence_index'] ?? null) || $rating['confidence_index'] < 0 || $rating['confidence_index'] > AllAgeRatingModel::HISTORICAL_CONFIDENCE_CAP
                    || ($rating['confidence_label'] ?? null) !== 'Low' || ($rating['confidence_band'] ?? null) !== 'Low'))) { throw new \UnexpectedValueException('Invalid historical connection confidence or provenance.'); }
        }
    }

    public function replace(array $payload, CarbonImmutable $asOf, string $fingerprint, array $manifest): void
    {
        if ($payload['preview_only'] ?? false) { throw new \LogicException('Hypothetical review snapshots cannot replace saved ratings.'); }
        if (!isset($payload['all_age'], $payload['ball_ratings']) || ($payload['cohorts'] ?? null) !== []) throw new \UnexpectedValueException('Independent ball pools are required.');
        foreach ($payload['cohorts'] as $cohort) {
            foreach ($cohort['components'] as $component) {
                if (!$component['converged']) { throw new \RuntimeException('Incomplete model cannot replace the saved snapshot.'); }
            }
        }
        if (array_key_exists('all_age', $payload)) {
            $this->assertAllAgeGraph($payload['all_age'], $asOf->toDateString(), ballFinishes: true);
            $this->assertBallGraphs($payload['ball_ratings'] ?? null, $asOf->toDateString());
            if ($payload['all_age'] !== $payload['ball_ratings']['standard']) throw new \UnexpectedValueException('CTR must equal the Green/Yellow graph.');
        }
        if ($asOf->toDateString() > CarbonImmutable::today('Africa/Johannesburg')->toDateString()) { throw new \RuntimeException('Future snapshots cannot be persisted.'); }
        if ($payload['reason'] || !$this->published($manifest)) { throw new \RuntimeException('Snapshot sources are not ready for replacement.'); }
        DB::transaction(function () use ($payload, $asOf, $fingerprint, $manifest) {
            $existing = DB::table('player_ability_snapshots')->where('snapshot_key', 'current')->lockForUpdate()->first();
            if ($existing && ((int) $existing->model_version > PlayerSharedAbilityService::VERSION || $existing->as_of > $asOf->toDateString() || ($existing->as_of === $asOf->toDateString() && $existing->built_at > $payload['built_at']))) {
                throw new \RuntimeException('An older calculation cannot replace the last successful snapshot.');
            }
            if (!$this->published($manifest)) { throw new \RuntimeException('Source publication changed before replacement.'); }
            DB::table('player_ability_snapshots')->updateOrInsert(['snapshot_key' => 'current'], [
                'model_version' => PlayerSharedAbilityService::VERSION, 'policy_hash' => $this->policyHash(),
                'as_of' => $asOf->toDateString(), 'built_at' => $payload['built_at'],
                'source_fingerprint' => $fingerprint, 'publication_fingerprint' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
                'publication_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
                'weighting_rules' => json_encode($this->rules(), JSON_THROW_ON_ERROR), 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
            app(PlayerRatingArchive::class)->recordSuccessfulSave($payload, $asOf, $fingerprint, $manifest, $this);
        });
        $this->loaded = null;
    }

    private function assertBallGraphs(mixed $graphs, string $asOf): void
    {
        if (!is_array($graphs) || array_keys($graphs) !== array_keys(BallRatingModel::LABELS)) throw new \UnexpectedValueException('Invalid ball-level graphs.');
        foreach ($graphs as $stage => $graph) {
            $this->assertAllAgeGraph($graph, $asOf, ballFinishes: true);
            if (($graph['policy']['ball_bucket'] ?? null) !== $stage || ($graph['policy']['classification_version'] ?? null) !== BallRatingModel::VERSION) throw new \UnexpectedValueException('Invalid ball-level policy.');
            foreach ($graph['history_evidence']['matches'] ?? [] as $match) {
                if (BallRatingModel::forMatch($match) !== $stage) throw new \UnexpectedValueException('Cross-pool match evidence.');
            }
            foreach ($graph['history_evidence']['fields'] ?? [] as $field) {
                if (($field['rating_ball_type'] ?? null) !== $stage) throw new \UnexpectedValueException('Cross-pool finishing evidence.');
            }
        }
    }
}
