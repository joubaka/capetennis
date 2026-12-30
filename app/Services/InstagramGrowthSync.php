<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class InstagramGrowthSync
{
    private const INSIGHTS = ['reach', 'shares', 'saved', 'total_interactions'];

    public function run(): bool
    {
        $mode = config('instagram.login_mode');
        $account = (string) config('instagram.account');
        $username = strtolower((string) (config('instagram.username') ?: ($mode === 'instagram' ? 'capetennis1' : '')));
        $business = (string) config('instagram.business');
        if (! in_array($mode, ['instagram', 'unified'], true)
            || ! ctype_digit($account)
            || ! preg_match('/^[a-z0-9._]{1,30}$/D', $username)
            || ! preg_match('/^v\d+\.\d+$/D', (string) config('instagram.version'))
            || blank(config('instagram.token'))
            || ($mode === 'unified' && ! ctype_digit($business))) {
            return false;
        }

        return Cache::lock('instagram-growth-sync', 90)->get(function () use ($mode, $business, $account, $username) {
            try {
                if ($mode === 'unified' && ($this->get('me', 'client_business_id')['client_business_id'] ?? null) !== $business) {
                    return false;
                }
                $profile = $this->get($account, 'id,username,followers_count,media_count');
                $followers = $this->metric($profile['followers_count'] ?? null);
                if (($profile['id'] ?? null) !== $account || ! is_string($profile['username'] ?? null)
                    || strtolower($profile['username']) !== $username || $followers === null) {
                    return false;
                }
            } catch (ConnectionException) {
                return false;
            }

            $now = now();
            $day = $now->copy()->timezone('Africa/Johannesburg')->toDateString();
            $posts = $this->posts($account);
            $updates = ['followers', 'updated_at'];
            if ($posts !== null) {
                $previous = DB::table('instagram_growth_snapshots')
                    ->where('username', $username)->where('snapshot_date', $day)->value('posts');
                $byId = collect(json_decode($previous ?? '[]', true))->keyBy('id');
                foreach ($posts as $index => $post) {
                    foreach (self::INSIGHTS as $metric) {
                        $posts[$index][$metric] ??= $byId->get($post['id'])[$metric] ?? null;
                    }
                }
                $updates[] = 'posts';
            }
            if ($this->metric($profile['media_count'] ?? null) !== null) {
                $updates[] = 'media_count';
            }
            DB::table('instagram_growth_snapshots')->upsert([
                'snapshot_date' => $day,
                'username' => $username,
                'followers' => $followers,
                'media_count' => $this->metric($profile['media_count'] ?? null),
                'posts' => $posts === null ? null : json_encode($posts, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ], ['username', 'snapshot_date'], $updates);

            return true;
        });
    }

    private function client(PendingRequest $request): PendingRequest
    {
        $host = config('instagram.login_mode') === 'unified' ? 'graph.facebook.com' : 'graph.instagram.com';

        return $request->baseUrl('https://'.$host.'/'.config('instagram.version').'/')
            ->withToken(config('instagram.token'))->withoutRedirecting()->connectTimeout(2)->timeout(4);
    }

    private function get(string $path, string $fields, array $params = []): array
    {
        $response = $this->client(Http::acceptJson())->get($path, ['fields' => $fields] + $params);

        return $response->successful() && is_array($response->json()) ? $response->json() : [];
    }

    private function posts(string $account): ?array
    {
        try {
            $media = $this->get($account.'/media', 'id,media_type,permalink,timestamp,like_count,comments_count', ['limit' => 12]);
        } catch (ConnectionException) {
            return null;
        }

        if (! is_array($media['data'] ?? null) || ! array_is_list($media['data'])) {
            return null;
        }

        $posts = [];
        foreach (array_slice($media['data'], 0, 12) as $item) {
            if (! is_string($item['id'] ?? null) || ! ctype_digit($item['id'])
                || ! in_array($item['media_type'] ?? null, ['IMAGE', 'VIDEO', 'CAROUSEL_ALBUM'], true)) {
                continue;
            }

            $url = $item['permalink'] ?? null;
            $date = $item['timestamp'] ?? null;
            $posts[] = [
                'id' => $item['id'],
                'media_type' => $item['media_type'],
                'permalink' => is_string($url) && preg_match('~^https://(?:www\.)?instagram\.com/(?:p|reel|tv)/[\w-]+/?$~D', $url) ? $url : null,
                'timestamp' => is_string($date) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:?\d\d)$/D', $date) && strtotime($date) !== false ? $date : null,
                'like_count' => $this->metric($item['like_count'] ?? null),
                'comments_count' => $this->metric($item['comments_count'] ?? null),
            ] + array_fill_keys(self::INSIGHTS, null);
        }

        // Keep public counts available when Insights access is missing or a media type omits a metric.
        if (! $posts) {
            return $media['data'] === [] ? [] : null;
        }
        $responses = Http::pool(function (Pool $pool) use ($posts) {
            foreach ($posts as $index => $post) {
                $this->client($pool->as((string) $index))->get($post['id'].'/insights', ['metric' => implode(',', self::INSIGHTS)]);
            }
        }, concurrency: 4);

        foreach ($responses as $index => $response) {
            if (! $response instanceof Response || ! $response->successful() || ! is_array($response->json('data'))) {
                continue;
            }
            foreach ($response->json('data') as $row) {
                if (in_array($row['name'] ?? null, self::INSIGHTS, true)) {
                    $posts[$index][$row['name']] = $this->metric($row['values'][0]['value'] ?? null);
                }
            }
        }

        return $posts;
    }

    private function metric(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }
}
