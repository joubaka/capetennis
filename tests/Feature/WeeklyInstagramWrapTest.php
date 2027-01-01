<?php

namespace Tests\Feature;

use App\Http\Controllers\Backend\WeeklyInstagramWrapController;
use App\Models\Event;
use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use App\Models\User;
use App\Services\Marketing\WeeklyInstagramWrap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_refresh_shows_inline_feedback_for_changed_and_unchanged_drafts(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 08:02', 'Africa/Johannesburg'));
        Http::preventStrayRequests();
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $index = route('superadmin.marketing.instagram.index');
        $refresh = route('superadmin.marketing.instagram.generate');

        $this->artisan('marketing:instagram-wrap')->assertSuccessful();
        $draft = InstagramWeeklyWrap::sole();
        $this->post($refresh)->assertRedirect($index.'#instagram-draft-feedback');
        $this->get($index)->assertOk()->assertSee('id="instagram-draft-feedback"', false)
            ->assertSee('Draft refreshed. No changes found.');

        DB::table('eventtypes')->insertOrIgnore(['id' => 91, 'name' => 'Wrap singles', 'type' => 1]);
        $entry = $this->event('New eligible entry', ['signUp' => true]);
        $this->post($refresh)->assertRedirect($index.'#instagram-draft-feedback');
        $this->get($index)->assertOk()->assertSee('Draft refreshed with the latest eligible updates.')
            ->assertSee($entry->name);
        $this->assertSame([$entry->id], array_column($draft->refresh()->content['entries'], 'id'));
        $this->assertDatabaseCount('instagram_weekly_wraps', 1);
        Http::assertNothingSent();
    }

    public function test_super_user_can_review_next_weeks_saved_draft_without_mutation_controls(): void
    {
        $this->travelTo(Carbon::parse('2026-12-27 12:00', 'Africa/Johannesburg'));
        Http::preventStrayRequests();
        $wrap = InstagramWeeklyWrap::create([
            'week_of' => '2026-12-28',
            'status' => 'draft',
            'content' => [
                'results' => [],
                'entries' => [],
                'ratings' => [[
                    'label' => 'Green/Yellow CTR U13 monthly gainers',
                    'date' => '2026-12-27',
                    'comparison_start' => '2026-12-06',
                    'players' => [['name' => 'Example Player', 'value' => '+2.9000', 'gender' => 'Girls']],
                ]],
            ],
        ]);
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));

        $this->get(route('superadmin.marketing.instagram.index'))
            ->assertOk()->assertSee('preview=next')->assertSee('Review monthly rating movers privately')
            ->assertSee('period=monthly')->assertDontSee('Example Player');
        $this->get(route('superadmin.marketing.instagram.index', ['preview' => 'next']))
            ->assertOk()->assertSee('21 Dec – 27 Dec 2026')
            ->assertSee('Monthly rating movers (6 Dec – 27 Dec 2026)')
            ->assertSee('period=custom')->assertSee('from=2026-12-06')->assertSee('to=2026-12-27')
            ->assertSee('Green/Yellow CTR U13')->assertSee('Example Player')->assertSee('+2.9000')
            ->assertDontSee('Low-confidence estimates on the Red and Orange slides are unranked.')
            ->assertDontSee('Low confidence means limited recorded results.')
            ->assertDontSee('The Green/Yellow CTR rankings in the Weekly Wrap include')
            ->assertDontSee('Refresh draft')->assertDontSee('Approve and publish');
        $this->assertSame('draft', $wrap->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_monitor_links_to_saved_published_wraps_without_enabling_publication(): void
    {
        $this->travelTo(Carbon::parse('2027-01-04 08:02', 'Africa/Johannesburg'));
        Http::fake();
        $content = ['ratings' => [], 'results' => [], 'entries' => [['name' => 'Archived entry']]];
        $published = InstagramWeeklyWrap::create(['week_of' => '2026-12-28', 'status' => 'published', 'content' => $content]);
        $draft = InstagramWeeklyWrap::create(['week_of' => '2027-01-04', 'status' => 'draft', 'content' => $content]);
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));

        $archiveUrl = route('superadmin.marketing.instagram.index', ['published_wrap' => $published->id]);
        $this->get(route('superadmin.marketing.instagram.index'))->assertOk()->assertSee($archiveUrl)
            ->assertSee('Monthly Biggest Movers')->assertSee('Friday Entry Deadlines')->assertSee('Event Wrap-Ups');
        $this->get($archiveUrl)->assertOk()->assertSee('21 Dec – 27 Dec 2026')->assertSee('Published')->assertSee('Archived entry')
            ->assertDontSee('Approve and publish')->assertDontSee('Refresh draft');
        $this->get(route('superadmin.marketing.instagram.index', ['published_wrap' => $draft->id]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_private_december_review_separates_saved_estimates_without_mutating_the_draft(): void
    {
        $this->travelTo(Carbon::parse('2026-12-27 12:00', 'Africa/Johannesburg'));
        Storage::fake('local')->put('instagram-review/2026-12-28.json', json_encode([
            'Green/Yellow CTR U13' => ['Girls' => [
                ['name' => 'Lower estimate', 'score' => '70', 'low' => true],
                ['name' => 'Higher estimate', 'score' => '85', 'low' => true],
                ['name' => 'Eligible rating', 'score' => '75', 'low' => false],
            ]],
        ], JSON_THROW_ON_ERROR));
        $content = ['results' => [], 'entries' => [], 'ratings' => [[
            'label' => 'Green/Yellow CTR U13',
            'date' => '2026-12-27',
            'players' => [['name' => 'Eligible rating', 'value' => '75', 'gender' => 'Girls']],
        ]]];
        $wrap = InstagramWeeklyWrap::create(['week_of' => '2026-12-28', 'status' => 'draft', 'content' => $content]);
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));

        $this->get(route('superadmin.marketing.instagram.index', ['preview' => 'next']))
            ->assertOk()
            ->assertSee('Numbered Low Confidence Estimates are shown separately below the ranked ratings.')
            ->assertSee('Low confidence means limited recorded results. Ratings may change with more matches.')
            ->assertDontSee('Rows marked (low confidence) are suggested ratings.')
            ->assertSeeInOrder(['Eligible rating', 'Low Confidence Estimates', 'Higher estimate', 'Lower estimate'])
            ->assertDontSee('Approve and publish');

        $this->assertSame($content, $wrap->refresh()->content);
        $this->assertSame('draft', $wrap->status);
    }

    public function test_historical_recalculation_is_labelled_and_rechecks_publication_at_approval(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 08:02', 'Africa/Johannesburg'));
        Http::preventStrayRequests();
        config([
            'app.url' => 'https://cape-tennis.test',
            'instagram.login_mode' => 'instagram', 'instagram.account' => '123',
            'instagram.token' => 'test-token', 'instagram.version' => 'v27.0',
        ]);
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $draft = InstagramWeeklyWrap::create([
            'week_of' => '2026-12-21', 'status' => 'draft',
            'content' => ['results' => [], 'ratings' => [], 'entries' => []],
        ]);
        DB::table('eventtypes')->insertOrIgnore(['id' => 91, 'name' => 'Wrap singles', 'type' => 1]);
        $evidence = $this->event('Historical evidence', ['results_published' => true]);
        $player = \App\Models\Player::factory()->create([
            'name' => 'Recalculated', 'surname' => 'Player', 'dateOfBirth' => '2016-05-01', 'gender' => 2,
        ]);
        $artifact = [
            'version' => \App\Services\Performance\PlayerRatingReconstruction::VERSION,
            'kind' => 'retrospective_reconstruction', 'as_of' => '2026-12-20',
            'built_at' => now()->toIso8601String(), 'rating_count' => 1,
            'publication_guard' => [
                'events' => [['id' => $evidence->id, 'published' => true, 'results_published' => true]],
                'draws' => [], 'archived_format_contexts' => [],
            ],
            'pools' => [
                'red' => ['ratings' => []], 'orange' => ['ratings' => []],
                'standard' => ['ratings' => [$player->id => ['score' => 56.25, 'comparable' => true, 'confidence_label' => 'High']]],
            ],
        ];

        $originalStorage = storage_path();
        $temporaryStorage = storage_path('framework/testing/wrap-reconstruction-'.bin2hex(random_bytes(6)));
        $this->app->useStoragePath($temporaryStorage);
        try {
            $reconstruction = app(\App\Services\Performance\PlayerRatingReconstruction::class);
            $reconstruction->save($artifact);
            $artifactPath = $reconstruction->path('2026-12-20');
            $originalArtifact = file_get_contents($artifactPath);
            $index = route('superadmin.marketing.instagram.index', ['preview' => 'recalculated']);
            $refresh = route('superadmin.marketing.instagram.recalculate', $draft);
            $approve = route('superadmin.marketing.instagram.approve', $draft);

            $this->post($refresh)->assertRedirect();
            $this->get($index)->assertOk()->assertSee('Recalculated ratings as of 20 December')
                ->assertSee('Recalculated Player')->assertSee('56.25')
                ->assertDontSee('The Green/Yellow CTR rankings in the Weekly Wrap include');
            $this->assertSame('2026-12-20', $draft->refresh()->content['ratings'][0]['date']);
            $preview = WeeklyInstagramWrapController::previewHash($draft);

            $evidence->update(['results_published' => false]);
            $this->post($approve, ['preview' => $preview])->assertStatus(409);
            $this->get(route('superadmin.marketing.instagram.preview', ['wrap' => $draft, 'slide' => 1]))->assertNotFound();
            $this->assertSame('draft', $draft->refresh()->status);
            $this->assertNull($draft->approved_at);

            $evidence->update(['results_published' => true]);
            $this->post($refresh)->assertRedirect();
            $publisher = \Mockery::mock(\App\Services\Marketing\InstagramWrapPublisher::class);
            $publisher->shouldReceive('ready')->andReturn(true);
            $publisher->shouldReceive('publish')->once()->withArgs(
                fn (InstagramWeeklyWrap $wrap) => $wrap->is($draft) && $wrap->status === 'publishing'
            )->andReturn('Publication accepted for test.');
            $this->app->instance(\App\Services\Marketing\InstagramWrapPublisher::class, $publisher);
            $preview = WeeklyInstagramWrapController::previewHash($draft->refresh());
            $this->post($approve, ['preview' => $preview])->assertRedirect();
            $this->assertNotNull($draft->refresh()->approved_at);

            $draft->update(['container_id' => '111']);
            $evidence->update(['results_published' => false]);
            $signed = URL::temporarySignedRoute('instagram-wrap.image', now()->addHour(), ['wrap' => $draft, 'slide' => 1]);
            $this->get($signed)->assertNotFound();
            $this->app->forgetInstance(\App\Services\Marketing\InstagramWrapPublisher::class);
            Http::fake(['https://graph.instagram.com/v27.0/111?*' => Http::response(['status_code' => 'FINISHED'])]);
            $this->post(route('superadmin.marketing.instagram.check', $draft))->assertRedirect();
            $this->assertSame('publishing', $draft->refresh()->status);
            Http::assertSentCount(1);
            Http::assertSent(fn ($request) => $request->method() === 'GET');
            $this->assertDatabaseCount('player_rating_builds', 0);
            $this->assertSame($originalArtifact, file_get_contents($artifactPath));
        } finally {
            $this->app->useStoragePath($originalStorage);
            \Illuminate\Support\Facades\File::deleteDirectory($temporaryStorage);
        }
    }

    public function test_private_full_ball_rankings_preserve_the_five_row_carousel(): void
    {
        $this->travelTo(Carbon::parse('2026-12-27 12:00', 'Africa/Johannesburg'));
        Http::preventStrayRequests();
        DB::table('eventtypes')->insertOrIgnore(['id' => 91, 'name' => 'Wrap singles', 'type' => 1]);
        $evidence = $this->event('Published rating evidence', []);
        $build = DB::table('player_rating_builds')->insertGetId([
            'build_key' => str_repeat('a', 64),
            'captured_on' => '2026-12-27',
            'as_of' => '2026-12-27',
            'built_at' => '2026-12-27 03:00:00',
            'model_version' => 1,
            'policy_hash' => str_repeat('b', 64),
            'source_fingerprint' => 'full-preview',
            'publication_fingerprint' => str_repeat('c', 64),
            'publication_guard' => json_encode([
                'events' => [['id' => $evidence->id, 'published' => true]],
                'draws' => [], 'archived_format_contexts' => [],
            ], JSON_THROW_ON_ERROR),
            'rating_count' => 29,
        ]);
        foreach ([...array_fill(0, 27, 'red'), 'orange', 'standard'] as $index => $pool) {
            $player = \App\Models\Player::factory()->create([
                'name' => ucfirst($pool).' Preview', 'surname' => 'Player '.sprintf('%02d', $index),
                'gender' => 2, 'dateOfBirth' => '2016-05-01',
            ]);
            DB::table('player_rating_build_scores')->insert([
                'build_id' => $build, 'player_id' => $player->id, 'ball_pool' => $pool,
                'score' => 90 - $index,
                'comparable' => $index !== 1,
                'suggested' => $index === 1,
                'confidence_label' => $index === 1 ? 'Low' : 'High',
            ]);
        }

        $service = app(\App\Services\Marketing\WeeklyInstagramWrap::class);
        $draft = InstagramWeeklyWrap::create([
            'week_of' => '2026-12-28', 'status' => 'draft',
            'content' => $service->content(Carbon::parse('2026-12-28', 'Africa/Johannesburg')->toImmutable()),
        ]);
        $carousel = $draft->content;
        $this->assertCount(5, $carousel['ratings'][0]['players']);
        $route = route('superadmin.marketing.instagram.rankings', $draft);
        $this->get($route)->assertRedirect();
        Role::findOrCreate('admin', 'web');
        $this->actingAs(User::factory()->create()->assignRole('admin'))->get($route)->assertForbidden();
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));

        $this->get(route('superadmin.marketing.instagram.index', ['preview' => 'next']))
            ->assertOk()->assertSee('View full Red and Orange rankings');
        $response = $this->get($route)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('id="instagram-private-rankings"', false)
            ->assertSee('Low confidence means limited recorded results. Ratings may change with more matches.')
            ->assertSeeInOrder(['Red Preview Player 00', 'Red Preview Player 01', '(low confidence)', 'Red Preview Player 02'])
            ->assertSee('Orange Preview Player 27')->assertSee('Standard Preview Player 28')
            ->assertDontSee('Red Preview Player 26')->assertDontSee('Approve and publish');
        $sidebar = \Illuminate\Support\Str::between($response->getContent(), '<aside id="instagram-private-rankings"', '</aside>');
        $this->assertStringNotContainsString('Standard Preview Player 28', $sidebar);
        $this->get(route('superadmin.marketing.instagram.rankings', ['wrap' => $draft, 'red_girls_page' => 2]))
            ->assertOk()->assertSee('Red Preview Player 26');
        $this->assertSame($carousel, $draft->refresh()->content);
        $this->assertSame('draft', $draft->status);
        $this->assertNull($draft->approved_at);
        $oldDraft = InstagramWeeklyWrap::create(['week_of' => '2026-12-21', 'status' => 'draft', 'content' => $carousel]);
        $this->get(route('superadmin.marketing.instagram.rankings', $oldDraft))->assertNotFound();

        $evidence->update(['published' => false]);
        $this->get($route)->assertOk()->assertDontSee('Red Preview Player 00')->assertDontSee('Orange Preview Player 27');
        Http::assertNothingSent();
    }

    public function test_reviewed_carousel_is_frozen_and_published_with_the_matching_caption(): void
    {
        if (! function_exists('imagejpeg') || ! function_exists('imagettftext')) {
            $this->markTestSkipped('Requires the application JPEG renderer.');
        }
        $this->travelTo(Carbon::parse('2026-12-29 12:00', 'Africa/Johannesburg'));
        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.login_mode' => 'instagram',
            'instagram.account' => '123',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
        ]);
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.instagram.com/v27.0/123/media' => Http::sequence()
                ->push(['id' => '101'])->push(['id' => '102'])->push(['id' => '103'])->push(['id' => '104'])
                ->push(['id' => '105'])->push(['id' => '106'])->push(['id' => '107'])->push(['id' => '108'])
                ->push(['id' => '109']),
            'https://graph.instagram.com/v27.0/123/media_publish' => Http::response(['id' => '222']),
        ]);
        $content = ['results' => [], 'ratings' => [], 'entries' => [['name' => 'Refreshed entry']]];
        $layout = [];
        foreach (['Red ball top 5', 'Orange ball top 5', 'U9', 'U10', 'U11', 'U12', 'U13'] as $label) {
            if (str_starts_with($label, 'U')) {
                $label = 'Green/Yellow CTR '.$label;
                $layout[$label] = ['Boys' => [], 'Girls' => [
                    ['name' => 'Estimated Player', 'score' => '88', 'low' => true],
                    ['name' => 'Ranked Player', 'score' => '75', 'low' => false],
                ]];
            }
            $content['ratings'][] = ['label' => $label, 'date' => '2026-12-27', 'players' => [
                ['name' => 'Ranked Player', 'value' => '75', 'gender' => 'Girls'],
            ]];
        }
        $this->partialMock(WeeklyInstagramWrap::class)->shouldReceive('approvalContent')->andReturn($content);
        $files = Storage::fake('local');
        $files->put('instagram-review/2026-12-28.json', json_encode($layout, JSON_THROW_ON_ERROR));
        $wrap = InstagramWeeklyWrap::create(['week_of' => '2026-12-28', 'status' => 'draft', 'content' => $content]);
        Role::findOrCreate('super-user', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super-user'));
        $approve = route('superadmin.marketing.instagram.approve', $wrap);
        $preview = WeeklyInstagramWrapController::previewHash($wrap, $layout);
        $this->post($approve, ['preview' => $preview])->assertConflict();

        $files->put('instagram-review/2026-12-28-publication.json', json_encode([
            'ratings' => WeeklyInstagramWrapController::reviewDigest($content['ratings']),
            'layout' => WeeklyInstagramWrapController::reviewDigest($layout),
        ], JSON_THROW_ON_ERROR));
        $this->post($approve, ['preview' => WeeklyInstagramWrapController::previewHash($wrap)])->assertSessionHasErrors('preview');
        Http::assertNothingSent();

        $draftGraphic = $this->get(route('superadmin.marketing.instagram.preview', ['wrap' => $wrap, 'slide' => 7]));
        $draftGraphic->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->post($approve, ['preview' => $preview])->assertSessionHas('success', 'Published to Instagram.');
        $this->assertSame('222', $wrap->refresh()->media_id);
        $this->assertEquals($layout, $wrap->content['review_layout']);
        Http::assertSentCount(10);
        Http::assertSent(fn ($request) => ($request['media_type'] ?? null) === 'CAROUSEL'
            && $request['children'] === '101,102,103,104,105,106,107,108'
            && str_contains($request['caption'], 'Numbered Low Confidence Estimates are shown separately below the ranked ratings.')
            && str_contains($request['caption'], 'Refreshed entry'));
        Http::assertSent(fn ($request) => str_contains($request['alt_text'] ?? '', 'Low Confidence Estimates. Girls: 1. Estimated Player 88.'));

        $files->delete('instagram-review/2026-12-28.json');
        $publishedGraphic = $this->get(URL::temporarySignedRoute('instagram-wrap.image', now()->addHour(), ['wrap' => $wrap, 'slide' => 7]));
        $publishedGraphic->assertOk();
        $this->assertSame($draftGraphic->getContent(), $publishedGraphic->getContent());
    }

    public static function loginModes(): array
    {
        return [
            'Instagram Login' => ['instagram', 'graph.instagram.com', 2],
            'Unified Login' => ['unified', 'graph.facebook.com', 5],
        ];
    }

    public function test_friday_publishes_one_entries_post_and_keeps_the_monday_wrap_separate(): void
    {
        if (! function_exists('imagejpeg') || ! function_exists('imagettftext')) {
            $this->markTestSkipped('Requires the application JPEG renderer.');
        }
        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.login_mode' => 'unified',
            'instagram.account' => '123',
            'instagram.business' => '456',
            'instagram.username' => 'capetennis1',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
            'instagram.friday_auto_publish_from' => '2027-01-08',
        ]);
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        Http::preventStrayRequests();
        Http::fake($this->unifiedVerificationResponses('capetennis1') + [
            'https://graph.facebook.com/v27.0/123/media' => Http::response(['id' => '111']),
            'https://graph.facebook.com/v27.0/123/media_publish' => Http::response(['id' => '222']),
        ]);
        $content = ['automatic' => true, 'ratings' => [], 'entries' => [
            ['id' => 1234, 'name' => 'Example Public Tournament', 'closes' => '2027-01-14T23:59:59+02:00'],
        ], 'more_entries' => false];
        $service = $this->partialMock(WeeklyInstagramWrap::class);
        $service->shouldReceive('fridayContent')->withArgs(fn ($week) => $week->toDateString() === '2027-01-11')
            ->andReturn(null, $content, $content, $content);
        $weekly = InstagramWeeklyWrap::create(['week_of' => '2027-01-11', 'content' => ['ratings' => []], 'status' => 'draft']);

        $this->travelTo(Carbon::parse('2027-01-07 08:02', 'Africa/Johannesburg'));
        $this->artisan('marketing:instagram:publish', ['--friday' => true])->assertSuccessful();
        $this->travelTo(Carbon::parse('2027-01-08 08:02', 'Africa/Johannesburg'));
        $this->artisan('marketing:instagram:publish', ['--friday' => true])
            ->expectsOutput('No public entries close next week. Nothing was posted.')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(0, InstagramFridayEntriesPost::count());

        $this->artisan('marketing:instagram:publish', ['--friday' => true])->expectsOutput('Published to Instagram.')->assertSuccessful();
        $this->artisan('marketing:instagram:publish', ['--friday' => true])->assertSuccessful();
        Http::assertSentCount(8);
        Http::assertSent(fn ($request) => str_contains($request['image_url'] ?? '', '/friday-graphic/')
            && str_contains($request['caption'] ?? '', 'Example Public Tournament')
            && str_contains($request['caption'] ?? '', '14 Jan')
            && empty($request['is_carousel_item']));
        $friday = InstagramFridayEntriesPost::sole();
        $this->assertSame('2027-01-11', $friday->week_of);
        $this->assertSame('222', $friday->media_id);
        $this->assertSame('draft', $weekly->refresh()->status);
        $this->get(route('instagram-friday-entries.image', ['wrap' => $friday, 'slide' => 0]))->assertForbidden();
        $image = URL::temporarySignedRoute('instagram-friday-entries.image', now()->addHour(), ['wrap' => $friday, 'slide' => 0]);
        $this->get($image)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_first_of_month_publishes_only_three_monthly_slides_without_touching_monday_wrap(): void
    {
        if (! function_exists('imagejpeg') || ! function_exists('imagettftext')) {
            $this->markTestSkipped('Requires the application JPEG renderer.');
        }
        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.login_mode' => 'unified',
            'instagram.account' => '123',
            'instagram.business' => '456',
            'instagram.username' => 'capetennis1',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
            'instagram.monthly_auto_publish_from' => '2027-02-01',
        ]);
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        Http::preventStrayRequests();
        Http::fake($this->unifiedVerificationResponses('capetennis1') + [
            'https://graph.facebook.com/v27.0/123/media' => Http::sequence()
                ->push(['id' => '101'])->push(['id' => '102'])->push(['id' => '103'])->push(['id' => '104']),
            'https://graph.facebook.com/v27.0/123/media_publish' => Http::response(['id' => '222']),
        ]);
        $content = ['automatic' => true, 'ratings' => array_map(fn ($label) => [
            'label' => $label, 'date' => '2027-02-27', 'comparison_start' => '2027-02-02',
            'players' => [['name' => 'Example Mover', 'value' => '+2.5000', 'gender' => 'Girls']],
        ], ['Red Ball', 'Orange Ball', 'Green/Yellow CTR'])];
        $service = $this->partialMock(WeeklyInstagramWrap::class);
        $this->mock(\App\Services\Marketing\InstagramReconstructedMovers::class)
            ->shouldReceive('prepare')->once()->withArgs(fn ($month) => $month->toDateString() === '2027-02-01');
        $service->shouldReceive('monthlyContent')->withArgs(fn ($month) => $month->toDateString() === '2027-02-01')
            ->andReturn($content);
        $monthly = InstagramMonthlyMoversPost::create(['month_of' => '2027-02-01', 'content' => $content, 'status' => 'draft']);
        $weekly = InstagramWeeklyWrap::create(['week_of' => '2027-03-01', 'content' => ['ratings' => []], 'status' => 'draft']);
        $image = fn (int $slide) => URL::temporarySignedRoute('instagram-movers.image', now()->addHour(), ['wrap' => $monthly, 'slide' => $slide]);

        $this->travelTo(Carbon::parse('2027-02-28 08:02', 'Africa/Johannesburg'));
        $this->artisan('marketing:instagram:publish', ['--monthly' => true])->assertSuccessful();
        Http::assertNothingSent();

        $this->travelTo(Carbon::parse('2027-03-01 08:02', 'Africa/Johannesburg'));
        $this->get($image(1))->assertNotFound();
        $this->artisan('marketing:instagram:publish', ['--monthly' => true])->expectsOutput('Published to Instagram.')->assertSuccessful();
        $this->artisan('marketing:instagram:publish', ['--monthly' => true])->assertSuccessful();
        Http::assertSentCount(11);
        Http::assertSent(fn ($request) => ($request['media_type'] ?? null) === 'CAROUSEL'
            && $request['children'] === '101,102,103'
            && str_contains($request['caption'], 'Cape Tennis Biggest Movers · February 2027')
            && str_contains($request['caption'], '2 Feb 2027 to 27 Feb 2027'));
        Http::assertSent(fn ($request) => str_contains($request['image_url'] ?? '', '/monthly-graphic/')
            && str_contains($request['image_url'], 'slide=3'));
        $this->assertSame('222', $monthly->refresh()->media_id);
        $this->assertSame('draft', $weekly->refresh()->status);
        $this->get($image(0))->assertNotFound();
        $this->get($image(3))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get($image(4))->assertNotFound();
    }

    public function test_monday_auto_publish_is_opt_in_and_claims_the_current_wrap_once(): void
    {
        if (! function_exists('imagejpeg') || ! function_exists('imagettftext')) {
            $this->markTestSkipped('Requires the application JPEG renderer.');
        }
        $command = 'marketing:instagram:publish';
        $this->travelTo(Carbon::parse('2027-01-04 08:02', 'Africa/Johannesburg'));
        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.login_mode' => 'unified',
            'instagram.account' => '123',
            'instagram.business' => '456',
            'instagram.username' => 'capetennis1',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
            'instagram.weekly_auto_publish_from' => null,
        ]);
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v27.0/me?*' => Http::response(['client_business_id' => '456']),
            'https://graph.facebook.com/v27.0/me/assigned_instagram_accounts?*' => Http::response(['data' => [
                ['id' => '123', 'username' => 'capetennis1'],
            ]]),
            'https://graph.facebook.com/v27.0/123/content_publishing_limit?*' => Http::response(['data' => [
                ['quota_usage' => 0, 'config' => ['quota_total' => 100]],
            ]]),
            'https://graph.facebook.com/v27.0/123/media' => Http::sequence()
                ->push(['id' => '101'])->push(['id' => '102'])->push(['id' => '103']),
            'https://graph.facebook.com/v27.0/123/media_publish' => Http::sequence()
                ->push([], 400)->push(['id' => '222']),
            'https://graph.facebook.com/v27.0/103?*' => Http::sequence()
                ->push(['status_code' => 'IN_PROGRESS'])->push(['status_code' => 'FINISHED']),
        ]);
        $content = [
            'automatic' => true,
            'results' => [],
            'entries' => [],
            'ratings' => [['label' => 'Green/Yellow CTR U13', 'date' => '2027-01-03', 'players' => []]],
            'review_layout' => ['Green/Yellow CTR U13' => ['Boys' => [
                ['name' => 'Estimated Player', 'score' => '80.00', 'low' => true],
            ], 'Girls' => []]],
        ];
        $service = $this->partialMock(WeeklyInstagramWrap::class);
        $service->shouldReceive('automaticContent')->andReturn(null, $content, $content, $content);

        $this->artisan($command)->assertSuccessful();
        config(['instagram.weekly_auto_publish_from' => '2027-01-04']);
        $this->travelTo(Carbon::parse('2027-01-04 07:57', 'Africa/Johannesburg'));
        $this->artisan($command)->assertSuccessful();
        $this->travelTo(Carbon::parse('2027-01-04 08:02', 'Africa/Johannesburg'));
        $this->artisan($command)->expectsOutput('No eligible saved ratings for the reporting week. Nothing was posted.')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(0, InstagramWeeklyWrap::count());

        $this->travelTo(Carbon::parse('2027-01-04 09:05', 'Africa/Johannesburg'));
        $this->artisan($command)->assertSuccessful();
        Http::assertNothingSent();

        $this->travelTo(Carbon::parse('2027-01-04 08:07', 'Africa/Johannesburg'));
        $this->artisan($command)->expectsOutput('Publication is awaiting confirmation. Check Instagram status before taking further action.')->assertSuccessful();
        $wrap = InstagramWeeklyWrap::sole();
        $this->assertSame('publishing', $wrap->status);
        $this->assertSame('103', $wrap->container_id);
        $this->travelTo(Carbon::parse('2027-01-04 09:07', 'Africa/Johannesburg'));
        $this->artisan($command)->expectsOutput('Published to Instagram.')->assertSuccessful();
        $wrap->refresh();
        $this->assertSame('published', $wrap->status);
        $this->assertSame('222', $wrap->media_id);
        $this->assertNull($wrap->approved_by);
        $this->assertEquals($content, $wrap->content);
        $this->artisan($command)->assertSuccessful();
        Http::assertSentCount(16);
        Http::assertSent(fn ($request) => ($request['media_type'] ?? null) === 'CAROUSEL'
            && str_contains($request['caption'], 'Numbered Low Confidence Estimates are shown separately below the ranked ratings.'));
    }

    #[DataProvider('loginModes')]
    public function test_publication_requires_current_approved_preview_and_cannot_be_repeated(string $mode, string $host, int $requestCount): void
    {
        if (! function_exists('imagejpeg')) {
            $this->markTestSkipped('Requires the application JPEG renderer.');
        }
        $this->travelTo(Carbon::parse('2026-12-21 08:02', 'Africa/Johannesburg'));
        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.login_mode' => $mode,
            'instagram.account' => '123',
            'instagram.business' => '456',
            'instagram.username' => 'reviewed_account',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
        ]);
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        Http::preventStrayRequests();
        $graph = 'https://'.$host.'/v27.0/';
        Http::fake($this->unifiedVerificationResponses() + [
            $graph.'123/media' => Http::response(['id' => '111']),
            $graph.'123/media_publish' => Http::response(['id' => '222']),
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
        Http::assertSentCount($requestCount);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/media')
            && str_starts_with($request->url(), $graph)
            && str_contains($request['caption'], 'Renamed open event')
            && str_contains($request['image_url'], 'signature='));
        $image = $this->get(URL::temporarySignedRoute('instagram-wrap.image', now()->addHour(), ['wrap' => $wrap]));
        $image->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame([1080, 1080], array_slice(getimagesizefromstring($image->getContent()), 0, 2));
    }

    public function test_unified_login_verification_checks_access_without_posting_or_changing_a_draft(): void
    {
        if (! function_exists('imagejpeg') || ! function_exists('imagettftext')) {
            $this->markTestSkipped('Requires the application JPEG renderer.');
        }

        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.login_mode' => 'unified',
            'instagram.account' => '123',
            'instagram.business' => '456',
            'instagram.username' => 'reviewed_account',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
        ]);
        $this->artisan('marketing:instagram-wrap')->assertSuccessful();
        $draft = InstagramWeeklyWrap::sole();
        Http::preventStrayRequests();
        Http::fake($this->unifiedVerificationResponses());

        $this->artisan('marketing:instagram-verify')
            ->expectsOutput('Verified Instagram publishing access for @reviewed_account.')
            ->assertSuccessful();
        Http::assertSentCount(3);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-token'));
            $this->assertStringNotContainsString('test-token', $request->url());
        }
        $this->assertSame($draft->getAttributes(), $draft->fresh()->getAttributes());
    }

    public function test_unified_login_rejects_a_different_account_even_in_the_expected_portfolio(): void
    {
        if (! function_exists('imagejpeg') || ! function_exists('imagettftext')) {
            $this->markTestSkipped('Requires the application JPEG renderer.');
        }

        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.login_mode' => 'unified',
            'instagram.account' => '123',
            'instagram.business' => '456',
            'instagram.username' => 'reviewed_account',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
        ]);
        Http::preventStrayRequests();
        Http::fake($this->unifiedVerificationResponses('another_account'));

        $this->artisan('marketing:instagram-verify')
            ->expectsOutput('Meta did not verify the configured Instagram account and username for this app.')
            ->assertFailed();
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET' || str_contains($request->url(), '/content_publishing_limit'));
    }

    private function unifiedVerificationResponses(string $username = 'reviewed_account'): array
    {
        return [
            'https://graph.facebook.com/v27.0/me?*' => Http::response(['client_business_id' => '456']),
            'https://graph.facebook.com/v27.0/me/assigned_instagram_accounts?*' => Http::response(['data' => [['id' => '123', 'username' => $username]]]),
            'https://graph.facebook.com/v27.0/123/content_publishing_limit?fields=quota_usage%2Cconfig' => Http::response([
                'data' => [['quota_usage' => 0, 'config' => ['quota_total' => 50]]],
            ]),
        ];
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
            'rating_count' => 14,
        ]);
        foreach (['red', 'orange', 'standard', 'standard', 'mixed', 'standard', 'standard', 'red', 'red', 'red', 'red', 'red', 'orange', 'red'] as $index => $pool) {
            $player = \App\Models\Player::factory()->create([
                'name' => 'Wrap',
                'surname' => 'Player '.$index,
                'dateOfBirth' => $index === 6 ? '2012-05-01' : '2016-05-01',
                'gender' => in_array($index, [5, 11, 12], true) ? 2 : 1,
            ]);
            DB::table('player_rating_build_scores')->insert([
                'build_id' => $build,
                'player_id' => $player->id,
                'ball_pool' => $pool,
                'score' => match ($index) { 7 => 75, 8 => 70, 9 => 60, 10 => 85, 11 => 50, 12 => 65, 13 => null, default => 40 },
                'comparable' => $index !== 12,
                'confidence_label' => $index === 3 || $index >= 7 ? 'Low' : 'Established',
                'suggested' => $index === 3 || $index >= 7,
            ]);
        }

        $service = app(\App\Services\Marketing\WeeklyInstagramWrap::class);
        $ratings = $service->content($service->week())['ratings'];
        $this->assertSame(['Red ball top 5', 'Orange ball top 5', 'Green/Yellow CTR U10'], array_column($ratings, 'label'));
        $this->assertSame(
            ['Wrap Player 10', 'Wrap Player 7', 'Wrap Player 8', 'Wrap Player 9', 'Wrap Player 0', 'Wrap Player 11'],
            array_column($ratings[0]['players'], 'name')
        );
        $this->assertSame(
            [true, true, true, true, false, true],
            array_map(fn (array $row) => $row['low_confidence'] ?? false, $ratings[0]['players'])
        );
        $this->assertArrayNotHasKey('estimates', $ratings[0]);
        $this->assertSame(['Wrap Player 1', 'Wrap Player 12'], array_column($ratings[1]['players'], 'name'));
        $this->assertTrue($ratings[1]['players'][1]['low_confidence']);
        $this->assertArrayNotHasKey('estimates', $ratings[2]);
        $this->assertSame([
            ['name' => 'Wrap Player 2', 'value' => '40.00', 'gender' => 'Boys'],
            ['name' => 'Wrap Player 5', 'value' => '40.00', 'gender' => 'Girls'],
        ], $ratings[2]['players']);
        $graphic = app(\App\Services\Marketing\InstagramWrapGraphic::class);
        $rankingsWrap = new InstagramWeeklyWrap(['week_of' => '2026-12-21', 'content' => $service->content($service->week())]);
        $this->assertStringNotContainsString('are unranked', $service->caption($rankingsWrap));
        $this->assertStringContainsString('Rows marked (low confidence) are suggested ratings.', $service->caption($rankingsWrap));
        $this->assertStringContainsString('Low confidence means limited recorded results. Ratings may change with more matches.', $service->caption($rankingsWrap));
        $this->assertStringContainsString(
            'The Green/Yellow CTR rankings in the Weekly Wrap include players with a comparable rating backed by enough recorded singles evidence.',
            $service->caption($rankingsWrap)
        );
        $this->get(route('instagram-wrap.events'))->assertOk()
            ->assertSee('The Green/Yellow CTR rankings in the Weekly Wrap include players with a comparable rating backed by enough recorded singles evidence.')
            ->assertSee('Eligible published results from events such as regional trials and the Wilson Series can contribute to CTR.')
            ->assertSee('Learn how to host a CTR event')
            ->assertSee(route('host-events.index'));
        $this->assertSame([1080, 1080], array_slice(getimagesizefromstring($graphic->jpeg($rankingsWrap, 1)), 0, 2));
        $this->assertSame([1080, 1080], array_slice(getimagesizefromstring($graphic->jpeg($rankingsWrap, 3)), 0, 2));
        DB::table('player_rating_build_scores')->where('build_id', $build)
            ->where('ball_pool', 'orange')->where('suggested', false)->delete();
        $estimateOnly = $service->content($service->week())['ratings'][1];
        $this->assertSame('Orange ball top 5', $estimateOnly['label']);
        $this->assertSame([$ratings[1]['players'][1]], $estimateOnly['players']);
        $baseline = (array) DB::table('player_rating_builds')->find($build);
        unset($baseline['id']);
        $previous = DB::table('player_rating_builds')->insertGetId(array_replace($baseline, [
            'build_key' => str_repeat('d', 64),
            'captured_on' => '2026-11-20',
            'built_at' => '2026-11-20 03:00:00',
        ]));
        $red = DB::table('player_rating_build_scores')->where('build_id', $build)->where('ball_pool', 'red');
        $red->update(['reference_group' => 'reference', 'comparison_group' => 'group']);
        $start = (array) $red->first();
        unset($start['id']);
        DB::table('player_rating_build_scores')->insert(array_replace($start, ['build_id' => $previous, 'score' => 38.75]));
        foreach ([...array_fill(0, 10, 1), ...array_fill(0, 5, 2), 0] as $index => $gender) {
            $player = \App\Models\Player::factory()->create(['name' => 'Mover', 'surname' => (string) $index, 'gender' => $gender]);
            DB::table('player_rating_build_scores')->insert([
                array_replace($start, ['player_id' => $player->id, 'build_id' => $previous, 'score' => 39]),
                array_replace($start, ['player_id' => $player->id]),
            ]);
        }
        $redRankings = app(\App\Services\Marketing\InstagramRatingHighlights::class)->sections($service->week(), movers: false)[0]['players'];
        $this->assertSame(['Boys' => 5, 'Girls' => 5], array_count_values(array_column($redRankings, 'gender')));
        DB::table('player_rating_builds')->where('id', $previous)->update(['captured_on' => '2026-12-13']);
        $nearest = $service->content($service->week())['ratings'][0];
        $this->assertSame('Red ball monthly gainers', $nearest['label']);
        $this->assertSame('2026-12-13', $nearest['comparison_start']);
        $this->assertSame('2026-12-20', $nearest['date']);

        $this->assertStringContainsString('Monthly rating movers (13 Dec – 20 Dec 2026)', $service->caption(
            new InstagramWeeklyWrap(['week_of' => '2026-12-21', 'content' => $service->content($service->week())])
        ));
        DB::table('player_rating_builds')->where('id', $previous)->update(['captured_on' => '2026-11-20']);
        $this->assertSame(['Red ball monthly gainers'], array_column($service->content($service->week())['ratings'], 'label'));

        $nearby = [];
        foreach (['2026-11-19', '2026-11-21'] as $offset => $date) {
            $nearby[$offset] = DB::table('player_rating_builds')->insertGetId(array_replace($baseline, [
                'build_key' => str_repeat((string) ($offset + 1), 64),
                'captured_on' => $date,
                'built_at' => $date.' 03:00:00',
            ]));
            foreach (DB::table('player_rating_build_scores')->where('build_id', $previous)->get() as $row) {
                $score = (array) $row;
                unset($score['id']);
                DB::table('player_rating_build_scores')->insert(array_replace($score, ['build_id' => $nearby[$offset]]));
            }
        }
        $this->assertSame('2026-11-20', $service->content($service->week())['ratings'][0]['comparison_start']);
        $revoked = json_encode(['events' => [['id' => 999999, 'published' => true]], 'draws' => [], 'archived_format_contexts' => []], JSON_THROW_ON_ERROR);
        DB::table('player_rating_builds')->where('id', $previous)->update(['publication_guard' => $revoked]);
        $this->assertSame('2026-11-19', $service->content($service->week())['ratings'][0]['comparison_start']);
        DB::table('player_rating_builds')->where('id', $nearby[0])->update(['policy_hash' => str_repeat('3', 64)]);
        $this->assertSame('2026-11-21', $service->content($service->week())['ratings'][0]['comparison_start']);
        DB::table('player_rating_build_scores')->whereIn('build_id', $nearby)->delete();
        DB::table('player_rating_builds')->whereIn('id', $nearby)->delete();
        DB::table('player_rating_builds')->where('id', $previous)->update(['publication_guard' => $baseline['publication_guard']]);

        $event->update(['start_date' => '2026-12-19', 'end_date' => '2026-12-20']);
        // The most recent saved ratings still appear when the exact Sunday build is missing.
        DB::table('player_rating_builds')->where('id', $build)->update(['captured_on' => '2026-12-19']);
        $fallback = $service->content($service->week())['ratings'];
        $this->assertSame('Red ball top 5', $fallback[0]['label']);
        $this->assertSame('2026-12-19', $fallback[0]['date']);
        DB::table('player_rating_builds')->where('id', $build)->update(['captured_on' => '2026-12-20']);

        $ratings = $service->content($service->week())['ratings'];
        $this->assertSame(['Red ball monthly gainers'], array_column($ratings, 'label'));
        $this->assertSame('2026-11-20', $ratings[0]['comparison_start']);
        $this->assertArrayNotHasKey('estimates', $ratings[0]);
        $this->assertCount(5, $ratings[0]['players']);
        $this->assertSame(['name' => 'Wrap Player 0', 'value' => '+1.2500', 'gender' => 'Boys'], $ratings[0]['players'][0]);
        $this->assertSame(['Boys' => 5], array_count_values(array_column($ratings[0]['players'], 'gender')));

        $wrap = new InstagramWeeklyWrap(['week_of' => '2026-12-21', 'content' => $service->content($service->week())]);
        $this->assertStringContainsString('Monthly rating movers (20 Nov – 20 Dec 2026)', $service->caption($wrap));
        $this->assertSame([1080, 1080], array_slice(getimagesizefromstring($graphic->jpeg($wrap, 1)), 0, 2));
        $wrap->fill(['status' => 'publishing', 'approved_at' => now()])->save();
        config(['instagram.account' => '123', 'instagram.token' => 'test', 'instagram.version' => 'v27.0']);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.instagram.com/v27.0/123/media' => Http::sequence()
                ->push(['id' => '101'])->push(['id' => '102'])->push(['id' => '104']),
            'https://graph.instagram.com/v27.0/123/media_publish' => Http::response(['id' => '105']),
        ]);
        $this->assertSame('Published to Instagram.', app(\App\Services\Marketing\InstagramWrapPublisher::class)->publish($wrap));
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => ! empty($request['is_carousel_item'])
            && str_contains($request['image_url'], 'slide=1') && str_contains($request['alt_text'], 'Wrap Player 0 +1.2500'));
        Http::assertSent(fn ($request) => ($request['media_type'] ?? null) === 'CAROUSEL' && $request['children'] === '101,102');

        DB::table('player_rating_build_scores')->where('build_id', $previous)->update(['score' => 40]);
        $fallback = $service->content($service->week())['ratings'];
        $this->assertSame('Red ball top 5', $fallback[0]['label']);
        $this->assertSame('2026-12-20', $fallback[0]['date']);

        foreach ([2016 => 6, 2015 => 5] as $year => $count) {
            foreach (range(1, $count) as $index) {
                $player = \App\Models\Player::factory()->create([
                    'name' => 'Division', 'surname' => 'Mover '.$index, 'gender' => 2, 'dateOfBirth' => $year.'-05-01',
                ]);
                DB::table('player_rating_build_scores')->insert([
                    array_replace($start, ['ball_pool' => 'standard', 'player_id' => $player->id, 'build_id' => $previous, 'score' => 40]),
                    array_replace($start, ['ball_pool' => 'standard', 'player_id' => $player->id, 'score' => 40 + $index]),
                ]);
            }
        }
        $divisions = $service->content($service->week())['ratings'];
        $this->assertSame(['Green/Yellow CTR U10 monthly gainers'], array_column($divisions, 'label'));
        $this->assertSame(['+6.0000', '+5.0000', '+4.0000', '+3.0000', '+2.0000'], array_column($divisions[0]['players'], 'value'));

        $event->update(['results_published' => false]);
        $this->assertSame([], $service->content($service->week())['ratings']);
    }

    private function event(string $name, array $attributes): Event
    {
        return Event::factory()->ctrApproved()->create($attributes + [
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
