<?php

namespace Tests\Feature;

use App\Models\CampConfiguration;
use App\Models\Event;
use App\Models\InstagramFridayEntriesPost;
use App\Models\SiteSetting;
use App\Services\Marketing\WeeklyInstagramWrap;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstagramFridayEntriesTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(
            DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            || DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing'
        );
    }

    public function test_friday_entries_use_local_closing_dates_and_skip_nonpublic_or_closed_registration(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01 08:05', WeeklyInstagramWrap::TIMEZONE));
        $week = CarbonImmutable::parse('2027-01-04', WeeklyInstagramWrap::TIMEZONE);
        $service = app(WeeklyInstagramWrap::class);
        DB::table('eventtypes')->insert(['id' => 91, 'name' => 'Friday event singles', 'type' => 1]);
        $this->assertNull($service->fridayContent($week));

        $before = $this->event('Current Sunday', '2027-01-03');
        $after = $this->event('Following Monday', '2027-01-11');
        $this->event('Closed registration', '2027-01-04', ['signUp' => false]);
        $this->event('Hidden event', '2027-01-04', ['published' => false]);
        $this->event('Results already published', '2027-01-04', ['results_published' => true]);
        $this->event('Postponed event', '2027-01-04', ['status' => 'postponed']);
        $sunday = $this->event('Last eligible Sunday', '2027-01-10');
        $monday = $this->event('Event starts later', '2027-02-04', ['deadline' => 31]);

        $content = $service->fridayContent($week);
        $this->assertSame([$monday->id, $sunday->id], array_column($content['entries'], 'id'));
        $this->assertSame(['2027-01-04T23:59:59+02:00', '2027-01-10T23:59:59+02:00'], array_column($content['entries'], 'closes'));
        $this->assertFalse($content['more_entries']);
        $this->assertNotContains($before->id, array_column($content['entries'], 'id'));
        $this->assertNotContains($after->id, array_column($content['entries'], 'id'));

        $post = new InstagramFridayEntriesPost(['week_of' => '2027-01-04', 'content' => $content]);
        $this->assertSame($content, $service->approvalContent($post));
        $this->assertStringContainsString('4 Jan 2027 – 10 Jan 2027 (SAST)', $service->caption($post));
        $this->assertStringContainsString('Event starts later · closes Mon 4 Jan, 23:59', $service->caption($post));
        $this->assertStringContainsString('Enter via the link in bio.', $service->caption($post));
        $monday->update(['signUp' => false]);
        $this->assertSame([$sunday->id], array_column($service->approvalContent($post)['entries'], 'id'));

        SiteSetting::set('registration_open', '0');
        $this->assertNull($service->approvalContent($post));
        SiteSetting::set('registration_open', '1');
        $this->travelTo(CarbonImmutable::parse('2027-01-02 08:05', WeeklyInstagramWrap::TIMEZONE));
        $this->assertNull($service->approvalContent($post));
    }

    public function test_friday_entries_follow_the_published_camp_deadline_and_exclude_invitation_only_events(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01 08:05', WeeklyInstagramWrap::TIMEZONE));
        DB::table('eventtypes')->insert(['id' => 92, 'name' => 'Friday camp events', 'type' => 3]);
        $open = $this->event('Open camp', '2027-02-04', ['eventType' => 92]);
        $invitation = $this->event('Invitation camp', '2027-02-04', ['eventType' => 92]);
        foreach ([$open->id => 'open_with_invitations', $invitation->id => 'invitation_only'] as $id => $method) {
            CampConfiguration::create([
                'event_id' => $id,
                'method' => $method,
                'registration_closes_at' => '2027-01-04 14:30:00',
                'divisions' => [],
                'revision' => (string) Str::uuid(),
                'updated_by' => 1,
            ]);
        }

        $service = app(WeeklyInstagramWrap::class);
        $content = $service->fridayContent(CarbonImmutable::parse('2027-01-04', WeeklyInstagramWrap::TIMEZONE));
        $this->assertSame([$open->id], array_column($content['entries'], 'id'));
        $this->assertSame($open->registrationClosesAt()->setTimezone(WeeklyInstagramWrap::TIMEZONE)->toIso8601String(), $content['entries'][0]['closes']);
    }

    public function test_friday_entries_keep_six_soonest_and_indicate_overflow(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01 08:05', WeeklyInstagramWrap::TIMEZONE));
        DB::table('eventtypes')->insert(['id' => 91, 'name' => 'Friday event singles', 'type' => 1]);
        $late = $this->event('Seventh deadline', '2027-01-10');
        $shown = [];
        foreach (range(1, 6) as $index) {
            $shown[] = $this->event('Event '.$index, '2027-01-04')->id;
        }

        $service = app(WeeklyInstagramWrap::class);
        $content = $service->fridayContent(CarbonImmutable::parse('2027-01-04', WeeklyInstagramWrap::TIMEZONE));
        $this->assertSame($shown, array_column($content['entries'], 'id'));
        $this->assertNotContains($late->id, array_column($content['entries'], 'id'));
        $this->assertTrue($content['more_entries']);
        $post = new InstagramFridayEntriesPost(['week_of' => '2027-01-04', 'content' => $content]);
        $this->assertStringContainsString('See more open events and enter via the link in bio.', $service->caption($post));
    }

    private function event(string $name, string $start, array $overrides = []): Event
    {
        return Event::factory()->create($overrides + [
            'name' => $name,
            'eventType' => 91,
            'start_date' => $start,
            'end_date' => $start,
            'deadline' => 0,
            'results_published' => false,
            'standings_published' => false,
        ]);
    }
}
