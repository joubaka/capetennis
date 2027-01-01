<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use App\Services\Marketing\InstagramRatingHighlights;
use App\Services\Marketing\InstagramRecalculatedRatings;
use App\Services\Marketing\InstagramWrapGraphic;
use App\Services\Marketing\InstagramWrapPublisher;
use App\Services\Marketing\WeeklyInstagramWrap;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class WeeklyInstagramWrapController extends Controller
{
    private const FULL_RANKINGS_WEEK = '2026-12-28';

    private const REVIEW_LAYOUT_PATH = 'instagram-review/2026-12-28.json';

    private const REVIEW_MANIFEST_PATH = 'instagram-review/2026-12-28-publication.json';

    public function index(Request $request, WeeklyInstagramWrap $service, InstagramWrapPublisher $publisher)
    {
        return response($this->draftPreview($request, $service, $publisher))
            ->header('Cache-Control', 'private, no-store');
    }

    public function rankings(
        Request $request,
        InstagramWeeklyWrap $wrap,
        WeeklyInstagramWrap $service,
        InstagramWrapPublisher $publisher,
        InstagramRatingHighlights $highlights,
    ) {
        abort_unless($this->canReviewFullRankings($wrap), 404);

        $reportDate = CarbonImmutable::parse($wrap->week_of, WeeklyInstagramWrap::TIMEZONE)->subDay();
        $rankings = $highlights->privateRankings($reportDate);

        return response($this->draftPreview($request, $service, $publisher, $wrap, $rankings))
            ->header('Cache-Control', 'private, no-store');
    }

    private function draftPreview(
        Request $request,
        WeeklyInstagramWrap $service,
        InstagramWrapPublisher $publisher,
        ?InstagramWeeklyWrap $rankingsWrap = null,
        ?array $privateRankings = null,
    ) {
        $showRankingsSidebar = $rankingsWrap !== null;
        $rankingsUnavailable = $showRankingsSidebar && $privateRankings === null;
        $ready = Schema::hasTable('instagram_weekly_wraps');
        $week = $service->week();
        $archiveId = $request->integer('published_wrap');
        $archive = $ready && ! $showRankingsSidebar && $archiveId > 0
            ? InstagramWeeklyWrap::where('status', 'published')->findOrFail($archiveId)
            : null;
        $upcomingDraft = $ready ? InstagramWeeklyWrap::where('week_of', $week->addWeek()->toDateString())
            ->where('status', 'draft')->first() : null;
        $previewUpcoming = ! $archive && $upcomingDraft !== null && ($showRankingsSidebar
            ? $rankingsWrap->is($upcomingDraft) : $request->query('preview') === 'next');
        $historicalWrap = $ready && InstagramRecalculatedRatings::WEEK_OF < $week->toDateString()
            ? InstagramWeeklyWrap::where('week_of', InstagramRecalculatedRatings::WEEK_OF)->first()
            : null;
        $previewHistorical = ! $archive && ! $showRankingsSidebar && $historicalWrap !== null && $request->query('preview') === 'recalculated';
        $wrap = match (true) {
            $showRankingsSidebar => $rankingsWrap,
            $archive !== null => $archive,
            $previewUpcoming => $upcomingDraft,
            $previewHistorical => $historicalWrap,
            default => $ready ? InstagramWeeklyWrap::where('week_of', $week->toDateString())->first() : null,
        };
        $graphicsEligible = ! $wrap || $service->recalculatedGraphicsEligible($wrap);
        $reviewLayout = $wrap ? $this->reviewLayout($wrap) : null;
        $publicationLayout = $wrap && $reviewLayout && $this->canReviewFullRankings($wrap)
            ? $this->publicationLayout($wrap, $reviewLayout)
            : null;
        if (! $graphicsEligible || $rankingsUnavailable) {
            $wrap->content = array_replace($wrap->content, ['ratings' => []]);
        }
        $history = $ready ? InstagramWeeklyWrap::where('status', 'published')->latest('week_of')->limit(8)->get() : collect();
        $reportDate = $wrap ? CarbonImmutable::parse($wrap->week_of, WeeklyInstagramWrap::TIMEZONE)->subDay() : $week->subDay();
        $movementsFilters = ['period' => 'monthly', 'direction' => 'gainers'];
        if (! $reportDate->isAfter(CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE))) {
            $movementsFilters['to'] = $reportDate->toDateString();
            $comparisonStart = $wrap->content['ratings'][0]['comparison_start'] ?? null;
            if ($comparisonStart !== null && $comparisonStart !== $reportDate->subMonthNoOverflow()->toDateString()) {
                $movementsFilters['period'] = 'custom';
                $movementsFilters['from'] = $comparisonStart;
            }
        }

        return view('backend.marketing.instagram-wrap', [
            'ready' => $ready,
            'wrap' => $wrap,
            'upcomingDraft' => $upcomingDraft,
            'previewUpcoming' => $previewUpcoming,
            'historicalWrap' => $historicalWrap,
            'previewHistorical' => $previewHistorical,
            'graphicsEligible' => $graphicsEligible,
            'archive' => $archive,
            'canReviewFullRankings' => $wrap && $this->canReviewFullRankings($wrap),
            'showRankingsSidebar' => $showRankingsSidebar,
            'rankingsUnavailable' => $rankingsUnavailable,
            'privateRankings' => $privateRankings,
            'reviewLayout' => $reviewLayout,
            'publicationLayout' => $publicationLayout,
            'reportDate' => $reportDate,
            'history' => $history,
            'connected' => $publisher->ready(),
            'caption' => $wrap ? $service->caption($wrap, numberedReviewEstimates: $graphicsEligible && ! $rankingsUnavailable && ! empty($reviewLayout)) : null,
            'movementsFilters' => $movementsFilters,
        ]);
    }

    private function canReviewFullRankings(InstagramWeeklyWrap $wrap): bool
    {
        return $wrap->week_of === self::FULL_RANKINGS_WEEK && $wrap->status === 'draft';
    }

    private function reviewLayout(InstagramWeeklyWrap $wrap): ?array
    {
        if (! $this->canReviewFullRankings($wrap)) {
            return $wrap->content['review_layout'] ?? null;
        }

        $layout = Storage::disk('local')->json(self::REVIEW_LAYOUT_PATH);

        return is_array($layout) && $layout !== [] ? $layout : null;
    }

    private function publicationLayout(InstagramWeeklyWrap $wrap, array $layout): ?array
    {
        $manifest = Storage::disk('local')->json(self::REVIEW_MANIFEST_PATH);
        if (! is_array($manifest)
            || ($manifest['ratings'] ?? null) !== self::reviewDigest($wrap->content['ratings'])
            || ($manifest['layout'] ?? null) !== self::reviewDigest($layout)) {
            return null;
        }

        return $layout;
    }

    public static function reviewDigest(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function recalculate(InstagramWeeklyWrap $wrap, WeeklyInstagramWrap $service)
    {
        abort_unless($wrap->week_of === InstagramRecalculatedRatings::WEEK_OF
            && $wrap->week_of < $service->week()->toDateString(), 404);

        $feedback = DB::transaction(function () use ($wrap, $service) {
            $locked = InstagramWeeklyWrap::lockForUpdate()->findOrFail($wrap->id);
            abort_unless($locked->status === 'draft', 409, 'This wrap has already been approved.');
            $content = $service->historicalContent($locked);
            if ($content === null) {
                return 'There are no eligible recalculated ratings to add to this draft.';
            }
            if ($locked->content == $content) {
                return 'Draft refreshed. No changes found.';
            }
            $locked->update(['content' => $content]);

            return 'Draft refreshed with recalculated ratings.';
        });

        return redirect()->to(route('superadmin.marketing.instagram.index', ['preview' => 'recalculated']).'#instagram-draft-feedback')
            ->with('instagram_draft_feedback', $feedback);
    }

    public function generate(WeeklyInstagramWrap $service)
    {
        $wrap = $service->generate();
        $feedback = 'This week’s draft is ready for review.';
        if (! $wrap->wasRecentlyCreated) {
            $week = CarbonImmutable::parse($wrap->week_of, WeeklyInstagramWrap::TIMEZONE);
            $content = $wrap->status === 'draft' ? $service->content($week) : null;
            $feedback = DB::transaction(function () use ($wrap, $content) {
                $locked = InstagramWeeklyWrap::lockForUpdate()->findOrFail($wrap->id);
                if ($locked->status !== 'draft' || $content === null) {
                    return 'This week’s wrap has already been approved.';
                }
                if ($locked->content == $content) {
                    return 'Draft refreshed. No changes found.';
                }

                $locked->update(['content' => $content]);

                return 'Draft refreshed with the latest eligible updates.';
            });
        }

        return redirect()->to(route('superadmin.marketing.instagram.index').'#instagram-draft-feedback')
            ->with('instagram_draft_feedback', $feedback);
    }

    public function approve(Request $request, InstagramWeeklyWrap $wrap, WeeklyInstagramWrap $service, InstagramWrapPublisher $publisher)
    {
        $data = $request->validate(['preview' => ['required', 'string', 'size:64']]);
        abort_unless($publisher->ready(), 409, 'Configure the Instagram connection first.');
        $approved = DB::transaction(function () use ($request, $wrap, $data, $service) {
            $locked = InstagramWeeklyWrap::lockForUpdate()->findOrFail($wrap->id);
            abort_unless($locked->status === 'draft', 409, 'This wrap has already been approved.');
            $currentContent = $service->approvalContent($locked);
            abort_if($currentContent === null, 409, 'Only the current wrap or the eligible recalculated December wrap can be approved.');
            $layout = null;
            if ($this->canReviewFullRankings($locked)) {
                $review = $this->reviewLayout($locked);
                $layout = $review ? $this->publicationLayout($locked, $review) : null;
                abort_unless($layout !== null, 409, 'The reviewed December carousel must match the verified ratings and player list.');
            }
            $approvedContent = $currentContent + ($layout ? ['review_layout' => $layout] : []);
            $savedContent = $layout ? array_diff_key($locked->content, ['review_layout' => true]) : $locked->content;
            $unchanged = $savedContent == $currentContent;
            if (! $unchanged) {
                $locked->update(['content' => $currentContent]);
            }
            if (! $unchanged || ! hash_equals(self::previewHash($locked, $layout), $data['preview'])) {
                return false;
            }
            abort_unless(array_filter($locked->content), 409, 'There is nothing to publish for this week.');
            $locked->update([
                'content' => $approvedContent,
                'status' => 'publishing',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);

            return true;
        });

        if (! $approved) {
            return back()->withErrors(['preview' => 'The wrap changed. Review the refreshed preview before approving.']);
        }

        return back()->with('success', $publisher->publish($wrap->refresh()));
    }

    public function check(InstagramWeeklyWrap $wrap, InstagramWrapPublisher $publisher)
    {
        abort_unless($publisher->ready() && $wrap->status === 'publishing', 409);

        return back()->with('success', $publisher->check($wrap));
    }

    public function preview(Request $request, InstagramWeeklyWrap $wrap, InstagramWrapGraphic $graphic, WeeklyInstagramWrap $service)
    {
        abort_unless(function_exists('imagejpeg'), 503);
        abort_unless($service->recalculatedGraphicsEligible($wrap), 404);

        $slide = $request->integer('slide');
        abort_unless($slide >= 0 && $slide <= count($wrap->content['ratings']), 404);
        abort_if($slide > 0 && ! isset($wrap->content['ratings'][$slide - 1]['players']), 404);
        if ($this->canReviewFullRankings($wrap) && ($layout = $this->reviewLayout($wrap))) {
            if ($this->publicationLayout($wrap, $layout)) {
                $wrap->content = array_replace($wrap->content, ['review_layout' => $layout]);
            }
        }

        return $this->jpeg($graphic->jpeg($wrap, $slide));
    }

    public function image(Request $request, InstagramWeeklyWrap $wrap, InstagramWrapGraphic $graphic, WeeklyInstagramWrap $service)
    {
        abort_unless(in_array($wrap->status, ['publishing', 'published'], true) && $wrap->approved_at, 404);

        return $this->preview($request, $wrap, $graphic, $service);
    }

    public function monthlyImage(Request $request, InstagramMonthlyMoversPost $wrap, InstagramWrapGraphic $graphic)
    {
        abort_unless(in_array($wrap->status, ['publishing', 'published'], true) && $wrap->approved_at, 404);
        if (isset($wrap->content['ratings'][0]['recalculated'])) {
            $month = CarbonImmutable::parse($wrap->month_of, WeeklyInstagramWrap::TIMEZONE);
            if ($wrap->status === 'published' && $wrap->month_of === '2026-12-01' && ! isset($wrap->content['monthly_layout'])) {
                $current = ['automatic' => true, 'ratings' => app(\App\Services\Marketing\InstagramReconstructedMovers::class)
                    ->sections($month, config('instagram.monthly_reconstructions.2026-12', []), publishedHistory: true)];
            } else {
                $current = app(WeeklyInstagramWrap::class)->monthlyContent($month);
            }
            abort_unless($current && $current == $wrap->content, 404);
        }
        $slide = $request->integer('slide');
        abort_unless($slide >= 1 && isset(InstagramWrapGraphic::monthlySlides($wrap)[$slide - 1]), 404);
        abort_unless(function_exists('imagejpeg'), 503);

        return $this->jpeg($graphic->jpeg($wrap, $slide));
    }

    public function fridayImage(Request $request, InstagramFridayEntriesPost $wrap, InstagramWrapGraphic $graphic)
    {
        abort_unless(in_array($wrap->status, ['publishing', 'published'], true) && $wrap->approved_at, 404);
        abort_unless($request->integer('slide') === 0, 404);
        abort_unless(function_exists('imagejpeg'), 503);

        return $this->jpeg($graphic->jpeg($wrap));
    }

    public function linkInBio(WeeklyInstagramWrap $service)
    {
        $wrap = Schema::hasTable('instagram_weekly_wraps')
            ? InstagramWeeklyWrap::where('status', 'published')->latest('week_of')->first() : null;
        $results = $wrap ? $service->results(CarbonImmutable::parse($wrap->week_of, WeeklyInstagramWrap::TIMEZONE)) : [];

        return view('frontend.instagram-events', ['entries' => $service->openEntries(), 'results' => $results]);
    }

    public static function previewHash(InstagramWeeklyWrap $wrap, ?array $layout = null): string
    {
        return self::reviewDigest($layout ? array_replace($wrap->content, ['review_layout' => $layout]) : $wrap->content);
    }

    private function jpeg(string $data)
    {
        return response($data)->header('Content-Type', 'image/jpeg')->header('Cache-Control', 'private, no-store');
    }
}
