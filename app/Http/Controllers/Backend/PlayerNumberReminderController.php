<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Services\PlayerNumberReminder;
use Illuminate\Http\Request;

final class PlayerNumberReminderController extends Controller
{
    public function index(Request $request, PlayerNumberReminder $reminders)
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
        $preview = $reminders->preview($request->user(), $request->integer('page', 1));

        return response()->view('backend.superadmin.player-number-reminders', $preview)
            ->header('Cache-Control', 'private, no-store');
    }

    public function send(Request $request, PlayerNumberReminder $reminders)
    {
        $data = $request->validate([
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
            'snapshot' => ['required', 'string', 'max:80'],
            'confirm' => ['accepted'],
        ]);
        $count = $reminders->queue($request->user(), (int) $data['page'], $data['snapshot']);

        return redirect()->route('superadmin.player-numbers.reminders', ['page' => $data['page']])
            ->with('reminder_status', "Queued {$count} reminder(s). Delivery is subject to a final eligibility check.");
    }
}
