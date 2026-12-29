<?php

namespace App\Services\Draw;

use App\Models\Event;
use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Changes rating and public badge eligibility without granting planner access. */
final class CtrPublicApproval
{
    public const OPTIONS = ['automatic' => 'Automatic', 'approved' => 'CTR Approved', 'excluded' => 'Not CTR Approved'];

    public function set(Event $event, User $actor, string $mode, string $expected): bool
    {
        abort_unless($actor->fresh()?->hasRole('super-user'), 403);
        abort_unless(isset(self::OPTIONS[$mode], self::OPTIONS[$expected]), 422);
        abort_unless(Schema::hasColumn('ctr_public_approvals', 'excluded'), 503);
        $this->requireTransactionalTables();

        $changed = DB::transaction(function () use ($event, $actor, $mode, $expected) {
            $target = Event::whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $approval = $target->ctrPublicApproval()->lockForUpdate()->firstOrNew();
            $target->setRelation('ctrPublicApproval', $approval);
            $previous = app(CtrCertificationStatus::class)->mode($target);
            if ($previous === $mode) {
                return false;
            }
            abort_unless($expected === $previous, 409, 'CTR approval changed. Refresh and try again.');

            $approval->approved = $mode === 'approved';
            $approval->excluded = $mode === 'excluded';
            $approval->updated_by = $actor->getKey();
            abort_unless($approval->save(), 409, 'The CTR approval could not be saved.');
            $audit = new PlatformAuditLog([
                'user_id' => $actor->getKey(),
                'action' => 'event.ctr_public_approval_changed',
                'subject_type' => 'Event',
                'subject_id' => $target->getKey(),
                'before' => ['mode' => $previous],
                'after' => ['mode' => $mode],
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
