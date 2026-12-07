<?php

namespace App\Domain\Finance\Services;

use App\Models\{Event, EventConvenor, User};
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Facades\{DB, Gate};
use Illuminate\Validation\ValidationException;

class EventDirectorProfitShares
{
    public function requireTransactionalTables(bool $includingScoringRoles = false): void
    {
        if (DB::getDriverName() !== 'mysql') return;
        $tables = ['events', 'event_convenors', 'audit_events'];
        if ($includingScoringRoles) {
            $tables[] = config('permission.table_names.roles', 'roles');
            $tables[] = config('permission.table_names.model_has_roles', 'model_has_roles');
        }
        $rows = DB::table('information_schema.tables')->where('TABLE_SCHEMA', DB::getDatabaseName())->whereIn('TABLE_NAME', $tables)->get();
        if ($rows->count() !== count($tables) || $rows->contains(fn ($row) => $row->ENGINE !== 'InnoDB')) throw ValidationException::withMessages(['shares' => 'Transactional director and audit tables are required before changing profit shares.']);
    }
    public function state(Event $event): array
    {
        return $event->convenors()->orderBy('id')->get(['id', 'user_id', 'role', 'profit_share_pct'])->toArray();
    }

    public function auditChange(Event $event, User $actor, array $before): void
    {
        $after = $this->state($event);
        if ($before === $after) return;
        EventProfitAllocation::assertWithinLimit($event->convenors()->get());
        $id = app(AuditWriter::class)->record(['category' => 'business', 'action' => 'director_profit_shares.saved',
            'actor' => $actor, 'subject' => $event, 'event_id' => $event->id, 'before' => $before, 'after' => $after], critical: true);
        if ($id === null) throw new \RuntimeException('Required profit-share audit evidence is unavailable.');
    }
    public function snapshot(Event $event): string
    {
        $rows = EventConvenor::where('event_id', $event->id)->orderBy('id')->get(['id', 'user_id', 'role', 'profit_share_pct']);
        return hash_hmac('sha256', $event->id.':'.$rows->toJson(), config('app.key'));
    }

    public function save(Event $event, User $actor, array $data): void
    {
        Gate::forUser($actor)->authorize('event-finance.convenor', $event);
        $this->requireTransactionalTables();
        validator($data, ['share_snapshot' => 'required|string|size:64', 'shares' => 'required|array',
            'shares.*' => 'nullable|numeric|decimal:0,2|min:0|max:100'])->validate();
        DB::transaction(function () use ($event, $actor, $data) {
            Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $directors = EventConvenor::where('event_id', $event->id)->where('role', '!=', 'score-keeper')->orderBy('id')->lockForUpdate()->get();
            if (! hash_equals($this->snapshot($event), $data['share_snapshot'])) {
                throw ValidationException::withMessages(['shares' => 'Director membership or profit shares changed. Reload before saving.']);
            }
            $keys = array_map('strval', array_keys($data['shares'])); sort($keys);
            $expected = $directors->pluck('id')->map(fn ($id) => (string) $id)->all(); sort($expected);
            if ($keys !== $expected) throw ValidationException::withMessages(['shares' => 'Submit the exact current directors for this event.']);
            $before = $this->state($event);
            foreach ($directors as $director) {
                $value = $data['shares'][$director->id];
                $director->profit_share_pct = $value === null || $value === '' ? null : EventExpenseAmounts::decimal(EventExpenseAmounts::cents($value));
            }
            EventProfitAllocation::assertWithinLimit($directors);
            if ($directors->every(fn ($director) => ! $director->isDirty('profit_share_pct'))) return;
            foreach ($directors as $director) $director->save();
            $this->auditChange($event, $actor, $before);
        });
    }
}
