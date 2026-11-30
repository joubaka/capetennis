<?php

namespace App\Services;

use App\Domain\Finance\Services\EventEntrySummary;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Personal review state only; never changes participation or refunds. */
class EventWithdrawalReviewService
{
    public function __construct(private readonly EventEntrySummary $summary) {}

    public function canReview(?User $user, Event $event): bool
    {
        return $user && ($user->hasRole('super-user') || ($user->hasRole('admin') && $user->is_event_admin($event->id)));
    }

    private function source(Event $event): string
    {
        return $event->isTeam() ? 'team' : 'individual';
    }

    private function unseen(Builder $query, Event $event, User $user): void
    {
        $query->whereNotExists(function ($ack) use ($event, $user) {
            $ack->selectRaw('1')->from('event_withdrawal_acknowledgements as ack')
                ->where('ack.event_id', $event->id)->where('ack.user_id', $user->id)
                ->where('ack.source', $this->source($event))->whereColumn('ack.entry_id', 'entry.id')
                ->where(fn ($time) => $time->whereColumn('ack.withdrawn_at', 'entry.withdrawn_at')
                    ->orWhere(fn ($null) => $null->whereNull('ack.withdrawn_at')->whereNull('entry.withdrawn_at')));
        });
    }

    public function counts(Event $event, User $user): array
    {
        $query = $this->summary->withdrawalQuery($event);
        $total = (clone $query)->count();
        $this->unseen($query, $event, $user);
        return ['total' => $total, 'new' => $query->count()];
    }

    public function review(Event $event, User $user, bool $history): array
    {
        $rows = $this->summary->withdrawals($event, $history ? null : fn ($query) => $this->unseen($query, $event, $user));
        $unseenIds = $this->summary->withdrawalQuery($event)->whereIn('entry.id', $rows->pluck('id'));
        $this->unseen($unseenIds, $event, $user);
        $unseenIds = $unseenIds->pluck('entry.id')->all();
        foreach ($rows as $row) $row->is_new = in_array($row->id, $unseenIds, true);
        $snapshot = Crypt::encryptString(json_encode([
            'event' => $event->id, 'user' => $user->id, 'source' => $this->source($event),
            'expires' => now()->addHours(2)->timestamp,
            'rows' => $rows->map(fn ($row) => ['id' => $row->id, 'at' => $row->withdrawn_at])->values()->all(),
        ], JSON_THROW_ON_ERROR));
        return ['withdrawals' => $rows, 'snapshot' => $snapshot, 'counts' => $this->counts($event, $user)];
    }

    public function acknowledge(Event $event, User $user, string $token): void
    {
        try {
            $snapshot = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['snapshot' => 'This review is invalid. Open the withdrawal list again.']);
        }
        if (($snapshot['event'] ?? null) !== $event->id || ($snapshot['user'] ?? null) !== $user->id
            || ($snapshot['source'] ?? null) !== $this->source($event) || ($snapshot['expires'] ?? 0) < now()->timestamp) {
            throw ValidationException::withMessages(['snapshot' => 'This review has expired or belongs to another event or administrator.']);
        }
        DB::transaction(function () use ($snapshot, $event, $user) {
            // Serialize overlapping reviews; stale reviews cannot overwrite newer ones.
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $rows = $this->summary->withdrawalQuery($event)->whereIn('entry.id', array_column($snapshot['rows'], 'id'))->get();
            foreach ($rows as $row) {
                $shown = collect($snapshot['rows'])->firstWhere('id', $row->id);
                if (!$shown || $shown['at'] !== $row->withdrawn_at) continue;
                DB::table('event_withdrawal_acknowledgements')->updateOrInsert([
                    'event_id' => $event->id, 'user_id' => $user->id, 'source' => $this->source($event), 'entry_id' => $row->id,
                ], ['withdrawn_at' => $row->withdrawn_at, 'acknowledged_at' => now()]);
            }
        });
    }
}
