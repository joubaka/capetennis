<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryEvent;
use App\Models\Draw;
use App\Models\Event;
use App\Models\EventAdmin;
use App\Models\EventNomination;
use App\Models\EventSelectionFinalization;
use App\Models\EventType;
use App\Models\NoProfileTeamPlayer;
use App\Models\Player;
use App\Models\Team;
use App\Models\TeamFixture;
use App\Models\TeamRegion;
use App\Models\TeamSelectionImport;
use App\Models\TeamSelectionInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CavaliersTrialRosterDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_roster_registration_flags_are_division_scoped_and_preserve_merit_order(): void
    {
        [$event, $division] = $this->division();
        [, $otherDivision] = $this->division();
        $this->actingAs($this->administrator($event));
        $players = Player::factory()->count(7)->create();
        $ids = $players->modelKeys();
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $this->putJson($url, ['revision' => null, 'selected' => $ids, 'reserves' => []])->assertOk();
        foreach ([0, 1, 2, 3, 4] as $index) {
            $registration = \App\Models\Registration::create([]);
            $registration->players()->attach($ids[$index]);
            $entry = \App\Models\CategoryEventRegistration::create([
                'category_event_id' => $index === 3 ? $otherDivision->id : $division->id,
                'registration_id' => $registration->id, 'payment_status_id' => 1,
                'status' => $index === 1 ? 'pending_checkout' : ($index === 2 ? 'withdrawn' : 'active'),
                'withdrawn_at' => $index === 2 ? now() : null,
            ]);
            if ($index === 4) $entry->delete();
        }
        $this->pendingCheckout($event, $division, $players[5]);
        $this->getJson($url)->assertOk()->assertJsonPath('selected', $players->map(fn ($p) => ['id' => $p->id, 'name' => $p->full_name])->all())
            ->assertJsonPath('registration_statuses.'.$ids[0], 'registered')
            ->assertJsonPath('registration_statuses.'.$ids[1], 'pending')
            ->assertJsonPath('registration_statuses.'.$ids[2], 'not_registered')
            ->assertJsonPath('registration_statuses.'.$ids[3], 'not_registered')
            ->assertJsonPath('registration_statuses.'.$ids[4], 'not_registered')
            ->assertJsonPath('registration_statuses.'.$ids[5], 'pending')
            ->assertJsonPath('registration_statuses.'.$ids[6], 'not_registered');
    }

    public function test_no_response_is_distinct_reversible_and_kept_by_legacy_saves(): void
    {
        [$event, $division] = $this->division();
        $this->actingAs($this->administrator($event));
        [$player, $remaining] = Player::factory()->count(2)->create()->all();
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$remaining->id], 'reserves' => [], 'no_response' => [$player->id]])
            ->assertOk()->json('revision');
        $this->getJson($url)->assertJsonPath('no_response.0.id', $player->id)->assertJsonPath('declined', []);
        $this->putJson($url, ['revision' => $revision, 'selected' => [$remaining->id], 'reserves' => []])->assertOk();
        $revision = $this->getJson($url)->assertJsonPath('no_response.0.id', $player->id)->json('revision');
        $this->putJson($url, ['revision' => $revision, 'selected' => [$remaining->id, $player->id], 'reserves' => [], 'no_response' => [$player->id]])->assertUnprocessable();
        $this->putJson($url, ['revision' => $revision, 'selected' => [$remaining->id, $player->id], 'reserves' => [], 'no_response' => []])->assertOk();
        $this->getJson($url)->assertJsonPath('no_response', [])->assertJsonPath('declined', []);
        $this->assertDatabaseCount('cavaliers_trial_roster_drafts', 1);
        $this->assertDatabaseCount('event_nominations', 0);
    }

    public function test_no_response_rejects_pending_checkout_and_stale_revision(): void
    {
        [$event, $division] = $this->division();
        $this->actingAs($this->administrator($event));
        $player = Player::factory()->create();
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$player->id], 'reserves' => []])->assertOk()->json('revision');
        $this->putJson($url, ['revision' => null, 'selected' => [], 'reserves' => [], 'no_response' => [$player->id]])->assertConflict();
        $this->pendingCheckout($event, $division, $player);
        $this->putJson($url, ['revision' => $revision, 'selected' => [], 'reserves' => [], 'no_response' => [$player->id]])->assertUnprocessable()->assertJsonValidationErrors('nomination');
        $this->getJson($url)->assertJsonPath('revision', $revision)->assertJsonPath('selected.0.id', $player->id)->assertJsonPath('no_response', []);
    }

    public function test_admin_decline_requires_participation_review_before_saving(): void
    {
        [$event, $division] = $this->division();
        $this->actingAs($this->administrator($event));
        $player = Player::factory()->create();
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$player->id], 'reserves' => []])
            ->assertOk()->json('revision');
        $this->pendingCheckout($event, $division, $player);
        $this->putJson($url, ['revision' => $revision, 'selected' => [], 'reserves' => [], 'declined' => [$player->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('nomination');
        $this->getJson($url)->assertJsonPath('revision', $revision)->assertJsonPath('selected.0.id', $player->id)->assertJsonPath('declined', []);
    }

    public static function refundedReceiptLinks(): array
    {
        return ['registration-linked' => [false], 'canonical-order-linked' => [true]];
    }

    public static function incompleteRefunds(): array
    {
        return ['no refund' => ['not_refunded'], 'pending bank refund' => ['pending']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('incompleteRefunds')]
    public function test_admin_can_decline_a_completed_withdrawal_before_refund_completion_without_financial_writes(string $refundStatus): void
    {
        Mail::fake();
        [$event, $division] = $this->division();
        $actor = $this->administrator($event);
        $this->actingAs($actor);
        $player = Player::factory()->create();
        [$entry, $order, $receipt] = $this->refundedEntry($event, $division, $player, $actor);
        $entry->forceFill(['refund_status' => $refundStatus, 'refund_method' => $refundStatus === 'pending' ? 'bank' : null,
            'refunded_at' => null, 'refund_gross' => 100, 'refund_fee' => 10, 'refund_net' => 90])->saveQuietly();
        \App\Models\WalletTransaction::where('source_type', 'admin_full_refund')->where('source_id', $entry->id)->delete();
        $nomination = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id]);
        $remaining = Player::factory()->create();
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$player->id, $remaining->id], 'reserves' => []])->assertOk()->json('revision');
        $history = [$entry->fresh()->getRawOriginal(), $order->fresh()->getRawOriginal(), $receipt->fresh()->getRawOriginal()];
        $counts = [\App\Models\WalletTransaction::count(), \App\Models\Transaction::count(), \App\Models\RegistrationOrder::count()];
        $this->putJson($url, ['revision' => $revision, 'selected' => [$remaining->id], 'reserves' => [], 'declined' => [$player->id]])->assertOk();
        $state = $this->getJson($url)->assertJsonPath('declined.0.id', $player->id)->json();
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]), ['publish' => true,
            'revision' => $state['revision'], 'fingerprint' => $state['publication']['fingerprint']])->assertOk();
        $this->assertDatabaseMissing('event_nominations', ['id' => $nomination->id]);
        $this->assertSame($history, [$entry->fresh()->getRawOriginal(), $order->fresh()->getRawOriginal(), $receipt->fresh()->getRawOriginal()]);
        $this->assertSame($counts, [\App\Models\WalletTransaction::count(), \App\Models\Transaction::count(), \App\Models\RegistrationOrder::count()]);
        try {
            app(\App\Services\CavaliersNominationDecline::class)->assertNoParticipation($division, $player->id);
            $this->fail('Public/no-response guard must retain payment protection.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertTrue(true);
        }
        Mail::assertNothingSent();
    }

    public static function competingWithdrawalCheckouts(): array
    {
        return ['normal withdrawal' => [false], 'competing checkout needs review' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('competingWithdrawalCheckouts')]
    public function test_canonical_self_withdrawal_declines_only_exact_nominee_and_invalidates_stale_roster_without_promotion(bool $competingCheckout): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Domain\Entries\Events\EntryWithdrawn::class]);
        [$event, $division] = $this->division();
        $event->update(['start_date' => now()->addMonth()]);
        $actor = $this->administrator($event);
        $this->actingAs($actor);
        $payer = User::factory()->create();
        [$player, $remaining, $reserve] = Player::factory()->count(3)->create()->all();
        [$entry, $order, $receipt] = $this->refundedEntry($event, $division, $player, $payer);
        $entry->forceFill(['status' => 'active', 'withdrawn_at' => null, 'refunded_at' => null, 'refund_status' => 'not_refunded'])->saveQuietly();
        \App\Models\WalletTransaction::where('source_type', 'admin_full_refund')->where('source_id', $entry->id)->delete();
        $nomination = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id]);
        $otherNomination = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $remaining->id]);
        [, $otherDivision] = $this->division($event);
        $unrelated = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $otherDivision->id, 'player_id' => $player->id]);
        [$otherEvent, $foreignDivision] = $this->division();
        $foreign = EventNomination::create(['event_id' => $otherEvent->id, 'category_event_id' => $foreignDivision->id, 'player_id' => $player->id]);
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $payload = ['revision' => null, 'selected' => [$player->id, $remaining->id], 'reserves' => [$reserve->id], 'declined' => []];
        $revision = $this->putJson($url, $payload)->assertOk()->json('revision');
        $history = [$order->fresh()->getRawOriginal(), $receipt->fresh()->getRawOriginal()];
        if ($competingCheckout) $this->pendingCheckout($event, $division, $player);
        app(\App\Domain\Entries\Services\EntryService::class)->withdrawEntry($entry->fresh(), $payer);
        $this->assertSame('withdrawn', $entry->fresh()->status);
        if ($competingCheckout) {
            $this->getJson($url)->assertJsonPath('revision', $revision)->assertJsonPath('selected.0.id', $player->id)->assertJsonPath('declined', []);
            $this->assertDatabaseHas('event_nominations', ['id' => $nomination->id]);
            $this->assertSame($history, [$order->fresh()->getRawOriginal(), $receipt->fresh()->getRawOriginal()]);
            return;
        }
        $state = $this->getJson($url)->assertJsonPath('selected.0.id', $remaining->id)->assertJsonCount(1, 'selected')
            ->assertJsonPath('reserves.0.id', $reserve->id)->assertJsonPath('declined.0.id', $player->id)->json();
        $this->assertNotSame($revision, $state['revision']);
        $this->putJson($url, array_replace($payload, ['revision' => $revision]))->assertConflict();
        $this->assertDatabaseMissing('event_nominations', ['id' => $nomination->id]);
        $this->assertDatabaseHas('event_nominations', ['id' => $otherNomination->id]);
        $this->assertDatabaseHas('event_nominations', ['id' => $unrelated->id]);
        $this->assertDatabaseHas('event_nominations', ['id' => $foreign->id]);
        $this->assertSame($history, [$order->fresh()->getRawOriginal(), $receipt->fresh()->getRawOriginal()]);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $auditCount = \Illuminate\Support\Facades\DB::table('activity_log')->where('description', 'Cavaliers withdrawn nomination declined')->count();
        $this->assertDatabaseHas('activity_log', ['description' => 'Cavaliers withdrawn nomination declined', 'causer_id' => $payer->id]);
        \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\CavaliersNominationWithdrawal::class)->synchronize($entry->fresh(), $actor));
        $this->assertSame($auditCount, \Illuminate\Support\Facades\DB::table('activity_log')->where('description', 'Cavaliers withdrawn nomination declined')->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refundedReceiptLinks')]
    public function test_admin_can_decline_and_publish_a_completed_refunded_withdrawal_without_changing_financial_history(bool $orderLinkedReceipt): void
    {
        Mail::fake();
        [$event, $division] = $this->division();
        $actor = $this->administrator($event);
        $this->actingAs($actor);
        $player = Player::factory()->create();
        [$entry, $order, $receipt] = $this->refundedEntry($event, $division, $player, $actor);
        if ($orderLinkedReceipt) $receipt->forceFill(['registration_id' => null])->saveQuietly();
        $nomination = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id]);
        $history = [$entry->fresh()->getRawOriginal(), $order->fresh()->getRawOriginal(), $receipt->fresh()->getRawOriginal()];
        $ledger = \App\Models\WalletTransaction::all()->map->getRawOriginal()->all();
        $remaining = Player::factory()->create();
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$player->id], 'reserves' => []])->assertOk()->json('revision');
        $payload = ['revision' => $revision, 'selected' => [$remaining->id], 'reserves' => [], 'declined' => [$player->id]];
        // The exception does not change the public or no-response checks.
        try {
            app(\App\Services\CavaliersNominationDecline::class)->assertNoParticipation($division, $player->id);
            $this->fail('Public decline must still reject financial history.');
        } catch (\Illuminate\Validation\ValidationException) {}
        $this->putJson($url, ['revision' => $revision, 'selected' => [], 'reserves' => [], 'no_response' => [$player->id]])->assertUnprocessable();
        $this->putJson($url, $payload)->assertOk();
        $this->putJson($url, $payload)->assertConflict();
        $state = $this->getJson($url)->assertJsonPath('declined.0.id', $player->id)->json();
        if ($orderLinkedReceipt) {
            // Exercise the mismatch across a clock tick without changing fixture history.
            $this->travel(5)->seconds();
            $receipt::withoutTimestamps(fn () => $receipt->forceFill(['custom_int4' => $actor->id + 1000])->saveQuietly());
            $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]), ['publish' => true,
                'revision' => $state['revision'], 'fingerprint' => $state['publication']['fingerprint']])
                ->assertUnprocessable()->assertJsonValidationErrors('nomination');
            $this->assertDatabaseHas('event_nominations', ['id' => $nomination->id]);
            $receipt::withoutTimestamps(fn () => $receipt->forceFill(['custom_int4' => $actor->id])->saveQuietly());
        }
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]), ['publish' => true,
            'revision' => $state['revision'], 'fingerprint' => $state['publication']['fingerprint']])->assertOk();
        $this->assertDatabaseMissing('event_nominations', ['id' => $nomination->id]);
        $this->assertSame($history, [$entry->fresh()->getRawOriginal(), $order->fresh()->getRawOriginal(), $receipt->fresh()->getRawOriginal()]);
        $this->assertSame($ledger, \App\Models\WalletTransaction::all()->map->getRawOriginal()->all());
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('category_event_registrations', 1);
        $this->assertDatabaseCount('registration_orders', 1);
        $this->assertDatabaseCount('transactions_pf', 1);
        [$foreignEvent, $foreignDivision] = $this->division();
        $this->actingAs($this->administrator($foreignEvent))->putJson($url, $payload)->assertForbidden();
        $this->actingAs($actor)->putJson(route('backend.cavaliers-roster.update', [$event, $foreignDivision]), $payload)->assertNotFound();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_order_linked_refunded_decline_rejects_mismatched_or_ambiguous_receipts_without_saving(): void
    {
        Mail::fake();
        [$event, $division] = $this->division();
        $actor = $this->administrator($event);
        $this->actingAs($actor);
        [$player, $remaining] = Player::factory()->count(2)->create()->all();
        [$entry, $order, $receipt] = $this->refundedEntry($event, $division, $player, $actor);
        $receipt->forceFill(['registration_id' => null])->saveQuietly();
        $original = $receipt->fresh()->getRawOriginal();
        $financialHistory = [$entry->fresh()->getRawOriginal(), $order->fresh()->getRawOriginal(),
            \App\Models\WalletTransaction::all()->map->getRawOriginal()->all()];
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$player->id], 'reserves' => []])->assertOk()->json('revision');
        $payload = ['revision' => $revision, 'selected' => [$remaining->id], 'reserves' => [], 'declined' => [$player->id]];
        foreach ([['registration_id' => $entry->registration_id + 1000], ['registration_id' => 0],
            ['custom_int5' => null], ['custom_int5' => $order->id + 1000],
            ['custom_int4' => null], ['custom_int4' => $actor->id + 1000],
            ['custom_int3' => $event->id + 1000], ['custom_int1' => $division->id + 1000], ['custom_int2' => $remaining->id],
            ['custom_str5' => 'TeamSelection'], ['event_id' => $event->id + 1000],
            ['category_event_id' => $division->id + 1000], ['player_id' => $remaining->id], ['amount_gross' => 99.99]] as $change) {
            $receipt->forceFill($change)->saveQuietly();
            $this->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('nomination');
            $this->getJson($url)->assertJsonPath('revision', $revision)->assertJsonPath('selected.0.id', $player->id)->assertJsonPath('declined', []);
            $receipt::withoutTimestamps(fn () => $receipt->forceFill($original)->saveQuietly());
        }
        // A provider ID is unique in the current schema; an additional receipt
        // with another provider ID must still block this exact player/order.
        $extraReceipt = $receipt->replicate()->forceFill(['pf_payment_id' => 'another-fictional-receipt']);
        $extraReceipt->saveQuietly();
        $this->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('nomination');
        $extraReceipt->delete();
        $this->assertSame($original, $receipt->fresh()->getRawOriginal());
        $this->assertSame($financialHistory, [$entry->fresh()->getRawOriginal(), $order->fresh()->getRawOriginal(),
            \App\Models\WalletTransaction::all()->map->getRawOriginal()->all()]);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('category_event_registrations', 1);
        $this->assertDatabaseCount('registration_orders', 1);
        $this->assertDatabaseCount('transactions_pf', 1);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_refunded_decline_still_blocks_active_pending_inconsistent_and_replacement_participation(): void
    {
        [$event, $division] = $this->division();
        $actor = $this->administrator($event);
        $this->actingAs($actor);
        $player = Player::factory()->create();
        [$entry, $order] = $this->refundedEntry($event, $division, $player, $actor, 10);
        $remaining = Player::factory()->create();
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$player->id], 'reserves' => []])->assertOk()->json('revision');
        $payload = ['revision' => $revision, 'selected' => [$remaining->id], 'reserves' => [], 'declined' => [$player->id]];
        foreach ([['status' => 'active'], ['refund_status' => 'pending'], ['refund_net' => 99], ['withdrawn_at' => null]] as $change) {
            $original = $entry->getRawOriginal();
            $entry->forceFill($change)->saveQuietly();
            $this->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('nomination');
            $entry->forceFill($original)->saveQuietly();
        }
        $credit = \App\Models\WalletTransaction::where('source_type', 'admin_full_refund')->firstOrFail();
        $credit->forceFill(['amount' => 1])->saveQuietly();
        $this->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('nomination');
        $credit->forceFill(['amount' => $entry->refund_net])->saveQuietly();
        $item = $order->items()->firstOrFail();
        $item->forceFill(['player_id' => $remaining->id])->saveQuietly();
        $this->putJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('nomination');
        $item->forceFill(['player_id' => $player->id])->saveQuietly();
        $this->putJson($url, $payload)->assertOk();
        $state = $this->getJson($url)->json();
        $this->pendingCheckout($event, $division, $player);
        EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id]);
        $state = $this->getJson($url)->json();
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]), ['publish' => true,
            'revision' => $state['revision'], 'fingerprint' => $state['publication']['fingerprint']])->assertUnprocessable()->assertJsonValidationErrors('nomination');
        $this->assertDatabaseCount('event_nominations', 1);
        $this->assertDatabaseCount('registration_orders', 2);
    }

    private function refundedEntry(Event $event, CategoryEvent $division, Player $player, User $payer, float $fee = 0): array
    {
        $registration = \App\Models\Registration::create([]);
        $registration->players()->attach($player);
        $order = \App\Models\RegistrationOrder::create(['user_id' => $payer->id, 'total_fee' => 100,
            'wallet_reserved' => 0, 'payfast_amount_due' => 100, 'wallet_debited' => false,
            'payfast_paid' => true, 'payfast_pf_payment_id' => 'fictional-refunded-payment', 'pay_status' => true, 'status' => 'completed']);
        (new \App\Models\RegistrationOrderItems())->forceFill(['order_id' => $order->id,
            'registration_id' => $registration->id, 'category_event_id' => $division->id,
            'player_id' => $player->id, 'user_id' => $payer->id, 'item_price' => 100])->save();
        $entry = \App\Models\CategoryEventRegistration::create(['category_event_id' => $division->id,
            'registration_id' => $registration->id, 'user_id' => $payer->id, 'payment_status_id' => 1,
            'payment_method' => 'payfast', 'pf_transaction_id' => $order->payfast_pf_payment_id,
            'status' => 'withdrawn', 'withdrawn_at' => now()]);
        $receipt = new \App\Models\Transaction();
        $receipt->forceFill(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id,
            'registration_id' => $registration->id, 'custom_int1' => $division->id, 'custom_int2' => $player->id,
            'custom_int3' => $event->id, 'custom_int4' => $payer->id, 'custom_int5' => $order->id, 'pf_payment_id' => $order->payfast_pf_payment_id,
            'amount_gross' => 100])->save();
        $wallet = $payer->wallet ?? $payer->wallet()->create([]);
        $entry = app(\App\Domain\Refunds\Services\RefundExecutionService::class)->executeWalletRefund(
            $entry, $wallet, 100 - $fee, 'admin_full_refund', $entry->id, [],
            ['refund_method' => 'wallet', 'refund_gross' => 100, 'refund_fee' => $fee, 'refund_net' => 100 - $fee]
        );
        return [$entry, $order, $receipt];
    }

    public function test_publication_rechecks_participation_after_no_response_was_saved(): void
    {
        [$event, $division] = $this->division();
        $this->actingAs($this->administrator($event));
        [$player, $remaining] = Player::factory()->count(2)->create()->all();
        $nomination = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id]);
        $division->update(['nominations_published' => true]);
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$remaining->id], 'reserves' => [], 'no_response' => [$player->id]])->assertOk()->json('revision');
        $fingerprint = $this->getJson($url)->json('publication.fingerprint');
        $this->pendingCheckout($event, $division, $player);
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]), ['publish' => true, 'revision' => $revision, 'fingerprint' => $fingerprint])->assertUnprocessable();
        $this->assertDatabaseHas('event_nominations', ['id' => $nomination->id]);
        $this->getJson($url)->assertJsonPath('no_response.0.id', $player->id)->assertJsonPath('declined', []);
    }

    public function test_publication_rechecks_participation_after_decline_was_saved(): void
    {
        [$event, $division] = $this->division();
        $this->actingAs($this->administrator($event));
        [$player, $remaining] = Player::factory()->count(2)->create()->all();
        $nomination = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id]);
        $division->update(['nominations_published' => true]);
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $revision = $this->putJson($url, ['revision' => null, 'selected' => [$remaining->id], 'reserves' => [], 'declined' => [$player->id]])
            ->assertOk()->json('revision');
        $fingerprint = $this->getJson($url)->json('publication.fingerprint');
        $this->pendingCheckout($event, $division, $player);
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]),
            ['publish' => true, 'revision' => $revision, 'fingerprint' => $fingerprint])
            ->assertUnprocessable()->assertJsonValidationErrors('nomination');
        $this->assertDatabaseHas('event_nominations', ['id' => $nomination->id, 'player_id' => $player->id]);
        $this->assertDatabaseCount('event_nominations', 1);
        $this->assertDatabaseHas('registration_orders', ['status' => 'pending', 'pay_status' => false]);
    }

    private function pendingCheckout(Event $event, CategoryEvent $division, Player $player): void
    {
        $payer = $this->administrator($event);
        $registration = \App\Models\Registration::create([]);
        $registration->players()->attach($player);
        $order = \App\Models\RegistrationOrder::create(['user_id' => $payer->id, 'total_fee' => 100,
            'wallet_reserved' => 0, 'payfast_amount_due' => 100, 'wallet_debited' => false,
            'payfast_paid' => false, 'pay_status' => false, 'status' => 'pending']);
        (new \App\Models\RegistrationOrderItems())->forceFill(['order_id' => $order->id,
            'registration_id' => $registration->id, 'category_event_id' => $division->id,
            'player_id' => $player->id, 'user_id' => $payer->id, 'item_price' => 100])->save();
    }

    public function test_only_event_252_under_13_girls_can_save_and_publish_33_selected_players(): void
    {
        Mail::fake();
        Queue::fake();
        [$event, $division] = $this->division(Event::factory()->create(['id' => 252, 'eventType' => 5]), 'U13 Girls');
        $division->id = 2157;
        $division->save();
        $otherDivision = $this->division($event, 'U13 Boys')[1];
        [$otherEvent, $foreignDivision] = $this->division(null, 'U13 Girls');
        $this->actingAs($this->administrator($event));
        $ids = Player::factory()->count(34)->create()->modelKeys();
        $payload = ['revision' => null, 'selected' => array_slice($ids, 0, 33), 'reserves' => []];
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $this->putJson(route('backend.cavaliers-roster.update', [$event, $otherDivision]), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('selected');
        $this->putJson(route('backend.cavaliers-roster.update', [$event, $foreignDivision]), $payload)->assertNotFound();
        $this->assertSame(32, \App\Http\Controllers\Backend\CavaliersTrialRosterController::selectedLimit($foreignDivision));
        $this->assertSame(32, \App\Http\Controllers\Backend\CavaliersTrialRosterController::selectedLimit(
            new CategoryEvent(['id' => 2157, 'event_id' => $otherEvent->id])
        ));
        $this->putJson($url, [...$payload, 'selected' => $ids])->assertUnprocessable()->assertJsonValidationErrors('selected');
        $revision = $this->putJson($url, $payload)->assertOk()->json('revision');
        $this->getJson($url)->assertJsonCount(33, 'selected')->assertJsonPath('selected.32.id', $ids[32]);
        $publication = $this->getJson($url)->json('publication');
        $publish = ['publish' => true, 'revision' => $revision, 'fingerprint' => $publication['fingerprint']];
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]), $publish)
            ->assertOk()->assertJsonCount(33, 'players')->assertJsonPath('players.32.id', $ids[32]);
        $this->assertDatabaseHas('event_nominations', [
            'event_id' => 252, 'category_event_id' => 2157, 'player_id' => $ids[32], 'roster_position' => 33,
        ]);
        $this->assertDatabaseCount('event_nominations', 33);
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]), $publish)->assertConflict();
        $this->assertDatabaseCount('event_nominations', 33);
        // Revalidate at publication, even if a draft was written outside the editor.
        \Illuminate\Support\Facades\DB::table('cavaliers_trial_roster_drafts')
            ->where('category_event_id', 2157)->update(['selected' => json_encode($ids)]);
        $publish['fingerprint'] = $this->getJson($url)->json('publication.fingerprint');
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $division]), $publish)->assertUnprocessable();
        $this->assertDatabaseCount('event_nominations', 33);
        $event->load('eventCategories.category');
        $html = view('backend.nominations.cavaliers-roster', compact('event'))->render();
        $this->assertStringContainsString('data-selected-limit="33"', $html);
        $this->assertStringContainsString('data-selected-limit="32"', $html);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_roster_edits_persist_in_order_without_touching_public_nominations_or_entries(): void
    {
        Mail::fake();
        Queue::fake();
        [$event, $division] = $this->division();
        $otherDivision = $this->division($event)[1];
        $this->actingAs($this->administrator($event));
        [$first, $second, $reserve, $legacy] = Player::factory()->count(4)->create()->all();
        EventNomination::create([
            'event_id' => $event->id,
            'category_event_id' => $division->id,
            'player_id' => $legacy->id,
        ]);
        $division->update(['nominations_published' => true]);

        $url = route('backend.cavaliers-roster.show', [$event, $division]);
        $this->getJson($url)->assertJsonPath('revision', null)->assertJsonPath('selected', [])->assertJsonPath('reserves', [])->assertJsonPath('declined', []);
        $saved = $this->putJson($url, [
            'revision' => null,
            'selected' => [$first->id, $second->id],
            'reserves' => [$reserve->id],
        ])->assertOk();
        $this->getJson($url)->assertJsonPath('selected.0.id', $first->id)
            ->assertJsonPath('selected.1.id', $second->id)->assertJsonPath('reserves.0.id', $reserve->id);
        $this->putJson($url, [
            'revision' => $saved->json('revision'),
            'selected' => [$reserve->id, $second->id],
            'reserves' => [$first->id],
        ])->assertOk();
        $this->getJson($url)->assertJsonPath('selected.0.id', $reserve->id)->assertJsonPath('reserves.0.id', $first->id);
        $this->getJson(route('backend.cavaliers-roster.show', [$event, $otherDivision]))
            ->assertJsonPath('revision', null)->assertJsonPath('selected', [])->assertJsonPath('reserves', [])->assertJsonPath('declined', []);

        $this->assertDatabaseCount('event_nominations', 1);
        $this->assertDatabaseHas('event_nominations', ['player_id' => $legacy->id, 'category_event_id' => $division->id]);
        $this->assertTrue((bool) $division->fresh()->nominations_published);
        $this->assertDatabaseCount('category_event_registrations', 0);
        $this->assertDatabaseCount('registration_orders', 0);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_saved_roster_publishes_reviewed_changes_and_unpublishes_without_losing_nominees(): void
    {
        Mail::fake();
        Queue::fake();
        [$event, $division] = $this->division();
        [$otherEvent, $otherDivision] = $this->division();
        [$first, $second, $reserve, $legacy] = Player::factory()->count(4)->create()->all();
        $this->actingAs($this->administrator($event));
        $draftUrl = route('backend.cavaliers-roster.show', [$event, $division]);
        $url = route('backend.cavaliers-roster.nominations', [$event, $division]);
        $page = route('events.show', $event);
        $legacyNomination = EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $legacy->id]);
        $division->update(['nominations_published' => true]);

        $revision = $this->putJson($draftUrl, [
            'revision' => null, 'selected' => [$second->id, $first->id], 'reserves' => [$reserve->id],
            'declined' => [$legacy->id],
        ])->assertOk()->json('revision');
        $publication = $this->getJson($draftUrl)->assertJsonPath('declined.0.id', $legacy->id)
            ->assertJsonPath('publication.players.0.id', $legacy->id)->json('publication');
        $this->get($page)->assertOk()->assertSee($legacy->full_name)->assertDontSee($first->full_name);

        $publish = ['revision' => $revision, 'publish' => true, 'fingerprint' => $publication['fingerprint']];
        $this->postJson(route('backend.cavaliers-roster.nominations', [$event, $otherDivision]), $publish)->assertNotFound();
        $this->postJson(route('backend.cavaliers-roster.nominations', [$otherEvent, $otherDivision]), $publish)->assertForbidden();
        $this->postJson($url, array_replace($publish, ['fingerprint' => str_repeat('a', 64)]))->assertConflict();
        $this->assertModelExists($legacyNomination);

        $published = $this->postJson($url, $publish)->assertOk()->assertJsonPath('published', true)->json();
        $this->assertSame([$second->id, $first->id], array_column($published['players'], 'id'));
        $publicNames = collect([$first, $second])->sortBy(fn ($player) => mb_strtolower($player->name).' '.mb_strtolower($player->surname))->map->full_name->all();
        $this->get($page)->assertOk()->assertSeeInOrder($publicNames)
            ->assertDontSee($reserve->full_name)->assertDontSee($legacy->full_name);
        $this->postJson($url, $publish)->assertConflict();
        $unpublished = $this->postJson($url, ['publish' => false, 'fingerprint' => $published['fingerprint']])
            ->assertOk()->assertJsonPath('published', false)->json();
        $this->assertSame($published['players'], $unpublished['players']);
        $this->get($page)->assertOk()->assertDontSee($first->full_name);
        $this->getJson($draftUrl)->assertJsonPath('revision', $revision)->assertJsonPath('declined.0.id', $legacy->id);
        $this->assertDatabaseCount('event_nominations', 2);
        $this->assertDatabaseCount('category_event_registrations', 0);
        $foreign = EventNomination::create(['event_id' => $otherEvent->id, 'category_event_id' => $division->id, 'player_id' => $reserve->id]);
        $review = $this->getJson($draftUrl)->assertOk()->assertJsonCount(2, 'publication.players')->json('publication');
        $this->postJson($url, array_replace($publish, ['fingerprint' => $review['fingerprint']]))->assertUnprocessable();
        $this->assertModelExists($foreign);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_direct_transfer_payloads_preserve_order_declines_and_publication_and_reject_stale_or_ineligible_additions(): void
    {
        Mail::fake();
        Queue::fake();
        [$event, $division] = $this->division(Event::factory()->create(['id' => 252, 'eventType' => 5, 'name' => 'Fictional Trials']), 'U11 Girls');
        $this->division($event, 'U12 Boys');
        $this->actingAs($this->administrator($event));
        [$first, $second, $reserve, $declined, $addition, $final, $ineligible] = Player::factory()->count(7)->create()->all();
        EventNomination::create(['event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $first->id]);
        $division->update(['nominations_published' => true]);
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $payload = ['revision' => null, 'selected' => [$first->id, $second->id], 'reserves' => [$reserve->id], 'declined' => [$declined->id]];
        $payload['revision'] = $this->putJson($url, $payload)->assertOk()->json('revision');
        foreach ([
            [[$first->id], [$reserve->id, $second->id]],
            [[$first->id, $addition->id], [$reserve->id, $second->id]],
            [[$addition->id], [$reserve->id, $second->id]],
            [[$addition->id, $reserve->id], [$second->id]],
            // A direct add saves the current manually reordered draft in the same write.
            [[$reserve->id, $addition->id, $final->id], [$second->id]],
        ] as [$selected, $reserves]) {
            $payload = [...$payload, 'selected' => $selected, 'reserves' => $reserves];
            $previousRevision = $payload['revision'];
            $payload['revision'] = $this->putJson($url, $payload)->assertOk()->json('revision');
            $this->getJson($url)->assertJsonPath('selected', array_map(fn ($id) => ['id' => $id, 'name' => Player::find($id)->full_name], $selected))
                ->assertJsonPath('reserves', array_map(fn ($id) => ['id' => $id, 'name' => Player::find($id)->full_name], $reserves))
                ->assertJsonPath('declined.0.id', $declined->id);
            $this->putJson($url, [...$payload, 'revision' => $previousRevision])->assertConflict();
        }
        $this->mock(\App\Services\PlayerEligibilityService::class)->shouldReceive('assertEligible')->once()
            ->with($ineligible->id, \Mockery::type(Event::class))->andThrow(new \RuntimeException('Ineligible player'));
        $this->putJson($url, [...$payload, 'selected' => [...$payload['selected'], $ineligible->id]])->assertUnprocessable();
        $this->getJson($url)->assertJsonPath('revision', $payload['revision'])->assertJsonCount(3, 'selected')->assertJsonCount(1, 'reserves');
        $this->assertDatabaseCount('cavaliers_trial_roster_drafts', 1);
        $this->assertDatabaseCount('event_nominations', 1);
        $this->assertDatabaseHas('event_nominations', ['event_id' => $event->id, 'player_id' => $first->id]);
        $this->assertTrue((bool) $division->fresh()->nominations_published);
        $this->assertDatabaseCount('registration_orders', 0);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        if ($output = getenv('CT_ROSTER_TRANSFER_QA_OUTPUT')) {
            if (! is_dir($output)) mkdir($output, 0777, true);
            $event->load('eventCategories.category');
            file_put_contents($output.'/roster.html', view('backend.nominations.cavaliers-roster', compact('event'))->render());
        }
    }

    public function test_public_cavaliers_nominees_are_first_name_alphabetical_without_changing_private_or_stored_merit_order(): void
    {
        [$event, $division] = $this->division();
        [$foreignEvent] = $this->division();
        $hiddenDivision = $this->division($event, 'U12 Boys')[1];
        $actor = $this->administrator($event);
        $players = collect([
            ['name' => 'Zoe', 'surname' => 'Alpha'], ['name' => 'Adam', 'surname' => 'Zebra'],
            ['name' => 'Alex', 'surname' => 'Brown'], ['name' => 'Alex', 'surname' => 'Able'],
            ['name' => 'alex', 'surname' => 'able'], ['name' => 'Private', 'surname' => 'Reserve'],
        ])->map(fn ($name) => Player::factory()->create($name));
        foreach ($players->take(5) as $index => $player) EventNomination::forceCreate([
            'event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id, 'roster_position' => $index + 1,
        ]);
        EventNomination::forceCreate(['event_id' => $event->id, 'category_event_id' => $division->id, 'nominee_name' => 'Aaron', 'nominee_surname' => 'Profileless', 'roster_position' => 6]);
        EventNomination::forceCreate(['event_id' => $foreignEvent->id, 'category_event_id' => $division->id, 'nominee_name' => 'AAA', 'nominee_surname' => 'Foreign']);
        EventNomination::forceCreate(['event_id' => $event->id, 'category_event_id' => $hiddenDivision->id, 'nominee_name' => 'AAA', 'nominee_surname' => 'Hidden']);
        $division->update(['nominations_published' => true]);
        $hiddenDivision->update(['nominations_published' => false]);
        $this->actingAs($actor);
        $url = route('backend.cavaliers-roster.show', [$event, $division]);
        $privateOrder = [$players[0]->id, $players[2]->id, $players[1]->id, $players[4]->id, $players[3]->id];
        $this->putJson($url, ['revision' => null, 'selected' => $privateOrder, 'reserves' => [$players[5]->id]])->assertOk();
        $privateBefore = $this->getJson($url)->assertOk()->json();
        $storedBefore = EventNomination::orderBy('id')->get()->map->getAttributes()->all();
        auth()->logout();
        $page = $this->get(route('events.show', $event))->assertOk()->assertSee('Each group is alphabetical by first name.')
            ->assertSeeInOrder(['Aaron Profileless', 'Adam Zebra', 'Alex Able', 'alex able', 'Alex Brown', 'Zoe Alpha'])
            ->assertDontSee('Private Reserve')->assertDontSee('AAA Foreign')->assertDontSee('AAA Hidden')
            ->assertDontSee('roster_position', false)->assertDontSee('data-roster-position', false);
        $this->assertSame($storedBefore, EventNomination::orderBy('id')->get()->map->getAttributes()->all());
        $this->actingAs($actor)->getJson($url)->assertOk()->assertExactJson($privateBefore);
        $this->assertSame($privateOrder, array_column($privateBefore['selected'], 'id'));
        $this->assertStringContainsString('<ul class="list-group list-group-flush">', $page->getContent());
    }

    public function test_rejects_duplicates_over_capacity_missing_players_and_stale_revisions(): void
    {
        [$event, $division] = $this->division();
        $this->actingAs($this->administrator($event));
        $ids = Player::factory()->count(38)->create()->modelKeys();
        $url = route('backend.cavaliers-roster.update', [$event, $division]);
        $empty = ['revision' => null, 'selected' => [], 'reserves' => []];
        $this->putJson($url, array_replace($empty, ['selected' => array_slice($ids, 0, 33)]))
            ->assertUnprocessable()->assertJsonValidationErrors('selected');
        $this->putJson($url, array_replace($empty, ['reserves' => array_slice($ids, 0, 6)]))
            ->assertUnprocessable()->assertJsonValidationErrors('reserves');
        $this->putJson($url, array_replace($empty, ['selected' => [$ids[0]], 'reserves' => [$ids[0]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('selected');
        $this->putJson($url, array_replace($empty, ['selected' => [max($ids) + 1]]))
            ->assertUnprocessable()->assertJsonValidationErrors('selected');
        $this->assertDatabaseCount('cavaliers_trial_roster_drafts', 0);

        $full = $this->putJson($url, [
            'revision' => null,
            'selected' => array_slice($ids, 0, 32),
            'reserves' => array_slice($ids, 32, 5),
        ])->assertOk();
        $this->putJson($url, $empty)->assertConflict();
        $this->putJson($url, array_replace($empty, ['revision' => $full->json('revision')]))->assertOk();
        $this->putJson($url, array_replace($empty, ['revision' => $full->json('revision'), 'selected' => [$ids[0]]]))
            ->assertConflict();
        $this->getJson($url)->assertJsonPath('selected', [])->assertJsonPath('reserves', []);
    }

    public function test_private_routes_require_event_authority_and_scope_search_to_names(): void
    {
        [$event, $division] = $this->division();
        [$foreignEvent, $foreignDivision] = $this->division();
        [$otherType, $otherDivision] = $this->division(Event::factory()->create(['eventType' => 1]));
        $player = Player::factory()->create(['name' => 'Synthetic', 'surname' => 'Cavalier']);
        $url = route('backend.cavaliers-roster.show', [$event, $division]);
        $search = route('backend.cavaliers-roster.players', [$event, $division, 'q' => 'cavalier SYN']);
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->administrator($foreignEvent))->getJson($url)->assertForbidden();
        $this->getJson($search)->assertForbidden();
        $this->putJson($url, ['revision' => null, 'selected' => [], 'reserves' => []])->assertForbidden();
        $this->actingAs($this->administrator($event));
        $this->getJson(route('backend.cavaliers-roster.show', [$event, $foreignDivision]))->assertNotFound();
        $this->getJson(route('backend.cavaliers-roster.show', [$otherType, $otherDivision]))->assertNotFound();
        $this->getJson($search)->assertOk()->assertExactJson([['id' => $player->id, 'name' => $player->full_name]]);
        $this->assertDatabaseCount('cavaliers_trial_roster_drafts', 0);
    }

    public function test_candidate_setup_is_private_per_division_and_separates_regions_from_result_exclusions(): void
    {
        [$event, $division] = $this->division(Event::factory()->create(['id' => 252, 'eventType' => 5]), 'U11 Girls');
        $event->team_result_settings = ['team_size' => 9];
        $event->save();
        $otherDivision = $this->division($event)[1];
        $teamType = EventType::forceCreate(['id' => 242, 'name' => 'Team trial source', 'type' => EventType::TEAM]);
        $source = Event::factory()->create(['id' => 242, 'name' => 'Inter-Districts Tournament Primary Schools 2026', 'eventType' => $teamType->id]);
        $sourceDivision = $this->division($source)[1];
        [$first, $second, $losing, $reserve, $drakenstein, $eden, $unpublished] = Player::factory()->count(7)->create()->all();
        $cavaliersTeam = $this->candidateTeam($sourceDivision, 'Cavaliers Platteland 2026', [1 => $first, 2 => $second, 5 => $losing, 11 => $reserve]);
        $drakensteinTeam = $this->candidateTeam($sourceDivision, 'Drakenstein 2026', [1 => $drakenstein]);
        $edenTeam = $this->candidateTeam($sourceDivision, 'Eden 2026', [1 => $eden]);
        $unpublishedTeam = $this->candidateTeam($sourceDivision, 'Winelands 2026', [1 => $unpublished], published: false);
        $draw = Draw::factory()->create([
            'event_id' => $source->id, 'category_event_id' => $sourceDivision->id, 'published' => true,
        ]);
        $this->candidateMatch($draw, $cavaliersTeam, $drakensteinTeam, $first, $drakenstein, 6, 2);
        $this->candidateMatch($draw, $cavaliersTeam, $drakensteinTeam, $losing, $drakenstein, 2, 6);
        $this->candidateMatch($draw, $cavaliersTeam, $edenTeam, $second, $eden, 2, 6);

        $setup = route('backend.cavaliers-roster.setup', [$event, $division]);
        $review = route('backend.cavaliers-roster.candidates', [$event, $division]);
        $cavaliers = (int) $cavaliersTeam->region_id;
        $drak = (int) $drakensteinTeam->region_id;
        $edenId = (int) $edenTeam->region_id;
        $winelands = (int) $unpublishedTeam->region_id;
        $defaults = ['region_ids' => [$cavaliers, $drak, $winelands], 'excluded_result_region_ids' => [$edenId]];
        $custom = ['region_ids' => [$cavaliers, $edenId], 'excluded_result_region_ids' => [$cavaliers]];

        $this->actingAs($this->administrator($source))->getJson($review)->assertForbidden();
        $this->putJson($setup, $custom)->assertForbidden();
        $actor = $this->administrator($event);
        $this->actingAs($actor)->getJson(route('backend.cavaliers-roster.candidates', [$event, $sourceDivision]))->assertNotFound();
        $this->getJson($setup)->assertOk()
            ->assertJsonPath('region_ids', $defaults['region_ids'])
            ->assertJsonPath('excluded_result_region_ids', $defaults['excluded_result_region_ids']);
        $this->putJson($setup, ['region_ids' => [99999], 'excluded_result_region_ids' => []])->assertUnprocessable();
        $this->putJson($setup, ['region_ids' => [$cavaliers], 'excluded_result_region_ids' => [99999]])->assertUnprocessable();

        $this->getJson($review)->assertOk()
            ->assertJsonPath('source_division', 'U10 Girls')
            ->assertJsonPath('missing_regions', ['Winelands 2026'])
            ->assertJsonPath('candidates.0.id', $first->id)
            ->assertJsonPath('candidates.0.source', 'Inter-Districts')
            ->assertJsonPath('candidates.0.wins', 1)
            ->assertJsonPath('candidates.0.lost_all', false)
            ->assertJsonPath('candidates.0.only_beat_winless', false)
            ->assertJsonPath('candidates.0.starting_credit', 1)
            ->assertJsonPath('candidates.0.matches', [[
                'opponent' => $drakenstein->full_name, 'outcome' => 'Won', 'playing_number' => 1, 'score' => '6–2, 6–2', 'format' => 'Singles',
            ]])
            ->assertJsonPath('candidates.1.id', $drakenstein->id)
            ->assertJsonPath('candidates.1.only_beat_winless', true)
            ->assertJsonPath('candidates.2.id', $second->id)
            ->assertJsonPath('candidates.2.wins', null)
            ->assertJsonPath('candidates.2.matches', [])
            ->assertJsonPath('candidates.2.lost_all', false)
            ->assertJsonPath('candidates.2.only_beat_winless', false)
            ->assertJsonPath('candidates.3.id', $losing->id)
            ->assertJsonPath('candidates.3.rank', 5)
            ->assertJsonPath('candidates.3.lost_all', true)
            ->assertJsonPath('candidates.3.matches', [[
                'opponent' => $drakenstein->full_name, 'outcome' => 'Lost', 'playing_number' => 5, 'score' => '2–6, 2–6', 'format' => 'Singles',
            ]])
            ->assertJsonCount(4, 'candidates');
        $this->assertSame(['team_size' => 9], $event->fresh()->team_result_settings);

        $draw->update(['published' => false]);
        $rows = collect($this->getJson($review)->assertOk()->json('candidates'));
        $this->assertTrue($rows->every(fn (array $row) => $row['wins'] === null && $row['matches'] === []));
        $draw->update(['published' => true]);

        $this->putJson($setup, ['region_ids' => [$cavaliers], 'excluded_result_region_ids' => [$edenId]])->assertOk();
        $this->getJson($review)->assertOk()
            ->assertJsonPath('candidates.0.id', $first->id)
            ->assertJsonPath('candidates.0.only_beat_winless', false)
            ->assertJsonCount(3, 'candidates');

        $this->putJson($setup, $custom)->assertOk()->assertExactJson($custom);
        $this->getJson($setup)->assertOk()->assertJsonPath('region_ids', $custom['region_ids'])
            ->assertJsonPath('excluded_result_region_ids', $custom['excluded_result_region_ids']);
        $this->getJson(route('backend.cavaliers-roster.setup', [$event, $otherDivision]))->assertOk()
            ->assertJsonPath('region_ids', $defaults['region_ids'])
            ->assertJsonPath('excluded_result_region_ids', $defaults['excluded_result_region_ids']);
        $rows = collect($this->getJson($review)->assertOk()->assertJsonCount(4, 'candidates')->json('candidates'));
        $this->assertEqualsCanonicalizing([$first->id, $second->id, $losing->id, $eden->id], $rows->pluck('id')->all());
        $this->assertTrue($rows->every(fn (array $row) => $row['wins'] === null));
        EventAdmin::create(['event_id' => $source->id, 'user_id' => $actor->id]);
        $this->getJson($review)->assertOk()->assertJsonCount(5, 'candidates')
            ->assertJsonPath('candidates.4.id', $reserve->id)
            ->assertJsonPath('candidates.4.list_status', 'Inter-Districts reserve')
            ->assertJsonPath('candidates.4.wins', null)
            ->assertJsonPath('candidates.4.matches', []);
        $this->assertNull($source->fresh()->team_result_settings);
        $this->assertSame(9, $event->fresh()->team_result_settings['team_size']);
        $this->assertDatabaseCount('cavaliers_trial_roster_drafts', 0);
        $this->assertDatabaseCount('event_nominations', 0);

        $pdf = route('backend.cavaliers-roster.pdf', [$event, $division]);
        $this->get($pdf)->assertNotFound();
        $this->putJson($setup, $defaults)->assertOk();
        $this->putJson(route('backend.cavaliers-roster.update', [$event, $division]), [
            'revision' => null, 'selected' => [$first->id], 'reserves' => [],
        ])->assertOk();
        $download = $this->get($pdf)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('cavaliers-trials-u11-girls.pdf');
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF-', $download->getContent());
        $this->actingAs($this->administrator($source))->get($pdf)->assertForbidden();
        $this->actingAs($actor)->get(route('backend.cavaliers-roster.pdf', [$event, $sourceDivision]))->assertNotFound();
    }

    public function test_platteland_step_requires_source_access_and_appends_only_frozen_reserves_then_additional_players(): void
    {
        [$event, $division] = $this->division(Event::factory()->create(['id' => 252, 'eventType' => 5]), 'U11 Girls');
        $teamType = EventType::forceCreate(['id' => 242, 'name' => 'Team trial source', 'type' => EventType::TEAM]);
        $inter = Event::factory()->create(['id' => 242, 'name' => 'Inter-Districts Tournament Primary Schools 2026', 'eventType' => $teamType->id]);
        $source = Event::factory()->create(['id' => 241, 'name' => 'Platteland Tennis Tournament Primary Schools 2026', 'eventType' => $teamType->id]);
        [$interPlayer, $main, $firstReserve, $linkedReserve, $staleLink] = Player::factory()->count(5)->create()->all();
        $this->candidateTeam($this->division($inter)[1], 'Cavaliers Platteland 2026', [1 => $interPlayer]);
        $sourceTeam = $this->candidateTeam($this->division($source)[1], 'Overberg Primary Schools 2026', [1 => $main, 2 => $firstReserve]);
        $additional = Player::factory()->count(21)->create();
        $profile = fn (Player $player, int $position) => [
            'id' => $player->id, 'draft_position' => $position, 'wins' => 2, 'losses' => 1, 'band' => '1–2', 'rank' => 1,
            'source_participants' => [['team_id' => $sourceTeam->id, 'type' => 'profile', 'id' => $player->id, 'profile_id' => $player->id]],
            'matches' => [
                ['opponent' => 'Synthetic opponent', 'won' => false, 'score' => '6–4, 6–2', 'format' => 'reverse_singles',
                    'opponent_id' => 'PRIVATE_MATCH_EVIDENCE'],
                ['opponent' => 'Another opponent', 'won' => true, 'score' => 'PRIVATE_SCORE_NOTE'],
                'PRIVATE_MALFORMED_MATCH',
            ],
        ];
        $imported = function (Player $player, int $position) use ($sourceTeam) {
            $slot = NoProfileTeamPlayer::create(['team_id' => $sourceTeam->id, 'name' => $player->name, 'surname' => $player->surname,
                'rank' => $position, 'pay_status' => 0, 'player_profile' => $player->id]);

            return [
                'id' => 'imported:'.$sourceTeam->id.':'.$slot->id,
                'name' => trim($player->name.' '.$player->surname),
                'draft_position' => $position,
                'source_participants' => [['team_id' => $sourceTeam->id, 'type' => 'imported', 'id' => $slot->id, 'profile_id' => $player->id]],
            ];
        };
        $lockedMain = $imported($main, 1);
        $lockedReserve = $imported($linkedReserve, 3) + ['wins' => 0, 'losses' => 1];
        $unselectedStaleLink = $imported($staleLink, 4);
        foreach ([$lockedMain, $unselectedStaleLink] as $changed) {
            NoProfileTeamPlayer::findOrFail($changed['source_participants'][0]['id'])->update(['player_profile' => $interPlayer->id]);
        }
        $snapshot = [
            $profile($interPlayer, 10), $lockedReserve, $profile($main, 5),
            $profile($firstReserve, 2), $unselectedStaleLink, $lockedMain,
            ...$additional->map(fn (Player $player, int $index) => array_replace($profile($player, 40 - $index), $index === 0 ? [
                'wins' => 1, 'losses' => 0,
                'matches' => [['won' => true, 'opponent_id' => $lockedReserve['id'], 'opponent' => $lockedReserve['name']]],
            ] : []))->all(),
        ];
        $actor = $this->administrator($event);
        $finalized = EventSelectionFinalization::create([
            'event_id' => $source->id, 'finalized_by' => $actor->id, 'draft_versions' => ['10-girls' => 1],
            'groups' => ['10-girls' => [
                'draft_version' => 1, 'selected_keys' => [$lockedReserve['id'], $lockedMain['id'], (string) $firstReserve->id],
                'snapshot' => $snapshot, 'reasons' => ['PRIVATE_SELECTION_COMMENT'],
            ]],
            'team_size' => 1, 'reserve_count' => 2, 'fingerprint' => str_repeat('a', 64), 'finalized_at' => now(),
        ]);
        $url = route('backend.cavaliers-roster.candidates', [$event, $division]);

        $this->actingAs($actor)->getJson($url)->assertOk()
            ->assertJsonCount(1, 'candidates')->assertJsonPath('candidates.0.id', $interPlayer->id)
            ->assertDontSee('Synthetic opponent')
            ->assertJsonPath('platteland_notice', 'You need access to the Platteland selection preview to review Step 2.');

        EventAdmin::create(['event_id' => $source->id, 'user_id' => $actor->id]);
        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('platteland_notice', null)
            ->assertJsonPath('candidates.1.list_status', 'Locked reserve')
            ->assertJsonPath('candidates.1.matches', [
                ['opponent' => 'Synthetic opponent', 'outcome' => 'Lost', 'playing_number' => null, 'score' => '6–4, 6–2', 'format' => 'Reverse singles'],
                ['opponent' => 'Another opponent', 'outcome' => 'Won', 'playing_number' => null, 'score' => null, 'format' => null],
            ])
            ->assertJsonPath('candidates.2.list_status', 'Locked reserve')
            ->assertJsonPath('candidates.2.lost_all', true)
            ->assertJsonPath('candidates.3.list_status', 'Additional candidate')
            ->assertJsonPath('candidates.3.only_beat_winless', true)
            ->assertDontSee('PRIVATE_MATCH_EVIDENCE')->assertDontSee('PRIVATE_SELECTION_COMMENT')
            ->assertDontSee('PRIVATE_SCORE_NOTE')->assertDontSee('PRIVATE_MALFORMED_MATCH');
        $this->assertSame([$interPlayer->id, $firstReserve->id, $linkedReserve->id, ...$additional->modelKeys()],
            array_column($response->json('candidates'), 'id'));
        $this->assertDatabaseCount('cavaliers_trial_roster_drafts', 0);
        $this->assertDatabaseCount('event_nominations', 0);
        // MySQL JSON normalizes object key order; compare the snapshot's values and indexed positions.
        $this->assertEquals($snapshot, $finalized->fresh()->groups['10-girls']['snapshot']);
    }

    public function test_u13_girls_missing_finalized_main_candidates_require_both_sources_and_are_opt_in(): void
    {
        [$event, $division] = $this->division(Event::factory()->create(['id' => 252, 'eventType' => 5]), 'U13 Girls');
        $type = EventType::forceCreate(['id' => 242, 'name' => 'Team trial source', 'type' => EventType::TEAM]);
        $inter = Event::factory()->create(['id' => 242, 'name' => 'Inter-Districts Tournament Primary Schools 2026', 'eventType' => $type->id]);
        $platteland = Event::factory()->create(['id' => 241, 'name' => 'Platteland Tennis Tournament Primary Schools 2026', 'eventType' => $type->id]);
        [$main, $declined, $missing, $assigned, $reserve] = Player::factory()->count(5)->create()->all();
        $interDivision = $this->division($inter, 'U12 Girls')[1];
        $interTeam = $this->candidateTeam($interDivision, 'Cavaliers Platteland 2026', [1 => $main]);
        $sourceTeam = $this->candidateTeam($this->division($platteland, 'U12 Girls')[1], 'Overberg 2026', [1 => $main]);
        $actor = $this->administrator($event);
        EventAdmin::create(['event_id' => $platteland->id, 'user_id' => $actor->id]);
        $players = collect([$main, $declined, $missing, $assigned, $reserve]);
        $snapshot = $players->map(fn (Player $player, int $index) => [
            'id' => $player->id, 'position' => $index + 1,
            'source_participants' => [['team_id' => $sourceTeam->id, 'type' => 'profile', 'id' => $player->id, 'profile_id' => $player->id]],
        ]);
        EventSelectionFinalization::create([
            'event_id' => $platteland->id, 'finalized_by' => $actor->id, 'draft_versions' => ['12-girls' => 1],
            'groups' => ['12-girls' => ['draft_version' => 1, 'selected_keys' => $players->pluck('id')->all(), 'snapshot' => $snapshot->all()]],
            'team_size' => 4, 'reserve_count' => 1, 'fingerprint' => str_repeat('a', 64), 'finalized_at' => now(),
        ]);
        $draw = Draw::factory()->create(['event_id' => $inter->id, 'category_event_id' => $interDivision->id, 'published' => true]);
        $this->candidateMatch($draw, $interTeam, $interTeam, $assigned, $main, 6, 1);
        $import = TeamSelectionImport::create([
            'source_id' => 1, 'event_id' => $inter->id, 'region_id' => $interTeam->region_id,
            'series_id' => 1, 'ranking_run_id' => 'cavaliers-source', 'status' => 'sent',
        ]);
        TeamSelectionInvitation::create([
            'import_id' => $import->id, 'event_id' => $inter->id, 'region_id' => $interTeam->region_id,
            'team_id' => $interTeam->id, 'player_id' => $declined->id, 'ranking_list_id' => 1, 'ranking_position' => 1, 'queue_position' => 1,
            'status' => TeamSelectionInvitation::DECLINED, 'declined_at' => now(), 'decline_method' => 'authenticated_invitation',
            'decline_reason' => 'PRIVATE_DECLINE_REASON',
        ]);
        $url = route('backend.cavaliers-roster.candidates', [$event, $division]);
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonCount(2, 'candidates');
        EventAdmin::create(['event_id' => $inter->id, 'user_id' => $actor->id]);
        $response = $this->getJson($url)->assertOk()->assertJsonCount(4, 'candidates')->assertDontSee('PRIVATE_DECLINE_REASON')
            ->assertJsonPath('candidates.2.opt_in', true)
            ->assertJsonPath('candidates.2.list_status', 'Locked main team · No Inter-Districts participation recorded · Confirmed Inter-Districts decline')
            ->assertJsonPath('candidates.3.opt_in', true)
            ->assertJsonPath('candidates.3.list_status', 'Locked main team · No Inter-Districts participation recorded · No current decline recorded');
        $this->assertSame([$main->id, $reserve->id, $declined->id, $missing->id], array_column($response->json('candidates'), 'id'));
        $this->assertDatabaseCount('cavaliers_trial_roster_drafts', 0);
    }

    private function candidateMatch(Draw $draw, Team $home, Team $away, Player $first, Player $second, int $homeScore, int $awayScore): void
    {
        $fixture = TeamFixture::create([
            'draw_id' => $draw->id, 'fixture_type' => 1, 'age' => 'U10 Girls', 'numSets' => 3,
            'match_nr' => 1, 'round_nr' => 1, 'region1' => $home->region_id, 'region2' => $away->region_id,
        ]);
        $fixture->fixturePlayers()->create(['slot_no' => 1, 'team1_id' => $first->id, 'team2_id' => $second->id]);
        foreach ([1, 2] as $set) {
            $fixture->teamResults()->create(['set_nr' => $set, 'team1_score' => $homeScore, 'team2_score' => $awayScore]);
        }
    }

    private function candidateTeam(CategoryEvent $division, string $name, array $players, int $capacity = 10, bool $published = true): Team
    {
        $region = TeamRegion::create(['region_name' => $name]);
        $division->event->regions()->attach($region);
        $team = Team::factory()->create([
            'category_event_id' => $division->id, 'region_id' => $region->id, 'name' => $name,
            'num_team_members' => $capacity, 'published' => $published, 'noProfile' => false,
        ]);
        foreach ($players as $rank => $player) {
            $team->team_players()->create(['player_id' => $player->id, 'rank' => $rank]);
        }

        return $team;
    }

    private function division(?Event $event = null, string $name = 'U10 Girls'): array
    {
        $event ??= Event::factory()->create(['eventType' => 5]);
        $division = CategoryEvent::factory()->create([
            'event_id' => $event->id,
            'category_id' => Category::factory()->create(['name' => $name])->id,
        ]);

        return [$event, $division];
    }

    private function administrator(Event $event): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        EventAdmin::create(['event_id' => $event->id, 'user_id' => $user->id]);

        return $user;
    }
}
