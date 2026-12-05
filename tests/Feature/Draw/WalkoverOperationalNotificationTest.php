<?php

namespace Tests\Feature\Draw;

use App\Jobs\SendMatchResultNotification;
use App\Mail\MatchResultMail;
use App\Models\{CategoryEvent, Draw, Event, Fixture, MatchResultNotification, Player, Registration, User};
use App\Services\Draw\FlexibleMonradService;
use App\Services\MatchResultNotificationService;
use Illuminate\Foundation\Testing\{DatabaseTruncation, RefreshDatabaseState};
use Illuminate\Support\Facades\{DB, Mail};
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WalkoverOperationalNotificationTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:') {
            RefreshDatabaseState::$migrated = false;
            $this->beforeApplicationDestroyed(function (): void {
                RefreshDatabaseState::$migrated = false;
                RefreshDatabaseState::$inMemoryConnections = [];
            });
        }
    }

    private function draw(): array
    {
        $event = Event::factory()->create(['published' => true, 'result_notifications_enabled' => true]);
        $category = CategoryEvent::factory()->create(['event_id' => $event->id]);
        $draw = Draw::factory()->create(['event_id' => $event->id, 'category_event_id' => $category->id, 'published' => false, 'locked' => false]);
        $draw->settings()->create(['workflow' => 'custom_monrad', 'num_sets' => 1]);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $actor = User::factory()->create()->assignRole('admin');
        $event->admins()->attach($actor);
        $this->actingAs($actor);
        $registrations = Registration::factory()->count(4)->create();
        foreach ($registrations as $index => $registration) {
            $registration->players()->attach(Player::factory()->create(['email' => 'player'.$index.'@example.test']));
            $registration->categoryEvents()->attach($category->id, ['status' => 'registered', 'payment_status_id' => 1]);
        }
        $slots = [];
        foreach (['aa', 'ab', 'ba', 'bb'] as $index => $path) $slots[$path] = ['type' => 'player', 'id' => $registrations[$index]->id];
        $service = app(FlexibleMonradService::class);
        $service->save($draw, ['size' => 4, 'slots' => $slots], 0);
        $record = $service->generate($draw, 1);
        $draw->update(['published' => true]);
        return [$draw, $record, $registrations];
    }

    public function test_unscheduled_walkover_notifies_both_sides_after_thirty_minutes_with_deduplicated_contacts_and_tailored_copy(): void
    {
        $this->freezeTime();
        Mail::fake();
        [$draw, $record, $registrations] = $this->draw();
        $registrations[0]->players->first()->update(['email_2' => ' SHARED@example.test ', 'email_3' => 'extra@example.test']);
        $registrations[1]->players->first()->update(['email_2' => 'shared@example.test']);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $service = app(FlexibleMonradService::class);
        $service->score($draw, $fixture->id, null, 2, false, null, (int) $fixture->registration2_id);
        $this->assertSame(4, MatchResultNotification::count());
        $this->assertSame([now()->addMinutes(30)->timestamp], DB::table('jobs')->distinct()->pluck('available_at')->map(fn ($time) => (int) $time)->all());
        $given = MatchResultNotification::where('recipient', 'player0@example.test')->firstOrFail();
        $received = MatchResultNotification::where('recipient', 'player1@example.test')->firstOrFail();
        $shared = MatchResultNotification::where('recipient', 'shared@example.test')->firstOrFail();
        $this->assertStringContainsString('Walkover given', (new MatchResultMail($given))->subjectLine());
        $this->assertStringContainsString('Walkover received', (new MatchResultMail($received))->subjectLine());
        $this->assertStringContainsString('both players', (new MatchResultMail($shared))->body([]));
        $service->score($draw, $fixture->id, null, $record->fresh()->revision, false, null, (int) $fixture->registration2_id);
        $this->assertSame(4, MatchResultNotification::count());
        $registrations[0]->players->first()->update(['email' => 'replacement@example.test']);
        $this->assertFalse(app(MatchResultNotificationService::class)->current($given));
        (new SendMatchResultNotification($given->id))->handle(app(MatchResultNotificationService::class));
        $this->assertSame('superseded', $given->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_future_definite_pair_notifies_once_after_absence_and_later_double_absence_revokes_it(): void
    {
        $this->freezeTime();
        [$draw, $record] = $this->draw();
        $service = app(FlexibleMonradService::class);
        $first = Fixture::findOrFail($record->fixture_map['main_a']);
        $service->score($draw, $first->id, null, 2, false, null, (int) $first->registration2_id, null, 'event');
        $placementId = $record->fixture_map['place_3'];
        $this->assertSame(0, MatchResultNotification::where('fixture_id', $placementId)->count());
        $other = Fixture::findOrFail($record->fixture_map['main_b']);
        $service->score($draw, $other->id, [[6, 2]], $record->fresh()->revision, false);
        $notice = MatchResultNotification::where('fixture_id', $placementId)->where('recipient', 'player0@example.test')->firstOrFail();
        $this->assertSame(2, MatchResultNotification::where('fixture_id', $placementId)->count());
        $this->assertSame('walkover', $notice->snapshot['result_type']);
        $this->assertSame((int) $first->registration1_id, $notice->snapshot['automatic_walkover']['unavailable']);
        $this->assertTrue(app(MatchResultNotificationService::class)->current($notice));
        $this->assertNull(Fixture::findOrFail($placementId)->registration1_id);
        $service->reconcileWithdrawals($draw, $record->fresh()->revision);
        $this->assertSame(2, MatchResultNotification::where('fixture_id', $placementId)->count());
        $service->score($draw, $other->id, null, $record->fresh()->revision, false, null, (int) $other->registration1_id, null, 'event');
        $this->assertFalse(app(MatchResultNotificationService::class)->current($notice));
        $this->assertNull(Fixture::findOrFail($placementId)->winner_registration);
        $this->assertSame(2, MatchResultNotification::where('fixture_id', $placementId)->count());
    }

    public function test_retirement_keeps_partial_score_and_event_gates_and_rollback_suppress_notifications(): void
    {
        $this->freezeTime();
        [$draw, $record] = $this->draw();
        $service = app(FlexibleMonradService::class);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        DB::beginTransaction();
        $service->score($draw, $fixture->id, [[3, 2]], 2, false, null, null, (int) $fixture->registration1_id);
        $this->assertSame(2, MatchResultNotification::count());
        $this->assertSame(0, DB::table('jobs')->count());
        DB::rollBack();
        $this->assertSame(0, MatchResultNotification::count());
        $service->score($draw, $fixture->id, [[3, 2]], 2, false, null, null, (int) $fixture->registration1_id);
        $notice = MatchResultNotification::firstOrFail();
        $this->assertSame([[3, 2]], $notice->snapshot['sets']);
        $this->assertSame('retired', $notice->snapshot['result_type']);
        $this->assertSame([now()->addMinutes(30)->timestamp], DB::table('jobs')->distinct()->pluck('available_at')->map(fn ($time) => (int) $time)->all());
        $draw->event->update(['result_notifications_enabled' => false]);
        $this->assertFalse(app(MatchResultNotificationService::class)->current($notice));
    }

    public function test_both_absent_never_queues_transient_future_award_and_overlapping_player_alias_is_not_notified(): void
    {
        [$draw, $record, $registrations] = $this->draw();
        $service = app(FlexibleMonradService::class);
        foreach (['main_a', 'main_b'] as $key) {
            $fixture = Fixture::findOrFail($record->fixture_map[$key]);
            $service->score($draw, $fixture->id, null, $record->fresh()->revision, false, null, (int) $fixture->registration2_id, null, 'event');
        }
        $this->assertSame(0, MatchResultNotification::where('fixture_id', $record->fixture_map['place_3'])->count());
        $this->assertNull(Fixture::findOrFail($record->fixture_map['place_3'])->winner_registration);
        $alias = Registration::factory()->create();
        $alias->players()->attach($registrations[1]->players->first()->id);
        $alias->categoryEvents()->attach($draw->category_event_id);
        $invalid = Fixture::factory()->create(['draw_id' => $draw->id, 'registration1_id' => $registrations[1]->id,
            'registration2_id' => $alias->id, 'match_status' => 3, 'winner_registration' => $registrations[1]->id]);
        app(MatchResultNotificationService::class)->record($invalid);
        $this->assertSame(0, MatchResultNotification::where('fixture_id', $invalid->id)->count());
        $invalid->update(['match_status' => 5]);
        $this->assertNull(app(MatchResultNotificationService::class)->snapshot($invalid));
    }

    public function test_scheduled_automatic_walkover_preserves_both_contacts_after_booking_clear_and_passes_managed_mail_guard(): void
    {
        $this->freezeTime();
        [$draw, $record] = $this->draw();
        $service = app(FlexibleMonradService::class);
        foreach (['main_a', 'main_b'] as $key) {
            $fixture = Fixture::findOrFail($record->fixture_map[$key]);
            $service->score($draw, $fixture->id, [[6, 2]], $record->fresh()->revision, false);
        }
        $placement = Fixture::findOrFail($record->fixture_map['place_3']);
        $this->assertNotNull($placement->registration1_id);
        $this->assertNotNull($placement->registration2_id);
        $venue = \App\Models\Venue::forceCreate(['name' => 'Operational notice court']);
        \App\Models\OrderOfPlay::create(['fixture_id' => $placement->id, 'draw_id' => $draw->id,
            'venue_id' => $venue->id, 'court' => '1', 'time' => now()->addHour()->format('Y-m-d H:i:s')]);
        $first = Fixture::findOrFail($record->fixture_map['main_a']);
        $service->score($draw, $first->id, null, $record->fresh()->revision, false, null, (int) $first->registration2_id, null, 'event');
        $this->assertSame(0, $placement->orderOfPlay()->count());
        $this->assertSame(2, MatchResultNotification::where('fixture_id', $placement->id)->count());
        $notice = MatchResultNotification::where('fixture_id', $placement->id)->where('recipient', 'player3@example.test')->firstOrFail();
        $this->assertSame([now()->addMinutes(30)->timestamp], DB::table('jobs')->distinct()->pluck('available_at')->map(fn ($time) => (int) $time)->all());
        $this->travel(30)->minutes();
        $this->mock(\App\Services\MailAccountManager::class)->shouldReceive('getMailer')->once()->andReturn('array');
        $job = new SendMatchResultNotification($notice->id);
        $job->handle(app(MatchResultNotificationService::class));
        $job->handle(app(MatchResultNotificationService::class));
        $this->assertSame('sent', $notice->fresh()->status);
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Walkover received', $messages->first()->getOriginalMessage()->getSubject());
    }

    public function test_direct_notification_record_rejects_interpro_carried_result_and_skipped_standard_challenge(): void
    {
        [$draw, , $registrations] = $this->draw();
        $format = \App\Services\Draw\InterproRoundRobinFormat::class;
        $source = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'MAIN', 'match_nr' => 2001,
            'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id,
            'match_status' => 1, 'winner_registration' => $registrations[0]->id]);
        $source->fixtureResults()->create(['set_nr' => 1, 'registration1_score' => 6, 'registration2_score' => 2]);
        $target = Fixture::factory()->create(['draw_id' => $draw->id, 'stage' => 'PLATE', 'match_nr' => 3007,
            'registration1_id' => $registrations[0]->id, 'registration2_id' => $registrations[1]->id,
            'match_status' => 0, 'winner_registration' => $registrations[0]->id]);
        $draw->settings()->update(['workflow' => 'round_robin_playoffs', 'preset_key' => $format::PRESET,
            'playoff_config' => [['trials_confirmed' => true, 'trials_carries' => [$target->id => [
                'source' => $source->id, 'fingerprint' => (new \ReflectionMethod($format, 'fingerprint'))->invoke(null, $source->fresh())]]]]]);
        $this->assertSame((int) $registrations[0]->id, app(\App\Services\IndividualMatchOutcomeService::class)->winner($target->fresh()));
        app(MatchResultNotificationService::class)->record($target);
        $this->assertSame(0, MatchResultNotification::count());
        $this->assertSame(0, DB::table('jobs')->count());
        $target->update(['stage' => 'PC2', 'match_status' => 0]);
        $draw->settings()->update(['preset_key' => null, 'playoff_config' => [[
            \App\Services\Draw\PositionChallengeService::KEY => [2 => ['fixture_id' => $target->id, 'skipped_source_id' => $source->id]]]]]);
        app(MatchResultNotificationService::class)->record($target->fresh());
        $this->assertSame(0, MatchResultNotification::count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_correcting_a_walkover_restarts_thirty_minute_buffer_and_suppresses_the_original_notice(): void
    {
        $this->freezeTime();
        Mail::fake();
        [$draw, $record] = $this->draw();
        $service = app(FlexibleMonradService::class);
        $fixture = Fixture::findOrFail($record->fixture_map['main_a']);
        $service->score($draw, $fixture->id, null, 2, false, null, (int) $fixture->registration2_id);
        $old = MatchResultNotification::where('recipient', 'player0@example.test')->firstOrFail();
        $this->travel(10)->minutes();
        $service->score($draw, $fixture->id, [[2, 1]], $record->fresh()->revision, false, null, null, (int) $fixture->registration1_id);
        $latest = MatchResultNotification::where('recipient', 'player0@example.test')->where('revision', 2)->firstOrFail();
        $this->assertSame('retired', $latest->snapshot['result_type']);
        $this->assertSame([[2, 1]], $latest->snapshot['sets']);
        $this->assertSame([now()->addMinutes(30)->timestamp], DB::table('jobs')->orderByDesc('id')->limit(2)
            ->pluck('available_at')->map(fn ($time) => (int) $time)->unique()->values()->all());
        $this->travel(20)->minutes();
        (new SendMatchResultNotification($old->id))->handle(app(MatchResultNotificationService::class));
        $this->assertSame('superseded', $old->fresh()->status);
        Mail::assertNothingSent();
        $this->assertSame(2, DB::table('jobs')->where('available_at', '>', now()->timestamp)->count());
        $this->travel(10)->minutes();
        $this->mock(\App\Services\MailAccountManager::class)->shouldReceive('getMailer')->once()->andReturn('array');
        (new SendMatchResultNotification($latest->id))->handle(app(MatchResultNotificationService::class));
        Mail::assertSent(MatchResultMail::class, fn ($mail) => $mail->resultNotification->id === $latest->id
            && str_contains($mail->body([]), '2–1 RET'));
        Mail::assertSent(MatchResultMail::class, 1);
    }
}
