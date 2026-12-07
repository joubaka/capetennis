<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\PayfastOnsiteService;
use Illuminate\Http\Request;

class PayfastOnsiteController extends Controller
{
    public function __invoke(Request $request, PayfastOnsiteService $onsite)
    {
        abort_unless(config('services.payfast.onsite_enabled'), 404);
        abort_unless($request->isSecure(), 409, 'Secure HTTPS is required to open PayFast.');
        $data = $request->validate(['checkout_token' => ['required', 'string', 'size:48']]);
        return response()->view('frontend.payments.payfast-onsite', $onsite->start($data['checkout_token']))
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
