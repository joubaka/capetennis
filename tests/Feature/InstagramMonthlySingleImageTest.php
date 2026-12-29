<?php

namespace Tests\Feature;

use App\Models\InstagramMonthlyMoversPost;
use App\Services\Marketing\InstagramWrapPublisher;
use App\Services\Marketing\WeeklyInstagramWrap;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class InstagramMonthlySingleImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-01 08:02', 'Africa/Johannesburg'));
        config([
            'app.url' => 'https://cape-tennis.example',
            'instagram.login_mode' => 'unified',
            'instagram.account' => '123',
            'instagram.business' => '456',
            'instagram.username' => 'capetennis1',
            'instagram.token' => 'test-token',
            'instagram.version' => 'v27.0',
            'instagram.monthly_auto_publish_from' => '2027-01-01',
        ]);
        URL::forceRootUrl(config('app.url'));
        URL::forceScheme('https');
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v27.0/me?*' => Http::response(['client_business_id' => '456']),
            'https://graph.facebook.com/v27.0/me/assigned_instagram_accounts?*' => Http::response(['data' => [['id' => '123', 'username' => 'capetennis1']]]),
            'https://graph.facebook.com/v27.0/123/content_publishing_limit?*' => Http::response([
                'data' => [['quota_usage' => 0, 'config' => ['quota_total' => 50]]],
            ]),
            'https://graph.facebook.com/v27.0/123/media' => Http::response(['id' => '101']),
            'https://graph.facebook.com/v27.0/123/media_publish' => Http::response(['id' => '222']),
        ]);
    }

    private function content(): array
    {
        return ['automatic' => true, 'ratings' => [[
            'label' => 'Green/Yellow CTR', 'date' => '2026-12-29', 'comparison_start' => '2026-12-06',
            'recalculated' => 'Recalculated CTR gains',
            'players' => [['name' => 'Example Mover', 'value' => '+2.5000', 'gender' => 'Girls']],
        ]]];
    }

    public function test_one_pool_publishes_once_as_a_signed_single_image_with_caption_and_alt_text(): void
    {
        $this->partialMock(WeeklyInstagramWrap::class)->shouldReceive('monthlyContent')
            ->withArgs(fn ($month) => $month->toDateString() === '2026-12-01')->andReturn($this->content());
        $this->artisan('marketing:instagram:publish', ['--monthly' => true])->expectsOutput('Published to Instagram.')->assertSuccessful();
        $this->artisan('marketing:instagram:publish', ['--monthly' => true])->assertSuccessful();
        $post = InstagramMonthlyMoversPost::sole();
        $this->assertSame('published', $post->status);
        $this->assertSame('222', $post->media_id);
        Http::assertSentCount(8);
        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v27.0/123/media'
            && ! array_intersect(['children', 'media_type', 'is_carousel_item'], array_keys($request->data()))
            && $request['image_url'] === URL::temporarySignedRoute('instagram-movers.image', now()->addHour(), ['wrap' => $post, 'slide' => 1])
            && str_contains($request['caption'], 'December 2026')
            && str_contains($request['alt_text'], 'Green/Yellow CTR')
            && str_ends_with($request['alt_text'], 'Girls: Example Mover +2.50'));
        Http::assertSent(fn ($request) => ($request['creation_id'] ?? null) === '101');
    }

    public function test_revoked_single_image_content_cannot_be_published_after_upload(): void
    {
        $content = $this->content();
        $this->partialMock(WeeklyInstagramWrap::class)->shouldReceive('monthlyContent')->twice()->andReturn($content, null);
        $post = InstagramMonthlyMoversPost::create([
            'month_of' => '2026-12-01', 'content' => $content, 'status' => 'publishing', 'approved_at' => now(),
        ]);
        app(InstagramWrapPublisher::class)->publish($post);
        $this->assertSame('draft', $post->refresh()->status);
        $this->assertNull($post->container_id);
        $this->assertNull($post->media_id);
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/media_publish'));
    }
}
