<?php

namespace App\Services\Marketing;

use App\Models\InstagramFridayEntriesPost;
use App\Models\InstagramMonthlyMoversPost;
use App\Models\InstagramWeeklyWrap;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

class InstagramWrapPublisher
{
    public function ready(): bool
    {
        return function_exists('imagejpeg') && function_exists('imagettftext')
            && str_starts_with((string) config('app.url'), 'https://')
            && in_array(config('instagram.login_mode'), ['instagram', 'unified'], true)
            && preg_match('/^v\d+\.\d+$/D', (string) config('instagram.version'))
            && ctype_digit((string) config('instagram.account'))
            && filled(config('instagram.token'))
            && (! $this->usesUnifiedLogin() || (
                ctype_digit((string) config('instagram.business'))
                && preg_match('/^[a-z0-9._]{1,30}$/iD', (string) config('instagram.username'))
            ));
    }

    public function unifiedConnectionError(): ?string
    {
        if (! $this->usesUnifiedLogin() || ! $this->ready()) {
            return 'Instagram Unified Login publishing is not configured.';
        }

        try {
            $business = $this->client()->get('me', ['fields' => 'client_business_id']);
            if (! $business->successful() || $business->json('client_business_id') !== (string) config('instagram.business')) {
                return 'Meta did not verify the configured Instagram business portfolio.';
            }

            $accounts = $this->client()->get('me/assigned_instagram_accounts', ['fields' => 'id,username']);
            $assigned = $accounts->json('data');
            $accountId = (string) config('instagram.account');
            $username = strtolower((string) config('instagram.username'));
            if (! $accounts->successful() || ! is_array($assigned) || ! collect($assigned)->contains(
                fn (mixed $account) => is_array($account)
                    && ($account['id'] ?? null) === $accountId
                    && is_string($account['username'] ?? null)
                    && strtolower($account['username']) === $username
            )) {
                return 'Meta did not verify the configured Instagram account and username for this app.';
            }

            $quota = $this->client()->get($accountId.'/content_publishing_limit', ['fields' => 'quota_usage,config']);
            $usage = $quota->json('data.0.quota_usage');
            $limit = $quota->json('data.0.config.quota_total');
            if (! $quota->successful() || ! is_int($usage) || $usage < 0 || ! is_int($limit) || $limit < 1) {
                return 'Meta did not verify access to the Instagram publishing limit.';
            }
            if ($usage >= $limit) {
                return 'The Instagram account has reached its publishing limit.';
            }
        } catch (ConnectionException) {
            return 'Cape Tennis could not reach Meta to verify the Instagram connection.';
        }

        return null;
    }

    public function publish(InstagramWeeklyWrap $wrap): string
    {
        return Cache::lock($this->lockName($wrap), 180)->get(
            fn () => $this->upload($wrap->refresh())
        ) ?: 'A publication request is already in progress.';
    }

    private function upload(InstagramWeeklyWrap $wrap): string
    {
        if ($wrap->status !== 'publishing' || $wrap->container_id) {
            return 'This wrap already has an Instagram publication request.';
        }
        if ((isset($wrap->content['ratings'][0]['recalculated']) || isset($wrap->content['review_layout']) || ! empty($wrap->content['automatic']))
            && $this->hasChanged($wrap)) {
            $this->updateClaim($wrap, ['status' => 'draft']);

            return 'The approved draft changed before upload. Refresh the draft and review it again.';
        }
        if ($this->usesUnifiedLogin() && ($error = $this->unifiedConnectionError()) !== null) {
            $this->updateClaim($wrap, ['status' => 'draft']);

            return $error;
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
        $monthly = $wrap instanceof InstagramMonthlyMoversPost;
        $sections = $wrap->content['ratings'];
        if ($monthly && (! is_array($sections) || $sections === [] || ! array_is_list($sections) || count($sections) > 3
            || array_any($sections, fn ($section) => empty($section['players'])))) {
            return null;
        }
        if ($monthly) {
            $slides = InstagramWrapGraphic::monthlySlides($wrap);
            if (array_sum(array_map(fn ($slide) => count($slide['pools'] ?? [$slide]), $slides)) !== count($sections)) {
                return null;
            }
            $sections = $slides;
        }

        $layout = $wrap->content['review_layout'] ?? [];
        $caption = app(WeeklyInstagramWrap::class)->caption($wrap, numberedReviewEstimates: $layout !== []);
        $friday = $wrap instanceof InstagramFridayEntriesPost;
        $imageRoute = match (true) {
            $monthly => 'instagram-movers.image',
            $friday => 'instagram-friday-entries.image',
            default => 'instagram-wrap.image',
        };
        $image = fn (int $slide) => URL::temporarySignedRoute($imageRoute, now()->addHour(), [
            'wrap' => $wrap,
            'slide' => $slide,
        ]);
        if ($monthly && count($sections) === 1) {
            return $this->client()->post($account.'/media', [
                'image_url' => $image(1),
                'caption' => $caption,
                'alt_text' => \Illuminate\Support\Str::limit($this->slideAlt($sections[0], null, true), 950),
            ])->json('id');
        }
        if ($sections === []) {
            return $this->client()->post($account.'/media', [
                'image_url' => $image(0),
                'caption' => $caption,
                'alt_text' => $friday ? 'Cape Tennis entries closing next week. Event names and deadlines are listed in the caption.'
                    : 'Cape Tennis Weekly Wrap. See the caption for this week’s events.',
            ])->json('id');
        }

        $children = [];
        foreach ([null, ...$sections] as $slide => $section) {
            if ($monthly && $slide === 0) {
                continue;
            }
            $alt = $section ? $this->slideAlt($section, $layout[$section['label']] ?? null, $monthly) : 'Cape Tennis Weekly Wrap';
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

    private function slideAlt(array $section, ?array $layout, bool $monthly): string
    {
        if ($monthly && isset($section['pools'])) {
            return implode('. ', array_map(fn ($pool) => $this->slideAlt($pool, null, true), $section['pools']));
        }
        if ($layout !== null) {
            $alt = [$section['label'].'.'];
            foreach (['Ranked ratings', 'Low Confidence Estimates'] as $estimates => $title) {
                $alt[] = $title.'.';
                foreach (['Boys', 'Girls'] as $gender) {
                    $rows = $layout[$gender];
                    $players = collect($rows)->whereStrict('low', (bool) $estimates)
                        ->sortByDesc(fn (array $row) => (float) $row['score'])->values();
                    if ($players->isNotEmpty()) {
                        $alt[] = $gender.': '.$players->map(fn (array $row, int $index) => ($index + 1).'. '.$row['name'].' '.$row['score'])->implode('; ').'.';
                    }
                }
            }

            return implode(' ', $alt);
        }

        return implode(' ', array_filter([
            $section['recalculated'] ?? null,
            $section['label'].'.',
            implode('; ', array_map(
                fn (array $row) => (isset($row['gender']) ? $row['gender'].': ' : '').$row['name'].' '
                    .($monthly ? InstagramWrapGraphic::monthlyGain($row['value']) : $row['value'])
                    .(! empty($row['low_confidence']) ? ' (low confidence)' : ''),
                $section['players'],
            )),
        ]));
    }

    private function hasChanged(InstagramWeeklyWrap $wrap): bool
    {
        $content = empty($wrap->content['automatic']) ? Arr::except($wrap->content, ['review_layout']) : $wrap->content;

        return $content != app(WeeklyInstagramWrap::class)->approvalContent($wrap);
    }

    private function finish(InstagramWeeklyWrap $wrap, bool $firstAttempt = false): string
    {
        if ($this->hasChanged($wrap)) {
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
        return Cache::lock($this->lockName($wrap), 180)->get(function () use ($wrap) {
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
            if ($this->usesUnifiedLogin() && ($error = $this->unifiedConnectionError()) !== null) {
                return $error;
            }

            return $this->finish($wrap);
        }

        return 'Publication is awaiting confirmation. Check Instagram status before taking further action.';
    }

    private function updateClaim(InstagramWeeklyWrap $wrap, array $attributes): void
    {
        $wrap->newQuery()->whereKey($wrap->id)->where('status', 'publishing')
            ->where('container_id', $wrap->container_id)->update($attributes);
    }

    private function lockName(InstagramWeeklyWrap $wrap): string
    {
        $prefix = match (true) {
            $wrap instanceof InstagramMonthlyMoversPost => 'instagram-movers:',
            $wrap instanceof InstagramFridayEntriesPost => 'instagram-friday-entries:',
            default => 'instagram-wrap:',
        };

        return $prefix.$wrap->id;
    }

    private function client(): PendingRequest
    {
        $host = $this->usesUnifiedLogin() ? 'graph.facebook.com' : 'graph.instagram.com';

        return Http::baseUrl('https://'.$host.'/'.config('instagram.version').'/')
            ->withToken(config('instagram.token'))->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10);
    }

    private function usesUnifiedLogin(): bool
    {
        return config('instagram.login_mode') === 'unified';
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && ctype_digit($id);
    }
}
