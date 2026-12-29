<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\InstagramEventWrap;
use App\Services\Marketing\InstagramEventWrapReviews;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class InstagramEventWrapController extends Controller
{
    public function index(Request $request, InstagramEventWrapReviews $reviews)
    {
        $ready = Schema::hasTable((new InstagramEventWrap)->getTable());
        $drafts = $ready ? InstagramEventWrap::query()->whereHas('event', fn ($query) => $query->where('published', true))
            ->with('event.eventTypeModel')->orderByDesc('id')->paginate(12)->withQueryString() : null;
        $selected = $request->integer('draft');
        $draft = $ready && $selected > 0 ? InstagramEventWrap::with('event.eventTypeModel')->findOrFail($selected) : null;
        if ($draft === null && $request->routeIs('superadmin.marketing.instagram.events')) {
            $draft = $drafts?->getCollection()->first(fn (InstagramEventWrap $item) => $item->content !== null);
        }
        abort_if($draft && ! $draft->event->published, 404);
        $preview = $draft ? $reviews->publishedContent($draft->event) : null;

        return response()->view('backend.marketing.instagram-event-wraps', compact('ready', 'drafts', 'draft', 'preview'))
            ->header('Cache-Control', 'private, no-store');
    }
}
