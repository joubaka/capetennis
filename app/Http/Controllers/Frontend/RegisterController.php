<?php

namespace App\Http\Controllers\Frontend;

use App\Services\Payfast;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CategoryEvent;
use App\Models\CategoryEventRegistration;
use App\Models\ClothingOrder;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Agreement;
use App\Models\Player;
use App\Models\PlayerRegistration;
use App\Models\Registration;
use App\Models\RegistrationOrder;
use App\Models\RegistrationOrderItems;
use App\Models\SellProduct;
use App\Models\Team;
use App\Models\TeamPlayer;
use App\Models\Transaction;
use App\Models\User;
use App\Models\SiteSetting;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use stdClass;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;


class RegisterController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        abort(404);
    }

  /**
   * Validate PayFast ITN signature.
   *
   * PayFast signs the raw POST body as-is (original field order + original encoding).
   * We must strip &signature=... from the raw string and append &passphrase=... to verify.
   * Re-parsing and re-building with http_build_query breaks the signature because it
   * changes the field order and re-encodes values differently.
   */
  private function validatePayfastSignature(Request $request = null): bool
  {
    // Get parsed data for reading individual fields (merchant_id, signature etc.)
    $data = [];
    if ($request instanceof Request) {
      $data = $request->all();
    } elseif (!empty($_POST)) {
      $data = $_POST;
    }

    $incoming = $data['signature'] ?? null;
    if (empty($incoming)) {
      Log::warning('[PAYFAST SIG] Missing signature in ITN data');
      return false;
    }

    $merchantId = (string) ($data['merchant_id'] ?? '');
    $sandbox = (bool) config('services.payfast.sandbox', false);
    $expectedMerchantId = (string) ($sandbox
      ? (config('services.payfast.sandbox_id') ?: config('services.payfast.sandbox_merchant_id'))
      : (config('services.payfast.merchant_id') ?: config('services.payfast.live_merchant_id')));
    $passphrase = $sandbox
      ? (config('services.payfast.passphrase_sandbox') ?: config('services.payfast.passphrase'))
      : (config('services.payfast.passphrase_live') ?: config('services.payfast.passphrase'));

    if ($expectedMerchantId === '' || $merchantId === '' || ! hash_equals($expectedMerchantId, $merchantId)) {
      Log::warning('[PAYFAST SIG] Merchant mismatch', [
        'pf_payment_id' => $data['pf_payment_id'] ?? null,
        'sandbox' => $sandbox,
      ]);
      return false;
    }

    if (empty($passphrase)) {
      Log::critical('[PAYFAST SIG] No passphrase configured — rejecting ITN.', [
        'pf_payment_id' => $data['pf_payment_id'] ?? null,
        'sandbox' => $sandbox,
      ]);
      return false;
    }

    // Get the raw POST body — PayFast signs this exact string
    $rawBody = $request instanceof Request
      ? $request->getContent()
      : file_get_contents('php://input');

    // If raw body is empty (e.g. unit tests), fall back to rebuilding from parsed data
    if (empty($rawBody)) {
      $rawBody = http_build_query($data);
    }

    // Strip &signature=<value> from the raw string (it appears at the end)
    $baseString = preg_replace('/&?signature=[^&]*/', '', $rawBody);
    $baseString = rtrim($baseString, '&');

    $computed = md5($baseString . '&passphrase=' . urlencode(trim((string) $passphrase)));
    if (hash_equals($computed, (string) $incoming)) {
      Log::info('[PAYFAST SIG] Valid signature', [
        'pf_payment_id' => $data['pf_payment_id'] ?? null,
        'sandbox' => $sandbox,
      ]);
      return true;
    }

    Log::error('[PAYFAST SIG] Signature validation failed', [
      'pf_payment_id' => $data['pf_payment_id'] ?? null,
      'sandbox' => $sandbox,
      'ip' => request()->ip(),
    ]);

    return false;
  }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */

    public function create()
    {
        abort(404);
    }


  /**
   * AJAX endpoint for Select2 player search.
   */
  public function searchPlayers(Request $request)
  {
    $term = $request->get('q', '');

    $query = Player::select('id', 'name', 'surname')
      ->orderBy('name')
      ->orderBy('surname');

    if ($term !== '') {
      $query->where(function ($q) use ($term) {
        $q->where('name', 'LIKE', "%{$term}%")
          ->orWhere('surname', 'LIKE', "%{$term}%")
          ->orWhereRaw("CONCAT(name, ' ', surname) LIKE ?", ["%{$term}%"]);
      });
    }

    $players = $query->limit(50)->get();

    return response()->json([
      'results' => $players->map(fn($p) => [
        'id'   => $p->id,
        'text' => $p->name . ' ' . $p->surname,
      ]),
    ]);
  }

  /**
   * AJAX endpoint to get player details for the confirm step.
   */
  public function getPlayerDetails(Request $request)
  {
    $request->validate(['player_id' => 'required|integer|exists:players,id']);

    $player = Player::findOrFail($request->player_id);
    $canDeclarePlayerOfColour = in_array($player->id, $request->user()->ownedPlayerIds(), true)
      || $request->user()->hasAnyRole(['super-user', 'admin']);

    $requirement = app(\App\Services\PlayerNumberRequirement::class);
    $missing = (bool) $requirement->missingIds([$player->id]);
    if (!$missing || $requirement->enabled()) {
      $related = $missing && app(\App\Services\PlayerRelationshipAccess::class)->related($request->user(), $player)
        && !\App\Models\PlayerFamilyRelationship::where('player_id', $player->id)
          ->where('user_id', $request->user()->id)->whereNull('revoked_at')->where('kind', 'staff_preview')->exists();

      return response()->json([
        'id' => $player->id, 'name' => $player->name, 'surname' => $player->surname,
        'ct_details_locked' => true, 'ct_number_required' => $missing,
        'ct_confirmation_url' => $related ? route('my.tennis.player-number.show', $player) : null,
        'can_declare_player_of_colour' => $canDeclarePlayerOfColour,
        'is_player_of_colour' => $canDeclarePlayerOfColour ? $player->is_player_of_colour : null,
      ])->header('Cache-Control', 'private, no-store');
    }

    // Only pre-fill date of birth if the profile was confirmed in 2026 or later
    $confirmedIn2026 = $player->profile_updated_at
      && $player->profile_updated_at->year >= 2026;

    return response()->json([
      'id'          => $player->id,
      'name'        => $player->name,
      'surname'     => $player->surname,
      'email'       => $player->email,
      'cellNr'      => $player->cellNr,
      'dateOfBirth' => $confirmedIn2026 ? $player->dateOfBirth : null,
      'gender'      => $player->gender == 1 ? 'Male' : ($player->gender == 2 ? 'Female' : ''),
      'can_declare_player_of_colour' => $canDeclarePlayerOfColour,
      'is_player_of_colour' => $canDeclarePlayerOfColour ? $player->is_player_of_colour : null,
    ]);
  }

  /**
   * AJAX endpoint to update player details from the confirm step.
   */
  public function updatePlayerDetails(Request $request)
  {
    $requirement = app(\App\Services\PlayerNumberRequirement::class);
    $request->validate(['player_id' => 'required|integer|exists:players,id']);
    $locked = $requirement->enabled() || !$requirement->missingIds([$request->integer('player_id')]);
    $validated = $request->validate($locked ? [
      'player_id' => 'required|integer|exists:players,id',
      'is_player_of_colour' => 'present|nullable|boolean',
      'name' => 'missing', 'surname' => 'missing', 'dateOfBirth' => 'missing',
      'email' => 'missing', 'cellNr' => 'missing', 'gender' => 'missing',
    ] : [
      'player_id'   => 'required|integer|exists:players,id',
      'name'        => 'required|string|max:255',
      'surname'     => 'required|string|max:255',
      'email'       => 'nullable|email|max:255',
      'cellNr'      => 'required|string|max:50',
      'dateOfBirth' => 'required|date|before:today',
      'gender'      => 'required|in:Male,Female',
      'is_player_of_colour' => 'sometimes|nullable|boolean',
    ]);

    $player = Player::findOrFail($validated['player_id']);
    $canDeclarePlayerOfColour = in_array($player->id, $request->user()->ownedPlayerIds(), true)
      || $request->user()->hasAnyRole(['super-user', 'admin']);

    if ($locked) {
      abort_unless($canDeclarePlayerOfColour, 403);
      $requirement->ensure($player->id);
    } else {
      $player = DB::transaction(function () use ($player, $validated, $requirement) {
        $current = Player::lockForUpdate()->findOrFail($player->id);
        $requirement->checkBirthDate($current, $validated['dateOfBirth']);
        $current->update([
          'name'        => $validated['name'],
          'surname'     => $validated['surname'],
          'email'       => $validated['email'] ?? $current->email,
          'cellNr'      => $validated['cellNr'],
          'dateOfBirth' => $validated['dateOfBirth'],
          'gender'      => $validated['gender'] === 'Male' ? 1 : 2,
        ]);

        return $current;
      });
    }

    if ($canDeclarePlayerOfColour && array_key_exists('is_player_of_colour', $validated)) {
      $previousPlayerOfColour = $player->is_player_of_colour;
      $player->update([
        'is_player_of_colour' => $validated['is_player_of_colour'],
        'player_of_colour_declared_at' => now(),
        'player_of_colour_declared_by_user_id' => $request->user()->id,
      ]);

      if ($previousPlayerOfColour !== $player->is_player_of_colour) {
        activity('player')
          ->performedOn($player)
          ->causedBy($request->user())
          ->withProperties([
            'is_player_of_colour_from' => $previousPlayerOfColour,
            'is_player_of_colour_to' => $player->is_player_of_colour,
            'source' => 'event_registration_confirmation',
          ])
          ->log('Updated player of colour declaration');
      }
    }

    if ($locked) {
      return response()->json(['success' => true, 'player' => ['id' => $player->id]]);
    }
    $player->markProfileUpdated();

    return response()->json([
      'success' => true,
      'message' => "Details for \"{$player->name} {$player->surname}\" updated.",
      'player'  => [
        'id'          => $player->id,
        'name'        => $player->name,
        'surname'     => $player->surname,
        'email'       => $player->email,
        'cellNr'      => $player->cellNr,
        'dateOfBirth' => $player->dateOfBirth,
        'gender'      => $player->gender == 1 ? 'Male' : ($player->gender == 2 ? 'Female' : ''),
      ],
    ]);
  }

  public function register(int $id)
  {
    $user = Auth::user();

    // Global registration switch
    if (SiteSetting::get('registration_open', '1') !== '1') {
      return redirect()->route('events.show', $id)
        ->withErrors('Registrations are currently closed. Please check back later or contact support@capetennis.co.za.');
    }

    // ✅ FIX 1: assign the event properly
    $event = Event::with('eventTypeModel')->findOrFail($id);

    if ($event->isMasters() || $event->isInterprovincialTrials()) {
      return redirect()->route('events.show', $event->id)
        ->withErrors(['msg' => 'Registration for this event is invitation-only. Open your invitation to register.']);
    }

    if ($message = $this->genericRegistrationGateMessage($event)) {
      return redirect()->route('events.show', $event->id)->withErrors(['msg' => $message]);
    }

    $nomination = null;
    if (request()->filled('camp_nominee') && app(\App\Services\Camps\CampAdmission::class)->configuration((int) $event->id)) {
      $input = request()->validate(['camp_nominee' => 'required|integer|min:1']);
      $nomination = \App\Models\CampNominee::with('player', 'categoryEvent.event')->where('event_id', $event->id)->where('status', 'approved')->findOrFail($input['camp_nominee']);
      try { app(\App\Domain\Entries\Services\EntryEligibilityService::class)->assertCanRegister($nomination->categoryEvent, (int) $nomination->player_id); }
      catch (\RuntimeException $e) { throw \Illuminate\Validation\ValidationException::withMessages(['camp_nominee' => $e->getMessage()]); }
    }
    $cavaliersEligibility = app(\App\Services\CavaliersNominationEligibility::class);
    if ($cavaliersEligibility->applies($event) && request()->has('nomination')) {
      $input = request()->validate(['nomination' => 'required|integer|min:1']);
      $nomination = \App\Models\EventNomination::with(['player:id,name,surname', 'categoryEvent.event'])
        ->whereKey($input['nomination'])->where('event_id', $event->id)->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))->firstOrFail();
      abort_unless($nomination->player_id && $nomination->player, 422, 'The event manager must link this nominee to a player profile before registration.');
      try { app(\App\Domain\Entries\Services\EntryEligibilityService::class)->assertCanRegister($nomination->categoryEvent, (int) $nomination->player_id); }
      catch (\RuntimeException $exception) { throw \Illuminate\Validation\ValidationException::withMessages(['nomination' => $exception->getMessage()]); }
    }

    $players = collect(); // Players loaded via AJAX Select2

    $eventCategories = CategoryEvent::where('event_id', $id)
      ->when($cavaliersEligibility->applies($event), fn ($query) => $query->where('nominations_published', true))
      ->with('category')
      ->get();

    $eventCats = $eventCategories->sortByDesc(
      fn($eventCat) => $eventCat->category->name ?? ''
    );

    /**
     * =========================
     * PAYFAST MODE LOGIC
     * =========================
     */
    $payfast = new Payfast();

    // Only user 584 (superuser) uses sandbox — all other users go through live PayFast
    if ($user->id === 584) {
      $payfast->setMode(0); // sandbox
    } else {
      $payfast->setMode(1); // live
    }

    /**
     * =========================
     * EVENT FLAGS
     * =========================
     */
    // ✅ FIX 2: use eventTypeModel (not eventType)
    $parentEvent = ($event->eventTypeModel?->id === 9) ? 1 : 0;

    $orderId = 0;

    // Site-wide toggles
    $requireCodeOfConduct = SiteSetting::get('require_code_of_conduct', '0') === '1';
    // Every self-service entry requires explicit acceptance of registration/refund terms.
    $requireTerms         = true;

    // Active Code of Conduct agreement (only load when toggle is on)
    $agreement = $requireCodeOfConduct
      ? Agreement::where('is_active', 1)->latest()->first()
      : null;

    return view('frontend.event.checkout', compact(
      'eventCats',
      'players',
      'eventCategories',
      'event',
      'user',
      'orderId',
      'payfast',
      'parentEvent',
      'agreement',
      'requireCodeOfConduct',
      'requireTerms',
      'nomination'
    ));
  }

  /**
   * Store a newly created resource in storage.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\Response
   */
    public function store(Request $request)
    {




        return 'none handled';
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
        //
    }
    //for individual event
  public function notify(Request $request)
  {
    
    $data = $request->all();

    Log::info('[HYBRID ITN RECEIVED]', [
      'order_id' => (int) ($data['custom_int5'] ?? 0),
      'pf_payment_id' => $data['pf_payment_id'] ?? null,
      'payment_status' => $data['payment_status'] ?? null,
      'amount_gross' => $data['amount_gross'] ?? null,
    ]);

    // 🔐 1️⃣ Validate signature
    if (!$this->validatePayfastSignature($request)) {
     

      Log::error('[HYBRID ITN INVALID SIGNATURE]', [
        'order_id' => (int) ($data['custom_int5'] ?? 0),
        'pf_payment_id' => $data['pf_payment_id'] ?? null,
      ]);

      return response('Invalid signature', 400);
    }

    // 2️⃣ Only process COMPLETE payments
    if (($data['payment_status'] ?? null) !== 'COMPLETE') {
      return response('Ignored', 200);
    }

    if (($data['custom_str5'] ?? null) === 'PlayerPlus') {
      try {
        app(\App\Services\Performance\PlayerPlusService::class)->receive($data);
        return response('OK', 200);
      } catch (\Illuminate\Validation\ValidationException|\RuntimeException $exception) {
        Log::warning('Player Plus ITN rejected', ['order_id' => (int) ($data['custom_int5'] ?? 0)]);
        return response('Payment verification failed', 400);
      }
    }

    if (($data['custom_str5'] ?? null) === 'CategoryAdjustment') {
      try {
        app(\App\Domain\Entries\Services\CategoryAdjustmentService::class)->receive($data);
        return response('OK', 200);
      } catch (\Illuminate\Validation\ValidationException|\RuntimeException $exception) {
        Log::warning('Category adjustment ITN rejected', ['adjustment_id' => (int) ($data['custom_int5'] ?? 0)]);
        return response('Payment verification failed', 400);
      }
    }

    // Route the legacy PayFast callback through the canonical payment adapter.
    try {
      if (! app(RegistrationPaymentController::class)->handlePayfastSuccess($data)) {
        return response('Payment verification failed', 400);
      }
    } catch (\Throwable $exception) {
      if (app(\Illuminate\Contracts\Database\ConcurrencyErrorDetector::class)->causedByConcurrencyError($exception)) {
        return response('Payment confirmation temporarily unavailable', 503);
      }

      throw $exception;
    }

    return response('OK', 200);

    if (false) { // Legacy inline implementation retained temporarily for rollback reference.
    try {

      DB::transaction(function () use ($data) {

        $orderId = (int) ($data['custom_int5'] ?? 0);

        $order = RegistrationOrder::with(['items.category_event.event', 'user.wallet'])
          ->lockForUpdate()
          ->find($orderId);

        if (!$order) {
          throw new \Exception("Order not found");
        }

        // 🔁 Prevent double processing
        if ($order->payfast_paid === true) {
          return;
        }

        // 🔎 Validate amount
        // If payfast_amount_due was reset to 0 (e.g. by cancel), fall back to items total
        $expectedAmount = (float) $order->payfast_amount_due;

        if ($expectedAmount <= 0) {
          $expectedAmount = (float) $order->items->sum('item_price') - (float) $order->wallet_reserved;
          $expectedAmount = round(max($expectedAmount, 0), 2);

          Log::info('[HYBRID ITN] payfast_amount_due was 0, recalculated from items', [
            'order_id' => $order->id,
            'recalculated' => $expectedAmount,
          ]);
        }

        $paidAmount = (float) ($data['amount_gross'] ?? 0);

        if (round($paidAmount, 2) !== round($expectedAmount, 2)) {
          throw new \Exception("Amount mismatch. Expected {$expectedAmount}, got {$paidAmount}");
        }

        // Restore payfast_amount_due so the order record is accurate
        $order->payfast_amount_due = $paidAmount;

        // 3️⃣ Mark PayFast portion
        $order->payfast_paid = true;
        $order->pay_status = 1;
        $order->payfast_pf_payment_id = $data['pf_payment_id'] ?? null;
        $order->save();

        // 4️⃣ Debit wallet if reserved
        if (
          $order->wallet_reserved > 0 &&
          $order->wallet_debited === false
        ) {

          $eventName = optional($order->items->first()?->category_event?->event)->name ?? 'Event Registration';

          app(\App\Services\Wallet\WalletService::class)->debit(
            $order->user->wallet,
            (float) $order->wallet_reserved,
            'event_registration_wallet_payment',
            $order->id,
            [
              'order_id' => $order->id,
              'source' => 'hybrid_notify',
              'reference' => $eventName,
            ]
          );

          activity('wallet')
            ->performedOn($order)
            ->causedBy($order->user)
            ->withProperties([
              'type' => 'debit',
              'amount' => $order->wallet_reserved,
              'reference' => $eventName,
              'order_id' => $order->id,
            ])
            ->log("Wallet debited R{$order->wallet_reserved} for {$eventName}");

          $order->wallet_debited = true;
          $order->save();
        }

        // 5️⃣ Mark registrations as paid
        foreach ($order->items as $item) {

          $registration = Registration::find($item->registration_id);

          if (!$registration) {
            Log::error('[HYBRID ITN] Registration not found for order item', [
              'order_id'         => $order->id,
              'registration_id'  => $item->registration_id,
              'player_id'        => $item->player_id,
              'category_event_id'=> $item->category_event_id,
            ]);
            continue;
          }

          try {
            $registration->players()->syncWithoutDetaching([
              $item->player_id
            ]);
          } catch (\Throwable $e) {
            Log::error('[HYBRID ITN] Failed to sync player to registration', [
              'order_id'        => $order->id,
              'registration_id' => $item->registration_id,
              'player_id'       => $item->player_id,
              'error'           => $e->getMessage(),
            ]);
          }

          try {
            // Check if CER already exists to avoid silent sync failure on unique constraint
            $cerExists = \App\Models\CategoryEventRegistration::where('registration_id', $item->registration_id)
              ->where('category_event_id', $item->category_event_id)
              ->exists();

            if ($cerExists) {
              // Already exists – just update pf_transaction_id if missing
              \App\Models\CategoryEventRegistration::where('registration_id', $item->registration_id)
                ->where('category_event_id', $item->category_event_id)
                ->whereNull('pf_transaction_id')
                ->update([
                  'pf_transaction_id'  => $data['pf_payment_id'] ?? null,
                  'payment_status_id'  => 1,
                  'user_id'            => $order->user_id,
                ]);
            } else {
              $registration->categoryEvents()->syncWithoutDetaching([
                $item->category_event_id => [
                  'payment_status_id' => 1,
                  'user_id'           => $order->user_id,
                  'pf_transaction_id' => $data['pf_payment_id'] ?? null,
                ],
              ]);
            }
          } catch (\Throwable $e) {
            Log::error('[HYBRID ITN] Failed to sync category event registration', [
              'order_id'         => $order->id,
              'registration_id'  => $item->registration_id,
              'category_event_id'=> $item->category_event_id,
              'pf_payment_id'    => $data['pf_payment_id'] ?? null,
              'error'            => $e->getMessage(),
            ]);
          }
        }

        // 6️⃣ Create a Transaction record for this PayFast registration
        try {
          // Enrich PayFast data with order info for transaction creation
          $firstItem = $order->items->first();
          $categoryEvent = $firstItem ? CategoryEvent::with('event', 'category')->find($firstItem->category_event_id) : null;
          $player = $firstItem ? Player::find($firstItem->player_id) : null;
          $event = $categoryEvent?->event;
          $category = $categoryEvent?->category;

          $enrichedData = $data;
          $enrichedData['custom_int5'] = $order->id;
          $enrichedData['custom_int4'] = $order->user_id;
          
          // Add event information
          if ($event) {
            $enrichedData['custom_int3'] = $event->id;
            $enrichedData['custom_str3'] = $event->name;
            $enrichedData['item_name'] = $event->name;
          }
          
          // Add category information
          if ($category) {
            $enrichedData['custom_int1'] = $categoryEvent->id; // category_event_id
            $enrichedData['custom_str1'] = $category->name;
          }
          
          // Add player information
          if ($player) {
            $enrichedData['custom_int2'] = $player->id;
            $enrichedData['custom_str2'] = $player->name . ' ' . $player->surname;
          }

          self::update_transaction($enrichedData, $order);
        } catch (\Throwable $e) {
          Log::error('[HYBRID ITN TRANSACTION FAILED]', [
            'message' => $e->getMessage(),
            'order_id' => $orderId,
          ]);
          // don't rethrow to avoid aborting the rest of the processing here
        }

        Log::info('[HYBRID ITN SUCCESS]', [
          'order_id' => $orderId
        ]);

        // Activity log: registration paid
        activity('registration')
          ->performedOn($order)
          ->causedBy($order->user)
          ->withProperties([
            'order_id' => $order->id,
            'event' => $event?->name ?? optional($order->items->first()?->category_event?->event)->name ?? '',
            'player' => $player ? trim($player->name . ' ' . $player->surname) : '',
            'category' => $category?->name ?? '',
            'method' => 'payfast_hybrid',
            'amount_gross' => $data['amount_gross'] ?? '',
          ])
          ->log('Registration paid via PayFast hybrid');
      });

      // Send registration confirmation email to the user (outside the DB transaction)
      if (\App\Models\SiteSetting::get('player_email_on_registration', '1') === '1') {
        try {
          $confirmedOrder = \App\Models\RegistrationOrder::with('items.category_event.event', 'items.category_event.category', 'user')->find((int) ($data['custom_int5'] ?? 0));
          if ($confirmedOrder && $confirmedOrder->user?->email) {
            \Illuminate\Support\Facades\Mail::to($confirmedOrder->user->email)
              ->queue(new \App\Mail\RegistrationConfirmationMail($confirmedOrder));
          }
        } catch (\Throwable $e) {
          \Illuminate\Support\Facades\Log::warning('[HYBRID ITN] Registration confirmation email failed', [
            'error' => $e->getMessage(),
          ]);
        }
      }

    } catch (\Throwable $e) {

      Log::error('[HYBRID ITN FAILED]', [
        'message' => $e->getMessage(),
        'order_id' => $data['custom_int5'] ?? null,
        'trace' => $e->getTraceAsString(),
      ]);
    }

    }

    return response('OK', 200)
      ->header('Content-Type', 'text/plain');
  }

  /**
   * Debug route for local development: simulate a PayFast ITN for an order.
   * Marks the order and its registrations as paid.
   */
  public function simulatePayfast($orderId)
  {
    if (!app()->environment('local')) {
      return response('Not allowed', 403);
    }

    $order = RegistrationOrder::with(['items.category_event.event', 'user.wallet'])
      ->lockForUpdate()
      ->find($orderId);

    if (!$order) {
      return response()->json(['error' => 'Order not found'], 404);
    }

    try {
      DB::transaction(function () use ($order) {
        $fakePfId = 'SIM' . time();
        $amount = (float) ($order->payfast_amount_due > 0 ? $order->payfast_amount_due : $order->items->sum('item_price'));

        // Mark order paid
        $order->payfast_amount_due = $amount;
        $order->payfast_paid = true;
        $order->pay_status = 1;
        $order->payfast_pf_payment_id = $fakePfId;
        $order->save();

        // Debit wallet if reserved
        if (
          $order->wallet_reserved > 0 &&
          $order->wallet_debited === false &&
          $order->user &&
          $order->user->wallet
        ) {
          app(\App\Services\Wallet\WalletService::class)->debit(
            $order->user->wallet,
            (float) $order->wallet_reserved,
            'event_registration_wallet_payment_sim',
            $order->id,
            [
              'order_id' => $order->id,
              'source' => 'simulate_payfast',
            ]
          );

          $order->wallet_debited = true;
          $order->save();
        }

        // Mark registrations as paid
        foreach ($order->items as $item) {
          $registration = Registration::find($item->registration_id);
          if (!$registration) {
            continue;
          }

          $registration->players()->syncWithoutDetaching([
            $item->player_id
          ]);

          $registration->categoryEvents()->syncWithoutDetaching([
            $item->category_event_id => [
              'payment_status_id' => 1,
              'user_id' => $order->user_id,
              'pf_transaction_id' => $fakePfId,
            ],
          ]);
        }

        // Create transaction record (best-effort)
        try {
          $fakeData = [
            'custom_int5' => $order->id,
            'custom_int4' => $order->user_id,
            'pf_payment_id' => $fakePfId,
            'amount_gross' => $amount,
          ];
          self::update_transaction($fakeData, $order);
        } catch (\Throwable $e) {
          Log::error('[SIMULATE PAYFAST] transaction failed', ['message' => $e->getMessage()]);
        }
      });

      return response()->json(['success' => true, 'order' => $order->id]);
    } catch (\Throwable $e) {
      Log::error('[SIMULATE PAYFAST] failed', ['message' => $e->getMessage()]);
      return response()->json(['error' => $e->getMessage()], 500);
    }
  }



  public function applyWallet(Request $request)
  {
    $orderId = $request->custom_int5;
    $walletApplied = (float) $request->wallet_applied;

    $wallet = Auth::user()->wallet;

    if (!$wallet || $walletApplied > $wallet->balance) {
      return back()->withErrors('Insufficient wallet balance.');
    }

    try {

      app(\App\Services\Wallet\WalletService::class)->debit(
        $wallet,
        $walletApplied,
        'event_registration_partial_payment',
        $orderId,
        [
          'order_id' => $orderId,
        ]
      );

      return back()->with('success', 'Wallet applied successfully.');

    } catch (\Throwable $e) {
      return back()->withErrors('Wallet application failed.');
    }
  }

  public function cancel(Request $request)
  {
    // ⚠️  HOTFIX — DO NOT restore wallet based on any client-supplied value.
    // The live registration cancel path is RegistrationPaymentController::hybridCancel()
    // which reads wallet_reserved from the DB. This legacy method must never be wired
    // to a registration payment route and performs no wallet mutation.
    Log::warning('[RegisterController::cancel] legacy cancel endpoint reached — no action taken', [
      'user_id'  => auth()->id(),
      'order_id' => $request->custom_int5 ?? null,
    ]);

    return redirect()->route('events.index')
      ->withErrors('Payment cancelled.');
  }

  public function notifyClothing(Request $request, \App\Services\Clothing\ClothingPaymentService $payments)
  {
    if (! $this->validatePayfastSignature($request)) {
      Log::warning('Rejected clothing PayFast ITN with an invalid signature', [
        'pf_payment_id' => $request->input('pf_payment_id'),
      ]);
      return response('Invalid signature', 400);
    }
    if ($request->input('payment_status') !== 'COMPLETE') {
      return response('Ignored', 200);
    }
    $orderId = (int) $request->input('custom_int5');
    if ($orderId <= 0) return response('Order reference missing', 400);

    try {
      $payments->finalizePayfast(
        $orderId,
        trim((string) $request->input('pf_payment_id')),
        (float) $request->input('amount_gross')
      );
    } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
      Log::warning('Rejected clothing PayFast ITN for an unknown order', ['order_id' => $orderId]);
      return response('Order not found', 404);
    } catch (\Throwable $exception) {
      Log::error('Rejected clothing PayFast ITN', [
        'order_id' => $orderId,
        'pf_payment_id' => $request->input('pf_payment_id'),
        'reason' => $exception->getMessage(),
      ]);
      return response('Payment verification failed', 400);
    }

    return response('OK', 200);
  }

  public function notify_order(Request $request)
    {

        // Tell PayFast that this page is reachable by triggering a header 200
        header('HTTP/1.0 200 OK');
        flush();
        $data = $_POST;
        $order = Order::find($data['custom_int1']);
        $order->pay_status = 1;
        $order->pf_payment_id = $data['pf_payment_id'];
        $order->save();
    }



  public function notify_team(Request $request)
  {
    $data = $request->all();

    Log::info('TEAM ITN RECEIVED', [
      'order_id' => (int) ($data['custom_int5'] ?? 0),
      'pf_payment_id' => $data['pf_payment_id'] ?? null,
      'payment_status' => $data['payment_status'] ?? null,
      'amount_gross' => $data['amount_gross'] ?? null,
    ]);

    if (! $this->validatePayfastSignature($request)) {
      return response('Invalid signature', 400);
    }

    if (($data['payment_status'] ?? '') !== 'COMPLETE') {
      return response('Ignored', 200);
    }

    $orderId = (int) ($data['custom_int5'] ?? 0);
    if ($orderId <= 0) {
      return response('No order ID', 400);
    }

    try {
      $processed = DB::transaction(function () use ($orderId, $data) {
        app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->lockForOrder($orderId);
        $checkoutTeamId = \App\Models\TeamPaymentOrder::query()->whereKey($orderId)->value('team_id');
        if ($checkoutTeamId) {
          \App\Models\Team::query()->whereKey($checkoutTeamId)->lockForUpdate()->firstOrFail();
        }
        $order = \App\Models\TeamPaymentOrder::query()
          ->lockForUpdate()
          ->with(['user.wallet', 'event', 'team', 'player'])
          ->findOrFail($orderId);

        if (($data['custom_str5'] ?? '') !== 'TeamOrder'
          || (string) ($data['custom_int4'] ?? '') !== (string) $order->user_id
          || (string) ($data['custom_int3'] ?? '') !== (string) $order->event_id
          || (string) ($data['custom_int2'] ?? '') !== (string) $order->player_id
          || trim((string) ($data['pf_payment_id'] ?? '')) === '') {
          throw new \RuntimeException('Team payment callback metadata does not match its order.');
        }
        $existingReceipt = \App\Models\Transaction::query()
          ->where('pf_payment_id', $data['pf_payment_id'])->lockForUpdate()->first();
        if ($existingReceipt && ($existingReceipt->custom_str5 !== 'TeamOrder'
          || (int) $existingReceipt->custom_int5 !== (int) $order->id)) {
          throw new \RuntimeException('PayFast receipt already belongs to another payment.');
        }

        if (app(\App\Domain\Payments\Services\ExpiredPayfastHandoffService::class)->recordReceipt($order, $data)) {
          return true;
        }
        if (app(\App\Domain\Payments\Services\TeamPaymentService::class)
          ->recordSupersededPayfastReceipt($order, $data)) {
          return true;
        }

        $trialParticipation = \App\Models\TrialParticipation::where('order_id', $order->id)->first();
        if ($trialParticipation && (
          ($data['custom_str5'] ?? null) !== 'TeamOrder'
          || (string) ($data['custom_int4'] ?? '') !== (string) $order->user_id
          || (string) ($data['custom_int3'] ?? '') !== (string) $order->event_id
          || (string) ($data['custom_int2'] ?? '') !== (string) $order->player_id
        )) {
          throw new \RuntimeException('Trials payment callback metadata does not match its order.');
        }
        if ((int) $order->pay_status === 1 || (bool) $order->payfast_paid) {
          return false;
        }

          if ($trialParticipation) {
            app(\App\Services\InterprovincialTrials\TrialParticipationService::class)->assertOrder($order);
          } elseif (! $order->event || ! $order->team || ! $order->player
          || ! app(\App\Domain\Teams\Services\ExternalTeamRosterService::class)
            ->teamBelongsToEvent($order->team, $order->event)
          || ! \App\Models\TeamPlayer::query()
            ->where('team_id', $order->team_id)
            ->where('player_id', $order->player_id)
            ->exists()) {
          throw new \RuntimeException('Team payment order relationships are invalid.');
        }

        $received = round((float) ($data['amount_gross'] ?? 0), 2);
        $order = app(\App\Domain\Payments\Services\TeamPaymentService::class)
          ->finalizePayment($order, [
            'pf_payment_id' => $data['pf_payment_id'] ?? null,
            'payfast_amount_due' => $received,
            'payfast_amount_received' => $received,
            'payment_method' => (float) $order->wallet_reserved > 0 ? 'hybrid' : 'payfast',
            'wallet_source_type' => 'team_registration_wallet_payment',
            'wallet_meta' => [
              'order_id' => $order->id,
              'reference' => optional($order->event)->name ?? 'Team Registration',
            ],
          ]);

          $teamEventName = optional($order->event)->name ?? 'Team Event';
          if ($trialParticipation) {
            $data['cape_tennis_fee'] = 0;
          }
        app(\App\Domain\Payments\Services\PaymentTransactionService::class)->record(array_merge($data, [
          'custom_int5' => $order->id,
          'custom_int4' => $order->user_id,
          'custom_int3' => $order->event_id,
          'custom_str3' => $teamEventName,
          'item_name' => $teamEventName,
          'custom_int2' => $order->player_id,
          'custom_str2' => trim($order->player->name . ' ' . $order->player->surname),
        ]), $order);

        activity('registration')
          ->performedOn($order)
          ->causedBy($order->user)
          ->withProperties([
            'order_id' => $order->id,
            'event' => $teamEventName,
            'player' => trim($order->player->name . ' ' . $order->player->surname),
            'team_id' => $order->team_id,
            'method' => 'payfast_team',
            'amount' => $received,
          ])
          ->log("Team registration paid for {$teamEventName}");

        return true;
      }, 3);

      Log::info($processed ? 'TEAM ITN COMPLETED' : 'TEAM ITN REPLAY IGNORED', [
        'order_id' => $orderId,
      ]);
    } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
      return response('Order not found', 404);
    } catch (\Throwable $e) {
      Log::error('TEAM ITN FAILED', [
        'order_id' => $orderId,
        'pf_payment_id' => $data['pf_payment_id'] ?? null,
        'message' => $e->getMessage(),
      ]);
      app(\App\Services\PaymentFailureReporter::class)->report(
        'team.payfast_itn',
        ['order_id' => $orderId, 'payfast_payment_id' => $data['pf_payment_id'] ?? null],
        $e
      );

      if (app(\Illuminate\Contracts\Database\ConcurrencyErrorDetector::class)->causedByConcurrencyError($e)) {
        return response('Payment confirmation temporarily unavailable', 503);
      }

      return response('Payment verification failed', 400);
    }

    return response('OK', 200)->header('Content-Type', 'text/plain');
  }


  private function calculateTeamAmount($teamId)
  {
    $team = Team::with('regions', 'event')->find($teamId);

    if (!$team) {
      return 0;
    }

    $eventFee = (float) ($team->event->entryFee ?? 0);

    $regionFee = (
      $team->regions &&
      (float) $team->regions->region_fee > 0
    )
      ? (float) $team->regions->region_fee
      : 0;

    return $eventFee + $regionFee;
  }

  public function updateTeamPayment($data)
  {
    $teamId = $data['custom_int1'] ?? null;
    $playerId = $data['custom_int2'] ?? null;

    if (!$teamId || !$playerId) {
      return null;
    }

    $team = Team::find($teamId);
    $player = Player::find($playerId);

    if (!$team || !$player) {
      return null;
    }

    $teamPlayer = TeamPlayer::where('team_id', $team->id)
      ->where('player_id', $player->id)
      ->first();

    if (!$teamPlayer) {
      return null;
    }

    // ✅ Mark paid
    $teamPlayer->pay_status = 1;
    $teamPlayer->save();

    return $teamPlayer;
  }


  public function updateRegistrationFromPayfast($payfastData)
  {
    $registrationOrder = RegistrationOrder::find($payfastData['custom_int5']);

    if (!$registrationOrder) {
      throw new \Exception("Registration order not found for ID: {$payfastData['custom_int5']}");
    }

    foreach ($registrationOrder->items as $item) {
      $registration = Registration::find($item->registration_id);
      if (!$registration) {
        continue; // skip if missing
      }

      // Attach player (avoid duplicates)
      $registration->players()->syncWithoutDetaching([$item->player_id]);

      // Attach category event with pivot data (avoid duplicates)
      $registration->categoryEvents()->syncWithoutDetaching([
        $item->category_event_id => [
          'payment_status_id' => 1,
          'user_id' => $payfastData['custom_int4'],
          'pf_transaction_id' => $payfastData['pf_payment_id'],
        ],
      ]);
    }

    return $this::update_transaction($payfastData, $registrationOrder);
  }


  public function registerPlayerInCategoryFromAdmin(Request $request)
    {
        $user = Auth::user();
        if (!$user || !$user->hasAnyRole(['super-user', 'admin'])) {
            abort(403, 'Unauthorized.');
        }

        $validated = $request->validate([
          'player_id' => ['required', 'integer', 'exists:players,id'],
          'categoryEvent' => ['required', 'integer', 'exists:category_events,id'],
        ]);

        $categoryEvent = CategoryEvent::findOrFail($validated['categoryEvent']);
        app(\App\Domain\Entries\Services\EntryService::class)->addPlayerAsAdmin(
          $categoryEvent,
          (int) $validated['player_id'],
          $user
        );

        return 'success';
    }
    public function payfast(Request $request)
    {



        return $request;
    }

  public static function update_transaction(array $data, $order)
  {
    /**
     * =====================================================
     * ADMIN REGISTRATION / REMOVE
     * =====================================================
     */
    if ($order === 'admin') {

      $categoryEvent = CategoryEvent::with('event', 'category')->find($data['categoryEvent'] ?? null);
      if (!$categoryEvent) {
        return null;
      }

      $transaction = new Transaction();
      $transaction->transaction_type = 'Registration';
      $transaction->amount_gross = 0;
      $transaction->amount_net = 0;
      $transaction->amount_fee = 0;
      $transaction->event_id = $categoryEvent->event->id;
      $transaction->item_name = $categoryEvent->event->name;
      $transaction->category_event_id = $categoryEvent->id;
      $transaction->player_id = $data['player_id'] ?? null;

      $transaction->custom_str1 = 'Admin Remove';

      // Add category name
      if ($categoryEvent->category) {
        $transaction->custom_str1 = $categoryEvent->category->name;
      }

      if (!empty($data['player_id'])) {
        $player = Player::find($data['player_id']);
        if ($player) {
          $transaction->custom_int2 = $player->id;
          $transaction->custom_str2 = $player->name . ' ' . $player->surname;
        }
      }

      $transaction->custom_int3 = $categoryEvent->event->id;
      $transaction->custom_str3 = $categoryEvent->event->name;

      // Auth only if available (NOT during ITN)
      if (auth()->check()) {
        $transaction->custom_int4 = auth()->id();
        $transaction->custom_str4 = auth()->user()->name;
      }

      $transaction->save();
      return $transaction;
    }

    /**
     * =====================================================
     * WITHDRAWAL BEFORE DEADLINE
     * =====================================================
     */
    if ($order === 'withdrawel_before_deadline') {

      $registration = CategoryEventRegistration::with('categoryEvent.event', 'categoryEvent.category')
        ->find($data['categoryEventRegistration'] ?? null);

      if (!$registration) {
        return null;
      }

      $transaction = new Transaction();
      $transaction->transaction_type = 'Withdrawal';
      $transaction->category_event_id = $registration->category_event_id;
      $transaction->event_id = $registration->categoryEvent->event->id;
      $transaction->item_name = $registration->categoryEvent->event->name;

      // Add category information
      if ($registration->categoryEvent->category) {
        $transaction->custom_int1 = $registration->category_event_id;
        $transaction->custom_str1 = $registration->categoryEvent->category->name;
      }

      if ($registration->payfast_id === 'Admin') {
        $transaction->amount_gross = 0;
        $transaction->amount_fee = 0;
        $transaction->amount_net = 10;
      } else {
        $entryFee = $registration->categoryEvent->entry_fee;

        $payfastFee = \App\Models\SiteSetting::calculatePayfastFee($entryFee);

        $transaction->cape_tennis_fee = 10;
        $transaction->amount_gross = -$entryFee;
        $transaction->amount_fee = -$payfastFee;
        $transaction->amount_net = ($entryFee - ($payfastFee - 10));
      }

      $player = $registration->registration->players->first();
      if ($player) {
        $transaction->custom_int2 = $player->player_id;
        $transaction->custom_str2 = $player->name . ' ' . $player->surname;
        $transaction->player_id = $player->player_id;
      }

      $transaction->custom_int3 = $registration->categoryEvent->event->id;
      $transaction->custom_str3 = $registration->categoryEvent->event->name;

      if (auth()->check()) {
        $transaction->custom_int4 = auth()->id();
        $transaction->custom_str4 = auth()->user()->name;
      }

      $transaction->save();
      return $transaction;
    }

    /**
     * =====================================================
     * PAYFAST REGISTRATION (STANDARD ITN)
     * =====================================================
     */

    $transaction = new Transaction();
    $transaction->transaction_type = 'Registration';

    $transaction->amount_gross = $data['amount_gross'] ?? null;

    // Use configured PayFast fee percentage per payment method (benefits Cape Tennis on negotiated discount)
    $gross = (float) ($data['amount_gross'] ?? 0);
    $paymentMethod = $data['payment_method'] ?? null;
    $configuredFee = \App\Models\SiteSetting::calculatePayfastFee($gross, $paymentMethod);
    $transaction->amount_fee = $configuredFee;
    $transaction->amount_net = round($gross - $configuredFee, 2);

    $transaction->event_id = $data['custom_int3'] ?? null;
    $transaction->category_event_id = $data['custom_int1'] ?? null;
    $transaction->player_id = $data['custom_int2'] ?? null;

    foreach (['1', '2', '3', '4', '5'] as $i) {
      $intKey = "custom_int{$i}";
      $strKey = "custom_str{$i}";

      if (!empty($data[$intKey])) {
        $transaction->{$intKey} = $data[$intKey];
      }

      if (!empty($data[$strKey])) {
        $transaction->{$strKey} = $data[$strKey];
      }
    }

    if (!empty($data['pf_payment_id'])) {
      $transaction->pf_payment_id = $data['pf_payment_id'];
    }

    $transaction->item_name = $data['item_name'] ?? null;
    $transaction->email_address = $data['email_address'] ?? null;

    $transaction->save();
    return $transaction;
  }

  public function payNowPayfast(Request $request)
  {
    // ----------------------------
    // Validate terms accepted
    // ----------------------------
    $request->validate(['terms_accepted' => ['required', 'accepted']]);

    // ----------------------------
    // Validate players/categories
    // ----------------------------
    $playerIds = $request->input('player');
    $categoryIds = $request->input('category');
    $request->validate(['camp_option' => 'sometimes|array', 'camp_option.*' => 'nullable|string|in:camp,capping,both']);
    if (!is_array($playerIds) || !is_array($categoryIds) || !array_is_list($playerIds) || !array_is_list($categoryIds)
        || !$playerIds || count($playerIds) !== count($categoryIds)) {
      return back()->withErrors(['msg' => 'Please select a player and category for each entry.']);
    }

    foreach (array_merge($playerIds, $categoryIds) as $id) {
      if ((!is_string($id) && !is_int($id)) || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
        return back()->withErrors([
          'msg' => 'Please confirm that you have selected a player and category for each player!'
        ]);
      }
    }

    $authUser = Auth::user();
    $privateLinks = app(\App\Domain\Entries\Services\PrivateRegistrationLinkService::class);
    $request->validate(['private_registration_link_id' => 'sometimes|required|integer|min:1']);
    $privateLink = $request->has('private_registration_link_id') ? $privateLinks->resolveById((int) $request->input('private_registration_link_id')) : null;
    if ($privateLink) {
      $privateLinks->assertLinkedAccount($privateLink, $authUser);
      $privateLinks->assertCart($privateLink, $playerIds, $categoryIds);
      if ($response = $privateLinks->resume($privateLink, $authUser)) return $response;
    }
    $cart = array_map(fn ($category, $player) => (int) $category.':'.(int) $player, $categoryIds, $playerIds);
    if (count($cart) !== count(array_unique($cart))) {
      return back()->withErrors(['msg' => 'A player can only be entered once in each category.']);
    }

    // ----------------------------
    // Pre-flight: duplicate checks (outside transaction, fail fast)
    // ----------------------------
    $duplicateErrors = [];

    $entryEligibility = app(\App\Domain\Entries\Services\EntryEligibilityService::class);

    for ($i = 0; $i < count($playerIds); $i++) {
      $playerId       = (int) $playerIds[$i];
      $categoryEventId = (int) $categoryIds[$i];

      $categoryEvent = CategoryEvent::find($categoryEventId);
      if (! $categoryEvent) {
        $duplicateErrors[] = "The selected category no longer exists.";
        continue;
      }

      $categoryEvent->loadMissing('event.eventTypeModel');
      if ($categoryEvent->event?->isMasters() || $categoryEvent->event?->isInterprovincialTrials()) {
        $duplicateErrors[] = 'Registration for this event is invitation-only. Open your invitation to register.';
        continue;
      }

      if (!$privateLink && ($message = $this->genericRegistrationGateMessage($categoryEvent->event))) {
        $duplicateErrors[] = $message;
        continue;
      }

      try {
        $entryEligibility->assertCanRegister($categoryEvent, $playerId);
      } catch (\RuntimeException $exception) {
        $duplicateErrors[] = $exception->getMessage();
        continue;
      }

      // Duplicate active registration check:
      // Only block if the player already has a PAID (payment_status_id = 1) and
      // non-withdrawn registration for this category.
      // Unpaid draft rows (payment_status_id = 0) from abandoned checkouts must
      // NOT block a fresh attempt — they are cleaned up by the order process.
      $activeStatuses = ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded', 'cancelled'];

      $duplicate = \App\Models\CategoryEventRegistration::where('category_event_id', $categoryEventId)
        ->where('payment_status_id', 1)
        ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', $activeStatuses))
        ->whereHas('registration.players', fn($q) => $q->where('players.id', $playerId))
        ->exists();

      if ($duplicate) {
        $categoryName  = optional($categoryEvent?->category)->name ?? "category ID {$categoryEventId}";
        $duplicateErrors[] = "Player ID {$playerId} is already registered for {$categoryName}.";
      }
    }

    if (!empty($duplicateErrors)) {
      return back()->withErrors(['msg' => implode(' ', $duplicateErrors)]);
    }

    // ----------------------------
    // Create order + registrations inside a single transaction
    // ----------------------------
    $campEventIds = CategoryEvent::whereIn('id', $categoryIds)->pluck('event_id')->unique()->all();
    $regorder = DB::transaction(function () use ($authUser, $playerIds, $categoryIds, $cart, $campEventIds, $privateLink, $privateLinks, $request) {

      app(\App\Services\Camps\CampAdmission::class)->lockEvents($campEventIds);
      $lockedDivisions = CategoryEvent::whereIn('id', $categoryIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

      if ($privateLink) {
        $privateLink = $privateLinks->resolveById((int) $request->input('private_registration_link_id'), true);
        $privateLinks->assertLinkedAccount($privateLink, $authUser, true);
        $privateLinks->assertCart($privateLink, $playerIds, $categoryIds);
        if ($response = $privateLinks->resume($privateLink, $authUser)) throw new \Illuminate\Http\Exceptions\HttpResponseException($response);
        $privateLinks->assertNoPendingCheckout($privateLink);
        try { app(\App\Domain\Entries\Services\EntryEligibilityService::class)->assertCanRegister($lockedDivisions->get($privateLink->category_event_id), $privateLink->player_id); }
        catch (\RuntimeException $exception) { throw \Illuminate\Validation\ValidationException::withMessages(['msg' => $exception->getMessage()]); }
      }

      // A decline/publication change may commit while the preflight waits for this
      // same division lock. Recheck scoped nomination admission before any writes.
      foreach ($cart as $pair) {
        [$lockedCategoryId, $lockedPlayerId] = array_map('intval', explode(':', $pair));
        $lockedDivision = $lockedDivisions->get($lockedCategoryId);
        abort_unless($lockedDivision, 404);
        if (app(\App\Services\Camps\CampAdmission::class)->configuration((int) $lockedDivision->event_id)
            || ((int) $lockedDivision->event_id === \App\Services\CavaliersTrialCandidates::TRIALS_EVENT
            && app(\App\Services\CavaliersNominationEligibility::class)->applies($lockedDivision->event))) {
          try { app(\App\Domain\Entries\Services\EntryEligibilityService::class)->assertCanRegister($lockedDivision, $lockedPlayerId); }
          catch (\RuntimeException $exception) { throw \Illuminate\Validation\ValidationException::withMessages(['msg' => $exception->getMessage()]); }
        }
      }

      $previousOrderIds = RegistrationOrderItems::where('user_id', $authUser->id)
        ->whereIn('category_event_id', $categoryIds)->whereIn('player_id', $playerIds)
        ->whereHas('order', fn ($query) => $query->where('user_id', $authUser->id)
          ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'cancelled')))
        ->get(['order_id', 'category_event_id', 'player_id'])
        ->filter(fn ($item) => in_array($item->category_event_id.':'.$item->player_id, $cart, true))
        ->pluck('order_id')->unique();
      $previousOrders = RegistrationOrder::whereIn('id', $previousOrderIds)
        ->where('user_id', $authUser->id)->orderBy('id')->lockForUpdate()->get();

      // Check current entry rows after acquiring order locks, since an earlier
      // checkout can settle while this confirmation waits for its order lock.
      foreach ($cart as $pair) {
        [$categoryEventId, $playerId] = explode(':', $pair);
        if (CategoryEventRegistration::where('category_event_id', $categoryEventId)->where('payment_status_id', 1)
          ->where(fn ($query) => $query->whereNull('status')
            ->orWhereNotIn('status', ['withdrawn', 'withdrawn_pending_refund', 'withdrawn_refunded', 'cancelled']))
          ->whereHas('registration.players', fn ($query) => $query->where('players.id', $playerId))
          ->lockForUpdate()->first(['id'])) {
          throw \Illuminate\Validation\ValidationException::withMessages(['msg' => 'You are already registered in this category.']);
        }
      }

      // Validate the entire cart before superseding another checkout or reserving funds.
      app(\App\Services\PlayerNumberRequirement::class)->ensureAll($playerIds);
      $payments = app(\App\Domain\Payments\Services\RegistrationPaymentService::class);
      $previousOrders = $previousOrders->filter(fn ($order) => !$order->pay_status && $order->status !== 'cancelled');
      $supersededOrderId = null;
      foreach ($previousOrders as $previousOrder) {
        if ($previousOrders->count() === 1 && $payments->supersedePayfastCartCheckout($previousOrder, $authUser, $cart)) {
          $supersededOrderId = $previousOrder->id;
        } elseif (!$payments->expireUnpaidCheckout($previousOrder)) {
          throw new \Illuminate\Http\Exceptions\HttpResponseException(redirect()->route('registration.checkout', $previousOrder));
        }
      }

      $regorder           = new RegistrationOrder();
      $regorder->user_id  = $authUser->id;
      $regorder->save();

      $totalFee = 0;
      $campPlayers = [];

      for ($i = 0; $i < count($playerIds); $i++) {

        $categoryEvent = CategoryEvent::findOrFail((int) $categoryIds[$i]);
        $campParticipation = app(\App\Services\Camps\CampParticipation::class);
        $campChoice = $request->input('camp_option.'.$i);
        if ($campParticipation->choices((int) $categoryEvent->event_id)) {
          $key = $categoryEvent->event_id.':'.$playerIds[$i];
          if (isset($campPlayers[$key])) throw \Illuminate\Validation\ValidationException::withMessages(['camp_option' => 'Choose one participation option per player for this event.']);
          $campPlayers[$key] = true;
          $orderItem = app(\App\Domain\Entries\Services\EntryService::class)->createCampCheckoutItem($regorder, $categoryEvent, (int) $playerIds[$i], $authUser, $campChoice);
          $totalFee += $orderItem->item_price;
          continue;
        }
        $campParticipation->quote($categoryEvent, $campChoice);
        app(\App\Services\Camps\CampAdmission::class)->assertAvailable($categoryEvent, (int) $playerIds[$i]);
        app(\App\Services\DivisionCapacityService::class)->assertAvailable($categoryEvent);
        $currentPlayerId = (int) $playerIds[$i];

        $registration = new Registration();
        $registration->save();

        $orderItem                    = new RegistrationOrderItems();
        $orderItem->order_id          = $regorder->id;
        $orderItem->category_event_id = $categoryEvent->id;
        $orderItem->registration_id   = $registration->id;
        $orderItem->player_id         = (int) $playerIds[$i];
        $orderItem->user_id           = $authUser->id;
        $orderItem->item_price        = $categoryEvent->entry_fee !== null
          ? (float) $categoryEvent->entry_fee
          : (float) ($categoryEvent->event()->value('entryFee') ?? 0);
        $orderItem->save();

        $registration->players()->syncWithoutDetaching([(int) $playerIds[$i]]);
        $registration->categoryEvents()->syncWithoutDetaching([
          $categoryEvent->id => [
            'payment_status_id' => 0,
            'user_id'           => $authUser->id,
            'refund_status'     => CategoryEventRegistration::REFUND_NOT_REFUNDED,
          ],
        ]);

        $totalFee += $orderItem->item_price;
      }

      if ($privateLink) {
        $privateLink->update(['order_id' => $regorder->id]);
        activity('registration')->performedOn($privateLink)->causedBy($authUser)
          ->withProperties(['order_id' => $regorder->id])->log('Private registration link claimed');
      }

      $regorder->total_fee = $totalFee;
      $regorder->save();

      if ($totalFee <= 0) {
        $regorder = app(\App\Domain\Payments\Services\RegistrationPaymentService::class)
          ->markFreeOrderPaid($regorder);
      } else {
        $regorder = app(\App\Domain\Payments\Services\RegistrationPaymentService::class)
          ->reservePayment($regorder, 0, round((float) $totalFee, 2));
      }

      if ($supersededOrderId) {
        activity('registration-payment')->performedOn($regorder)->causedBy($authUser)
          ->withProperties(['previous_order_id' => $supersededOrderId])
          ->log('Replacement registration checkout created');
      }

      return $regorder;
    }, 3);

    app(\App\Services\RegistrationTermsConsent::class)->remember($request, $regorder);
    $totalFee = $regorder->total_fee ?? $regorder->payfast_amount_due ?? 0;

    // Free event confirmation email + redirect
    if ($regorder->pay_status == 1) {
      if (\App\Models\SiteSetting::get('player_email_on_registration', '1') === '1') {
        try {
          $regorder->loadMissing('items.category_event.event', 'items.category_event.category', 'user');
          if ($regorder->user?->email) {
            \Illuminate\Support\Facades\Mail::to($regorder->user->email)
              ->queue(new \App\Mail\RegistrationConfirmationMail($regorder));
          }
        } catch (\Throwable $e) {
          Log::warning('[FREE REG] Confirmation email failed', ['error' => $e->getMessage()]);
        }
      }

      return redirect()
        ->route('frontend.registration.success', ['order' => $regorder->id])
        ->with('success', 'Your registration was successful (no payment required).');
    }

    // -----------------------------------
    // PayFast for full amount
    // -----------------------------------
    $payfast = new Payfast();
    $payfast->setMode(config('services.payfast.sandbox') ? 0 : 1);

    $request['amount']               = $totalFee;
    $request['custom_int5']          = $regorder->id;
    $request['custom_wallet_reserved'] = 0;

    Log::info('HYBRID CREATE ORDER', [
      'order_id'        => $regorder->id,
      'total_fee'       => $totalFee,
      'wallet_reserved' => 0,
      'payfast_due'     => $totalFee,
    ]);

    $order = $regorder->load('items.category_event.event', 'items.category_event.category', 'items.player', 'user.wallet');

    if ($order->payfast_handed_off_at) {
      return redirect()->route('registration.checkout', $order);
    }

    return view('frontend.payfast.check_out', compact('request', 'payfast', 'order'));
  }

  private function genericRegistrationGateMessage(Event $event): ?string
  {
    if (! $event->published || ! $event->registrationIsOpen()) {
      return 'Registration for this event is closed.';
    }

    return null;
  }



  public function registrationSuccess($orderId)
  {
    $order = RegistrationOrder::with('items.category_event')->findOrFail($orderId);
    abort_unless((int) $order->user_id === (int) auth()->id(), 403);

    // Redirect back to the event the user registered for
    $eventId = optional($order->items->first()?->category_event)->event_id;

    // A browser return is not proof that PayFast has confirmed settlement.
    if (! $order->pay_status || $order->status === 'cancelled' || $order->status === 'reconciliation_required') {
      $message = 'Payment confirmation is still pending. Your registration is not confirmed yet. Please do not pay again while we check your payment.';
      if ($order->status === 'cancelled' || $order->status === 'reconciliation_required') {
        $message = 'This checkout is closed or needs payment review. Your registration is not confirmed. If PayFast charged you, please contact support with your payment receipt before paying again.';
      }

      return redirect()->route($eventId ? 'events.show' : 'home', $eventId ? ['event' => $eventId] : [])
        ->with('warning', $message);
    }

    $activeEntries = $order->items->isNotEmpty() && $order->items->every(fn ($item) => \App\Models\CategoryEventRegistration::query()
      ->where('registration_id', $item->registration_id)->where('category_event_id', $item->category_event_id)
      ->where('user_id', $order->user_id)->where('payment_status_id', 1)->where('status', 'active')->whereNull('withdrawn_at')->exists());
    if (! $activeEntries) {
      return redirect()->route($eventId ? 'events.show' : 'home', $eventId ? ['event' => $eventId] : [])
        ->with('info', 'Payment recorded. Your current registration is inactive or needs review. Check the event page for its current status.');
    }

    if ($eventId) {
      return redirect()->route('events.show', $eventId)
        ->with('success', 'Registration completed successfully!')
        ->with('confirmed_registration_event', $eventId);
    }

    return view('frontend.event.registration_success', compact('order'));
  }

  public function payOrderPayfast(Request $request)
    {
        $order = new Order();
        $order->user_id = Auth::user()->id;
        $order->save();

        for ($i = 0; $i < count($request->product); $i++) {
            $p = SellProduct::find($request->product[$i]);
            $orderItem = new OrderItem();
            $orderItem->order_id = $order->id;
            $orderItem->product_id = $p->id;
            $orderItem->nrOf = $request->nrOf[$i];
            $orderItem->user_id = Auth::user()->id;
            $orderItem->name = $request->name;
            $orderItem->save();
        }

        $mode = 'live';
        $payfast = new Payfast();
        //0 for sandbox and 1 for live
        if (Auth::user()->id == 584) {
            if ($mode == 'test') {
                $payfast->setMode(2);
            } else {
                $payfast->setMode(0);
            }
        } else {
            $payfast->setMode(1);
        }
        $amount = 0;
        for ($i = 0; $i < count($request->product); $i++) {

            $product = SellProduct::find($request->product[$i])->price;
            $nrOf = $request->nrOf[$i];
            $amount += $product * $nrOf;
        }



        $request['notify_url'] = \App\Support\PayfastCallbackUrl::for('notify_order');
        $request['cancel_url'] = $payfast->cancel_url;

        $request['amount'] = $amount;
        $request['item_name'] = 'Meals';
        $request['custom_int1'] = $order->id;
        $request['custom_str1'] = 'ordernr';

        return view('frontend.payfast.pay_now', compact('request', 'payfast'));
    }

}
