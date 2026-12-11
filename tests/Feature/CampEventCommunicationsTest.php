<?php

namespace Tests\Feature;

use App\Models\{BulkEmailLog, CampConfiguration, CampNominee, CategoryEvent, CategoryEventRegistration, Event, Player, Registration, User};
use App\Services\EventCommunicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB, Mail};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CampEventCommunicationsTest extends TestCase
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
        Bus::fake(); Mail::fake();
        Role::findOrCreate('admin', 'web');
    }

    private function scenario(): array
    {
        $type = DB::table('eventtypes')->insertGetId(['name'=>'Camp', 'type'=>3]);
        $event = Event::factory()->create(['eventType'=>$type, 'published'=>false, 'signUp'=>0]);
        $actor = User::factory()->create()->assignRole('admin');
        DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$actor->id]);
        $division = CategoryEvent::factory()->create(['event_id'=>$event->id]);
        $configuration = CampConfiguration::create(['event_id'=>$event->id,'method'=>'invitation_only',
            'divisions'=>[$division->id=>['min_age'=>8,'max_age'=>13,'gender'=>1]],'revision'=>(string)Str::uuid(),'updated_by'=>$actor->id]);
        return [$event,$actor,$division,$configuration];
    }

    private function nominee(Event $event, User $actor, CategoryEvent $division, array $attributes = [], string $status = 'approved'): CampNominee
    {
        $player = Player::factory()->create($attributes + ['userId'=>null,'surname'=>'Campfixture']);
        return CampNominee::create(['event_id'=>$event->id,'category_event_id'=>$division->id,'player_id'=>$player->id,
            'status'=>$status,'approved_by'=>$actor->id,'approved_at'=>now(),'token_hash'=>hash('sha256',(string)Str::uuid()),'token_encrypted'=>(string)Str::uuid()]);
    }

    private function audienceOptions(array $extra = []): array
    {
        return $extra + ['scope'=>'all','filter'=>'all','recipients'=>'players'];
    }

    public function test_approved_configured_nominees_use_deduplicated_contacts_and_reviewed_dispatch_metadata(): void
    {
        [$event,$actor,$division] = $this->scenario();
        $first = $this->nominee($event,$actor,$division,['email'=>'primary@example.test','email_2'=>' COPY@example.test ','email_3'=>'copy@example.test']);
        $second = $this->nominee($event,$actor,$division,['email'=>'primary@example.test']);
        $this->nominee($event,$actor,$division,['email'=>'declined@example.test'],'declined');
        $this->nominee($event,$actor,$division,['email'=>'revoked@example.test'],'revoked');
        $unconfigured = CategoryEvent::factory()->create(['event_id'=>$event->id]);
        $this->nominee($event,$actor,$unconfigured,['email'=>'unconfigured@example.test']);
        [$foreignEvent,,$foreignDivision] = $this->scenario();
        $this->nominee($event,$actor,$foreignDivision,['email'=>'foreign-division@example.test']);
        $this->nominee($foreignEvent,$actor,$division,['email'=>'foreign-event@example.test']);
        Player::factory()->create(['email'=>'ranking-outsider@example.test']);
        $service = app(EventCommunicationService::class);
        $batch = $service->preview($event,$actor,$this->audienceOptions(['from_name'=>'Fictional Schools','reply_to'=>'reply@example.test']), 'Camp information', 'See '.route('events.show',$event).'#camp-nominations');
        $recipients = collect($batch->recipients)->keyBy('email');
        $this->assertEqualsCanonicalizing(['copy@example.test','primary@example.test'],$recipients->keys()->all());
        $this->assertTrue($recipients['copy@example.test']['notification_only']);
        $this->assertFalse($recipients['primary@example.test']['notification_only']);
        $this->assertCount(2,$recipients['primary@example.test']['player_keys']);
        $this->assertStringNotContainsString($first->token_encrypted,json_encode($batch->recipients));
        $this->assertStringNotContainsString('/camp-invitations/',json_encode($batch->recipients));
        $this->actingAs($actor)->get(route('backend.event-communications.index',$event))->assertOk()->assertSee('Approved camp nominees');
        $this->assertSame(2,$service->approve($batch,$actor,false)['queued']);
        $this->assertTrue($service->approve($batch->fresh(),$actor,false)['duplicate']);
        $this->assertDatabaseCount('bulk_email_logs',2);
        $log = BulkEmailLog::where('recipient_email','copy@example.test')->sole();
        $this->assertTrue($log->payload['notification_only']);
        $this->assertSame('Fictional Schools',$log->payload['from_name']);
        $this->assertSame('reply@example.test',$log->payload['reply_to']);
        $this->assertCount(2,$service->individualOptions($event,$actor,'Campfixture'));
        try { $service->plan($event,$actor,$this->audienceOptions(['scope'=>'registrations']),'S','B'); $this->fail('Nominees leaked into registered-only audience.'); } catch (ValidationException $e) { $this->assertArrayHasKey('audience',$e->errors()); }
        $this->assertCount(2,$service->plan($event,$actor,$this->audienceOptions(['scope'=>'nominations','category_event_id'=>$division->id]),'S','B')['recipients']);
        Mail::assertNothingSent();
    }

    public function test_generic_assigned_actor_keeps_registration_audience_but_cannot_read_private_nominee_contacts(): void
    {
        [$event,$actor,$division] = $this->scenario();
        $nominee = $this->nominee($event,$actor,$division,['email'=>'private-nominee@example.test']);
        $generic = User::factory()->create();
        DB::table('event_admins')->insert(['event_id'=>$event->id,'user_id'=>$generic->id]);
        $registered = Player::factory()->create(['email'=>'registered@example.test','userId'=>null,'surname'=>'Registeredfixture']);
        $registration = Registration::factory()->create(); $registration->players()->attach($registered);
        CategoryEventRegistration::factory()->create(['category_event_id'=>$division->id,'registration_id'=>$registration->id]);
        $service = app(EventCommunicationService::class);
        $this->assertFalse($service->canContactCampNominees($event,$generic));
        $this->assertSame(['registered@example.test'],array_column($service->plan($event,$generic,$this->audienceOptions(),'S','B')['recipients'],'email'));
        $this->assertSame(['player:'.$registered->id],$service->individualOptions($event,$generic,'Registeredfixture')->pluck('key')->all());
        foreach ([$this->audienceOptions(['scope'=>'nominations']),$this->audienceOptions(['scope'=>'individual','individual_key'=>'player:'.$nominee->player_id])] as $options) {
            try { $service->plan($event,$generic,$options,'S','B'); $this->fail('Private camp audience was accepted.'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertContains($e->getStatusCode(),[403,404]); }
        }
        $this->assertDatabaseCount('bulk_email_logs',0);
    }

    public function test_nominee_contact_decision_and_configuration_changes_invalidate_review_without_queueing(): void
    {
        [$event,$actor,$division,$configuration] = $this->scenario();
        $nominee = $this->nominee($event,$actor,$division,['email'=>'primary@example.test','email_2'=>'copy@example.test']);
        $service = app(EventCommunicationService::class);
        foreach (['contact','decision','configuration'] as $change) {
            $nominee->update(['status'=>'approved']);
            $batch = $service->preview($event,$actor,$this->audienceOptions(),'S','B');
            if ($change==='contact') $nominee->player->update(['email_2'=>'changed@example.test']);
            elseif ($change==='decision') $nominee->update(['status'=>'declined']);
            else $configuration->update(['revision'=>(string)Str::uuid()]);
            try { $service->approve($batch,$actor,false); $this->fail('Stale camp audience was accepted.'); }
            catch (ValidationException $e) { $this->assertTrue(isset($e->errors()['preview']) || isset($e->errors()['audience'])); }
        }
        $this->assertDatabaseCount('bulk_email_logs',0);
        Mail::assertNothingSent();
    }

    public function test_invalid_configuration_and_foreign_division_are_rejected(): void
    {
        [$event,$actor,$division,$configuration] = $this->scenario();
        $this->nominee($event,$actor,$division,['email'=>'nominee@example.test']);
        [,,$foreignDivision] = $this->scenario();
        $service = app(EventCommunicationService::class);
        try { $service->plan($event,$actor,$this->audienceOptions(['scope'=>'nominations','category_event_id'=>$foreignDivision->id]),'S','B'); $this->fail('Foreign division accepted.'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(404,$e->getStatusCode()); }
        $configuration->update(['divisions'=>['invalid'=>'not a rule']]);
        $this->expectException(ValidationException::class);
        $service->plan($event,$actor,$this->audienceOptions(),'S','B');
    }

    public function test_registered_nominees_merge_exact_division_and_preserve_current_paid_and_pending_states(): void
    {
        [$event,$actor,$division] = $this->scenario();
        [,,$foreignDivision] = $this->scenario();
        $otherDivision = CategoryEvent::factory()->create(['event_id'=>$event->id]);
        $paid = $this->nominee($event,$actor,$division,['email'=>'paid@example.test']);
        $pending = $this->nominee($event,$actor,$division,['email'=>'pending@example.test']);
        $unregistered = $this->nominee($event,$actor,$division,['email'=>'unregistered@example.test']);
        $entry = function (CampNominee $nominee, CategoryEvent $category, array $state): void {
            $registration = Registration::factory()->create();
            $registration->players()->attach($nominee->player_id);
            CategoryEventRegistration::factory()->create($state + ['category_event_id'=>$category->id,'registration_id'=>$registration->id]);
        };
        foreach ([$paid,$pending] as $nominee) {
            $entry($nominee,$division,['payment_status_id'=>1,'status'=>'withdrawn','withdrawn_at'=>now()]);
        }
        $entry($paid,$division,['payment_status_id'=>1]);
        $entry($pending,$division,['payment_status_id'=>0]);
        $order = \App\Models\RegistrationOrder::create(['user_id'=>$actor->id,'pay_status'=>0,'status'=>'pending','total_fee'=>450]);
        DB::table('registration_order_items')->insert(['order_id'=>$order->id,'player_id'=>$pending->player_id,'category_event_id'=>$division->id,'item_price'=>450]);
        $entry($unregistered,$otherDivision,['payment_status_id'=>1]);
        $entry($unregistered,$foreignDivision,['payment_status_id'=>1]);
        $service = app(EventCommunicationService::class);
        $rows = $service->entries($event,$actor)->where('category_event_id',$division->id);
        foreach ([[$paid,'paid_confirmed'],[$pending,'accepted_pending_payment']] as [$nominee,$status]) {
            $merged = $rows->where('key','player:'.$nominee->player_id);
            $this->assertNotEmpty($merged);
            $this->assertTrue($merged->every(fn($row)=>$row['nominated'] && $row['registered'] && $row['status']===$status));
        }
        $untouched = $rows->where('key','player:'.$unregistered->player_id)->sole();
        $this->assertTrue($untouched['nominated']); $this->assertFalse($untouched['registered']);
        $this->assertSame('not_registered',$untouched['status']);
        foreach (['paid'=>'paid@example.test','payment_pending'=>'pending@example.test'] as $filter=>$email) {
            $plan = $service->plan($event,$actor,$this->audienceOptions(['scope'=>'nominations','filter'=>$filter,'category_event_id'=>$division->id]),'S','B');
            $this->assertSame([$email],array_column($plan['recipients'],'email'));
            $this->assertCount(1,$plan['recipients'][0]['player_keys']);
        }
        $batch = $service->preview($event,$actor,$this->audienceOptions(['scope'=>'nominations','category_event_id'=>$division->id]),'S','B');
        $this->assertCount(3,$batch->recipients);
        $this->assertSame(3,$service->approve($batch,$actor,false)['queued']);
        $this->assertDatabaseCount('bulk_email_logs',3);
        Mail::assertNothingSent();
    }
}
