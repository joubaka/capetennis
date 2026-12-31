<?php

namespace App\Http\Controllers\Backend;

use App\Domain\Payments\Services\PaymentTransactionService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Frontend\RegisterController;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\Registration;
use App\Models\RegistrationOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Withdrawals;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;


class RegistrationController extends Controller
{
  /**
   * Display a listing of the resource.
   *
   * @return \Illuminate\Http\Response
   */
  public function index()
  {
    //
  }

  /**
   * Show the form for creating a new resource.
   *
   * @return \Illuminate\Http\Response
   */
  public function create()
  {
    //
  }

  /**
   * Store a newly created resource in storage.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\Response
   */
  public function store(Request $request)
  {
    //
  }

  /**
   * Display the specified resource.
   *
   * @param  int  $id
   * @return \Illuminate\Http\Response
   */
  public function show($id)
  {
    //
  }

  /**
   * Show the form for editing the specified resource.
   *
   * @param  int  $id
   * @return \Illuminate\Http\Response
   */
  public function edit($id)
  {
    //
  }

  /**
   * Update the specified resource in storage.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $id
   * @return \Illuminate\Http\Response
   */
  public function update(Request $request, $id)
  {
    //
  }

  /**
   * Remove the specified resource from storage.
   *
   * @param  int  $id
   * @return \Illuminate\Http\Response
   */
  public function destroy($id)
  {
    $registration = Registration::find($id);
    return '$registration';
  }


  public function delete(Request $request, PaymentTransactionService $transactions)
  {
    $input = $request->validate(['id' => 'required|integer|min:1', 'categoryEvent' => 'required|integer|min:1']);
    $actor = $request->user();
    abort_unless($actor?->hasAnyRole(['admin', 'super-user']), 403);

    return DB::transaction(function () use ($input, $actor, $transactions) {
      $category = CategoryEvent::lockForUpdate()->findOrFail($input['categoryEvent']);
      $this->authorize('event.settings.manage', $category->event);
      $entries = CategoryEventRegistration::where('category_event_id', $category->id)
        ->where('registration_id', $input['id'])->lockForUpdate()->get();
      abort_if($entries->isEmpty(), 404);
      abort_unless($entries->count() === 1, 409, 'Ambiguous registration. Review the entry.');
      $entry = $entries->first();

      $transaction = $transactions->record([
        'categoryEventRegistration' => $entry->id,
      ], PaymentTransactionService::WITHDRAWAL_BEFORE_DEADLINE_CONTEXT);
      app(\App\Domain\Entries\Services\EntryService::class)->withdrawEntryAsAdmin($entry, $actor);

      return response()->json([
        'status' => 'success',
        'data' => ['message' => 'Withdrawal recorded', 'transaction' => $transaction],
      ]);
    });
  }

  public function withdraw($registration_id, $categoryEvent_id)
  {
    $withdrawal = new Withdrawals();
    $withdrawal->user_id = Auth::user()->id;
    $withdrawal->registration_id = $registration_id;
    $withdrawal->category_event_id = $categoryEvent_id;
    $withdrawal->save();

    return $withdrawal;
  }

  public function withdraw_player(Request $request)
  {
    $categoryEventRegistration = CategoryEventRegistration::find($request->categoryEventRegistration);

    $this->withdraw($categoryEventRegistration->registration_id, $categoryEventRegistration->category_event_id);

    $user = Auth::user();
    $user = User::find($user->id);

    $user->deposit(($categoryEventRegistration->categoryEvent->entry_fee) - 10);
    $order = 'withdrawel_before_deadline';
    $trans = RegisterController::update_transaction($request, $order);
    app(\App\Domain\Entries\Services\EntryService::class)
      ->withdrawEntryAsAdmin($categoryEventRegistration, auth()->user());

    // have to send mail to admin and owner

    //refund payfast or wallet?


    return $trans;
  }


  public function addPlayerToCategory(Request $request)
  {
    \Log::info('[ADD PLAYER TO CATEGORY PAYLOAD]', $request->all());

    $validated = $request->validate([
      'player_id'         => 'required|integer|exists:players,id',
      'category_event_id' => 'required|integer|exists:category_events,id',
      'event_id'          => 'required|integer|exists:events,id',
    ]);

    $playerId        = $validated['player_id'];
    $categoryEventId = $validated['category_event_id'];

    $categoryEvent = \App\Models\CategoryEvent::findOrFail($categoryEventId);
    $actingUser    = auth()->user();

    try {
      $entry = app(\App\Domain\Entries\Services\EntryService::class)
        ->addPlayerAsAdmin($categoryEvent, $playerId, $actingUser);
    } catch (\RuntimeException $e) {
      return response()->json([
        'success' => false,
        'message' => $e->getMessage(),
      ]);
    }

    $player = \App\Models\Player::find($playerId);

    return response()->json([
      'success'         => true,
      'message'         => 'Player added successfully!',
      'registration_id' => $entry->registration_id,
      'email'           => $player->email ?? null,
      'cellNr'          => $player->cellNr ?? null,
    ]);
  }

}

