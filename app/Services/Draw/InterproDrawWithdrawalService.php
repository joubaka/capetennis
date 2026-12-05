<?php

namespace App\Services\Draw;

use App\Models\{CategoryEventRegistration, Draw, DrawAuditLog, Fixture};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/** Preserve the fixed qualifier topology while retiring withdrawn participation. */
final class InterproDrawWithdrawalService
{
    public function canUseUncategorisedDraw(CategoryEventRegistration $entry): bool
    {
        return !CategoryEventRegistration::where('registration_id', $entry->registration_id)
            ->where('category_event_id', '!=', $entry->category_event_id)
            ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $entry->categoryEvent->event_id))
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'withdrawn'))->exists();
    }

    public function withdrawnIds(Draw $draw): Collection
    {
        $ids = CategoryEventRegistration::where('status', 'withdrawn')
            ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $draw->event_id))
            ->when($draw->category_event_id, fn ($query) => $query->where('category_event_id', $draw->category_event_id))
            ->pluck('registration_id')->map(fn ($id) => (int) $id);
        if ($draw->category_event_id === null) {
            // Membership alone cannot identify which category an unscoped draw
            // represents. An active entry elsewhere keeps that identity available.
            $active = CategoryEventRegistration::whereIn('registration_id', $ids)
                ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $draw->event_id))
                ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'withdrawn'))
                ->pluck('registration_id')->map(fn ($id) => (int) $id);
            $ids = $ids->diff($active);
        }
        return app(AlternateReplacementService::class)->withdrawalIdentities(collect([$draw->id]), $ids);
    }

    public function resolve(Draw $draw, CategoryEventRegistration $entry): void
    {
        DB::transaction(function () use ($draw, $entry) {
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            $category = $entry->categoryEvent;
            abort_unless($entry->status === 'withdrawn' && $category
                && (int) $draw->event_id === (int) $category->event_id
                && InterproRoundRobinFormat::selected($draw) && !$draw->isTeamDraw()
                && ((int) $draw->category_event_id === (int) $category->id
                    || ($draw->category_event_id === null && $this->canUseUncategorisedDraw($entry)
                        && $draw->groups()->whereHas('groupRegistrations', fn ($query) => $query
                        ->where('registration_id', $entry->registration_id))->exists())),
                409, 'Choose a withdrawn entry belonging to this individual Interpro draw.');
            $withdrawn = $this->withdrawnIds($draw);
            do {
                $progressed = false;
                $fixtures = Fixture::where('draw_id', $draw->id)->where('stage', 'RR')->whereIn('match_status', [0, 2])
                    ->where(fn ($query) => $query->whereIn('registration1_id', $withdrawn)->orWhereIn('registration2_id', $withdrawn))
                    ->orderBy('round')->orderBy('id')->lockForUpdate()->get();
                foreach ($fixtures as $fixture) {
                    $outcomes = app(\App\Services\IndividualMatchOutcomeService::class);
                    if ($fixture->isRoundRobinVoided() || InterproRoundRobinFormat::noMatchRequired($fixture)
                        || ((int) $fixture->match_status !== 2 && ($outcomes->winner($fixture) !== null || $outcomes->isDraw($fixture)))
                        || !$fixture->registration1_id || !$fixture->registration2_id) continue;
                    $firstOut = $withdrawn->contains((int) $fixture->registration1_id);
                    $secondOut = $withdrawn->contains((int) $fixture->registration2_id);
                    $winner = $firstOut && $secondOut ? null : (int) ($firstOut ? $fixture->registration2_id : $fixture->registration1_id);
                    $fixture->update(['match_status' => $winner ? $fixture->withdrawalMatchStatus() : 5, 'winner_registration' => $winner]);
                    if ($winner) app(\App\Services\MatchResultNotificationService::class)->record($fixture);
                    $progressed = true;
                    DrawAuditLog::record($draw->id, $category->event->isInterprovincialTrials() ? 'trials_withdrawal_loss' : 'interpro_withdrawal_loss',
                        $fixture->id, ['registration_id' => $entry->registration_id]);
                }
            } while ($progressed);
            // The canonical topological resolver handles both current and future
            // reachable playoff losses, without recursing through score advancement.
            app(InterproRoundRobinFormat::class)->resolve($draw, notifyResults: true);
            $draw->registrations()->detach(app(AlternateReplacementService::class)
                ->withdrawalIdentities(collect([$draw->id]), collect([(int) $entry->registration_id])));
        });
    }
}
