<?php

namespace Tests\Feature;

use App\Models\{BulkEmailLog, CampConfiguration, CampNominee, CategoryEvent, Event, EventAdmin, Player, PracticeCampPlan, User};
use App\Services\Camps\{CampInvitations, CampWorkflow};
use Illuminate\Support\Facades\{Bus, DB, Mail};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/** The inherited camp fixture uses an isolated in-memory SQLite database. */
class CampManagementRegisterTest extends CampWorkflowTest
{
    private function registerScenario(): array
    {
        Role::findOrCreate('super-user', 'web');
        $actor = User::factory()->create()->assignRole('super-user');
        $event = Event::factory()->create(['name' => 'Fictional Camp and Capping Register', 'eventType' => 6, 'published' => false, 'signUp' => false]);
        $plan = PracticeCampPlan::create(['camp_key' => 'register-'.Str::uuid(), 'event_id' => $event->id, 'revision' => (string) Str::uuid(),
            'created_by' => $actor->id, 'updated_by' => $actor->id, 'candidates' => []]);
        app(CampWorkflow::class)->settings($actor, $plan, ['revision' => $plan->revision, 'name' => $event->name, 'start_date' => '2027-01-16', 'end_date' => '2027-01-16',
            'venue' => 'Example Courts', 'organizer' => 'Example Organiser', 'email' => 'organiser@example.test', 'entry_fee' => 450,
            'method' => 'invitation_only', 'registration_closes_at' => '2027-01-10 17:00:00', 'coach_min_age' => 8, 'coach_max_age' => 10,
            'participation_options' => 1, 'participation_fees' => ['camp' => 450, 'capping' => 250],
            'divisions' => [['name' => 'A Boys', 'min_age' => 10, 'max_age' => 11, 'gender' => 1, 'fee' => 450], ['name' => 'B Girls', 'min_age' => 10, 'max_age' => 11, 'gender' => 2, 'fee' => 450]]]);
        $event->refresh()->update(['published' => true, 'signUp' => true]);

        return [$actor, $plan->fresh(), $event->categoryEvents()->orderBy('id')->get()];
    }

    private function registerNominee(User $actor, PracticeCampPlan $plan, CategoryEvent $division, int $rank, bool $manual = false): CampNominee
    {
        $gender = CampConfiguration::where('event_id', $plan->event_id)->first()->divisions[$division->id]['gender'];
        $player = Player::factory()->create(['name' => 'Example', 'surname' => sprintf('Player %03d', $rank), 'dateOfBirth' => '2016-05-01',
            'gender' => $gender, 'email' => 'parent-'.$division->id.'-'.$rank.'@example.test', 'email_2' => null, 'email_3' => null]);

        return app(CampWorkflow::class)->approve($actor, $plan, $player->id, $division->id,
            $manual ? 'Manual organiser nomination: reviewed identity' : json_encode(['source' => 'published_event_position_ranking', 'position' => $rank]));
    }

    private function registerLog(CampNominee $nominee, string $status, ?string $email = null, bool $stamped = false): BulkEmailLog
    {
        return BulkEmailLog::create(['mail_type' => 'camp_invitation', 'related_type' => CampNominee::class, 'related_id' => $nominee->id,
            'recipient_email' => $email ?? $nominee->player->email, 'recipient_name' => $nominee->player->full_name,
            'status' => $status, 'sent_at' => $stamped ? now() : null, 'payload' => ['event_id' => $nominee->event_id, 'notification_only' => $email !== null]]);
    }

    private function registerPurchase(CampNominee $nominee, User $actor, string $option, bool $paid, bool $withdrawn = false): int
    {
        $registration = DB::table('registrations')->insertGetId([]);
        DB::table('player_registrations')->insert(['registration_id' => $registration, 'player_id' => $nominee->player_id]);
        DB::table('category_event_registrations')->insert(['registration_id' => $registration, 'category_event_id' => $nominee->category_event_id,
            'payment_status_id' => $paid ? 1 : 0, 'status' => $withdrawn ? 'withdrawn' : 'active', 'withdrawn_at' => $withdrawn ? now() : null]);
        $order = DB::table('registration_orders')->insertGetId(['user_id' => $actor->id, 'pay_status' => $paid, 'payfast_paid' => $paid, 'status' => 'pending']);
        DB::table('registration_order_items')->insert(['order_id' => $order, 'registration_id' => $registration, 'category_event_id' => $nominee->category_event_id,
            'player_id' => $nominee->player_id, 'camp_participation' => json_encode(['option' => $option, 'event_id' => $nominee->event_id])]);

        return $registration;
    }

    public function test_register_paginates_in_ranking_order_and_filters_without_losing_event_wide_counts(): void
    {
        [$actor, $plan, $divisions] = $this->registerScenario();
        $a = []; $b = [];
        foreach (range(1, 31) as $rank) $a[$rank] = $this->registerNominee($actor, $plan, $divisions[0], $rank);
        $manual = $this->registerNominee($actor, $plan, $divisions[0], 999, true);
        foreach (range(1, 26) as $rank) $b[$rank] = $this->registerNominee($actor, $plan, $divisions[1], $rank);
        $this->registerLog($a[1], 'sent', null, true); $this->registerLog($a[2], 'acceptance_unknown', null, true); $this->registerLog($a[3], 'queued'); $this->registerLog($a[4], 'failed');
        [$otherActor, $otherPlan, $otherDivisions] = $this->registerScenario();
        $foreign = $this->registerNominee($otherActor, $otherPlan, $otherDivisions[0], 88);
        $coachLink = \App\Models\CampCoachLink::create(['event_id' => $plan->event_id, 'coach_name' => 'Example Coach', 'token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDay(), 'created_by' => $actor->id]);
        foreach (range(1, 32) as $number) \App\Models\CampCoachSubmission::create(['event_id' => $plan->event_id, 'coach_link_id' => $coachLink->id,
            'request_token' => (string) Str::uuid(), 'name' => 'Coach', 'surname' => 'Candidate '.$number, 'date_of_birth' => '2016-05-01', 'gender' => 1,
            'guardian_name' => 'Example Guardian', 'guardian_email' => 'guardian@example.test', 'status' => 'pending']);
        $url = route('backend.camps.show', $plan);
        $page = $this->actingAs($actor)->get($url)->assertOk()->assertSee('Nominations &amp; invitations', false)->assertSee('pagination')->assertDontSee('w-5 h-5', false);
        $rows = $page->viewData('nominees'); $register = $page->viewData('register');
        $this->assertSame(58, $rows->total()); $this->assertCount(50, $rows->items());
        $this->assertSame($a[1]->id, $rows->items()[0]['id']); $this->assertSame($manual->id, $rows->items()[31]['id']);
        $this->assertSame(58, $register['counts']['all']); $this->assertSame(55, $register['counts']['ready']);
        $this->assertSame(1, $register['counts']['delivery_review']); $this->assertSame(32, $register['division_counts'][$divisions[0]->id]);
        $this->assertSame(32, $page->viewData('pendingCoachCount')); $page->assertSee('32 awaiting review');
        $second = $this->get($url.'?nominees_page=2')->assertOk();
        $this->assertCount(8, $second->viewData('nominees')->items()); $this->assertSame($b[19]->id, $second->viewData('nominees')->items()[0]['id']);
        $filtered = $this->get($url.'?'.http_build_query(['division_id' => $divisions[1]->id, 'nominee_search' => 'Player 026', 'nominee_status' => 'ready']))->assertOk();
        $this->assertSame(1, $filtered->viewData('nominees')->total()); $this->assertSame($b[26]->id, $filtered->viewData('nominees')->items()[0]['id']);
        $this->assertSame(58, $filtered->viewData('register')['counts']['all']);
        $this->get($url.'?division_id='.$foreign->category_event_id)->assertNotFound();
        $this->get($url.'?nominee_status=unknown')->assertSessionHasErrors('nominee_status');
        Role::findOrCreate('admin', 'web'); $unrelated = User::factory()->create()->assignRole('admin'); EventAdmin::create(['event_id' => $otherPlan->event_id, 'user_id' => $unrelated->id]);
        $this->actingAs($unrelated)->get($url)->assertForbidden();
        if (getenv('CAMP_RENDER_FIXTURE')) {
            @mkdir(storage_path('framework/testing'), 0777, true);
            file_put_contents(storage_path('framework/testing/camp-register.html'), $page->getContent());
            file_put_contents(storage_path('framework/testing/camp-register-page2.html'), $second->getContent());
            file_put_contents(storage_path('framework/testing/camp-register-filtered.html'), $filtered->getContent());
        }
        Mail::assertNothingSent(); Bus::assertNothingDispatched();
    }

    public function test_ready_audience_tracks_current_recipient_protection_and_distinguishes_notification_copies(): void
    {
        [$actor, $plan, $divisions] = $this->registerScenario();
        $sent = $this->registerNominee($actor, $plan, $divisions[0], 1); $this->registerLog($sent, 'sent', null, true);
        $unknown = $this->registerNominee($actor, $plan, $divisions[0], 2); $this->registerLog($unknown, 'acceptance_unknown', null, true);
        $failed = $this->registerNominee($actor, $plan, $divisions[0], 3); $this->registerLog($failed, 'failed');
        $failed->update(['provenance' => json_encode(['source' => 'published_event_position_ranking', 'position' => 1.5])]);
        $copy = $this->registerNominee($actor, $plan, $divisions[0], 4); $copy->player->update(['email_2' => 'copy@example.test']);
        $this->registerLog($copy, 'sent', null, true); $this->registerLog($copy, 'failed', 'copy@example.test');
        $changed = $this->registerNominee($actor, $plan, $divisions[0], 5); $this->registerLog($changed, 'sent', null, true); $changed->player->update(['email' => 'new-parent@example.test']);
        $page = $this->actingAs($actor)->get(route('backend.camps.show', [$plan, 'nominee_status' => 'ready']))->assertOk();
        $this->assertSame(3, $page->viewData('nominees')->total());
        $ids = collect($page->viewData('nominees')->items())->pluck('id');
        $this->assertFalse($ids->contains($sent->id)); $this->assertFalse($ids->contains($unknown->id));
        $this->assertTrue($ids->contains($failed->id)); $this->assertTrue($ids->contains($copy->id)); $this->assertTrue($ids->contains($changed->id));
        $this->assertNull(collect($page->viewData('nominees')->items())->firstWhere('id', $failed->id)['rank']);
        $copyRow = collect($page->viewData('nominees')->items())->firstWhere('id', $copy->id);
        $this->assertSame('sent', $copyRow['delivery']); $this->assertSame(['failed' => 1], $copyRow['copies']); $this->assertSame(1, $copyRow['outstanding']);
        $this->assertSame(1, $page->viewData('register')['counts']['delivery_review']);
        $plan->event->update(['published' => false, 'signUp' => false]);
        $closed = $this->get(route('backend.camps.show', $plan))->assertOk()->assertSee('data-camp-selection-closed="1"', false)->assertSee('sending is unavailable');
        if (getenv('CAMP_RENDER_FIXTURE')) {
            @mkdir(storage_path('framework/testing'), 0777, true);
            file_put_contents(storage_path('framework/testing/camp-register-private.html'), $closed->getContent());
        }
        $this->assertDatabaseCount('camp_mail_reviews', 0); Mail::assertNothingSent(); Bus::assertNothingDispatched();
    }

    public function test_register_participation_precedence_uses_active_purchase_not_withdrawn_history(): void
    {
        [$actor, $plan, $divisions] = $this->registerScenario();
        $paid = $this->registerNominee($actor, $plan, $divisions[0], 1);
        $this->registerPurchase($paid, $actor, 'both', true); $this->registerPurchase($paid, $actor, 'camp', true, true);
        $pending = $this->registerNominee($actor, $plan, $divisions[0], 2);
        $this->registerPurchase($pending, $actor, 'both', true, true); $this->registerPurchase($pending, $actor, 'capping', false);
        $withdrawn = $this->registerNominee($actor, $plan, $divisions[0], 3); $this->registerPurchase($withdrawn, $actor, 'camp', true, true);
        $declined = $this->registerNominee($actor, $plan, $divisions[0], 4); $declined->update(['status' => 'declined']);
        $page = $this->actingAs($actor)->get(route('backend.camps.show', $plan))->assertOk(); $rows = collect($page->viewData('nominees')->items())->keyBy('id');
        $this->assertSame('paid', $rows[$paid->id]['participation']); $this->assertSame('Camp and capping', $rows[$paid->id]['choice']);
        $this->assertSame('checkout_pending', $rows[$pending->id]['participation']); $this->assertSame('Capping only', $rows[$pending->id]['choice']);
        $this->assertSame('withdrawn', $rows[$withdrawn->id]['participation']); $this->assertNull($rows[$withdrawn->id]['choice']);
        foreach ([$paid, $pending, $withdrawn, $declined] as $nominee) $this->assertFalse($rows[$nominee->id]['ready']);
        foreach (['registered' => $paid, 'pending' => $pending, 'withdrawn' => $withdrawn, 'declined' => $declined] as $status => $nominee) {
            $filtered = $this->get(route('backend.camps.show', [$plan, 'nominee_status' => $status]))->assertOk();
            $this->assertSame(1, $filtered->viewData('nominees')->total()); $this->assertSame($nominee->id, $filtered->viewData('nominees')->items()[0]['id']);
            $this->assertSame(4, $filtered->viewData('register')['counts']['all']);
        }
    }
}
