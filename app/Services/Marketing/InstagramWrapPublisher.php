<?php

namespace App\Services\Marketing;

use App\Models\InstagramWeeklyWrap;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

class InstagramWrapPublisher
{
    public function ready(): bool
    {
        return function_exists('imagejpeg') && function_exists('imagettftext')
            && str_starts_with((string) config('app.url'), 'https://')
            && preg_match('/^v\d+\.\d+$/D', (string) config('instagram.version'))
            && ctype_digit((string) config('instagram.account'))
            && filled(config('instagram.token'));
    }

    public function publish(InstagramWeeklyWrap $wrap): string
    {
        return Cache::lock('instagram-wrap:'.$wrap->id, 180)->get(
            fn () => $this->upload($wrap->refresh())
        ) ?: 'A publication request is already in progress.';
    }

    private function upload(InstagramWeeklyWrap $wrap): string
    {
        if ($wrap->status !== 'publishing' || $wrap->container_id) {
            return 'This wrap already has an Instagram publication request.';
        }
        try {
            $account = config('instagram.account');
            $container = $this->createContainer($account, $wrap);

            if (! $this->validId($container)) {
                $wrap->update(['status' => 'draft']);

                return 'Instagram did not accept the graphic. Check the connection and try again.';
            }
            $wrap->update(['container_id' => $container]);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            $wrap->update(['status' => 'draft']);

            return 'Could not upload the graphic to Instagram. Try again.';
        }

        return $this->finish($wrap, firstAttempt: true);
    }

    private function createContainer(string $account, InstagramWeeklyWrap $wrap): mixed
    {
        $caption = app(WeeklyInstagramWrap::class)->caption($wrap);
        $image = fn (int $slide) => URL::temporarySignedRoute('instagram-wrap.image', now()->addHour(), [
            'wrap' => $wrap,
            'slide' => $slide,
        ]);
        $sections = $wrap->content['ratings'];
        if ($sections === []) {
            return $this->client()->post($account.'/media', [
                'image_url' => $image(0),
                'caption' => $caption,
                'alt_text' => 'Cape Tennis Weekly Wrap. See the caption for this week’s events.',
            ])->json('id');
        }

        $children = [];
        foreach ([null, ...$sections] as $slide => $section) {
            $alt = $section ? $section['label'].'. '.implode('; ', array_map(
                fn (array $row) => $row['name'].' '.$row['value'], $section['players']
            )) : 'Cape Tennis Weekly Wrap';
            $child = $this->client()->post($account.'/media', [
                'image_url' => $image($slide),
                'is_carousel_item' => true,
                'alt_text' => \Illuminate\Support\Str::limit($alt, 950),
            ])->json('id');
            if (! $this->validId($child)) {
                return null;
            }
            $children[] = $child;
        }

        return $this->client()->post($account.'/media', [
            'media_type' => 'CAROUSEL',
            'children' => implode(',', $children),
            'caption' => $caption,
        ])->json('id');
    }

    private function finish(InstagramWeeklyWrap $wrap, bool $firstAttempt = false): string
    {
        $service = app(WeeklyInstagramWrap::class);
        if ($wrap->week_of !== $service->week()->toDateString()
            || $wrap->content != $service->content($service->week())) {
            if ($firstAttempt) {
                $this->updateClaim($wrap, ['status' => 'draft', 'container_id' => null]);

                return 'The approved draft changed before publication. Refresh the draft and review it again.';
            }

            return 'The approved draft changed before publication. Wait for the unpublished container to expire before refreshing.';
        }

        try {
            $media = $this->client()->post(config('instagram.account').'/media_publish', [
                'creation_id' => $wrap->container_id,
            ])->json('id');
            if ($this->validId($media)) {
                $this->updateClaim($wrap, ['media_id' => $media, 'status' => 'published']);

                return 'Published to Instagram.';
            }
        } catch (\Illuminate\Http\Client\ConnectionException) {
            // Meta may have accepted the request before the connection dropped.
        }

        return $this->readStatus($wrap, false);
    }

    public function check(InstagramWeeklyWrap $wrap): string
    {
        return Cache::lock('instagram-wrap:'.$wrap->id, 180)->get(function () use ($wrap) {
            $wrap->refresh();
            if ($wrap->status !== 'publishing') {
                return 'This wrap already has a final status.';
            }
            if ($wrap->container_id) {
                return $this->readStatus($wrap, true);
            }
            if ($wrap->approved_at?->lte(now()->subMinutes(5))) {
                $this->updateClaim($wrap, ['status' => 'draft']);

                return 'No Instagram container was saved. Review the draft to try again.';
            }

            return 'The graphic upload is still in progress.';
        }) ?: 'A publication request is already in progress.';
    }

    private function readStatus(InstagramWeeklyWrap $wrap, bool $resume): string
    {
        try {
            $status = $this->client()->get($wrap->container_id, ['fields' => 'status_code'])->json('status_code');
        } catch (\Illuminate\Http\Client\ConnectionException) {
            $status = null;
        }

        if ($status === 'PUBLISHED') {
            $this->updateClaim($wrap, ['status' => 'published']);

            return 'Instagram confirmed publication.';
        }
        if (in_array($status, ['ERROR', 'EXPIRED'], true)) {
            $this->updateClaim($wrap, ['status' => 'draft', 'container_id' => null]);

            return 'The Instagram container failed or expired. Review the draft to try again.';
        }
        if ($resume && $status === 'FINISHED') {
            return $this->finish($wrap);
        }

        return 'Publication is awaiting confirmation. Check Instagram status before taking further action.';
    }

    private function updateClaim(InstagramWeeklyWrap $wrap, array $attributes): void
    {
        InstagramWeeklyWrap::whereKey($wrap->id)->where('status', 'publishing')
            ->where('container_id', $wrap->container_id)->update($attributes);
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl('https://graph.instagram.com/'.config('instagram.version').'/')
            ->withToken(config('instagram.token'))->acceptJson()->connectTimeout(4)->timeout(10);
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && ctype_digit($id);
    }
}
