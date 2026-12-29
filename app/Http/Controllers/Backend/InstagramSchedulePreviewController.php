<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use App\Services\Marketing\InstagramWrapGraphic;
use App\Services\Marketing\InstagramWrapPublisher;
use App\Services\Marketing\WeeklyInstagramWrap;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class InstagramSchedulePreviewController extends Controller
{
    public function show(Request $request, string $kind, WeeklyInstagramWrap $service, InstagramWrapGraphic $graphic)
    {
        $now = CarbonImmutable::now(WeeklyInstagramWrap::TIMEZONE);
        $today = $now->startOfDay();
        $friday = $today->isFriday() ? $today : $today->next(CarbonImmutable::FRIDAY);
        [$model, $dateColumn, $target, $title, $emptyMessage] = match ($kind) {
            'weekly-auto' => [
                new InstagramWeeklyWrap, 'week_of', $service->week(), 'Monday Weekly Wrap',
                'No eligible saved ratings are available for this reporting week.',
            ],
            'monthly' => [
                new InstagramMonthlyMoversPost, 'month_of', $today->startOfMonth(), 'Monthly Biggest Movers',
                'No qualifying gains are available for this month.',
            ],
            'friday' => [
                new InstagramFridayEntriesPost, 'week_of', $friday->startOfWeek(CarbonImmutable::MONDAY)->addWeek(),
                'Friday Entry Deadlines', 'No eligible open entries close in this preview week.',
            ],
            default => abort(404),
        };

        $query = Schema::hasTable($model->getTable()) ? $model->newQuery() : null;
        if ($kind === 'weekly-auto') {
            $query?->where('content->automatic', true);
        }
        $saved = $query ? (clone $query)->orderByDesc($dateColumn)->limit(8)->get() : collect();

        $months = [];
        if ($kind === 'monthly') {
            if ($today->day === 1 && $now->format('H:i') <= '12:00') {
                $previous = $target->subMonthNoOverflow();
                $state = $query ? (clone $query)->where($dateColumn, $previous->toDateString())->value('status') : null;
                if ($state === 'publishing' || ($state !== 'published' && $now->format('H:i') <= '09:00')) {
                    $target = $previous;
                }
            }
            foreach (range(0, 12) as $offset) {
                $date = $target->subMonthsNoOverflow($offset);
                $months[$date->format('Y-m')] = $date->format('F Y');
            }
            foreach ($saved as $entry) {
                $date = CarbonImmutable::parse($entry->month_of, WeeklyInstagramWrap::TIMEZONE);
                if ($date->lessThanOrEqualTo($target)) {
                    $months[$date->format('Y-m')] = $date->format('F Y');
                }
            }
            krsort($months);
        }
        $period = $target;
        if ($request->has('month')) {
            $month = $request->query('month');
            abort_unless(is_string($month) && isset($months[$month]) && ! $request->has('post'), 404);
            $period = CarbonImmutable::parse($month.'-01', WeeklyInstagramWrap::TIMEZONE);
        }
        $record = $kind === 'monthly' && $query && ! $request->has('post')
            ? (clone $query)->where($dateColumn, $period->toDateString())->first() : null;
        $showPreview = true;
        if ($request->has('post')) {
            abort_unless($query && $request->integer('post') > 0, 404);
            $post = $query->findOrFail($request->integer('post'));
            $record = $post;
            $period = CarbonImmutable::parse($post->{$dateColumn}, WeeklyInstagramWrap::TIMEZONE);
            $showPreview = $post->status === 'published' || (
                $period->isSameDay($target)
                && $post->content == $this->content($service, $kind, $period)
            );
        } elseif ($record?->status === 'published') {
            $post = $record;
        } else {
            $content = $this->content($service, $kind, $period);
            $post = $content ? $model->fill([$dateColumn => $period->toDateString(), 'content' => $content]) : null;
            if ($record?->status === 'publishing') {
                $showPreview = $content && $record->content == $content;
            }
        }

        $canRender = function_exists('imagejpeg') && function_exists('imagettftext');
        $slides = [];
        $caption = null;
        if ($post && $showPreview) {
            $sections = array_slice($post->content['ratings'], 0, 7);
            $labels = array_column($sections, 'label');
            if ($kind !== 'monthly') {
                array_unshift($labels, $kind === 'friday' ? 'Entries closing next week' : 'Weekly wrap cover');
            }
            foreach ($labels as $index => $label) {
                $slide = $index + (int) ($kind === 'monthly');
                $slides[] = [
                    'label' => $label,
                    'image' => $canRender ? 'data:image/jpeg;base64,'.base64_encode($graphic->jpeg($post, $slide)) : null,
                ];
            }
            $caption = $service->caption($post, numberedReviewEstimates: ! empty($post->content['review_layout']));
        }

        $monthly = [];
        if ($kind === 'monthly') {
            $publishDate = $period->startOfMonth()->addMonth();
            $isUpcoming = $period->isSameDay($target);
            [$status, $detail] = $this->monthlyStatus($record, $publishDate, $isUpcoming, $query !== null, $showPreview, $slides !== []);
            $monthly = compact('months', 'publishDate', 'isUpcoming', 'status', 'detail');
        }

        return response()->view('backend.marketing.instagram-scheduled-preview', $monthly + [
            'kind' => $kind,
            'title' => $title,
            'saved' => $saved,
            'dateColumn' => $dateColumn,
            'post' => $post,
            'period' => $period,
            'emptyMessage' => $showPreview ? $emptyMessage : 'This saved draft is outside the current preview period or its source data has changed. Select the preview from current data.',
            'slides' => $slides,
            'caption' => $caption,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function monthlyStatus(?InstagramMonthlyMoversPost $record, CarbonImmutable $date, bool $upcoming,
        bool $available, bool $current, bool $content): array
    {
        $from = config('instagram.monthly_auto_publish_from');

        return match (true) {
            $record?->status === 'published' => ['Published', 'Showing the saved post.'],
            ! $current => ['Blocked', 'The saved preview is no longer current.'],
            $record?->status === 'publishing' => ['Publishing', 'Awaiting Instagram confirmation.'],
            ! $upcoming => ['History', 'Preview only. This month is outside the upcoming schedule.'],
            ! $available => ['Blocked', 'The monthly publishing table is unavailable.'],
            $record && ($record->status !== 'draft' || $record->approved_at || $record->media_id || $record->container_id)
                => ['Blocked', 'An existing publication request needs review.'],
            ! is_string($from) || ! CarbonImmutable::canBeCreatedFromFormat($from, 'Y-m-d') || $from > $date->toDateString()
                => ['Blocked', 'Automatic publishing is off for this date.'],
            ! app(InstagramWrapPublisher::class)->ready() || config('instagram.login_mode') !== 'unified'
                || strtolower((string) config('instagram.username')) !== 'capetennis1'
                => ['Blocked', 'Check the Instagram account and image rendering settings.'],
            ! $content && ! config('instagram.monthly_reconstructions.'.$date->subMonth()->format('Y-m'))
                && $date->isAfter(CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE))
                => ['Scheduled', 'Waiting for qualifying gains. The post will be skipped if none qualify.'],
            ! $content => ['Blocked', 'No eligible comparison is available. Check the rating sources and approvals.'],
            default => ['Ready', 'Automatic publishing is scheduled for @capetennis1. Ratings and Instagram access are checked again before posting.'],
        };
    }

    private function content(WeeklyInstagramWrap $service, string $kind, CarbonImmutable $period): ?array
    {
        return match ($kind) {
            'weekly-auto' => $service->automaticContent($period),
            'monthly' => $service->monthlyContent($period),
            'friday' => $service->fridayContent($period),
        };
    }
}
