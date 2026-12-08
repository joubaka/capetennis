<?php

namespace App\Services\Camps;

use App\Models\{CategoryEvent, RegistrationOrderItems};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Optional camp/capping choices; ordinary camps keep their original division pricing. */
final class CampParticipation
{
    public const LABELS = ['camp' => 'Camp only', 'capping' => 'Capping only', 'both' => 'Camp and capping'];

    public function assertCategoryChangeAllowed(int $sourceEventId, int $targetEventId): void
    {
        if ($this->choices($sourceEventId) || $this->choices($targetEventId)) {
            throw ValidationException::withMessages(['category' => 'Camp and capping registrations keep their purchased division and attendance option. Contact the organiser to review a correction.']);
        }
    }

    public function choices(int $eventId): array
    {
        $fees = app(CampAdmission::class)->configuration($eventId)?->participation_fees;
        if (! $fees) return [];

        $choices = [];
        foreach (self::LABELS as $key => $label) {
            if (! isset($fees[$key]) || ! is_numeric($fees[$key]) || (float) $fees[$key] < 0) {
                throw ValidationException::withMessages(['camp_option' => 'The organiser must review the participation fees.']);
            }
            $choices[$key] = ['label' => $label, 'fee' => (int) $fees[$key] / 100];
        }

        return $choices;
    }

    public function quote(CategoryEvent $division, ?string $choice): ?array
    {
        $choices = $this->choices((int) $division->event_id);
        if (! $choices) {
            if ($choice !== null && $choice !== '') {
                throw ValidationException::withMessages(['camp_option' => 'Participation choices are not available for this event.']);
            }
            return null;
        }
        if (! isset($choices[$choice ?? ''])) {
            throw ValidationException::withMessages(['camp_option' => 'Choose camp only, capping only, or camp and capping for each player.']);
        }
        $config = app(CampAdmission::class)->configuration((int) $division->event_id);

        return ['option' => $choice, 'label' => $choices[$choice]['label'],
            'fee_cents' => (int) $config->participation_fees[$choice], 'event_id' => (int) $division->event_id,
            'category_event_id' => (int) $division->id, 'configuration_revision' => $config->revision,
            'programme' => $config->programme];
    }

    /** Paid active entries only, paginated and scoped by the saved purchase, never current prices. */
    public function attendance(int $eventId, string $activity)
    {
        abort_unless(in_array($activity, ['camp', 'capping'], true), 404);

        return RegistrationOrderItems::query()->with(['player', 'category_event.category'])
            ->whereHas('category_event', fn ($q) => $q->where('event_id', $eventId))
            ->whereIn('camp_participation->option', [$activity, 'both'])
            ->where('camp_participation->event_id', $eventId)
            ->whereHas('order', fn ($q) => $q->where('pay_status', 1))
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('category_event_registrations as entry')
                    ->whereColumn('entry.registration_id', 'registration_order_items.registration_id')
                    ->whereColumn('entry.category_event_id', 'registration_order_items.category_event_id')
                    ->where('entry.payment_status_id', 1)->whereNull('entry.deleted_at')->whereNull('entry.withdrawn_at')
                    ->where(fn ($s) => $s->whereNull('entry.status')->orWhereNotIn('entry.status', ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded', 'cancelled']));
            })->orderBy('player_id')->paginate(50, ['*'], $activity.'_page');
    }

    /** A player buys one package in one division, not parallel attendance registrations. */
    public function assertNoOtherCheckout(CategoryEvent $division, int $playerId, int $payerId): void
    {
        if (! $this->choices((int) $division->event_id)) return;
        $items = DB::table('registration_order_items as item')->join('registration_orders as checkout', 'checkout.id', '=', 'item.order_id')
            ->join('category_events as division', 'division.id', '=', 'item.category_event_id')
            ->where('division.event_id', $division->event_id)->where('item.player_id', $playerId)
            ->where(fn ($q) => $q->whereNull('checkout.status')->orWhereNotIn('checkout.status', ['cancelled', 'expired']))
            ->where('checkout.pay_status', 0)
            ->where(fn ($q) => $q->where('checkout.user_id', '!=', $payerId)->orWhere('item.category_event_id', '!=', $division->id))
            ->lockForUpdate()->exists();
        if ($items) throw ValidationException::withMessages(['camp_option' => 'This player already has a checkout in progress. Its payer must complete or cancel it first.']);
        $paid = DB::table('category_event_registrations as entry')->join('category_events as division', 'division.id', '=', 'entry.category_event_id')
            ->join('player_registrations as player', 'player.registration_id', '=', 'entry.registration_id')
            ->where('division.event_id', $division->event_id)->where('player.player_id', $playerId)->where('entry.payment_status_id', 1)
            ->whereNull('entry.deleted_at')->whereNull('entry.withdrawn_at')
            ->where(fn ($q) => $q->whereNull('entry.status')->orWhereNotIn('entry.status', ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded', 'cancelled']))->lockForUpdate()->exists();
        if ($paid) throw ValidationException::withMessages(['camp_option' => 'This player already has an active registration for this event.']);
    }
}
