<?php

namespace Tests\Feature;

use App\Jobs\SendHostingEnquiryNotification;
use App\Jobs\SendHostingEnquiryReply;
use App\Models\HostingEnquiryReply;
use App\Mail\HostingEnquiryMail;
use App\Models\HostingEnquiry;
use App\Models\HostingEnquiryNotification;
use App\Models\User;
use App\Services\MailAccountManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HostingEnquiryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        config(['cache.default' => 'array', 'app.url' => 'https://tennis.example.test']);
        foreach ([
            '2013_01_01_000000_create_base_schema_for_testing.php',
            '2026_12_15_120000_add_calendar_region_to_events.php',
            '2026_12_15_130000_create_calendar_regions.php',
            '2026_12_30_100000_create_instagram_growth_tables.php',
            '2027_01_01_130000_create_hosting_enquiries_table.php',
            '2027_01_01_140000_create_hosting_enquiry_notifications_table.php',
            '2027_01_01_150000_create_hosting_enquiry_replies_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        Schema::table('category_event_registrations', fn ($table) => $table->softDeletes());
        Schema::create('event_mail_issues', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->timestamp('read_at')->nullable();
        });
        Schema::create('site_settings', function ($table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
        Mail::fake();
        Bus::fake();
    }

    private function form(): array
    {
        $token = $this->get(route('hosting-enquiries.create'))->assertOk()->viewData('submissionToken');

        return [
            'submission_token' => $token, 'contact_name' => 'Local Coach', 'email' => 'coach?team@example.test',
            'region' => 'Outside calendar regions', 'town' => 'Local Town', 'event_type' => 'CTR',
            'details' => '<script>test()</script>', 'status' => 'closed',
        ];
    }

    public function test_guest_enquiry_is_private_and_duplicate_posts_are_safe(): void
    {
        $form = $this->form();
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('hosting-enquiries.store'), $form)->assertRedirect(route('hosting-enquiries.create'))->assertSessionHas('hosting_enquiry_success');
        }
        $enquiry = HostingEnquiry::sole();
        $this->assertSame('new', $enquiry->status);
        $this->assertSame('Outside calendar regions', $enquiry->region);
        $this->get(route('hosting-enquiries.index'))->assertRedirect();
        $this->get(route('hosting-enquiries.show', $enquiry))->assertRedirect();
        Bus::assertDispatchedTimes(SendHostingEnquiryNotification::class, 1);
        $this->patch(route('hosting-enquiries.update', $enquiry), ['status' => 'closed'])->assertRedirect();
        $this->assertSame('new', $enquiry->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_invalid_or_automated_submissions_do_not_create_enquiries(): void
    {
        $form = $this->form();
        $this->from(route('hosting-enquiries.create'))->post(route('hosting-enquiries.store'), [
            'region' => ['invalid'], 'email' => 'invalid', 'event_type' => 'Invalid', 'phone' => 'invalid',
        ] + $form)->assertSessionHasErrors(['region', 'email', 'event_type', 'phone']);
        $this->get(route('hosting-enquiries.create'))->assertOk();
        $this->post(route('hosting-enquiries.store'), ['website' => 'spam'] + $form)->assertSessionHasErrors('website');
        $this->post(route('hosting-enquiries.store'), ['submission_token' => (string) Str::uuid()] + $form)->assertSessionHasErrors('submission_token');
        $this->assertDatabaseCount('hosting_enquiries', 0);
        Bus::assertNotDispatched(SendHostingEnquiryNotification::class);
    }

    public function test_mail_is_private_per_recipient_and_safe_to_replay(): void
    {
        Role::findOrCreate('super-user', 'web');
        $admin = User::factory()->create()->assignRole('super-user');
        $revoked = User::factory()->create()->assignRole('super-user');
        User::factory()->create();
        $form = $this->form();
        $form['email'] = 'organiser@example.test';
        $form['contact_name'] = 'Untrusted name https://example.test';
        foreach ([1, 2] as $attempt) {
            $this->post(route('hosting-enquiries.store'), $form)->assertSessionHas('hosting_enquiry_success');
        }
        $enquiry = HostingEnquiry::sole();
        Bus::assertDispatchedTimes(SendHostingEnquiryNotification::class, 3);
        $this->assertDatabaseCount('hosting_enquiry_notifications', 3);
        $revoked->removeRole('super-user');
        $accounts = \Mockery::mock(MailAccountManager::class);
        $accounts->shouldReceive('getMailer')->twice()->andReturn('array');
        foreach (HostingEnquiryNotification::all() as $notification) {
            Bus::assertDispatched(SendHostingEnquiryNotification::class, fn ($job) => $job->notificationId === $notification->id);
            $job = new SendHostingEnquiryNotification($notification->id);
            $job->handle($accounts);
            $job->handle($accounts);
            $this->assertSame($notification->admin_id === $revoked->id ? 'skipped' : 'sent', $notification->fresh()->status);
        }
        Mail::assertSent(HostingEnquiryMail::class, 2);
        foreach ([[$admin->email, true], [$form['email'], false]] as [$email, $isAdmin]) {
            Mail::assertSent(HostingEnquiryMail::class, function ($mail) use ($email, $isAdmin, $enquiry) {
                if ($mail->forAdmin !== $isAdmin) {
                    return false;
                }
                $this->assertTrue($mail->hasTo($email));
                $this->assertCount(1, $mail->to);
                $this->assertEmpty($mail->cc);
                $this->assertEmpty($mail->bcc);
                $html = $mail->render();
                if ($isAdmin) {
                    $this->assertStringContainsString(config('app.url').route('hosting-enquiries.show', $enquiry, false), $html);
                } else {
                    $this->assertStringNotContainsString('superadmin', $html);
                    $this->assertStringNotContainsString('Untrusted name', $html);
                    $this->assertStringNotContainsString('test()', $html);
                }
                return true;
            });
        }
    }

    public function test_one_queue_failure_does_not_block_other_recipients(): void
    {
        Role::findOrCreate('super-user', 'web');
        $admin = User::factory()->create()->assignRole('super-user');
        $form = $this->form();
        $attempts = [];
        Bus::shouldReceive('dispatch')->twice()->andReturnUsing(function (SendHostingEnquiryNotification $job) use (&$attempts) {
            $attempts[] = $job->notificationId;
            if (count($attempts) === 1) {
                throw new \RuntimeException('Queue unavailable');
            }
        });
        $this->post(route('hosting-enquiries.store'), $form)->assertSessionHas('hosting_enquiry_success');
        $this->assertSame('new', HostingEnquiry::sole()->status);
        $this->assertDatabaseHas('hosting_enquiry_notifications', ['id' => $attempts[0], 'admin_id' => null, 'status' => 'needs_review']);
        $this->assertDatabaseHas('hosting_enquiry_notifications', ['id' => $attempts[1], 'admin_id' => $admin->id, 'status' => 'queued']);
    }

    public function test_failed_transport_does_not_lose_the_enquiry_or_retry_automatically(): void
    {
        $this->post(route('hosting-enquiries.store'), $this->form())->assertSessionHas('hosting_enquiry_success');
        $notification = HostingEnquiryNotification::sole();
        $accounts = \Mockery::mock(MailAccountManager::class);
        $accounts->shouldReceive('getMailer')->once()->andThrow(new \RuntimeException('Unavailable'));
        $job = new SendHostingEnquiryNotification($notification->id);
        try {
            $job->handle($accounts);
        } catch (\RuntimeException $error) {
            $this->assertSame('Unavailable', $error->getMessage());
        }
        $job->handle($accounts);
        $this->assertSame('needs_review', $notification->fresh()->status);
        $this->assertSame('new', HostingEnquiry::sole()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_confirmation_limit_preserves_admin_notifications(): void
    {
        Role::findOrCreate('super-user', 'web');
        User::factory()->create()->assignRole('super-user');
        foreach (range(1, 4) as $attempt) {
            $this->post(route('hosting-enquiries.store'), $this->form())->assertSessionHas('hosting_enquiry_success');
        }
        $accounts = \Mockery::mock(MailAccountManager::class);
        $accounts->shouldReceive('getMailer')->andReturn('array');
        foreach (HostingEnquiryNotification::orderBy('id')->get() as $notification) {
            (new SendHostingEnquiryNotification($notification->id))->handle($accounts);
        }
        $this->assertSame(4, HostingEnquiryNotification::whereNotNull('admin_id')->where('status', 'sent')->count());
        $this->assertSame(3, HostingEnquiryNotification::whereNull('admin_id')->where('status', 'sent')->count());
        Mail::assertSent(HostingEnquiryMail::class, 7);
    }

    public function test_rollback_cannot_dispatch_any_enquiry_mail(): void
    {
        $form = $this->form();
        DB::beginTransaction();
        try {
            $this->post(route('hosting-enquiries.store'), $form)->assertSessionHas('hosting_enquiry_success');
            $this->assertDatabaseCount('hosting_enquiry_notifications', 1);
            Bus::assertNotDispatched(SendHostingEnquiryNotification::class);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('hosting_enquiry_notifications', 0);
        Bus::assertNotDispatched(SendHostingEnquiryNotification::class);
    }

    public function test_only_super_users_can_review_and_filter_enquiries(): void
    {
        $this->actingAs(User::factory()->create());
        $this->post(route('hosting-enquiries.store'), ['event_type' => 'Other'] + $this->form())->assertSessionHas('hosting_enquiry_success');
        $enquiry = HostingEnquiry::sole();
        $index = route('hosting-enquiries.index');
        $show = route('hosting-enquiries.show', $enquiry);
        $update = route('hosting-enquiries.update', $enquiry);
        Role::findOrCreate('admin', 'web');
        $this->actingAs(User::factory()->create()->assignRole('admin'))->get($index)->assertForbidden();
        $this->patch($update, ['status' => 'closed'])->assertForbidden();
        $this->get($show)->assertForbidden();
        $this->assertSame('new', $enquiry->fresh()->status);

        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'))->get($index)
            ->assertOk()->assertSee('mailto:coach%3Fteam@example.test', false)->assertSee($enquiry->email)->assertSee($enquiry->details)->assertDontSee($enquiry->details, false);
        $this->get($show)->assertOk()->assertSee($enquiry->email)->assertSee('Save status');
        $this->get(route('hosting-enquiries.show', 99999))->assertNotFound();
        $this->patch($update, ['status' => 'approved'])->assertSessionHasErrors('status');
        $this->patch($update, ['status' => 'contacted', 'email' => 'changed@example.test'])->assertSessionHas('success');
        $this->assertSame('contacted', $enquiry->fresh()->status);
        $this->assertSame($enquiry->email, $enquiry->fresh()->email);
        $this->get($index.'?status=new')->assertOk()->assertDontSee($enquiry->email);
        $this->get($index.'?status=contacted')->assertOk()->assertSee($enquiry->email);
        $this->get($show)->assertOk()->assertSee('value="contacted" selected', false);
        Bus::assertDispatchedTimes(SendHostingEnquiryNotification::class, 1);
    }

    private function replyScenario(): array
    {
        Role::findOrCreate('super-user', 'web');
        $admin = User::factory()->create()->assignRole('super-user');
        $this->post(route('hosting-enquiries.store'), ['email' => 'host@example.test'] + $this->form());
        $enquiry = HostingEnquiry::sole();
        $this->actingAs($admin);

        return [$admin, $enquiry, route('hosting-enquiries.reply', $enquiry), [
            'reply_body' => "Welcome!\n<em>When would you like to play?</em>",
            'reply_token' => $enquiry->replyToken($admin->id),
            'reply_enquiry_id' => (string) $enquiry->id,
            'recipient' => 'wrong@example.test',
        ]];
    }

    public function test_reply_is_bound_to_the_reviewed_enquiry_and_marks_contacted_only_after_send(): void
    {
        [$admin, $enquiry, $url, $data] = $this->replyScenario();
        $show = route('hosting-enquiries.show', $enquiry);
        $this->get(route('hosting-enquiries.index'))->assertOk()->assertSee('Send reply');
        $this->get($show)->assertOk()->assertSee($data['reply_token'])->assertSee('Send reply');
        $this->from($show)->post($url, $data)->assertRedirect($show)->assertSessionHas('success');
        $this->post($url, $data)->assertSessionHasErrors('reply_body');
        $reply = HostingEnquiryReply::sole();
        $this->assertSame('host@example.test', $reply->recipient);
        $this->assertSame($admin->id, $reply->admin_id);
        $this->assertSame('new', $enquiry->fresh()->status);
        $this->get($show)->assertOk()->assertSee('data-reply-pending')->assertDontSee('name="reply_body"', false);
        Bus::assertDispatchedTimes(SendHostingEnquiryReply::class, 1);

        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        $accounts = \Mockery::mock(MailAccountManager::class);
        $accounts->shouldReceive('getMailer')->once()->andReturn('array');
        $job = new SendHostingEnquiryReply($reply->id);
        $job->handle($accounts);
        $job->handle($accounts);
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertCount(1, $message->getTo());
        $this->assertSame($enquiry->email, $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('&lt;em&gt;', $message->getHtmlBody());
        $this->assertStringNotContainsString('superadmin', $message->getHtmlBody());
        $this->assertSame('sent', $reply->fresh()->status);
        $this->assertNotNull($reply->fresh()->sent_at);
        $this->assertSame('contacted', $enquiry->fresh()->status);
        $this->get($show)->assertOk()->assertSee('Reply sent')->assertSee('Send reply');
        $this->post($url, $data)->assertSessionHasErrors('reply_body');
        $this->assertDatabaseCount('hosting_enquiry_replies', 1);
    }

    public function test_replies_reject_unprivileged_stale_cross_enquiry_and_closed_submissions(): void
    {
        [$admin, $enquiry, $url, $data] = $this->replyScenario();
        auth()->guard()->forgetUser();
        $this->post($url, $data)->assertRedirect(route('login'));
        Role::findOrCreate('admin', 'web');
        $this->actingAs(User::factory()->create()->assignRole('admin'))->post($url, $data)->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('super-user'))->post($url, $data)->assertSessionHasErrors('reply_body');
        $this->actingAs($admin);
        $other = $enquiry->replicate();
        $other->submission_token = Str::uuid();
        $other->save();
        $this->post(route('hosting-enquiries.reply', $other), $data)->assertSessionHasErrors('reply_body');
        $this->post($url, ['reply_body' => ' '] + $data)->assertSessionHasErrors('reply_body');
        $enquiry->update(['email' => 'changed@example.test']);
        $this->post($url, $data)->assertSessionHasErrors('reply_body');
        $enquiry->status = 'closed';
        $enquiry->save();
        $data['reply_token'] = $enquiry->replyToken($admin->id);
        $this->post($url, $data)->assertSessionHasErrors('reply_body');
        $this->get(route('hosting-enquiries.show', $enquiry))->assertOk()->assertDontSee('name="reply_body"', false);
        $this->assertDatabaseCount('hosting_enquiry_replies', 0);
        Bus::assertNotDispatched(SendHostingEnquiryReply::class);
    }

    public function test_revocation_before_processing_prevents_reply_and_contacted_status(): void
    {
        [$admin, $enquiry, $url, $data] = $this->replyScenario();
        $this->post($url, $data)->assertSessionHas('success');
        $admin->removeRole('super-user');
        $reply = HostingEnquiryReply::sole();
        (new SendHostingEnquiryReply($reply->id))->handle(\Mockery::mock(MailAccountManager::class));
        $this->assertSame('skipped', $reply->fresh()->status);
        $this->assertSame('new', $enquiry->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_ajax_submission_and_worker_recheck_the_recipient(): void
    {
        [, $enquiry, $url, $data] = $this->replyScenario();
        $this->postJson($url, $data)->assertOk()->assertSee('data-reply-pending')->assertDontSee('<script>', false);
        $this->postJson($url, $data)->assertUnprocessable();
        $enquiry->update(['email' => 'replacement@example.test']);
        $reply = HostingEnquiryReply::sole();
        (new SendHostingEnquiryReply($reply->id))->handle(\Mockery::mock(MailAccountManager::class));
        $this->assertSame('skipped', $reply->fresh()->status);
        $this->assertSame('new', $enquiry->fresh()->status);
        $this->getJson(route('hosting-enquiries.show', $enquiry))->assertOk()->assertSee('Reply not sent');
        Mail::assertNothingOutgoing();
    }

    public function test_closure_during_transport_is_preserved(): void
    {
        [, $enquiry, $url, $data] = $this->replyScenario();
        $this->post($url, $data)->assertSessionHas('success');
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        $accounts = \Mockery::mock(MailAccountManager::class);
        $accounts->shouldReceive('getMailer')->once()->andReturnUsing(function () use ($enquiry) {
            $enquiry->status = 'closed';
            $enquiry->save();
            return 'array';
        });
        (new SendHostingEnquiryReply(HostingEnquiryReply::sole()->id))->handle($accounts);
        $this->assertSame('sent', HostingEnquiryReply::sole()->status);
        $this->assertSame('closed', $enquiry->fresh()->status);
    }

    public function test_null_mail_result_never_marks_an_enquiry_contacted(): void
    {
        [, $enquiry, $url, $data] = $this->replyScenario();
        $this->post($url, $data)->assertSessionHas('success');
        $accounts = \Mockery::mock(MailAccountManager::class);
        $accounts->shouldReceive('getMailer')->once()->andReturn('array');
        try {
            (new SendHostingEnquiryReply(HostingEnquiryReply::sole()->id))->handle($accounts);
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('not accepted', $error->getMessage());
        }
        $this->assertSame('needs_review', HostingEnquiryReply::sole()->status);
        $this->assertSame('new', $enquiry->fresh()->status);
    }

    public function test_reply_failure_is_not_contact_and_replaying_job_does_not_retry(): void
    {
        [, $enquiry, $url, $data] = $this->replyScenario();
        $this->post($url, $data)->assertSessionHas('success');
        $reply = HostingEnquiryReply::sole();
        $accounts = \Mockery::mock(MailAccountManager::class);
        $accounts->shouldReceive('getMailer')->once()->andThrow(new \RuntimeException('Unavailable'));
        $job = new SendHostingEnquiryReply($reply->id);
        try {
            $job->handle($accounts);
        } catch (\RuntimeException $error) {
            $this->assertSame('Unavailable', $error->getMessage());
        }
        $job->handle($accounts);
        $this->assertSame('needs_review', $reply->fresh()->status);
        $this->assertSame('new', $enquiry->fresh()->status);
        $this->get(route('hosting-enquiries.show', $enquiry))->assertSee('Delivery unconfirmed');
    }
}
