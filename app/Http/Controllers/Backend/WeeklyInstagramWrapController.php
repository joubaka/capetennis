<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\InstagramWeeklyWrap;
use App\Services\Marketing\InstagramWrapGraphic;
use App\Services\Marketing\InstagramWrapPublisher;
use App\Services\Marketing\WeeklyInstagramWrap;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WeeklyInstagramWrapController extends Controller
{
    public function index(Request $request, WeeklyInstagramWrap $service, InstagramWrapPublisher $publisher)
    {
        $ready = Schema::hasTable('instagram_weekly_wraps');
        $week = $service->week();
        $upcomingDraft = $ready ? InstagramWeeklyWrap::where('week_of', $week->addWeek()->toDateString())
            ->where('status', 'draft')->first() : null;
        $previewUpcoming = $upcomingDraft !== null && $request->query('preview') === 'next';
        $wrap = $previewUpcoming
            ? $upcomingDraft
            : ($ready ? InstagramWeeklyWrap::where('week_of', $week->toDateString())->first() : null);
        $history = $ready ? InstagramWeeklyWrap::where('status', 'published')->latest('week_of')->limit(8)->get() : collect();

        return view('backend.marketing.instagram-wrap', [
            'ready' => $ready,
            'wrap' => $wrap,
            'upcomingDraft' => $upcomingDraft,
            'previewUpcoming' => $previewUpcoming,
            'history' => $history,
            'connected' => $publisher->ready(),
            'caption' => $wrap ? $service->caption($wrap) : null,
        ]);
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
        $week = $service->week();
        abort_unless($wrap->week_of === $week->toDateString(), 409, 'Only the current weekly wrap can be approved.');
        $currentContent = $service->content($week);

        $approved = DB::transaction(function () use ($request, $wrap, $data, $currentContent) {
            $locked = InstagramWeeklyWrap::lockForUpdate()->findOrFail($wrap->id);
            abort_unless($locked->status === 'draft', 409, 'This wrap has already been approved.');
            $unchanged = $locked->content == $currentContent;
            if (! $unchanged) {
                $locked->update(['content' => $currentContent]);
            }
            if (! $unchanged || ! hash_equals(self::previewHash($locked), $data['preview'])) {
                return false;
            }
            abort_unless(array_filter($locked->content), 409, 'There is nothing to publish for this week.');
            $locked->update([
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

    public function preview(Request $request, InstagramWeeklyWrap $wrap, InstagramWrapGraphic $graphic)
    {
        abort_unless(function_exists('imagejpeg'), 503);

        $slide = $request->integer('slide');
        abort_unless($slide >= 0 && $slide <= count($wrap->content['ratings']), 404);
        abort_if($slide > 0 && ! isset($wrap->content['ratings'][$slide - 1]['players']), 404);

        return $this->jpeg($graphic->jpeg($wrap, $slide));
    }

    public function image(Request $request, InstagramWeeklyWrap $wrap, InstagramWrapGraphic $graphic)
    {
        abort_unless(in_array($wrap->status, ['publishing', 'published'], true) && $wrap->approved_at, 404);

        return $this->preview($request, $wrap, $graphic);
    }

    public function linkInBio(WeeklyInstagramWrap $service)
    {
        $wrap = Schema::hasTable('instagram_weekly_wraps')
            ? InstagramWeeklyWrap::where('status', 'published')->latest('week_of')->first() : null;
        $results = $wrap ? $service->results(CarbonImmutable::parse($wrap->week_of, WeeklyInstagramWrap::TIMEZONE)) : [];

        return view('frontend.instagram-events', ['entries' => $service->openEntries(), 'results' => $results]);
    }

    public static function previewHash(InstagramWeeklyWrap $wrap): string
    {
        return hash('sha256', json_encode($wrap->content, JSON_THROW_ON_ERROR));
    }

    private function jpeg(string $data)
    {
        return response($data)->header('Content-Type', 'image/jpeg')->header('Cache-Control', 'private, no-store');
    }
}
