<?php

namespace Tests\Unit;

use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use App\Services\Marketing\InstagramWrapGraphic;
use Tests\TestCase;

class InstagramWrapGraphicTest extends TestCase
{
    public function test_weekly_review_renders_equivalent_accents_identically_and_preserves_the_diaeresis(): void
    {
        $render = function (string $name): string {
            $post = new InstagramWeeklyWrap(['content' => [
                'ratings' => [['label' => 'Green/Yellow CTR', 'date' => '2026-12-31']],
                'review_layout' => ['Green/Yellow CTR' => [
                    'Boys' => [
                        ['name' => 'First Example', 'score' => '92.0', 'low' => false],
                        ['name' => 'Second Example', 'score' => '90.0', 'low' => false],
                        ['name' => $name, 'score' => '88.5', 'low' => false],
                    ],
                    'Girls' => [],
                ]],
            ]]);

            return hash('sha256', app(InstagramWrapGraphic::class)->jpeg($post, 1));
        };

        $card = $render('Daniël Example');
        $this->assertSame($card, $render("Danie\u{0308}l Example"));
        $this->assertNotSame($card, $render('Daniel Example'));
        $this->assertNotSame($card, $render("Dani\u{FFFF}l Example"));
    }

    public function test_monthly_gains_use_two_decimals_and_preserve_tiny_positive_movements(): void
    {
        $this->assertSame('+1.10', InstagramWrapGraphic::monthlyGain('+1.1000'));
        $this->assertSame('+0.01', InstagramWrapGraphic::monthlyGain('+0.0050'));
        $this->assertSame('<0.01', InstagramWrapGraphic::monthlyGain('+0.0001'));
    }

    public function test_monthly_graphic_renders_distinct_accents_and_formats_gains_without_zeroing_small_movements(): void
    {
        $render = function (string $name, string $gain): string {
            $post = new InstagramMonthlyMoversPost(['content' => ['ratings' => [[
                'label' => 'Green/Yellow CTR',
                'date' => '2026-12-31',
                'comparison_start' => '2026-12-01',
                'players' => [['gender' => 'Girls', 'name' => $name, 'value' => $gain]],
            ]]]]);
            $jpeg = app(InstagramWrapGraphic::class)->jpeg($post, 1);
            $this->assertSame([1080, 1080], array_slice(getimagesizefromstring($jpeg), 0, 2));

            return hash('sha256', $jpeg);
        };

        $card = $render('Zoë Example', '+1.1000');
        $this->assertNotSame($card, $render('Zoé Example', '+1.1000'));
        $this->assertSame($card, $render('Zoë Example', '+1.10'));
        $this->assertSame($render('Zoë Example', '<0.01'), $render('Zoë Example', '+0.0001'));
    }
}
