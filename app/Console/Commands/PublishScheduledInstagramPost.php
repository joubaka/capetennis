<?php

namespace App\Console\Commands;

use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use App\Services\Marketing\InstagramWrapPublisher;
use App\Services\Marketing\InstagramReconstructedMovers;
use App\Services\Marketing\WeeklyInstagramWrap;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PublishScheduledInstagramPost extends Command
{
    protected $signature = 'marketing:instagram:publish
        {--monthly : Publish the previous calendar month’s movers}
        {--friday : Publish entry deadlines for the following week}';

    protected $description = 'Publish a scheduled post to Cape Tennis Instagram';

    public function handle(WeeklyInstagramWrap $service, InstagramWrapPublisher $publisher): int
    {
        $now = CarbonImmutable::now(WeeklyInstagramWrap::TIMEZONE);
        $monthly = $this->option('monthly');
        $friday = $this->option('friday');
        if ($monthly && $friday) {
            $this->error('Choose one scheduled Instagram post.');

            return self::FAILURE;
        }
        $enabledFrom = config(match (true) {
            $monthly => 'instagram.monthly_auto_publish_from',
            $friday => 'instagram.friday_auto_publish_from',
            default => 'instagram.weekly_auto_publish_from',
        });
        $scheduledDay = match (true) {
            $monthly => $now->day === 1,
            $friday => $now->isFriday(),
            default => $now->isMonday(),
        };
        if (! is_string($enabledFrom) || ! CarbonImmutable::canBeCreatedFromFormat($enabledFrom, 'Y-m-d')
            || $enabledFrom > $now->toDateString() || ! $scheduledDay
            || $now->format('H:i') < '08:00' || $now->format('H:i') > '12:00') {
            return self::SUCCESS;
        }

        $model = match (true) {
            $monthly => new InstagramMonthlyMoversPost,
            $friday => new InstagramFridayEntriesPost,
            default => new InstagramWeeklyWrap,
        };
        if (! Schema::hasTable($model->getTable())) {
            $this->error('The scheduled Instagram post database migration is required.');

            return self::FAILURE;
        }
        if (! $publisher->ready() || config('instagram.login_mode') !== 'unified'
            || strtolower((string) config('instagram.username')) !== 'capetennis1') {
            $this->error('The verified Cape Tennis Instagram publishing connection is required.');

            return self::FAILURE;
        }

        $period = match (true) {
            $monthly => $now->startOfMonth()->subMonthNoOverflow(),
            $friday => $now->startOfWeek(CarbonImmutable::MONDAY)->addWeek(),
            default => $service->week(),
        };
        $key = [$monthly ? 'month_of' : 'week_of' => $period->toDateString()];
        $wrap = $model->newQuery()->where($key)->first();
        if ($wrap && $wrap->status === 'publishing' && $wrap->container_id
            && $wrap->approved_by === null && ! empty($wrap->content['automatic'])) {
            $this->info($publisher->check($wrap));

            return self::SUCCESS;
        }
        if ($now->format('H:i') > '09:00'
            || ($wrap && ($wrap->status !== 'draft' || $wrap->approved_at || $wrap->container_id || $wrap->media_id))) {
            return self::SUCCESS;
        }

        if ($monthly) {
            app(InstagramReconstructedMovers::class)->prepare($period);
        }
        $content = match (true) {
            $monthly => $service->monthlyContent($period),
            $friday => $service->fridayContent($period),
            default => $service->automaticContent($period),
        };
        if ($content === null) {
            $this->warn(match (true) {
                $monthly => 'No eligible movers for the reporting month. Nothing was posted.',
                $friday => 'No public entries close next week. Nothing was posted.',
                default => 'No eligible saved ratings for the reporting week. Nothing was posted.',
            });

            return self::SUCCESS;
        }
        if (($error = $publisher->unifiedConnectionError()) !== null) {
            $this->error($error);

            return self::FAILURE;
        }

        $wrap ??= $model->newQuery()->firstOrCreate($key, ['content' => $content]);
        $claimed = DB::transaction(function () use ($wrap, $content) {
            $locked = $wrap->newQuery()->lockForUpdate()->findOrFail($wrap->id);
            if ($locked->status !== 'draft' || $locked->approved_at || $locked->container_id || $locked->media_id) {
                return false;
            }
            $locked->update(['status' => 'publishing', 'content' => $content, 'approved_by' => null, 'approved_at' => now()]);

            return true;
        });
        if ($claimed) {
            $this->info($publisher->publish($wrap));
        }

        return self::SUCCESS;
    }
}
