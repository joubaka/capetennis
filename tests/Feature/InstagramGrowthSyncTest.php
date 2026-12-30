<?php

namespace Tests\Feature;

use App\Services\InstagramGrowthSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstagramGrowthSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'instagram.account' => '123',
            'instagram.username' => 'CapeTennis1',
            'instagram.login_mode' => 'unified',
            'instagram.business' => '900',
            'instagram.token' => 'fake-token',
            'instagram.version' => 'v27.0',
        ]);
        Http::preventStrayRequests();
    }

    public function test_daily_upsert_is_read_only_and_keeps_missing_metrics_distinct_from_zero(): void
    {
        $this->travelTo(now()->parse('2026-12-30 22:10:00 UTC'));
        $base = 'https://graph.facebook.com/v27.0/';
        Http::fake([
            $base.'me?*' => Http::response(['client_business_id' => '900']),
            $base.'123?*' => Http::sequence()->push($this->profile(18))->push($this->profile(20))->push($this->profile(21))->push($this->profile(19)),
            $base.'123/media?*' => Http::sequence()->push(['data' => [
                ['id' => '555', 'media_type' => 'IMAGE', 'permalink' => 'https://www.instagram.com/p/abc/', 'like_count' => 3, 'caption' => 'ignored'],
                ['id' => '222', 'media_type' => 'VIDEO', 'permalink' => 'https://unrelated.example/abc'],
            ]])->push(['data' => [
                ['id' => '222', 'media_type' => 'VIDEO'],
                ['id' => '555', 'media_type' => 'IMAGE', 'like_count' => 4],
            ]])->whenEmpty(Http::response([], 503)),
            $base.'555/insights?*' => Http::sequence()->push(['data' => [
                ['name' => 'shares', 'values' => [['value' => 0]]],
                ['name' => 'reach', 'values' => [['value' => 41]]],
            ]])->push([], 403),
            $base.'222/insights?*' => Http::response(['error' => 'ignored'], 403),
        ]);
        $this->artisan('marketing:instagram-growth')->assertSuccessful();
        $this->artisan('marketing:instagram-growth')->assertSuccessful();
        $snapshot = DB::table('instagram_growth_snapshots')->sole();
        $this->assertSame('2026-12-31', $snapshot->snapshot_date);
        $this->assertSame('capetennis1', $snapshot->username);
        $this->assertSame(20, $snapshot->followers);
        $posts = json_decode($snapshot->posts, true);
        $this->assertSame(41, $posts[1]['reach']);
        $this->assertSame(0, $posts[1]['shares']);
        $this->assertSame(4, $posts[1]['like_count']);
        $this->assertNull($posts[0]['reach']);
        $this->assertNull($posts[0]['permalink']);
        $this->assertStringNotContainsString('ignored', $snapshot->posts);
        $this->artisan('marketing:instagram-growth')->assertSuccessful();
        $this->assertSame($snapshot->posts, DB::table('instagram_growth_snapshots')->sole()->posts);
        $this->travel(1)->day();
        $this->artisan('marketing:instagram-growth')->assertSuccessful();
        $this->assertDatabaseCount('instagram_growth_snapshots', 2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET' || ! $request->hasHeader('Authorization', 'Bearer fake-token'));
    }

    public function test_wrong_portfolio_account_or_missing_count_cannot_replace_a_valid_snapshot(): void
    {
        $base = 'https://graph.facebook.com/v27.0/';
        Http::fake([
            $base.'me?*' => Http::sequence()->push([])->whenEmpty(Http::response(['client_business_id' => '900'])),
            $base.'123?*' => Http::sequence()->push($this->profile(0))
                ->push(['id' => '444'] + $this->profile(25))->push(['username' => 'other'] + $this->profile(25))
                ->push(['id' => '123', 'username' => 'capetennis1'])->push(['error' => 'fake-token'], 403),
            $base.'123/media?*' => Http::response([], 403),
        ]);
        $this->assertFalse(app(InstagramGrowthSync::class)->run());
        $this->assertTrue(app(InstagramGrowthSync::class)->run());
        foreach (range(1, 4) as $attempt) {
            $this->assertFalse(app(InstagramGrowthSync::class)->run());
        }
        $this->assertDatabaseHas('instagram_growth_snapshots', ['followers' => 0, 'posts' => null]);
    }

    public function test_instagram_mode_uses_fixed_host_and_rejects_bad_configuration(): void
    {
        config(['instagram.login_mode' => 'instagram', 'instagram.username' => null]);
        Http::fake([
            'https://graph.instagram.com/v27.0/123?*' => Http::response($this->profile(12)),
            'https://graph.instagram.com/v27.0/123/media?*' => Http::failedConnection(),
        ]);
        $this->assertTrue(app(InstagramGrowthSync::class)->run());
        config(['instagram.version' => 'invalid']);
        $this->assertFalse(app(InstagramGrowthSync::class)->run());
        $this->assertDatabaseHas('instagram_growth_snapshots', ['followers' => 12, 'posts' => null]);
    }

    private function profile(int $followers): array
    {
        return ['id' => '123', 'username' => 'capetennis1', 'followers_count' => $followers, 'media_count' => 2];
    }
}
