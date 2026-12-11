<?php

namespace Tests\Feature;

use App\Domain\Payments\Services\RegistrationPaymentService;
use App\Http\Middleware\{EnsureAgreementAccepted, EnsurePlayerProfileUpdated};
use App\Models\{CampConfiguration, CampNominee, CategoryEvent, Event, EventAdmin, Player, PracticeCampPlan, RegistrationOrder, User};
use App\Services\Camps\{CampInvitations, CampWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Mail};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CampNominationPageTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue((DB::connection()->getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing')
            || (DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'), 'Use an isolated testing database.');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-08 10:00:00'));
        Mail::fake();
        DB::table('eventtypes')->insertOrIgnore(['id' => 2000, 'name' => 'Camp', 'type' => 3]);
        $this->withoutMiddleware([EnsureAgreementAccepted::class, EnsurePlayerProfileUpdated::class]);
    }

    private function scenario(bool $published = true, bool $open = true): array
    {
        Role::findOrCreate('super-user', 'web');
        $manager = User::factory()->create()->assignRole('super-user');
        $event = Event::factory()->create(['eventType' => 2000, 'name' => 'Fictional Camp and Capping', 'start_date' => '2027-01-16', 'end_date' => '2027-01-16',
            'deadline' => 0, 'entryFee' => 450, 'published' => $published, 'signUp' => $open]);
        $division = CategoryEvent::factory()->create(['event_id' => $event->id, 'entry_fee' => 450]);
        $player = Player::factory()->create(['name' => 'Nominee', 'surname' => 'Example '.$event->id, 'dateOfBirth' => '2016-05-01', 'gender' => 1,
            'email' => 'private-parent-'.$event->id.'@example.test', 'email_2' => 'private-copy-'.$event->id.'@example.test']);
        $plan = PracticeCampPlan::create(['event_id' => $event->id, 'camp_key' => 'fictional-'.$event->id, 'created_by' => $manager->id, 'updated_by' => $manager->id,
            'revision' => (string) Str::uuid(), 'candidates' => []]);
        CampConfiguration::create(['event_id' => $event->id, 'method' => 'invitation_only', 'divisions' => [$division->id => ['min_age' => 10, 'max_age' => 11, 'gender' => 1]],
            'participation_fees' => ['camp' => 45000, 'capping' => 25000, 'both' => 70000], 'programme' => ['capping_start' => '17:00'],
            'registration_closes_at' => '2027-01-10 17:00:00', 'revision' => (string) Str::uuid(), 'updated_by' => $manager->id]);
        $nominee = app(CampWorkflow::class)->approve($manager, $plan, $player->id, $division->id,
            json_encode(['source' => 'published_event_position_ranking', 'position' => 1, 'private_review_note' => 'Secret organiser note']));

        return [$manager, $event, $division, $player, $plan, $nominee];
    }

    public function test_published_nomination_names_open_safe_player_specific_registration_review(): void
    {
        [, $event, , $player, , $nominee] = $this->scenario();
        [, $otherEvent, , $otherPlayer, , $otherNominee] = $this->scenario();
        $url = route('camp.nominee.show', [$event, $nominee]);
        $page = $this->get(route('events.show', $event))->assertOk()->assertSee('Camp and capping nominations')
            ->assertSee($player->full_name)->assertSee(route('register.register', ['id'=>$event->id,'camp_nominee'=>$nominee->id]), false)
            ->assertSee(route('camp.nominee.decline.preview',[$event,$nominee]),false)->assertDontSee('href="'.$url.'"',false)->assertDontSee($otherPlayer->full_name);
        $registerUrl = route('register.register',['id'=>$event->id,'camp_nominee'=>$nominee->id]);
        $this->get($registerUrl)->assertRedirect(route('login'))->assertSessionHas('url.intended',$registerUrl);
        $detail = $this->get($url)->assertOk()->assertSee('Register')->assertSee('Capping only')->assertSee('R250.00')
            ->assertSee(route('camp.nominee.decline.preview',[$event,$nominee]),false)->assertDontSee('Confirm decline');
        $this->assertTrue(app(\App\Support\Auth\PostLoginDestination::class)->isAllowedDestination(route('camp.nominee.show', [$event, $nominee], false)));
        foreach ([$page, $detail] as $response) {
            foreach ([$nominee->token_encrypted, 'token_encrypted', 'token_hash', $player->email, $player->email_2, '2016-05-01', 'Secret organiser note', '/camp-invitations/'] as $private) {
                $response->assertDontSee($private, false);
            }
        }
        $this->get(route('camp.nominee.show', [$event, $otherNominee]))->assertNotFound();
        $this->get(route('camp.nominee.show', [$otherEvent, $nominee]))->assertNotFound();
        if (getenv('CAMP_RENDER_FIXTURE')) {
            @mkdir(storage_path('framework/testing'), 0777, true);
            file_put_contents(storage_path('framework/testing/camp-public-nominations.html'), $page->getContent());
            file_put_contents(storage_path('framework/testing/camp-nominee-review.html'), $detail->getContent());
        }
        $this->assertDatabaseCount('registration_orders', 0); Mail::assertNothingSent();
    }

    public function test_private_event_and_name_page_are_visible_only_to_exact_camp_managers_and_keep_closed_state(): void
    {
        [$manager, $event, , $player, , $nominee] = $this->scenario(false, false);
        $url = route('camp.nominee.show', [$event, $nominee]);
        $this->get(route('events.show', $event))->assertNotFound(); $this->get($url)->assertNotFound();
        Role::findOrCreate('admin', 'web');
        $unrelated = User::factory()->create()->assignRole('admin');
        $this->actingAs($unrelated)->get($url)->assertNotFound();
        $linked = User::factory()->create(); $linked->players()->attach($player);
        $this->actingAs($linked)->get($url)->assertNotFound();
        $this->get(route('camp.nominee.decline.preview',[$event,$nominee]))->assertNotFound();
        $assigned = User::factory()->create()->assignRole('admin');
        EventAdmin::create(['event_id' => $event->id, 'user_id' => $assigned->id]);
        $this->actingAs($assigned)->get($url)->assertOk()->assertSee('Private organiser preview')->assertDontSee('Register this player')->assertDontSee('Confirm decline');
        $this->get(route('camp.nominee.decline.preview',[$event,$nominee]))->assertUnprocessable();
        if (getenv('CAMP_RENDER_FIXTURE')) {
            @mkdir(storage_path('framework/testing'), 0777, true);
            $preview = $this->get($url)->assertOk();
            file_put_contents(storage_path('framework/testing/camp-private-nominee-preview.html'), $preview->getContent());
        }
        $this->actingAs($manager)->get(route('events.show', $event))->assertOk()->assertSee($player->full_name)->assertSee('Private organiser preview');
        $this->post(route('camp.nominee.decline', [$event, $nominee]), ['confirmed' => 1])->assertUnprocessable();
        $this->assertSame('approved', $nominee->fresh()->status);
        $this->assertFalse($event->fresh()->published); $this->assertFalse($event->fresh()->signUp);
    }

    public function test_direct_list_decline_preview_is_authorized_read_only_and_post_rechecks_new_checkout(): void
    {
        [, $event, $division, $player, , $nominee] = $this->scenario();
        $previewUrl = route('camp.nominee.decline.preview', [$event,$nominee]);
        $registerUrl = route('register.register',['id'=>$event->id,'camp_nominee'=>$nominee->id]);
        $guest = $this->get(route('events.show',$event))->assertOk()->assertSee('href="'.$registerUrl.'"',false)->assertSee('href="'.$previewUrl.'"',false);
        $this->get($previewUrl)->assertRedirect(route('login'))->assertSessionHas('url.intended',$previewUrl);
        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get($previewUrl)->assertForbidden();
        $this->get(route('events.show',$event))->assertOk()->assertSee('href="'.$registerUrl.'"',false)->assertDontSee('href="'.$previewUrl.'"',false);
        $linked = User::factory()->create(); $linked->players()->attach($player);
        $before = DB::table('activity_log')->count();
        $review = $this->actingAs($linked)->get($previewUrl)->assertOk()->assertSee('data-nomination-decline-card',false)
            ->assertSee('Confirm decline')->assertSee(route('camp.nominee.decline',[$event,$nominee]),false);
        $this->assertStringContainsString('no-store',$review->headers->get('Cache-Control'));
        $this->assertSame($before,DB::table('activity_log')->count());
        $this->assertSame('approved',$nominee->fresh()->status); $this->assertDatabaseCount('registration_orders',0);
        [, $foreignEvent, , , , $foreignNominee] = $this->scenario();
        $this->get(route('camp.nominee.decline.preview',[$event,$foreignNominee]))->assertNotFound();
        if (getenv('CAMP_RENDER_FIXTURE')) {
            @mkdir(storage_path('framework/testing'),0777,true);
            file_put_contents(storage_path('framework/testing/camp-shared-list-guest.html'),$guest->getContent());
            file_put_contents(storage_path('framework/testing/camp-shared-id-decline.html'),$review->getContent());
            file_put_contents(storage_path('framework/testing/camp-shared-list-linked.html'),$this->get(route('events.show',$event))->assertOk()->getContent());
        }
        $this->post(route('pay.now.payfast'),['terms_accepted'=>1,'player'=>[$player->id],'category'=>[$division->id],'camp_option'=>['camp']])->assertOk();
        $this->post(route('camp.nominee.decline',[$event,$nominee]),['confirmed'=>1])->assertUnprocessable();
        $this->get($previewUrl)->assertUnprocessable();
        $this->get(route('events.show',$event))->assertOk()->assertSee('Registration in progress')->assertDontSee('href="'.$registerUrl.'"',false)->assertDontSee('href="'.$previewUrl.'"',false);
        $this->assertSame('approved',$nominee->fresh()->status); Mail::assertNothingSent();
    }

    public function test_private_invitation_uses_shared_confirmation_for_its_holder_without_granting_public_id_decline(): void
    {
        [, $event, , $player, , $nominee] = $this->scenario();
        $url = route('camp.invitation.decline.preview',$nominee->token_encrypted);
        $this->get(route('camp.invitation.show',$nominee->token_encrypted))->assertOk()->assertSee('href="'.$url.'"',false);
        $this->get($url)->assertRedirect(route('login'))->assertSessionHas('url.intended',$url);
        $holder = User::factory()->create();
        $this->actingAs($holder)->get(route('camp.nominee.decline.preview',[$event,$nominee]))->assertForbidden();
        $review = $this->get($url)->assertOk()->assertSee('data-nomination-decline-card',false)->assertSee('Confirm decline');
        $this->assertStringContainsString('no-store',$review->headers->get('Cache-Control'));
        $this->assertSame('approved',$nominee->fresh()->status); $this->assertDatabaseCount('registration_orders',0); $this->assertDatabaseCount('user_players',0);
        if (getenv('CAMP_RENDER_FIXTURE')) {
            @mkdir(storage_path('framework/testing'),0777,true);
            file_put_contents(storage_path('framework/testing/camp-shared-invitation-decline.html'),$review->getContent());
        }
        $response = $this->post(route('camp.invitation.decline',$nominee->token_encrypted),['confirmed'=>1])->assertRedirect(route('events.show',$event).'#camp-nominations');
        $this->assertStringNotContainsString($nominee->token_encrypted,$response->headers->get('Location'));
        $this->assertSame($holder->id,$nominee->fresh()->declined_by);
        $this->get(route('events.show',$event))->assertOk()->assertDontSee($player->full_name)->assertSee('This player’s nomination has been declined.');
    }

    public function test_public_id_decline_requires_link_or_exact_manager_but_sponsor_registration_does_not(): void
    {
        [$manager, $event, $division, $player, , $nominee] = $this->scenario();
        $declineUrl = route('camp.nominee.decline', [$event, $nominee]);
        $this->post($declineUrl, ['confirmed' => 1])->assertRedirect();
        $sponsor = User::factory()->create();
        $this->actingAs($sponsor)->post($declineUrl, ['confirmed' => 1])->assertForbidden();
        $this->get(route('camp.nominee.show', [$event, $nominee]))->assertOk()->assertSee('Register')->assertDontSee('Confirm decline');
        $this->get(route('register.register', [$event->id, 'camp_nominee' => $nominee->id]))->assertOk()->assertSee($player->full_name);
        $this->post(route('pay.now.payfast'), ['terms_accepted' => 1, 'player' => [$player->id], 'category' => [$division->id], 'camp_option' => ['capping']])->assertOk();
        $this->assertDatabaseCount('user_players', 0);
        $order = RegistrationOrder::where('user_id', $sponsor->id)->sole();
        $this->assertSame(250.0, (float) $order->total_fee);
        app(RegistrationPaymentService::class)->cancelCheckout($order, $sponsor);
        $linked = User::factory()->create(); $linked->players()->attach($player);
        $this->actingAs($linked)->get(route('camp.nominee.show', [$event, $nominee]))->assertOk()->assertSee(route('camp.nominee.decline.preview',[$event,$nominee]),false);
        $this->post($declineUrl, ['confirmed' => 1])->assertRedirect(route('events.show',$event).'#camp-nominations')->assertSessionHas('success');
        $this->assertSame('declined', $nominee->fresh()->status); $this->assertSame($linked->id, $nominee->fresh()->declined_by);
        $this->get(route('events.show',$event))->assertOk()->assertDontSee($player->full_name)->assertSee('This player’s nomination has been declined.');
        $this->post($declineUrl, ['confirmed' => 1])->assertRedirect();
        $this->actingAs($sponsor)->get(route('camp.nominee.show', [$event, $nominee]))->assertNotFound();
        $this->get(route('events.show', $event))->assertOk()->assertDontSee($player->full_name);
        $this->assertDatabaseCount('camp_nominees', 1); Mail::assertNothingSent();
    }

    public function test_legacy_direct_player_link_and_exact_manager_may_decline_but_unrelated_event_admin_may_not(): void
    {
        [, $event, , $player, , $nominee] = $this->scenario();
        $linked = User::factory()->create(); $player->update(['userId' => $linked->id]);
        $this->actingAs($linked)->post(route('camp.nominee.decline', [$event, $nominee]), ['confirmed' => 1])->assertRedirect();
        $this->assertSame($linked->id, $nominee->fresh()->declined_by);
        [, $otherEvent, , , , $otherNominee] = $this->scenario();
        Role::findOrCreate('admin', 'web'); $admin = User::factory()->create()->assignRole('admin');
        EventAdmin::create(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin)->post(route('camp.nominee.decline', [$otherEvent, $otherNominee]), ['confirmed' => 1])->assertForbidden();
        EventAdmin::create(['event_id' => $otherEvent->id, 'user_id' => $admin->id]);
        $this->post(route('camp.nominee.decline', [$otherEvent, $otherNominee]), ['confirmed' => 1])->assertRedirect();
        $this->assertSame($admin->id, $otherNominee->fresh()->declined_by);
    }

    public function test_revoked_link_and_revoked_manager_assignment_cannot_decline_from_an_earlier_open_page(): void
    {
        [, $event, , $player, , $nominee] = $this->scenario();
        $linked = User::factory()->create(); $linked->players()->attach($player);
        $url = route('camp.nominee.show', [$event, $nominee]);
        $declineUrl = route('camp.nominee.decline', [$event, $nominee]);
        $this->actingAs($linked)->get($url)->assertOk()->assertSee(route('camp.nominee.decline.preview',[$event,$nominee]),false);
        $linked->players()->detach($player);
        $before = DB::table('activity_log')->count();
        $this->post($declineUrl, ['confirmed' => 1])->assertForbidden();
        $this->assertSame('approved', $nominee->fresh()->status);
        $this->assertSame($before, DB::table('activity_log')->count());
        Role::findOrCreate('admin', 'web'); $admin = User::factory()->create()->assignRole('admin');
        $assignment = EventAdmin::create(['event_id' => $event->id, 'user_id' => $admin->id]);
        $this->actingAs($admin)->get($url)->assertOk()->assertSee(route('camp.nominee.decline.preview',[$event,$nominee]),false);
        $assignment->delete();
        $this->post($declineUrl, ['confirmed' => 1])->assertForbidden();
        $this->assertSame('approved', $nominee->fresh()->status);
    }

    public function test_login_return_preserves_exact_nominee_review_and_rejects_external_or_mutating_destinations(): void
    {
        $user = User::factory()->create();
        $target = route('camp.nominee.show', [123, 456], false);
        $service = app(\App\Support\Auth\PostLoginDestination::class);
        $request = \Illuminate\Http\Request::create('/login', 'POST', ['redirect' => $target]);
        $request->setLaravelSession(app('session')->driver());
        $this->assertSame($target, $service->resolve($request, $user));
        $external = \Illuminate\Http\Request::create('/login', 'POST', ['redirect' => 'https://example.test/events/123/camp-nominees/456']);
        $external->setLaravelSession(app('session')->driver());
        $this->assertSame('/', $service->resolve($external, $user));
        $preview = route('camp.nominee.decline.preview', [123,456], false);
        $this->assertTrue($service->isAllowedDestination($preview));
        $this->assertSame('camp.nominee.decline.preview', app('router')->getRoutes()->match(\Illuminate\Http\Request::create($preview,'GET'))->getName());
        $this->assertFalse($service->isAllowedDestination(route('pay.now.payfast', [], false)));
    }

    public function test_id_decline_preserves_pending_paid_closed_and_exact_event_protections_and_private_token_semantics(): void
    {
        [$manager, $event, $division, $player, , $nominee] = $this->scenario();
        $linked = User::factory()->create(); $linked->players()->attach($player);
        $this->actingAs($linked)->post(route('pay.now.payfast'), ['terms_accepted' => 1, 'player' => [$player->id], 'category' => [$division->id], 'camp_option' => ['camp']])->assertOk();
        $this->post(route('camp.nominee.decline', [$event, $nominee]), ['confirmed' => 1])->assertUnprocessable();
        $this->get(route('camp.nominee.decline.preview',[$event,$nominee]))->assertUnprocessable();
        $order = RegistrationOrder::where('user_id', $linked->id)->sole();
        $linked->wallet()->create()->transactions()->create(['type' => 'credit', 'amount' => 450, 'source_type' => 'test']);
        $payments = app(RegistrationPaymentService::class); $payments->reservePayment($order, 450, 0); $payments->finalizeWalletPayment($order->fresh(), ['user_id' => $linked->id]);
        $this->post(route('camp.nominee.decline', [$event, $nominee]), ['confirmed' => 1])->assertUnprocessable();
        $this->get(route('camp.nominee.decline.preview',[$event,$nominee]))->assertUnprocessable();
        $this->assertSame('approved', $nominee->fresh()->status);
        [, $otherEvent, , , , $otherNominee] = $this->scenario();
        $this->post(route('camp.nominee.decline', [$event, $otherNominee]), ['confirmed' => 1])->assertNotFound();
        $otherEvent->update(['signUp' => false]);
        $this->actingAs($manager)->post(route('camp.nominee.decline', [$otherEvent, $otherNominee]), ['confirmed' => 1])->assertUnprocessable();
        $otherEvent->update(['signUp' => true]);
        $unlinkedInvitationHolder = User::factory()->create();
        $this->actingAs($unlinkedInvitationHolder)->post(route('camp.invitation.decline', $otherNominee->token_encrypted), ['confirmed' => 1])->assertRedirect();
        $this->assertSame($unlinkedInvitationHolder->id, $otherNominee->fresh()->declined_by);
    }
}
