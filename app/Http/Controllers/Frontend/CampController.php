<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\Camps\{CampAdmission, CampInvitations, CampWorkflow};
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CampController extends Controller
{
    public function declineNomineePreview(Request $request, \App\Models\Event $event, int $nominee, \App\Services\Camps\CampNominationAccess $access, CampInvitations $invitations)
    {
        $nominee = $access->resolve($event, $nominee, $request->user());
        abort_unless($access->canDecline($request->user(), $nominee), 403);
        if ($nominee->status !== 'declined') $invitations->assertDeclinable($nominee);

        return $this->declinePreviewResponse($nominee, route('camp.nominee.decline', [$event, $nominee]));
    }

    public function declineInvitationPreview(string $token, CampInvitations $invitations)
    {
        $nominee = $invitations->token($token);
        abort_unless($nominee->event->published, 404);
        if ($nominee->status !== 'declined') $invitations->assertDeclinable($nominee);

        return $this->declinePreviewResponse($nominee, route('camp.invitation.decline', $token));
    }

    private function declinePreviewResponse(\App\Models\CampNominee $nominee, string $actionUrl)
    {
        return response()->view('frontend.event.camp-decline', compact('nominee', 'actionUrl'))->header('Cache-Control', 'private, no-store');
    }

    public function nominee(Request $request, \App\Models\Event $event, int $nominee, \App\Services\Camps\CampNominationAccess $access)
    {
        $nominee = $access->resolve($event, $nominee, $request->user());
        $participation = app(CampInvitations::class)->participation($nominee);
        $config = app(CampAdmission::class)->configuration((int) $event->id);
        $registrationOpen = $event->published && $event->registrationIsOpen()
            && (! $config?->registration_closes_at || now()->lte($config->registration_closes_at));
        $canDecline = $access->canDecline($request->user(), $nominee);
        $canRespond = $registrationOpen && $nominee->status === 'approved' && ! in_array($participation, ['paid', 'checkout_pending', 'withdrawn'], true);

        return view('frontend.camp.nominee', compact('event', 'nominee', 'participation', 'config', 'registrationOpen', 'canDecline', 'canRespond'));
    }

    public function declineNominee(Request $request, \App\Models\Event $event, int $nominee, \App\Services\Camps\CampNominationAccess $access)
    {
        $request->validate(['confirmed' => 'accepted']);
        $access->decline($request->user(), $event, $nominee);

        return redirect()->to(route('events.show', $event).'#camp-nominations')->with('success', 'This player’s nomination has been declined.');
    }

    public function coach(string $token, CampWorkflow $workflow)
    {
        $link = $workflow->coachByToken($token);
        $config = app(CampAdmission::class)->configuration($link->event_id);
        $requestToken = (string) Str::uuid();
        return view('frontend.camp.coach', compact('link', 'config', 'token', 'requestToken'));
    }

    public function submit(Request $request, string $token, CampWorkflow $workflow)
    {
        $data = $request->validate(['request_token' => 'required|uuid', 'name' => 'required|string|max:100', 'surname' => 'required|string|max:100',
            'date_of_birth' => 'required|date|before:today', 'gender' => 'required|integer|in:1,2', 'guardian_name' => 'required|string|max:255',
            'guardian_email' => 'required|email|max:255', 'reason' => 'nullable|string|max:2000']);
        $workflow->submitCoach($token, $data);
        return back()->with('status', 'Nomination submitted for organiser review. An invitation will follow only if approved.');
    }

    public function invitation(string $token, CampInvitations $invitations)
    {
        $nominee = $invitations->token($token);
        abort_unless($nominee->event->published, 404);
        $participation = $invitations->participation($nominee);
        return view('frontend.camp.invitation', compact('nominee', 'participation', 'token'));
    }

    public function decline(Request $request, string $token, CampInvitations $invitations)
    {
        $request->validate(['confirmed' => 'accepted']);
        $eventId = $invitations->token($token)->event_id;
        $invitations->decline($request->user(), $token);
        return redirect()->to(route('events.show', $eventId).'#camp-nominations')->with('success', 'This player’s nomination has been declined.');
    }
}
