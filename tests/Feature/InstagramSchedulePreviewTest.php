<?php

namespace Tests\Feature;

use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use App\Models\User;
use App\Services\Marketing\InstagramWrapGraphic;
use App\Services\Marketing\WeeklyInstagramWrap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InstagramSchedulePreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(
            DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            || DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing'
        );
    }

    public function test_previews_render_their_own_graphics_and_captions_without_publishing(): void
    {
        $this->travelTo(Carbon::parse('2026-12-30 12:00', 'Africa/Johannesburg'));
        Http::preventStrayRequests();
        Role::findOrCreate('super-user', 'web');
        $url = fn (string $kind, ?int $id = null) => route('superadmin.marketing.instagram.scheduled', array_filter(['kind' => $kind, 'post' => $id]));
        $this->get($url('monthly'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url('friday'))->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('super-user'));

        $monthlyContent = [
            'automatic' => true,
            'ratings' => array_map(fn (string $label) => [
                'label' => $label,
                'comparison_start' => '2026-11-01',
                'date' => '2026-11-30',
                'players' => [['name' => 'Test Player', 'gender' => 'Girls', 'value' => '+8']],
            ], ['Red Ball', 'Orange Ball', 'Green/Yellow CTR']),
        ];
        $this->partialMock(WeeklyInstagramWrap::class, function ($mock) use ($monthlyContent) {
            $mock->shouldReceive('monthlyContent')
                ->once()->withArgs(fn ($date) => $date->toDateString() === '2026-11-01')->andReturn($monthlyContent);
            $mock->shouldReceive('fridayContent')
                ->once()->withArgs(fn ($date) => $date->toDateString() === '2027-01-04')->andReturn([
                    'automatic' => true, 'ratings' => [],
                    'entries' => [['name' => 'Fixture Friday Cup', 'closes' => '2027-01-05T18:00:00+02:00']],
                    'more_entries' => false,
                ]);
            $mock->shouldReceive('automaticContent')
                ->once()->withArgs(fn ($date) => $date->toDateString() === '2027-01-04')->andReturnNull();
        });

        $response = $this->get($url('monthly').'?month=2026-11')->assertOk()
            ->assertViewHas('status', 'History')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Preview from current data')
            ->assertSee('Saved ratings compared 1 Nov 2026 to 30 Nov 2026')
            ->assertSee('Green/Yellow CTR · 3 / 3')
            ->assertDontSee('Weekly wrap cover')
            ->assertDontSee('Approve and publish');
        if (function_exists('imagejpeg') && function_exists('imagettftext')) {
            $model = new InstagramMonthlyMoversPost(['month_of' => '2026-11-01', 'content' => $monthlyContent]);
            $response->assertSee('data:image/jpeg;base64,'.base64_encode(app(InstagramWrapGraphic::class)->jpeg($model, 1)), false);
        }
        $this->get($url('friday'))->assertOk()->assertSee('Fixture Friday Cup')->assertSee('4 Jan – 10 Jan 2027')
            ->assertSee('Friday Entry Deadlines')->assertSee('Monthly Biggest Movers')->assertSee('Event Wrap-Ups')
            ->assertSee('Entries closing next week · 1 / 1')->assertDontSee('Approve and publish');
        $this->get($url('weekly-auto'))->assertOk()->assertSee('No eligible saved ratings are available for this reporting week.');
        $this->assertDatabaseCount('instagram_monthly_movers_posts', 0);
        $this->assertDatabaseCount('instagram_friday_entries_posts', 0);
        $this->assertDatabaseCount('instagram_weekly_wraps', 0);
        Http::assertNothingSent();
    }

    public function test_weekly_schedules_follow_local_post_dates_and_keep_saved_history_separate(): void
    {
        Http::fake();
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        config(['instagram.weekly_auto_publish_from' => '2027-01-04', 'instagram.friday_auto_publish_from' => '2027-01-01',
            'instagram.login_mode' => 'unified', 'instagram.username' => 'capetennis1']);
        $this->mock(\App\Services\Marketing\InstagramWrapPublisher::class)->shouldReceive('ready')->andReturnTrue();
        $monday = ['automatic' => true, 'entries' => [], 'results' => [], 'ratings' => [
            ['label' => 'Green/Yellow CTR U10', 'date' => '2026-12-30', 'players' => [['name' => 'Example Player', 'gender' => 'Girls', 'value' => '40.00']]],
        ]];
        $friday = ['automatic' => true, 'ratings' => [], 'more_entries' => false,
            'entries' => [['name' => 'Friday Fixture', 'closes' => '2027-01-05T18:00:00+02:00']]];
        $this->partialMock(WeeklyInstagramWrap::class, function ($mock) use ($monday, $friday) {
            foreach (['automaticContent' => $monday, 'fridayContent' => $friday] as $method => $content) {
                $mock->shouldReceive($method)->andReturnUsing(fn ($week) => $week->toDateString() === '2027-01-04' ? $content : null);
            }
        });
        foreach (['friday' => '2027-01-01', 'weekly-auto' => '2027-01-04'] as $kind => $day) {
            $url = route('superadmin.marketing.instagram.scheduled', ['kind' => $kind]);
            $weekly = $kind === 'weekly-auto';
            $this->travelTo(Carbon::parse('2026-12-30 12:00', 'Africa/Johannesburg'));
            $this->get($url)->assertOk()->assertSee('Previous weeks')->assertSee('Upcoming post')
                ->assertViewHas('publishDate', fn ($date) => $date->toDateString() === $day)
                ->assertViewHas('status', 'Ready')->assertSee($weekly ? 'Manage manual drafts' : 'Friday Fixture')
                ->assertSee($weekly ? 'Weekly wrap cover · 1 / 2' : 'Entries closing next week · 1 / 1')
                ->assertSee($weekly ? '28 Dec – 3 Jan 2027' : '4 Jan – 10 Jan 2027');
            foreach (['2027-01-11', '2027-01-03', '2027-01-04&post=1', 'invalid'] as $invalid) {
                $this->get($url.'?week='.$invalid)->assertNotFound();
            }
            $this->get($url.'?week=2026-12-28')->assertViewHas('status', 'History')->assertSee('No published automatic post');
            $this->travelTo(Carbon::parse($day.' 09:01', 'Africa/Johannesburg'));
            $this->get($url)->assertViewHas('status', 'Scheduled')->assertViewHas('period', fn ($week) => $week->toDateString() === '2027-01-11');
            $this->travelTo(Carbon::parse($day.' 08:02', 'Africa/Johannesburg'));
            $this->get($url)->assertViewHas('status', 'Ready');
            $model = $weekly ? new InstagramWeeklyWrap : new InstagramFridayEntriesPost;
            $this->assertDatabaseCount($model->getTable(), 0);
            $row = $model->create(['week_of' => '2027-01-04', 'content' => $weekly ? $monday : $friday, 'status' => 'publishing', 'container_id' => '123']);
            if ($weekly) {
                $row->update(['content' => ['entries' => [['name' => 'Private draft']]]]);
                $this->get($url)->assertViewHas('status', 'Blocked')->assertDontSee('Private draft');
                $this->travelTo(Carbon::parse($day.' 09:10', 'Africa/Johannesburg'));
                $this->get($url)->assertViewHas('period', fn ($week) => $week->toDateString() === '2027-01-11');
                $row->update(['content' => $monday]);
            }
            $this->travelTo(Carbon::parse($day.' 09:10', 'Africa/Johannesburg'));
            $this->get($url)->assertViewHas('status', 'Publishing');
            $row->update(['status' => 'published']);
            $this->get($url)->assertViewHas('status', 'Scheduled');
            $this->get($url.'?week=2027-01-04')->assertViewHas('status', 'Published')->assertSee('Back to upcoming post');
        }
        Http::assertNothingSent();
    }

    public function test_upcoming_preview_tracks_the_sast_window_without_publishing(): void
    {
        Http::fake();
        Role::findOrCreate('super-user', 'web');
        $url = route('superadmin.marketing.instagram.scheduled', ['kind' => 'monthly']);
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $this->travelTo(Carbon::parse('2026-12-29 14:00', 'Africa/Johannesburg'));
        config(['instagram.monthly_auto_publish_from' => '2027-01-01', 'instagram.login_mode' => 'unified', 'instagram.username' => 'capetennis1']);
        $this->mock(\App\Services\Marketing\InstagramWrapPublisher::class)->shouldReceive('ready')->andReturnTrue();
        $content = ['automatic' => true, 'ratings' => [[
            'label' => 'Green/Yellow CTR', 'baseline' => '2026-11-30', 'comparison_start' => '2026-12-01', 'date' => '2026-12-31',
            'recalculated' => 'Recalculated CTR gains', 'players' => [['name' => 'Test Player', 'gender' => 'Girls', 'value' => '+1.1000']],
        ]]];
        $this->partialMock(WeeklyInstagramWrap::class, function ($mock) use ($content) {
            $mock->shouldReceive('monthlyContent')->andReturnUsing(fn ($date) => $date->toDateString() === '2026-12-01' ? $content : null);
        });
        $this->get($url)->assertOk()->assertSee('Upcoming post')->assertSee('Previous months')
            ->assertViewHas('status', 'Ready')->assertSee('Ready')->assertSee('December 2026')
            ->assertViewHas('publishDate', fn ($date) => $date->toDateString() === '2027-01-01')
            ->assertSee('Recalculated CTR gains from 1 Dec 2026 to 31 Dec 2026')
            ->assertViewHas('slides', fn ($slides) => count($slides) === 1);
        foreach (['2027-01', '2025-11', '2026-13', '2026-11&post=1', 'invalid'] as $invalid) {
            $this->get($url.'?month='.$invalid)->assertNotFound();
        }
        config(['instagram.monthly_auto_publish_from' => null]);
        $this->get($url)->assertViewHas('status', 'Blocked');
        config(['instagram.monthly_auto_publish_from' => '2027-01-01']);
        $this->travelTo(Carbon::parse('2027-01-01 09:01', 'Africa/Johannesburg'));
        $this->get($url)->assertViewHas('status', 'Scheduled')
            ->assertViewHas('publishDate', fn ($date) => $date->toDateString() === '2027-02-01');
        $this->travelTo(Carbon::parse('2027-01-01 08:02', 'Africa/Johannesburg'));
        $this->get($url)->assertViewHas('status', 'Ready')->assertSee('December 2026');
        $this->assertDatabaseCount('instagram_monthly_movers_posts', 0);
        $saved = InstagramMonthlyMoversPost::create(['month_of' => '2026-12-01', 'status' => 'publishing', 'content' => $content]);
        $this->get($url)->assertViewHas('status', 'Publishing');
        $saved->update(['status' => 'published']);
        $this->get($url)->assertViewHas('status', 'Scheduled')->assertViewHas('publishDate', fn ($date) => $date->toDateString() === '2027-02-01');
        $this->get($url.'?month=2026-12')->assertViewHas('status', 'Published')->assertSee('Recalculated CTR gains from');
        Http::assertNothingSent();
    }

    public function test_saved_posts_are_bound_to_the_selected_schedule(): void
    {
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $saved = InstagramFridayEntriesPost::create([
            'week_of' => '2027-01-04',
            'status' => 'published',
            'content' => [
                'automatic' => true,
                'ratings' => [],
                'entries' => [['name' => 'Saved Friday Cup', 'closes' => '2027-01-05T18:00:00+02:00']],
                'more_entries' => false,
            ],
        ]);
        $this->get(route('superadmin.marketing.instagram.scheduled', ['kind' => 'friday', 'post' => $saved->id]))
            ->assertOk()->assertSee('Saved posts')->assertSee('Published')->assertSee('Saved Friday Cup');
        $this->get(route('superadmin.marketing.instagram.scheduled', ['kind' => 'monthly', 'post' => $saved->id]))
            ->assertNotFound();
        $manual = InstagramWeeklyWrap::create([
            'week_of' => '2027-01-04',
            'content' => ['ratings' => [], 'entries' => [], 'results' => []],
        ]);
        $this->get(route('superadmin.marketing.instagram.scheduled', ['kind' => 'weekly-auto', 'post' => $manual->id]))
            ->assertNotFound();
    }

    public function test_saved_unpublished_content_is_hidden_when_source_data_changes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-30 12:00', 'Africa/Johannesburg'));
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $content = [
            'automatic' => true, 'ratings' => [], 'more_entries' => false,
            'entries' => [['name' => 'Previously Eligible Cup', 'closes' => '2027-01-05T18:00:00+02:00']],
        ];
        $saved = InstagramFridayEntriesPost::create(['week_of' => '2027-01-04', 'status' => 'draft', 'content' => $content]);
        $this->partialMock(WeeklyInstagramWrap::class, function ($mock) use ($content) {
            $mock->shouldReceive('fridayContent')->withArgs(fn ($date) => $date->toDateString() === '2027-01-04')
                ->twice()->andReturn($content, null);
        });

        $url = route('superadmin.marketing.instagram.scheduled', ['kind' => 'friday', 'post' => $saved->id]);
        $this->get($url)->assertOk()->assertSee('Previously Eligible Cup');
        $this->get($url)->assertOk()->assertSee('its source data has changed')->assertDontSee('Previously Eligible Cup');
        $this->assertSame($content, $saved->refresh()->content);
    }
}
