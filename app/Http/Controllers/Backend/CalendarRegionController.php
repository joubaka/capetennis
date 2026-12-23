<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\CalendarRegion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CalendarRegionController extends Controller
{
    public function index(): View
    {
        return view('backend.superadmin.calendar-regions', [
            'regions' => CalendarRegion::query()->orderBy('id')->paginate(24),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $name = $request->input('name');
        $request->merge(['slug' => is_string($name) ? rtrim(Str::limit(Str::slug($name), 32, ''), '-') : '']);
        $data = $request->validateWithBag('createRegion', [
            'name' => ['required', 'string', 'max:100', Rule::unique('calendar_regions')],
            'slug' => ['required', 'string', 'max:32', Rule::notIn(['all']), Rule::unique('calendar_regions')],
        ], [
            'slug.required' => 'Use a name that contains letters or numbers for the calendar link.',
            'slug.not_in' => 'Choose a name other than All.',
            'slug.unique' => 'This name produces a calendar link that is already in use.',
        ]);

        try {
            CalendarRegion::create($data + ['is_active' => true]);
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['name' => 'That region name or calendar link is already in use.'], 'createRegion');
        }

        return back()->with('calendar_status', 'Calendar region added.');
    }

    public function update(Request $request, CalendarRegion $calendarRegion): RedirectResponse
    {
        $errorBag = 'region'.$calendarRegion->id;
        $data = $request->validateWithBag($errorBag, [
            'name' => ['required', 'string', 'max:100', Rule::unique('calendar_regions')->ignore($calendarRegion)],
            'is_active' => ['required', 'boolean'],
        ]);

        try {
            $calendarRegion->update($data);
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['name' => 'That region name is already in use.'], $errorBag);
        }

        return back()->with('calendar_status', 'Calendar region saved.');
    }
}
