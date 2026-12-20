<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\CategoryEventRegistration;
use App\Models\Event;
use Illuminate\Http\Request;

final class EventRegistrationAssistanceController extends Controller
{
    public function __invoke(Request $request, Event $event)
    {
        $this->authorize('event.settings.manage', $event);
        abort_unless($request->user()->hasAnyRole(['admin', 'super-user']) && $event->isIndividual()
            && ! $event->isMasters() && ! $event->isInterprovincialTrials(), 403);

        $input = $request->validate([
            'name' => ['nullable', 'string', 'min:2', 'max:100', 'required_with:surname'],
            'surname' => ['nullable', 'string', 'min:2', 'max:100', 'required_with:name'],
        ]);
        $rows = collect();
        if (filled($input['name'] ?? null) && filled($input['surname'] ?? null)) {
            $rows = CategoryEventRegistration::query()
                ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))
                ->whereHas('registration.players', fn ($query) => $query
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($input['name']))])
                    ->whereRaw('LOWER(TRIM(surname)) = ?', [mb_strtolower(trim($input['surname']))]))
                ->with('categoryEvent.category:id,name')
                ->orderByDesc('id')->limit(20)->get(['id', 'category_event_id', 'status', 'payment_status_id'])
                ->map(fn ($entry) => [
                    'category' => $entry->categoryEvent?->category?->name ?? 'Division',
                    'status' => str_starts_with((string) $entry->status, 'withdrawn') ? 'Withdrawn'
                        : ((int) $entry->payment_status_id === 1 && $entry->status !== 'pending_checkout'
                            ? 'Confirmed entry' : 'Registration not confirmed'),
                ]);
        }

        return response()->view('backend.event.individual.registration-assistance', [
            'event' => $event, 'rows' => $rows, 'searched' => filled($input['name'] ?? null),
        ])->header('Cache-Control', 'private, no-store');
    }
}
