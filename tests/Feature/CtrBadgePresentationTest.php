<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Mockery;
use Tests\TestCase;

class CtrBadgePresentationTest extends TestCase
{
    public function test_ajax_configuration_uses_the_same_stamp_component_for_both_variants(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasRole')->with('super-user')->andReturnTrue();
        $user->shouldReceive('hasAnyRole')->andReturnFalse();
        auth()->setUser($user);
        $this->app->instance(\App\Services\Performance\PendingBankRefundCount::class, new class {
            public function count(): int { return 0; }
        });

        $html = view('draw.partials.player-rating-assets')->render();
        $this->assertSame(1, preg_match('/stampTemplates:\s*(\{.*\})\s*\};/s', $html, $matches));
        $templates = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['unknown', 'red', 'orange', 'green', 'yellow', 'standard'], array_keys($templates));
        foreach ($templates as $variants) {
            $this->assertSame(['shared', 'suggested_shared', 'local', 'suggested_local'], array_keys($variants));
            foreach ($variants as $template) {
                $this->assertStringContainsString('data-ctr-badge', $template);
                $this->assertStringContainsString('stroke-dasharray=', $template);
                $this->assertStringContainsString('__CTR_SCORE__', $template);
                $this->assertStringContainsString('__CTR_TITLE__', $template);
                $this->assertStringNotContainsString('98.7', $template);
                $this->assertStringNotContainsString(\App\Services\Performance\SuggestedCtrPresentation::EXPLANATION, $template, 'Dynamic titles arrive complete from the canonical badge service.');
            }
        }
        $this->assertStringContainsString('within-group only', $templates['unknown']['local']);
        $this->assertStringNotContainsString('within-group only', $templates['unknown']['shared']);
        $this->assertStringContainsString('Red ball', $templates['red']['shared']);
        $this->assertStringContainsString('Orange ball', $templates['orange']['local']);
        $this->assertStringContainsString('Suggested CTR', $templates['standard']['suggested_shared']);
        $this->assertStringNotContainsString('Suggested CTR', $templates['standard']['shared']);
    }

    public function test_explicit_ball_stage_controls_colour_independently_of_local_status(): void
    {
        foreach (['red' => '#c91822', 'orange' => '#b94a00', 'green' => '#095c60', 'yellow' => '#095c60', 'standard' => '#095c60'] as $stage => $ink) {
            foreach ([false, true] as $local) {
                $html = Blade::render('<x-ctr-badge :stage="$stage" :local="$local" :score="62.3" />', compact('stage', 'local'));
                $this->assertStringContainsString('color:'.$ink.'!important', $html);
                $this->assertStringContainsString('data-ctr-stage-known="true"', $html);
                $this->assertStringContainsString(in_array($stage, ['red', 'orange'], true) ? ucfirst($stage).' ball' : 'Green/Yellow ball', $html);
                $this->assertStringContainsString('62.3/100', preg_replace('/\s+/', '', strip_tags($html)));
                if ($local) {
                    $this->assertStringContainsString('within-group only', $html);
                }
            }
        }
        foreach ([null, 'unknown', 'u10', 'javascript:alert(1)', ['red']] as $stage) {
            $html = Blade::render('<x-ctr-badge :stage="$stage" :score="92.1" />', compact('stage'));
            $this->assertStringContainsString('color:#095c60!important', $html);
            $this->assertStringContainsString('data-ctr-stage="standard"', $html);
            $this->assertStringContainsString('data-ctr-stage-known="false"', $html);
            $this->assertStringContainsString('Ball stage not recorded', $html);
            $this->assertStringNotContainsString('Standard ball', $html);
        }
    }

    public function test_default_and_dense_variants_use_the_same_stamp_with_dynamic_scores(): void
    {
        foreach (['standard', 'small', 'inline'] as $size) {
            $shared = Blade::render('<x-ctr-badge :size="$size" :score="62.3" data-example="rating" />', compact('size'));
            $this->assertStringContainsString('data-ctr-badge', $shared);
            $this->assertStringContainsString('stroke-dasharray=', $shared);
            $this->assertStringContainsString('62.3/100', preg_replace('/\s+/', '', strip_tags($shared)));
            $this->assertStringContainsString('data-example="rating"', $shared);
            $this->assertStringNotContainsString('ctr-rating-badge', $shared);

            $local = Blade::render('<x-ctr-badge :size="$size" :score="93.1" :local="true" />', compact('size'));
            $this->assertStringContainsString('within-group only', $local);
            $this->assertStringContainsString('#754b0c', $local);
            $unrated = Blade::render('<x-ctr-badge :size="$size" />', compact('size'));
            $this->assertStringContainsString('unavailable', $unrated);
            $this->assertStringNotContainsString('/100', $unrated);
        }
    }

    public function test_badge_names_ctr_and_visibly_distinguishes_local_scores(): void
    {
        $shared = Blade::render('<x-ctr-badge :compact="true" :score="$score" />', ['score' => 72.4]);
        $this->assertStringContainsString('CTR 72.4', $shared);
        $this->assertStringContainsString('72/100', preg_replace('/\s+/', '', strip_tags($shared)));
        $this->assertStringNotContainsString('within-group only', $shared);
        $local = Blade::render('<x-ctr-badge :compact="true" :score="$score" :local="true" :title="$title" />', ['score' => 93.1, 'title' => '<script>unsafe</script>']);
        $this->assertStringContainsString('within-group only', $local);
        $this->assertStringContainsString('93/100', preg_replace('/\s+/', '', strip_tags($local)));
        $this->assertStringNotContainsString('<script>', $local);
        $this->assertStringContainsString('&lt;script&gt;', $local);
    }

    public function test_compact_display_truncates_only_the_visible_score_and_preserves_precise_details(): void
    {
        foreach ([[73.8, '73'], [99.9, '99'], [100, '100'], [0.9, '0']] as [$score, $expected]) {
            $html = Blade::render('<x-ctr-badge :compact="true" :score="$score" title="Saved fictional rating" />', compact('score'));
            $document = new \DOMDocument;
            @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new \DOMXPath($document);
            $this->assertSame($expected, $xpath->evaluate('string(//span[@data-ctr-badge]/span[2])'));
            $this->assertStringContainsString('CTR '.number_format($score, 1), $xpath->evaluate('string(//span[@data-ctr-badge]/@title)'));
            $this->assertStringContainsString('CTR '.number_format($score, 1), $xpath->evaluate('string(//span[@data-ctr-badge]/@aria-label)'));
        }
        foreach (['standard', 'small', 'inline'] as $size) {
            $html = Blade::render('<x-ctr-badge :size="$size" :score="73.8" />', compact('size'));
            $this->assertStringContainsString('73.8/100', preg_replace('/\s+/', '', strip_tags($html)), 'Profile/detail precision is not inferred from CSS size.');
        }
    }

    public function test_inline_overall_badge_keeps_scope_accessible_without_a_second_visible_label(): void
    {
        $html = Blade::render('<x-ctr-badge size="inline" :overall="true" :score="100.0" />');
        $this->assertStringContainsString('aria-label="CTR 100.0 · CTR · Green/Yellow · all ages"', $html);
        $this->assertStringContainsString('CTR100.0/100', preg_replace('/\s+/', '', strip_tags($html)));
        $this->assertStringNotContainsString('all ball levels', strip_tags($html));
    }

    public function test_missing_or_nonfinite_scores_cannot_appear_as_numeric_ctr(): void
    {
        foreach ([null, 'not-a-score', INF, NAN] as $score) {
            $html = Blade::render('<x-ctr-badge :compact="true" :score="$score" />', compact('score'));
            $this->assertStringContainsString('unavailable', $html);
            $this->assertStringNotContainsString('/100', $html);
            $this->assertStringNotContainsString('Suggested CTR', $html);
        }
    }

    public function test_suggested_ctr_is_visible_and_accessible_without_changing_the_score_or_ball(): void
    {
        $supported = ['score' => 68.9, 'comparable' => true, 'confidence_index' => 40,
            'confidence_label' => 'Medium', 'played' => 10, 'rating_scope' => 'all_age', 'component_inferred' => 0, 'bridge_count' => 0];
        foreach (['standard', 'small', 'inline'] as $size) {
            $normal = Blade::render('<x-ctr-badge :score="$rating[\'score\']" :rating="$rating" :size="$size" stage="orange" />', ['rating' => $supported, 'size' => $size]);
            $this->assertStringNotContainsString('Suggested CTR', $normal);
            foreach ([['evidence_basis' => 'finish_only'], ['comparable' => false], ['confidence_index' => 39], ['historical_connection' => true], ['within_group_score' => 68.9]] as $change) {
                $rating = array_replace($supported, $change);
                $html = Blade::render('<x-ctr-badge :score="$rating[\'score\']" :rating="$rating" :size="$size" stage="orange" />', compact('rating', 'size'));
                $this->assertStringContainsString('data-ctr-suggested="true"', $html);
                $this->assertStringContainsString('aria-label="Suggested CTR 68.9', $html);
                $this->assertStringContainsString('>Suggested CTR</span>', $html);
                $this->assertStringContainsString('background:#fff3d9', $html);
                $this->assertStringContainsString('68.9/100', preg_replace('/\s+/', '', strip_tags($html)));
                $this->assertStringContainsString('data-ctr-stage="orange"', $html);
                $this->assertStringNotContainsString('confirmed CTR', $html);
            }
        }
        $rating = array_replace($supported, ['evidence_basis' => 'finish_only']);
        $title = \App\Services\Performance\SuggestedCtrPresentation::EXPLANATION;
        $html = Blade::render('<x-ctr-badge :score="68.9" :rating="$rating" :title="$title" />', compact('rating', 'title'));
        $this->assertSame(1, substr_count($html, 'Suggested CTR:'));
    }
}
