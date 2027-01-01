<?php

namespace Tests\Feature;

use App\Models\InstagramMonthlyMoversPost;
use App\Services\Marketing\InstagramWrapGraphic;
use App\Services\Marketing\InstagramWrapPublisher;
use App\Services\Marketing\WeeklyInstagramWrap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class InstagramPairedMoversTest extends TestCase
{
    use RefreshDatabase;

    private function moversPost(bool $standard): InstagramMonthlyMoversPost
    {
        $this->travelTo(now('Africa/Johannesburg')->setDate(2027, 2, 1)->setTime(8, 5));
        config(['instagram.login_mode' => 'instagram', 'instagram.account' => '123', 'instagram.version' => 'v27.0', 'instagram.token' => 'fake']);
        Http::preventStrayRequests();
        Http::fakeSequence()->push(['id' => '11'])->push(['id' => '12'])->push(['id' => '13'])->push(['id' => '14']);
        $labels = ['Red Ball', 'Orange Ball'];
        if ($standard) {
            $labels[] = 'Green/Yellow CTR';
        }
        $content = ['automatic' => true, 'monthly_layout' => 'paired-v1', 'ratings' => array_map(fn ($label) => [
            'label' => $label, 'comparison_start' => '2027-01-01', 'date' => '2027-01-31', 'baseline' => '2026-12-31',
            'recalculated' => 'Recalculated CTR gains  /  1-31 January 2027',
            'players' => [['name' => $label.' Player', 'gender' => 'Girls', 'value' => '+1.2000']],
        ], $labels)];
        $this->partialMock(WeeklyInstagramWrap::class)->shouldReceive('monthlyContent')->andReturn($content);

        return InstagramMonthlyMoversPost::create(['month_of' => '2027-01-01', 'status' => 'publishing', 'approved_at' => now(), 'content' => $content]);
    }

    public function test_three_pools_publish_two_signed_images_with_separate_rankings_and_legacy_order_preserved(): void
    {
        $post = $this->moversPost(true);
        $slides = InstagramWrapGraphic::monthlySlides($post);
        $this->assertSame(['Green/Yellow CTR', 'Orange Ball and Red Ball'], array_column($slides, 'label'));
        $this->assertSame([$post->content['ratings'][1], $post->content['ratings'][0]], $slides[1]['pools']);
        $this->assertSame('Published to Instagram.', app(InstagramWrapPublisher::class)->publish($post));
        Http::assertSentCount(4);
        $requests = Http::recorded();
        $this->assertSame('11,12', $requests[2][0]['children']);
        $this->assertStringContainsString('Green/Yellow CTR Player', $requests[0][0]['alt_text']);
        $this->assertStringNotContainsString('Red Ball Player', $requests[0][0]['alt_text']);
        foreach ([1, 2, 3] as $slide) {
            $url = URL::temporarySignedRoute('instagram-movers.image', now()->addHour(), ['wrap' => $post, 'slide' => $slide]);
            if ($slide === 3) {
                $this->get($url)->assertNotFound();
            } else {
                $this->assertSame($url, $requests[$slide - 1][0]['image_url']);
                $this->assertSame(app(InstagramWrapGraphic::class)->jpeg($post, $slide), $this->get($url)->assertOk()->getContent());
            }
        }
        $post->content = ['ratings' => $post->content['ratings']];
        $this->assertSame($post->content['ratings'], InstagramWrapGraphic::monthlySlides($post));
    }

    public function test_only_orange_and_red_publish_as_one_image_with_both_labels(): void
    {
        $post = $this->moversPost(false);
        $this->assertSame('Published to Instagram.', app(InstagramWrapPublisher::class)->publish($post));
        Http::assertSentCount(2);
        $request = Http::recorded()[0][0];
        $this->assertArrayNotHasKey('is_carousel_item', $request->data());
        $this->assertStringContainsString('Orange Ball Player +1.20', $request['alt_text']);
        $this->assertStringContainsString('Red Ball Player +1.20', $request['alt_text']);
        $this->assertStringContainsString('January 2027', $request['caption']);
    }
}
