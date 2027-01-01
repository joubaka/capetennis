<?php

namespace App\Http\Controllers;

use App\Models\CalendarRegion;
use App\Models\HostingEnquiry;
use App\Models\HostingEnquiryNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
            'enquiries' => HostingEnquiry::latest('id')->when($status, fn ($query) => $query->where('status', $status))
                ->paginate(20)->appends(['status' => $status]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(HostingEnquiry $enquiry)
    {
        return response()->view('backend.marketing.enquiry', compact('enquiry'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, HostingEnquiry $enquiry)
    {
        $data = $request->validate(['status' => 'required|string|in:new,contacted,closed']);
        $enquiry->status = $data['status'];
        $enquiry->save();

        return back()->with('success', 'Enquiry status updated.');
    }
}
