<?php

namespace Tests\Feature;

use App\Http\Controllers\Backend\WeeklyInstagramWrapController;
use App\Models\Event;
use App\Models\InstagramWeeklyWrap;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WeeklyInstagramWrapTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(
            DB::getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            || DB::getDriverName() === 'mysql' && DB::connection()->getDatabaseName() === 'ct_testing'
        );
    }

    public function test_monday_draft_is_idempotent_and_uses_public_events_in_the_correct_window(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 08:02', 'Africa/Johannesburg'));
        Http::preventStrayRequests();
        DB::table('eventtypes')->insertOrIgnore(['id' => 91, 'name' => 'Wrap singles', 'type' => 1]);
        $result = $this->event('Public result', ['start_date' => '2026-12-14', 'end_date' => null, 'results_published' => true]);
        $this->event('Unpublished results', ['end_date' => '2026-12-20', 'results_published' => false]);
        $this->event('Hidden event', ['end_date' => '2026-12-20', 'published' => false, 'results_published' => true]);
        $this->event('Old event', ['end_date' => '2026-12-13', 'results_published' => true]);
        $this->event('Monday event', ['end_date' => '2026-12-21', 'results_published' => true]);
        $entry = $this->event('Public entries', ['signUp' => true]);
        $this->event('Closed entries', ['signUp' => true, 'deadline' => 30]);
        $this->event('Cancelled entries', ['signUp' => true, 'status' => 'cancelled']);

        $this->artisan('marketing:instagram-wrap')->assertSuccessful();
        $this->artisan('marketing:instagram-wrap')->assertSuccessful();
        $wrap = InstagramWeeklyWrap::sole();
        $this->assertSame('2026-12-21', $wrap->week_of);
        $this->assertSame([$result->id], array_column($wrap->content['results'], 'id'));
        $this->assertSame([$entry->id], array_column($wrap->content['entries'], 'id'));
        $this->assertSame('draft', $wrap->status);
        Http::assertNothingSent();
    }

    public function test_publication_requires_current_approved_preview_and_cannot_be_repeated(): void
    {
        if (! function_exists('imagejpeg')) {
            $this->markTestSkipped('Requires the application JPEG renderer.');
        }
        $this->travelTo(Carbon::parse('2026-12-21 08:02', 'Africa/Johannesburg'));
        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.account' => '123',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
        ]);
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.instagram.com/v27.0/123/media' => Http::response(['id' => '111']),
            'https://graph.instagram.com/v27.0/123/media_publish' => Http::response(['id' => '222']),
        ]);

        DB::table('eventtypes')->insertOrIgnore(['id' => 91, 'name' => 'Wrap singles', 'type' => 1]);
        $entry = $this->event('Public entries', ['signUp' => true]);
        $this->artisan('marketing:instagram-wrap')->assertSuccessful();
        $wrap = InstagramWeeklyWrap::sole();
        $route = route('superadmin.marketing.instagram.approve', $wrap);
        $preview = ['preview' => WeeklyInstagramWrapController::previewHash($wrap)];

        $this->actingAs(User::factory()->create())->post($route, $preview)->assertForbidden();
        $this->get(route('instagram-wrap.image', $wrap))->assertForbidden();
        $this->get(URL::temporarySignedRoute('instagram-wrap.image', now()->addHour(), ['wrap' => $wrap]))->assertNotFound();

        Role::findOrCreate('super-user', 'web');
        $admin = User::factory()->create()->assignRole('super-user');
        $this->actingAs($admin);
        $entry->update(['name' => 'Renamed open event']);
        $this->post($route, $preview)->assertSessionHasErrors('preview');
        Http::assertNothingSent();

        $preview = ['preview' => WeeklyInstagramWrapController::previewHash($wrap->refresh())];
        $this->post($route, $preview)->assertSessionHas('success', 'Published to Instagram.');
        $this->assertSame('222', $wrap->refresh()->media_id);
        $this->assertSame($admin->id, $wrap->approved_by);
        $this->post($route, $preview)->assertStatus(409);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/media')
            && str_contains($request['caption'], 'Renamed open event')
            && str_contains($request['image_url'], 'signature='));
        $image = $this->get(URL::temporarySignedRoute('instagram-wrap.image', now()->addHour(), ['wrap' => $wrap]));
        $image->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame([1080, 1080], array_slice(getimagesizefromstring($image->getContent()), 0, 2));
    }

    public function test_rating_summary_keeps_pools_separate_and_drops_revoked_evidence(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 08:02', 'Africa/Johannesburg'));
        DB::table('eventtypes')->insertOrIgnore(['id' => 91, 'name' => 'Wrap singles', 'type' => 1]);
        $event = $this->event('Evidence event', ['results_published' => true]);
        $build = DB::table('player_rating_builds')->insertGetId([
            'build_key' => str_repeat('a', 64),
            'captured_on' => '2026-12-20',
            'as_of' => '2026-12-20',
            'built_at' => '2026-12-20 03:00:00',
            'model_version' => 1,
            'policy_hash' => str_repeat('b', 64),
            'source_fingerprint' => 'fixture',
            'publication_fingerprint' => str_repeat('c', 64),
            'publication_guard' => json_encode([
                'events' => [['id' => $event->id, 'published' => true, 'results_published' => true]],
                'draws' => [],
                'archived_format_contexts' => [],
            ], JSON_THROW_ON_ERROR),
            'rating_count' => 5,
        ]);
        foreach (['red', 'orange', 'standard', 'standard', 'mixed'] as $index => $pool) {
            $player = \App\Models\Player::factory()->create(['name' => 'Wrap', 'surname' => 'Player '.$index, 'dateOfBirth' => '2016-05-01', 'gender' => 1]);
            DB::table('player_rating_build_scores')->insert([
                'build_id' => $build,
                'player_id' => $player->id,
                'ball_pool' => $pool,
                'score' => 40,
                'comparable' => true,
                'confidence_label' => 'Established',
                'suggested' => $index === 3,
            ]);
        }

        $service = app(\App\Services\Marketing\WeeklyInstagramWrap::class);
        $ratings = $service->content($service->week())['ratings'];
        $this->assertSame(['Red ball top 8', 'Orange ball top 8', 'Green/Yellow CTR U10', 'Green/Yellow CTR Open'], array_column($ratings, 'label'));
        $this->assertSame([['name' => 'Wrap Player 2', 'value' => '40.00']], $ratings[2]['players']);
        $baseline = (array) DB::table('player_rating_builds')->find($build);
        unset($baseline['id']);
        $previous = DB::table('player_rating_builds')->insertGetId(array_replace($baseline, [
            'build_key' => str_repeat('d', 64),
            'captured_on' => '2026-12-13',
            'built_at' => '2026-12-13 03:00:00',
        ]));
        $red = DB::table('player_rating_build_scores')->where('build_id', $build)->where('ball_pool', 'red');
        $red->update(['reference_group' => 'reference', 'comparison_group' => 'group']);
        $start = (array) $red->first();
        unset($start['id']);
        DB::table('player_rating_build_scores')->insert(array_replace($start, ['build_id' => $previous, 'score' => 38.75]));
        foreach ([...array_fill(0, 10, 1), 2, 0] as $index => $gender) {
            $player = \App\Models\Player::factory()->create(['name' => 'Mover', 'surname' => (string) $index, 'gender' => $gender]);
            DB::table('player_rating_build_scores')->insert([
                array_replace($start, ['player_id' => $player->id, 'build_id' => $previous, 'score' => 39]),
                array_replace($start, ['player_id' => $player->id]),
            ]);
        }
        $event->update(['start_date' => '2026-12-19', 'end_date' => '2026-12-20']);
        $ratings = $service->content($service->week())['ratings'];
        $this->assertSame(['Red ball / Boys gainers', 'Red ball / Girls gainers'], array_column($ratings, 'label'));
        $this->assertCount(10, $ratings[0]['players']);
        $this->assertSame(['name' => 'Wrap Player 0', 'value' => '+1.2500'], $ratings[0]['players'][0]);
        $this->assertSame([['name' => 'Mover 10', 'value' => '+1.0000']], $ratings[1]['players']);

        $graphic = app(\App\Services\Marketing\InstagramWrapGraphic::class);
        $wrap = new InstagramWeeklyWrap(['week_of' => '2026-12-21', 'content' => $service->content($service->week())]);
        $this->assertSame([1080, 1080], array_slice(getimagesizefromstring($graphic->jpeg($wrap, 1)), 0, 2));
        $wrap->fill(['status' => 'publishing', 'approved_at' => now()])->save();
        config(['instagram.account' => '123', 'instagram.token' => 'test', 'instagram.version' => 'v27.0']);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.instagram.com/v27.0/123/media' => Http::sequence()
                ->push(['id' => '101'])->push(['id' => '102'])->push(['id' => '103'])->push(['id' => '104']),
            'https://graph.instagram.com/v27.0/123/media_publish' => Http::response(['id' => '105']),
        ]);
        $this->assertSame('Published to Instagram.', app(\App\Services\Marketing\InstagramWrapPublisher::class)->publish($wrap));
        Http::assertSentCount(5);
        Http::assertSent(fn ($request) => ! empty($request['is_carousel_item'])
            && str_contains($request['image_url'], 'slide=1') && str_contains($request['alt_text'], 'Wrap Player 0 +1.2500'));
        Http::assertSent(fn ($request) => ($request['media_type'] ?? null) === 'CAROUSEL' && $request['children'] === '101,102,103');

        $event->update(['results_published' => false]);
        $this->assertSame([], $service->content($service->week())['ratings']);
    }

    private function event(string $name, array $attributes): Event
    {
        return Event::factory()->create($attributes + [
            'eventType' => 91,
            'name' => $name,
            'published' => true,
            'results_published' => false,
            'standings_published' => false,
            'signUp' => false,
            'status' => 'active',
            'start_date' => '2027-01-07',
            'end_date' => '2027-01-09',
            'deadline' => 0,
        ]);
    }
}
