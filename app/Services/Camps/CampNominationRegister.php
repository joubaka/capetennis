<?php

namespace App\Services\Camps;

use App\Models\{BulkEmailLog, CampNominee, PracticeCampPlan, User};
use App\Services\PracticeCampPlanner;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Manager-only read model. Counts span this event; rendering and history reads remain bounded. */
final class CampNominationRegister
{
    public const FILTERS = ['all' => 'All nominees', 'ready' => 'Ready to invite', 'sent' => 'Invitation sent',
        'queued' => 'Invitation in progress', 'delivery_review' => 'Delivery needs review', 'failed' => 'Delivery failed',
        'registered' => 'Registered', 'pending' => 'Checkout in progress', 'declined' => 'Declined', 'withdrawn' => 'Withdrawn', 'revoked' => 'Revoked'];

    public function forPlan(User $actor, PracticeCampPlan $plan, array $filters): array
    {
        app(PracticeCampPlanner::class)->authorizePlan($actor, $plan);
        $counts = array_fill_keys(array_keys(self::FILTERS), 0);
        $divisionCounts = []; $visible = []; $matched = 0; $page = max(1, (int) ($filters['nominees_page'] ?? 1));
        $offset = ($page - 1) * 50;
        $query = $this->query((int) $plan->event_id)->with(['player.user', 'player.users', 'categoryEvent.category'])
            ->orderBy('category_event_id')->orderByRaw('CASE WHEN source_rank IS NULL THEN 1 ELSE 0 END')->orderBy('source_rank')->orderBy('id');
        $query->chunk(200, function ($nominees) use (&$counts, &$divisionCounts, &$visible, &$matched, $offset, $filters, $plan) {
            $deliveries = $this->deliveries($nominees);
            foreach ($nominees as $nominee) {
                $recipients = app(CampInvitations::class)->recipients($nominee->player);
                $primary = $recipients['primary'];
                $primaryLog = $primary ? ($deliveries[$nominee->id][$primary] ?? null) : null;
                $delivery = $primaryLog['status'] ?? 'not_sent';
                $outstanding = collect($recipients['emails'])->filter(fn ($email) => ! ($deliveries[$nominee->id][$email]['protected'] ?? false))->count();
                $participation = $nominee->participation_state;
                $ready = $nominee->status === 'approved' && $participation === 'approved' && $primary && $outstanding > 0;
                $flags = ['all' => true, 'ready' => (bool) $ready, 'sent' => $delivery === 'sent',
                    'queued' => in_array($delivery, ['queued', 'sending'], true), 'delivery_review' => $delivery === 'acceptance_unknown',
                    'failed' => $delivery === 'failed', 'registered' => $participation === 'paid', 'pending' => $participation === 'checkout_pending',
                    'declined' => $nominee->status === 'declined', 'withdrawn' => $participation === 'withdrawn', 'revoked' => $nominee->status === 'revoked'];
                foreach ($flags as $key => $yes) if ($yes) $counts[$key]++;
                $divisionCounts[$nominee->category_event_id] = ($divisionCounts[$nominee->category_event_id] ?? 0) + 1;
                $search = mb_strtolower(trim((string) ($filters['nominee_search'] ?? '')));
                $haystack = mb_strtolower($nominee->player->full_name.' '.($primary ?? '').' '.$nominee->categoryEvent->category?->name);
                if ((! empty($filters['division_id']) && (int) $nominee->category_event_id !== (int) $filters['division_id'])
                    || ($search !== '' && ! str_contains($haystack, $search)) || ! $flags[$filters['nominee_status'] ?? 'all']) continue;
                if ($matched >= $offset && count($visible) < 50) {
                    $snapshot = json_decode((string) $nominee->purchase_snapshot, true);
                    $copies = [];
                    foreach ($recipients['emails'] as $email) if ($email !== $primary) $copies[] = $deliveries[$nominee->id][$email]['status'] ?? 'not_sent';
                    $visible[] = ['id' => $nominee->id, 'player_id' => $nominee->player_id, 'name' => $nominee->player->full_name,
                        'division_id' => $nominee->category_event_id, 'division' => $nominee->categoryEvent->category?->name,
                        'rank' => $nominee->source_rank > 0 ? (int) $nominee->source_rank : null, 'decision' => $nominee->status,
                        'participation' => $participation, 'primary' => $primary, 'delivery' => $delivery, 'copies' => array_count_values($copies),
                        'ready' => (bool) $ready, 'outstanding' => $outstanding,
                        'choice' => is_array($snapshot) ? (CampParticipation::LABELS[$snapshot['option'] ?? ''] ?? null) : null,
                        'url' => route('camp.nominee.show', [$plan->event_id, $nominee->id])];
                }
                $matched++;
            }
        });

        return ['rows' => new LengthAwarePaginator($visible, $matched, 50, $page, ['path' => request()->url(), 'pageName' => 'nominees_page', 'query' => request()->query()]),
            'counts' => $counts, 'division_counts' => $divisionCounts];
    }

    private function query(int $eventId)
    {
        $entry = DB::table('category_event_registrations as entry')->join('player_registrations as beneficiary', 'beneficiary.registration_id', '=', 'entry.registration_id')
            ->whereColumn('entry.category_event_id', 'camp_nominees.category_event_id')->whereColumn('beneficiary.player_id', 'camp_nominees.player_id');
        $paid = (clone $entry)->where('entry.payment_status_id', 1)->whereNull('entry.deleted_at')->whereNull('entry.withdrawn_at')
            ->where(fn ($q) => $q->whereNull('entry.status')->orWhereNotIn('entry.status', ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded', 'cancelled']))->selectRaw('1');
        $pending = DB::table('registration_order_items as item')->join('registration_orders as checkout', 'checkout.id', '=', 'item.order_id')
            ->whereColumn('item.category_event_id', 'camp_nominees.category_event_id')->whereColumn('item.player_id', 'camp_nominees.player_id')
            ->where('checkout.pay_status', 0)->where(fn ($q) => $q->whereNull('checkout.status')->orWhereNotIn('checkout.status', ['expired', 'cancelled']))->selectRaw('1');
        $move = DB::table('category_adjustments')->whereColumn('event_id', 'camp_nominees.event_id')
            ->whereColumn('target_category_id', 'camp_nominees.category_event_id')->whereColumn('player_id', 'camp_nominees.player_id')->where('status', 'pending')->selectRaw('1');
        $withdrawn = (clone $entry)->where(fn ($q) => $q->whereNotNull('entry.withdrawn_at')
            ->orWhereIn('entry.status', ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded'])
            ->orWhere(fn ($q) => $q->where('entry.payment_status_id', 1)->whereNotNull('entry.deleted_at')))->selectRaw('1');
        $state = 'CASE WHEN EXISTS ('.$paid->toSql().") THEN 'paid' WHEN EXISTS (".$pending->toSql().') OR EXISTS ('.$move->toSql().") THEN 'checkout_pending' WHEN EXISTS (".$withdrawn->toSql().") THEN 'withdrawn' ELSE camp_nominees.status END";
        $snapshot = DB::table('registration_order_items as purchase')->join('registration_orders as purchase_order', 'purchase_order.id', '=', 'purchase.order_id')
            ->whereColumn('purchase.category_event_id', 'camp_nominees.category_event_id')->whereColumn('purchase.player_id', 'camp_nominees.player_id')
            ->where(fn ($q) => $q->whereNull('purchase_order.status')->orWhereNotIn('purchase_order.status', ['expired', 'cancelled']))
            ->where(fn ($q) => $q->where('purchase_order.pay_status', 0)->orWhere(fn ($q) => $q->where('purchase_order.pay_status', 1)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('category_event_registrations as purchased_entry')
                    ->whereColumn('purchased_entry.registration_id', 'purchase.registration_id')->whereColumn('purchased_entry.category_event_id', 'purchase.category_event_id')
                    ->where('purchased_entry.payment_status_id', 1)->whereNull('purchased_entry.deleted_at')->whereNull('purchased_entry.withdrawn_at')
                    ->where(fn ($q) => $q->whereNull('purchased_entry.status')->orWhereNotIn('purchased_entry.status', ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded', 'cancelled'])))))
            ->orderByDesc('purchase_order.pay_status')->orderByDesc('purchase.id')->limit(1)->select('purchase.camp_participation');
        $source = "JSON_EXTRACT(camp_nominees.provenance, '$.source')";
        $position = "JSON_EXTRACT(camp_nominees.provenance, '$.position')";
        $integer = "JSON_TYPE(camp_nominees.provenance, '$.position') = 'integer'";
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $integer = "JSON_TYPE({$position}) = 'INTEGER'";
            $source = 'JSON_UNQUOTE('.$source.')'; $position = 'JSON_UNQUOTE('.$position.')';
        }
        $rank = "CASE WHEN JSON_VALID(camp_nominees.provenance) THEN CASE WHEN {$source} = 'published_event_position_ranking' AND {$integer} AND CAST({$position} AS UNSIGNED) > 0 THEN CAST({$position} AS UNSIGNED) END END";

        return CampNominee::where('event_id', $eventId)->whereHas('player')->whereHas('categoryEvent', fn ($q) => $q->where('event_id', $eventId))
            ->select(['camp_nominees.id', 'camp_nominees.event_id', 'camp_nominees.category_event_id', 'camp_nominees.player_id', 'camp_nominees.status', 'camp_nominees.provenance'])
            ->selectRaw($state.' as participation_state', array_merge($paid->getBindings(), $pending->getBindings(), $move->getBindings(), $withdrawn->getBindings()))
            ->selectSub($snapshot, 'purchase_snapshot')->selectRaw($rank.' as source_rank');
    }

    private function deliveries($nominees): array
    {
        $emails = $nominees->flatMap(fn ($nominee) => app(CampInvitations::class)->recipients($nominee->player)['emails'])->unique()->values()->all();
        if (! $emails) return [];
        $aggregate = BulkEmailLog::where('mail_type', 'camp_invitation')->where('related_type', CampNominee::class)
            ->whereIn('related_id', $nominees->modelKeys())->whereIn('recipient_email', $emails)
            ->groupBy('related_id', 'recipient_email')->select(['related_id', 'recipient_email'])
            ->selectRaw('MAX(id) as latest_id, MAX(CASE WHEN status IN (?, ?, ?, ?) OR sent_at IS NOT NULL THEN 1 ELSE 0 END) as protected_delivery, MAX(CASE WHEN status = ? THEN 1 ELSE 0 END) as sent_delivery',
                [...CampInvitations::PROTECTED_DELIVERY_STATUSES, 'sent'])->get();
        $latest = BulkEmailLog::whereIn('id', $aggregate->pluck('latest_id'))->get(['id', 'status'])->keyBy('id');
        $rows = [];
        foreach ($aggregate as $row) {
            $status = $latest->get($row->latest_id)?->status ?? 'not_sent';
            if ($row->protected_delivery && ! in_array($status, CampInvitations::PROTECTED_DELIVERY_STATUSES, true)) $status = 'acceptance_unknown';
            $rows[$row->related_id][$row->recipient_email] = ['protected' => (bool) $row->protected_delivery, 'status' => $row->sent_delivery ? 'sent' : $status];
        }

        return $rows;
    }
}
