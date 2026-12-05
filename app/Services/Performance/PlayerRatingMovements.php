<?php

namespace App\Services\Performance;

use App\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Compare actual retained observations. It never estimates an unrecorded day. */
class PlayerRatingMovements
{
    public const STATUSES = ['comparable' => 'Comparable saved scores', 'new' => 'No start rating', 'missing' => 'No end rating',
        'unrated' => 'Unrated endpoint', 'local' => 'Within-group estimate', 'group_changed' => 'Comparison group changed', 'policy_changed' => 'Model or policy changed'];

    public function build(array $filters): array
    {
        abort_unless(auth()->user()?->hasRole('super-user'), 403);
        if (($filters['period'] ?? 'daily') !== 'custom') unset($filters['from']);
        $filters = validator($filters, [
            'period' => ['sometimes', 'in:daily,weekly,monthly,custom'],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'before:to'],
            'to' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::today('Africa/Johannesburg')->toDateString()],
            'ball_pool' => ['sometimes', 'in:red,orange,standard'], 'direction' => ['sometimes', 'in:gainers,losers,all,unranked'],
            'event_id' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'in:25,50,100'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ])->validate();
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'] ?? CarbonImmutable::today('Africa/Johannesburg')->toDateString(), 'Africa/Johannesburg');
        $period = $filters['period'] ?? 'daily';
        $start = match ($period) {
            'weekly' => $end->subDays(7), 'monthly' => $end->subMonthNoOverflow(),
            'custom' => CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], 'Africa/Johannesburg'), default => $end->subDay(),
        };
        $pool = $filters['ball_pool'] ?? 'standard';
        $direction = $filters['direction'] ?? 'gainers';
        $perPage = (int) ($filters['per_page'] ?? 25);
        $page = (int) ($filters['page'] ?? 1);
        $settings = ['period' => $period, 'from' => $start->toDateString(), 'to' => $end->toDateString(), 'ball_pool' => $pool,
            'direction' => $direction, 'per_page' => $perPage, 'search' => trim($filters['search'] ?? ''), 'event_id' => $filters['event_id'] ?? null];
        $event = !empty($settings['event_id']) ? Event::findOrFail($settings['event_id']) : null;
        abort_if($event?->isTeam(), 422, 'Choose an individual event for the participant filter.');
        $events = Event::whereHas('eventTypeModel', fn ($q) => $q->where('type', \App\Models\EventType::INDIVIDUAL))->orderByDesc('id')->limit(50)->get(['id', 'name']);
        if ($event && !$events->contains('id', $event->id)) $events->push($event->only(['id', 'name']));
        $data = ['settings' => $settings, 'event' => $event, 'eventOptions' => $events, 'startBuild' => null, 'endBuild' => null, 'archiveRange' => null,
            'issue' => null, 'counts' => [], 'players' => new LengthAwarePaginator([], 0, $perPage, $page, ['path' => request()->url(), 'query' => $settings])];
        if (!app(PlayerRatingArchive::class)->ready()) return array_replace($data, ['issue' => 'Retained CTR history is not available yet. Its storage migration is required.']);
        $data['archiveRange'] = DB::table('player_rating_builds')->selectRaw('MIN(captured_on) as first_date, MAX(captured_on) as last_date')->first();
        $builds = [];
        foreach (['startBuild' => $start, 'endBuild' => $end] as $key => $date) {
            $builds[$key] = DB::table('player_rating_builds')->where('captured_on', $date->toDateString())->orderByDesc('built_at')->orderByDesc('id')
                ->select(['id', 'captured_on', 'as_of', 'built_at', 'model_version', 'policy_hash'])->selectRaw('LENGTH(publication_guard) as guard_bytes')->first();
            $data[$key] = $builds[$key] ? (object) array_intersect_key((array) $builds[$key], array_flip(['id', 'captured_on', 'as_of', 'built_at', 'model_version'])) : null;
        }
        if (!$data['startBuild'] || !$data['endBuild']) {
            $data['issue'] = 'An actual successful saved build is missing on one or both requested dates. No nearby date or reconstructed rating has been substituted.';
            return $data;
        }
        foreach (['startBuild', 'endBuild'] as $key) {
            try {
                $allowed = false;
                if ($builds[$key]->guard_bytes <= PlayerRatingArchive::GUARD_BYTES && app(PlayerRatingReadBudget::class)->ensure()) {
                    $guard = DB::table('player_rating_builds')->where('id', $builds[$key]->id)->value('publication_guard');
                    $allowed = is_string($guard) && strlen($guard) <= PlayerRatingArchive::GUARD_BYTES
                        && app(PlayerAbilitySnapshotStore::class)->archivePublished(json_decode($guard, true, 512, JSON_THROW_ON_ERROR));
                }
            }
            catch (\Throwable) { $allowed = false; }
            if (!$allowed) { $data['issue'] = 'A selected saved build is withheld because its source publication, identity or ball context is no longer available.'; return $data; }
        }
        $first = $builds['startBuild']; $last = $builds['endBuild'];
        $samePolicy = $first->model_version === $last->model_version && $first->policy_hash === $last->policy_hash;
        $ids = DB::table('player_rating_build_scores')->where('build_id', $first->id)->where('ball_pool', $pool)->select('player_id')
            ->union(DB::table('player_rating_build_scores')->where('build_id', $last->id)->where('ball_pool', $pool)->select('player_id'));
        $query = DB::query()->fromSub($ids, 'ids')->join('players as p', 'p.id', '=', 'ids.player_id')
            ->leftJoin('player_rating_build_scores as a', fn ($join) => $join->on('a.player_id', '=', 'p.id')->where('a.build_id', $first->id)->where('a.ball_pool', $pool))
            ->leftJoin('player_rating_build_scores as b', fn ($join) => $join->on('b.player_id', '=', 'p.id')->where('b.build_id', $last->id)->where('b.ball_pool', $pool));
        if ($event) $query->whereExists(function ($q) use ($event) {
            $q->selectRaw('1')->from('player_registrations as pr')->join('category_event_registrations as cer', 'cer.registration_id', '=', 'pr.registration_id')
                ->join('category_events as ce', 'ce.id', '=', 'cer.category_event_id')->whereColumn('pr.player_id', 'p.id')->where('ce.event_id', $event->id)
                ->where('cer.status', 'active')->where('cer.payment_status_id', 1)->whereNull('cer.withdrawn_at')->whereNull('cer.deleted_at');
        });
        if ($settings['search'] !== '') $query->where(fn ($q) => $q->where('p.name', 'like', '%'.$settings['search'].'%')->orWhere('p.surname', 'like', '%'.$settings['search'].'%'));
        $status = "CASE WHEN a.id IS NULL THEN 'new' WHEN b.id IS NULL THEN 'missing' WHEN a.score IS NULL OR b.score IS NULL THEN 'unrated' "
            .(!$samePolicy ? "WHEN 1=1 THEN 'policy_changed' " : '')
            ."WHEN a.comparable = 0 OR b.comparable = 0 THEN 'local' WHEN a.comparison_group IS NULL OR b.comparison_group IS NULL OR a.comparison_group <> b.comparison_group "
            ."OR a.reference_group IS NULL OR b.reference_group IS NULL OR a.reference_group <> b.reference_group THEN 'group_changed' ELSE 'comparable' END";
        $query->select(['p.id', 'p.name', 'p.surname', 'a.score as start_score', 'b.score as end_score', 'a.confidence_label as start_confidence', 'b.confidence_label as end_confidence',
            'a.suggested as start_suggested', 'b.suggested as end_suggested'])->selectRaw($status.' as movement_status')
            ->selectRaw("CASE WHEN ($status) = 'comparable' THEN ROUND(b.score - a.score, 4) ELSE NULL END as raw_delta");
        $rows = DB::query()->fromSub($query, 'movement');
        $data['counts'] = (clone $rows)->select('movement_status')->selectRaw('COUNT(*) as total')->groupBy('movement_status')->pluck('total', 'movement_status')->all();
        if ($direction === 'unranked') $rows->where('movement_status', '<>', 'comparable');
        else {
            $rows->where('movement_status', 'comparable');
            if ($direction === 'gainers') $rows->where('raw_delta', '>', 0);
            if ($direction === 'losers') $rows->where('raw_delta', '<', 0);
        }
        if ($direction === 'unranked') $rows->orderBy('name')->orderBy('surname');
        else $rows->orderBy('raw_delta', $direction === 'losers' ? 'asc' : 'desc');
        $data['players'] = $rows->orderBy('id')->paginate($perPage, ['*'], 'page', $page)->withQueryString();
        return $data;
    }
}
