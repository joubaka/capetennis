<?php

namespace App\Http\Controllers;

use App\Models\CalendarRegion;
use App\Models\HostingEnquiry;
use App\Models\HostingEnquiryNotification;
use App\Models\HostingEnquiryReply;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HostingEnquiryController extends Controller
{
    public function create(Request $request)
    {
        $submissionToken = (string) Str::uuid();
        $tokens = $request->session()->get('hosting_enquiry_tokens', []);
        $tokens[] = $submissionToken;
        $request->session()->put('hosting_enquiry_tokens', array_slice($tokens, -10));

        $regions = CalendarRegion::activeOptions();
        if ($request->old()) {
            $request->session()->put('_old_input', array_filter($request->old(), 'is_string'));
        }

        return response()->view('frontend.host-events.enquire', compact('submissionToken', 'regions'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'submission_token' => ['required', 'uuid', Rule::in($request->session()->get('hosting_enquiry_tokens', []))],
            'website' => 'prohibited',
            'contact_name' => 'required|string|max:120',
            'email' => 'required|string|email:rfc|max:254',
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^\+?(?=(?:\D*\d){7})[0-9() .-]+$/'],
            'region' => 'required|string|max:120',
            'town' => 'required|string|max:120',
            'event_type' => 'required|string|in:CTR,Other,Unsure',
            'timing' => 'nullable|string|max:160',
            'details' => 'required|string|max:3000',
        ], ['submission_token.in' => 'This form expired. Please submit again.']);
        unset($data['website']);
        $enquiry = DB::transaction(function () use ($data) {
            $enquiry = HostingEnquiry::firstOrCreate(['submission_token' => $data['submission_token']], $data);
            if ($enquiry->wasRecentlyCreated) {
                HostingEnquiryNotification::queueForNewEnquiry($enquiry);
            }

            return $enquiry;
        });
        if (! $enquiry->wasRecentlyCreated && $enquiry->fill($data)->isDirty()) {
            return to_route('hosting-enquiries.create')->withInput()
                ->withErrors(['submission_token' => 'This form was already submitted. Submit again to send a separate enquiry.']);
        }

        return to_route('hosting-enquiries.create')->with('hosting_enquiry_success', 'Thank you. Your enquiry has been sent to Cape Tennis for review.');
    }

    public function index(Request $request)
    {
        $status = $request->query('status');
        $status = in_array($status, ['new', 'contacted', 'closed'], true) ? $status : null;

        return response()->view('backend.marketing.enquiries', [
            'status' => $status,
            'enquiries' => HostingEnquiry::with('latestReply')->latest('id')->when($status, fn ($query) => $query->where('status', $status))
                ->paginate(20)->appends(['status' => $status]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, HostingEnquiry $enquiry)
    {
        $enquiry->load('latestReply');

        if ($request->expectsJson()) {
            return response()->json(['html' => view('backend.marketing.enquiry-card', compact('enquiry'))->render()])
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->view('backend.marketing.enquiry', compact('enquiry'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function reply(Request $request, HostingEnquiry $enquiry)
    {
        $data = $request->validate([
            'reply_body' => 'required|string|max:5000',
            'reply_token' => 'required|string|size:64',
        ]);
        $adminId = $request->user()->id;

        $reply = DB::transaction(function () use ($enquiry, $adminId, $data) {
            $current = HostingEnquiry::lockForUpdate()->findOrFail($enquiry->id);
            if ($current->status === 'closed' || in_array($current->latestReply?->status, ['queued', 'sending'], true)
                || ! hash_equals($current->replyToken($adminId), $data['reply_token'])) {
                throw ValidationException::withMessages(['reply_body' => 'The enquiry has changed or a reply is pending. Refresh and review it before sending.']);
            }

            return HostingEnquiryReply::queueReply($current, $adminId, $data['reply_body']);
        });

        if ($request->expectsJson()) {
            return $this->show($request, $enquiry->refresh());
        }

        if ($reply->refresh()->status === 'needs_review') {
            return back()->withErrors(['reply_body' => 'The reply could not be queued. Review its status before trying again.'])->withInput();
        }

        return to_route('hosting-enquiries.show', $enquiry)->with('success', 'Reply submitted for sending.');
    }

    public function update(Request $request, HostingEnquiry $enquiry)
    {
        $data = $request->validate(['status' => 'required|string|in:new,contacted,closed']);
        $enquiry->status = $data['status'];
        $enquiry->save();

        return back()->with('success', 'Enquiry status updated.');
    }
}
