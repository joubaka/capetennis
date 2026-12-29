<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\InstagramEventWrap;
use App\Services\Marketing\InstagramEventWrapReviews;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PrepareInstagramEventWraps extends Command
{
    protected $signature = 'marketing:instagram:event-reviews {event?* : Published event IDs to check for private review}';

    protected $description = 'Prepare private event wrap-ups from official published results';

    public function handle(InstagramEventWrapReviews $reviews): int
    {
        if (! Schema::hasTable((new InstagramEventWrap)->getTable())) {
            return self::SUCCESS;
        }

        $ids = $this->argument('event');
        if ($ids === []) {
            $reviews->enqueueRecent();

            return self::SUCCESS;
        }
        foreach ($ids as $id) {
            $event = ctype_digit($id) ? Event::query()->with('eventTypeModel')->find($id) : null;
            if (! $event || ! $reviews->canQueue($event)) {
                $this->error('Event '.$id.' is unavailable for wrap-up review.');

                return self::FAILURE;
            }
            $wrap = InstagramEventWrap::firstOrCreate(['event_id' => $event->id]);
            $wrap->setRelation('event', $event);
            $reviews->check($wrap);
            $this->info($event->name.($wrap->content ? ' · Unpublished draft' : ' · Waiting for published results'));
        }

        return self::SUCCESS;
    }
}
