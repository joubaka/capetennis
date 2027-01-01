<?php

namespace Tests\Feature;

use App\Jobs\SendBulkEmailJob;
use App\Models\{BulkEmailLog, Player, PlayerFamilyRelationship, User};
use App\Services\{PlayerFamilyAccessService, PlayerNumberReminder, PlayerNumberRequirement, PlayerNumberService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\{Bus, Mail};
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mime\{Address, Email};
use Tests\TestCase;

class PlayerNumberReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $guardian;
    private Player $player;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Bus::fake();
        Role::findOrCreate('super-user', 'web');
        $this->staff = User::factory()->create()->assignRole('super-user');
        $this->guardian = User::factory()->create(['email' => 'family@example.test']);
        $this->player = Player::factory()->create([
            'dateOfBirth' => now()->subYears(11)->toDateString(), 'userId' => $this->guardian->id,
            'email_2' => 'extra@example.test',
        ]);
        app(PlayerFamilyAccessService::class)->verify($this->staff, $this->player, $this->guardian, 'guardian', 'Verified guardian relationship');
        $this->url = route('superadmin.player-numbers.reminders');
    }

    private function review(): array
    {
        app(PlayerNumberRequirement::class)->change($this->staff, true, 'initial');
        $preview = $this->actingAs($this->staff)->get($this->url)->assertOk()
            ->assertSee('family@example.test')->assertDontSee('extra@example.test');
        $this->assertDatabaseCount('bulk_email_logs', 0);

        return ['page' => 1, 'confirm' => '1', 'snapshot' => $preview->viewData('snapshot')];
    }

    public function test_preview_requires_activation_and_explicit_approval_and_rejects_stale_mailbox(): void
    {
        $this->actingAs($this->staff)->get($this->url)->assertStatus(409);
        $data = $this->review();
        $this->actingAs($this->guardian)->get($this->url)->assertForbidden();
        $this->post($this->url, $data)->assertForbidden();
        $this->actingAs($this->staff)->post($this->url, ['confirm' => '0'] + $data)->assertSessionHasErrors('confirm');
        $this->guardian->update(['email' => 'other@example.test']);
        $this->post($this->url, $data)->assertSessionHasErrors('snapshot');
        $this->assertDatabaseCount('bulk_email_logs', 0);
        Bus::assertNotDispatched(SendBulkEmailJob::class);
    }

    public function test_exact_reviewed_message_queues_once_and_switch_revision_invalidates_pending_mail(): void
    {
        $data = $this->review();
        $this->post($this->url, $data)->assertRedirect()->assertSessionHas('reminder_status');
        $this->post($this->url, $data)->assertSessionHasErrors('snapshot');
        Bus::assertDispatchedTimes(SendBulkEmailJob::class, 1);
        $log = BulkEmailLog::sole();
        $this->assertSame('family@example.test', $log->recipient_email);
        $log->update(['status' => 'sending']);
        $service = app(PlayerNumberReminder::class);
        $mail = $service->authorizedMailable($log);
        $this->assertStringContainsString(route('my.tennis.player-number.show', $this->player, false), $mail->body);
        $this->assertStringNotContainsString($this->player->dateOfBirth, $mail->body);
        $message = fn () => (new Email)->from(new Address($mail->fromAddress, $mail->fromName))
            ->replyTo($mail->replyToAddress)->to($log->recipient_email)->subject($mail->subjectLine)->html($mail->body);
        $event = fn ($email) => new MessageSending($email, ['player_number_reminder_log_id' => $log->id]);
        app('events')->dispatch($event($message()));
        try {
            app('events')->dispatch($event($message()->cc('extra@example.test')));
            $this->fail('Unreviewed recipient reached transport approval.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $switch = app(PlayerNumberRequirement::class);
        foreach ([false, true] as $enabled) {
            $switch->change($this->staff, $enabled, $switch->state()['revision']);
            $this->assertNull($service->authorizedMailable($log));
        }
        Mail::assertNothingOutgoing();
    }

    public function test_revoked_access_or_new_number_stops_queued_mail(): void
    {
        $data = $this->review();
        $this->post($this->url, $data)->assertRedirect();
        $log = BulkEmailLog::sole();
        $link = PlayerFamilyRelationship::sole();
        $link->update(['revoked_at' => now()]);
        $this->assertNull(app(PlayerNumberReminder::class)->authorizedMailable($log));
        $link->update(['revoked_at' => null]);
        $numbers = app(PlayerNumberService::class);
        $this->assertNotNull($numbers->submit($this->player, $this->guardian, $numbers->snapshot($this->player)));
        $this->assertNull(app(PlayerNumberReminder::class)->authorizedMailable($log));
    }

    public function test_expired_review_never_queues_mail(): void
    {
        $data = $this->review();
        $this->travel(16)->minutes();
        $this->post($this->url, $data)->assertSessionHasErrors('snapshot');
        $this->assertDatabaseCount('bulk_email_logs', 0);
        Bus::assertNotDispatched(SendBulkEmailJob::class);
    }
}
