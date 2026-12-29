<?php

namespace App\Services\Draw;

use App\Models\Event;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Explicit badge approval only. Never grants access to the CTR planner. */
final class CtrPublicApproval
{
    public function set(Event $event, User $actor, bool $approved): bool
    {
        abort_unless($actor->fresh()?->hasRole('super-user'), 403);
        abort_unless(app(CtrCertificationStatus::class)->publicApprovalsAvailable(), 503);
        $this->requireTransactionalTables();

        $changed = DB::transaction(function () use ($event, $actor, $approved) {
            $target = Event::whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $approval = $target->ctrPublicApproval()->lockForUpdate()->firstOrNew();
            $previous = (bool) $approval->approved;
            if ($previous === $approved) {
                return false;
            }

            $approval->approved = $approved;
            $approval->updated_by = $actor->getKey();
            abort_unless($approval->save(), 409, 'The CTR approval could not be saved.');
            $audit = new PlatformAuditLog([
                'user_id' => $actor->getKey(),
                'action' => 'event.ctr_public_approval_changed',
                'subject_type' => 'Event',
                'subject_id' => $target->getKey(),
                'before' => ['approved' => $previous],
                'after' => ['approved' => $approved],
                'metadata' => [
                    'source' => app()->runningInConsole() && ! app()->runningUnitTests()
                        ? 'operator_console'
                        : 'event_settings',
                ],
                'created_at' => now(),
            ]);
            abort_unless($audit->save(), 409, 'The CTR approval could not be audited.');

            return true;
        });
        $event->unsetRelation('ctrPublicApproval');

        return $changed;
    }

    private function requireTransactionalTables(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $tables = ['events', 'ctr_public_approvals', 'platform_audit_logs'];
        $count = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->whereIn('TABLE_NAME', $tables)->where('ENGINE', 'InnoDB')->count();
        abort_unless($count === count($tables), 409, 'CTR approval requires transactional event and audit tables.');
    }
}
