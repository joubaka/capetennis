<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use App\Services\Marketing\InstagramWrapGraphic;
use App\Services\Marketing\WeeklyInstagramWrap;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class InstagramSchedulePreviewController extends Controller
{
    public function show(Request $request, string $kind, WeeklyInstagramWrap $service, InstagramWrapGraphic $graphic)
    {
        $today = CarbonImmutable::today(WeeklyInstagramWrap::TIMEZONE);
        $friday = $today->isFriday() ? $today : $today->next(CarbonImmutable::FRIDAY);
        [$model, $dateColumn, $target, $title, $emptyMessage] = match ($kind) {
            'weekly-auto' => [
                new InstagramWeeklyWrap, 'week_of', $service->week(), 'Monday Weekly Wrap',
                'No eligible saved ratings are available for this reporting week.',
            ],
            'monthly' => [
                new InstagramMonthlyMoversPost, 'month_of', $today->startOfMonth()->subMonthNoOverflow(), 'Monthly Biggest Movers',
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

        $period = $target;
        $showPreview = true;
        if ($request->has('post')) {
            abort_unless($query && $request->integer('post') > 0, 404);
            $post = $query->findOrFail($request->integer('post'));
            $period = CarbonImmutable::parse($post->{$dateColumn}, WeeklyInstagramWrap::TIMEZONE);
            $showPreview = $post->status === 'published' || (
                $period->isSameDay($target)
                && $post->content == $this->content($service, $kind, $period)
            );
        } else {
            $content = $this->content($service, $kind, $target);
            $post = $content ? $model->fill([$dateColumn => $target->toDateString(), 'content' => $content]) : null;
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

        return response()->view('backend.marketing.instagram-scheduled-preview', [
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

    private function content(WeeklyInstagramWrap $service, string $kind, CarbonImmutable $period): ?array
    {
        return match ($kind) {
            'weekly-auto' => $service->automaticContent($period),
            'monthly' => $service->monthlyContent($period),
            'friday' => $service->fridayContent($period),
        };
    }
}
