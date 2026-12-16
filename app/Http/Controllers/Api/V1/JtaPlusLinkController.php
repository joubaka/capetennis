<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Integrations\JtaPlusAccountLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class JtaPlusLinkController extends Controller
{
    public function consent(Request $request)
    {
        return response()->view('frontend.jta-plus-consent', ['link' => $this->authorizeRequest($request)])
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function confirm(Request $request, JtaPlusAccountLink $accounts)
    {
        $data = $this->authorizeRequest($request);
        $callback = config('integrations.jta.plus_callback');
        abort_unless(is_string($callback) && str_starts_with($callback, 'https://'), 503);

        $code = Str::random(64);
        $key = 'jta-plus-code:'.hash('sha256', $code);
        Cache::put($key, [
            'subject' => $data['subject'],
            'state' => $data['state'],
            'challenge' => $data['challenge'],
            'assertion' => $accounts->issue($request->user(), $data['subject']),
        ], now()->addMinutes(2));

        return redirect()->away($callback.'?'.http_build_query(['code' => $code, 'state' => $data['state']]))
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function redeem(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'alpha_num:ascii', 'size:64'],
            'state' => ['required', 'string', 'alpha_num:ascii', 'size:64'],
            'subject' => ['required', 'string', 'alpha_num:ascii', 'size:64'],
            'verifier' => ['required', 'string', 'alpha_num:ascii', 'size:64'],
        ]);
        $key = 'jta-plus-code:'.hash('sha256', $data['code']);
        $assertion = Cache::lock($key.':lock', 10)->block(2, function () use ($key, $data) {
            $grant = Cache::get($key);
            abort_unless(is_array($grant) && hash_equals($grant['subject'], $data['subject'])
                && hash_equals($grant['state'], $data['state'])
                && hash_equals($grant['challenge'], hash('sha256', $data['verifier'])), 403);
            Cache::forget($key);

            return $grant['assertion'];
        });

        return response()->json(['assertion' => $assertion])->header('Cache-Control', 'private, no-store');
    }

    private function authorizeRequest(Request $request): array
    {
        $data = $request->validate([
            'state' => ['required', 'string', 'alpha_num:ascii', 'size:64'],
            'challenge' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'subject' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'expires' => ['required', 'integer'],
            'signature' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $secret = config('integrations.jta.plus_signing_key');
        abort_unless(is_string($secret) && strlen($secret) >= 32, 503);
        $expected = hash_hmac('sha256', implode(':', [
            'jta-plus-link-v1', $data['subject'], $data['state'], $data['challenge'], $data['expires'],
        ]), $secret);
        abort_unless($data['expires'] >= now()->timestamp && $data['expires'] <= now()->addMinutes(10)->timestamp
            && hash_equals($expected, $data['signature']), 403);

        return $data;
    }
}
