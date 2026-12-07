<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationOrder;
use App\Models\User;
use App\Models\Player;
use Illuminate\Support\Facades\Http;

class Payfast
{
  /* =====================================================
   * CORE PAYMENT DATA
   * ===================================================== */
  public $amount = null;
  public $item_name = null;
  private array $subscriptionFields = [];

  public function setMonthlySubscription(string $billingDate): void
  {
    $this->setSubscription($billingDate, 3);
  }

  public function setSubscription(string $billingDate, int $frequency): void
  {
    if (! in_array($frequency, [3, 6], true)) throw new \InvalidArgumentException('Unsupported subscription frequency.');
    $this->subscriptionFields = ['subscription_type' => 1, 'billing_date' => $billingDate,
      'recurring_amount' => $this->amount, 'frequency' => $frequency, 'cycles' => 0];
  }

  /* =====================================================
   * PAYFAST CUSTOM FIELDS
   * ===================================================== */
  public $custom_int1 = null;
  public $custom_int2 = null;
  public $custom_int3 = null; // event_id
  public $custom_int4 = null; // registration_id
  public $custom_int5 = null; // order_id

  public $custom_str1 = null;
  public $custom_str2 = null;
  public $custom_str3 = null;
  public $custom_str4 = null; // payer name
  public $custom_str5 = null; // used for TeamOrder flag

  /* =====================================================
   * PAYFAST CONFIG
   * ===================================================== */
  public $payfast_url;
  public $sandbox_url;

  public $api_url = 'https://api.payfast.co.za';
  public $api_sandbox_url = 'https://api.payfast.co.za';  // same host, testing=true param used

  public $payfast_id;
  public $sandbox_id;

  public $payfast_key;
  public $sandbox_key;

  public $notify_url;
  public $notify_url_team;
  public $cancel_url;
  public $return_url;

  public $mode = 'live';

  public $url;
  public $id;
  public $key;

  /* =====================================================
   * CONSTRUCTOR
   * ===================================================== */
  public function __construct()
  {
    $this->payfast_url = 'https://www.payfast.co.za/eng/process';
    $this->sandbox_url = 'https://sandbox.payfast.co.za/eng/process';

    $this->payfast_id  = config('services.payfast.merchant_id');
    $this->sandbox_id  = config('services.payfast.sandbox_id');

    $this->payfast_key  = config('services.payfast.merchant_key');
    $this->sandbox_key  = config('services.payfast.sandbox_key');

    $this->notify_url       = \App\Support\PayfastCallbackUrl::for('notify');
    $this->notify_url_team  = \App\Support\PayfastCallbackUrl::for('notify_team');
    $this->cancel_url       = config('app.url') . '/cancel';
    $this->return_url       = config('app.url');

    // default = live
    $this->url = $this->payfast_url;
    $this->id = $this->payfast_id;
    $this->key = $this->payfast_key;
  }

  /* =====================================================
   * MODE
   * ===================================================== */
  public function setMode(int $type): void
  {
    if ($type === 1) {
      $this->url = $this->payfast_url;
      $this->id = $this->payfast_id;
      $this->key = $this->payfast_key;
      $this->mode = 'live';

    } elseif ($type === 0) {
      $this->url = $this->sandbox_url;
      $this->id = $this->sandbox_id;
      $this->key = $this->sandbox_key;
      $this->mode = 'sandbox';

    } elseif ($type === 2) {
      $this->mode = 'test';

    } else {
      throw new \InvalidArgumentException('Invalid PayFast mode');
    }
  }

  /* =====================================================
   * SAFE URL NORMALIZER
   * ===================================================== */
  private function normalizeUrl(string $url): string
  {
    if (filter_var($url, FILTER_VALIDATE_URL)) {
      return $url;
    }

    return rtrim(url('/'), '/') . '/' . ltrim($url, '/');
  }

  /* =====================================================
   * URL SETTERS (SAFE)
   * ===================================================== */
  public function setNotifyUrl(string $url): void
  {
    $this->notify_url = $this->normalizeUrl($url);
  }

  public function setTeamNotifyUrl(string $url): void
  {
    $this->notify_url_team = $this->normalizeUrl($url);
  }

  public function setReturnUrl(string $url): void
  {
    $this->return_url = $this->normalizeUrl($url);
  }

  public function setCancelUrl(string $url): void
  {
    $this->cancel_url = $this->normalizeUrl($url);
  }

  /* =====================================================
   * DOMAIN OBJECT SETTERS
   * ===================================================== */
  public function setEvent(Event $event): void
  {
    $this->custom_int3 = $event->id;
    $this->custom_str3 = $event->name;
    $this->item_name = $event->name;
  }

  public function setRegistration(Registration $registration): void
  {
    $this->custom_int4 = $registration->id;
  }

  public function setOrder(RegistrationOrder $order): void
  {
    $this->custom_int5 = $order->id;
  }

  public function setPayer(User $user): void
  {
    $this->custom_str4 = trim((string) $user->name);
  }

  public function setPlayerInfo(?Player $player): void
  {
    if ($player) {
      $this->custom_int2 = $player->id;
      $this->custom_str2 = $player->name . ' ' . $player->surname;
    }
  }

  public function setCategoryEventId(?int $categoryEventId): void
  {
    $this->custom_int1 = $categoryEventId;
  }

  public function setCategoryEvent(CategoryEvent $categoryEvent): void
  {
    $this->custom_int1 = $categoryEvent->id;
    $this->custom_str1 = optional($categoryEvent->category)->name;
  }

  /* =====================================================
   * AMOUNT
   * ===================================================== */
  public function setAmount(float $amount): void
  {
    $this->amount = number_format($amount, 2, '.', '');
  }

  public function setItem(string $item): void
  {
    $this->item_name = $item;
  }

  /* =====================================================
   * FORM SIGNATURE GENERATOR
   * PayFast validates the checkout form signature using the fields
   * in the EXACT ORDER they are posted — NOT alphabetically sorted.
   * Passphrase is appended last after all real fields.
   * ===================================================== */
  public function generateFormSignature(array $fields): string
  {
    $passphrase = $this->mode === 'sandbox'
      ? (config('services.payfast.passphrase_sandbox') ?: config('services.payfast.passphrase'))
      : (config('services.payfast.passphrase_live') ?: config('services.payfast.passphrase'));

    // Remove empty values and signature/passphrase
    $data = array_filter($fields, fn($v) => $v !== null && $v !== '');
    unset($data['signature'], $data['passphrase']);

    // Add passphrase into the array, sort alphabetically, then http_build_query
    // per PayFast docs: sort all variables alphabetically before hashing
    if (!empty($passphrase)) {
      $data['passphrase'] = trim($passphrase);
    }
    ksort($data);

    return md5(http_build_query($data));
  }


  /* =====================================================
   * BUILD FORM
   * ===================================================== */
  public function getForm(): string
  {
    // Decide notify endpoint based on order type
    $notifyUrl = $this->custom_str5 === 'TeamOrder'
      ? $this->notify_url_team
      : $this->notify_url;

    $fields = [
      'merchant_id' => $this->id,
      'merchant_key' => $this->key,
      'return_url' => $this->return_url,
      'cancel_url' => $this->cancel_url,
      'notify_url' => $notifyUrl,
      'amount' => $this->amount,
      'item_name' => $this->item_name,

      'custom_int1' => $this->custom_int1,
      'custom_int2' => $this->custom_int2,
      'custom_int3' => $this->custom_int3,
      'custom_int4' => $this->custom_int4,
      'custom_int5' => $this->custom_int5,

      'custom_str1' => $this->custom_str1,
      'custom_str2' => $this->custom_str2,
      'custom_str3' => $this->custom_str3,
      'custom_str4' => $this->custom_str4,
      'custom_str5' => $this->custom_str5,
    ];

    $fields = array_merge($fields, $this->subscriptionFields);
    return $this->renderCheckoutForm($fields);
  }

  public function renderCheckoutForm(array $fields): string
  {
    if (config('services.payfast.onsite_enabled')) {
      return app(PayfastOnsiteService::class)->form($fields, $this->mode);
    }
    $signature = $this->generateFormSignature($fields);

    $html = '<form id="payfastForm" action="' . $this->url . '" method="post">';

    foreach ($fields as $name => $value) {
      if ($value !== null && $value !== '') {
        $html .= '<input type="hidden" name="' . $name . '" value="' . e($value) . '">';
      }
    }

    $html .= '<input type="hidden" name="signature" value="' . $signature . '">';
    $html .= '</form>';

    return $html;
  }

  /* =====================================================
   * SIGNED HEADER BUILDER (shared by refund + refundQuery)
   * ===================================================== */
  private function buildApiHeaders(array $bodyParams = []): array
  {
    $passphrase = $this->mode === 'sandbox'
      ? (config('services.payfast.passphrase_sandbox') ?: config('services.payfast.passphrase'))
      : (config('services.payfast.passphrase_live') ?: config('services.payfast.passphrase'));

    $timestamp = now()->toIso8601String();

    // Combine header params + body params for signing (PayFast requires both)
    $allParams = array_merge([
      'merchant-id' => $this->id,
      'timestamp'   => $timestamp,
      'version'     => 'v1',
    ], $bodyParams);

    if (!empty($passphrase)) {
      $allParams['passphrase'] = $passphrase;
    }

    ksort($allParams);
    $signatureString = http_build_query($allParams);
    $signature = md5($signatureString);

    \Log::debug('PayFast buildApiHeaders', [
      'mode'             => $this->mode,
      'merchant_id'      => $this->id,
      'passphrase_set'   => !empty($passphrase),
      'timestamp'        => $timestamp,
    ]);

    return [
      'merchant-id' => $this->id,
      'version'     => 'v1',
      'timestamp'   => $timestamp,
      'signature'   => $signature,
    ];
  }

  /**
   * Query the status of a previously issued refund via PayFast API.
   *
   * @param string $pf_payment_id
   * @return array{success: bool, data: array|null, error: string|null}
   */
  public function refundQuery(string $pf_payment_id): array
  {
    $testing = $this->mode === 'sandbox';
    $apiUrl = 'https://api.payfast.co.za/refunds/query/' . urlencode($pf_payment_id)
      . ($testing ? '?testing=true' : '');

    $headers = $this->buildApiHeaders();

    \Log::info('PayFast refund query request', [
      'pf_payment_id' => $pf_payment_id,
      'api_url'       => $apiUrl,
      'headers_sent'  => [
        'merchant-id' => $headers['merchant-id'],
        'version'     => $headers['version'],
        'timestamp'   => $headers['timestamp'],
        'signature_set' => !empty($headers['signature']),
      ],
    ]);

    try {
      $response = Http::timeout(15)
        ->withHeaders($headers)
        ->get($apiUrl);

      \Log::info('PayFast refund query response', [
        'pf_payment_id'  => $pf_payment_id,
        'http_status'    => $response->status(),
        'response_body'  => $response->body(),
        'response_json'  => $response->json(),
      ]);

      if ($response->successful()) {
        return [
          'success' => true,
          'data'    => $response->json(),
          'error'   => null,
        ];
      }

      return [
        'success' => false,
        'data'    => $response->json(),
        'error'   => 'HTTP ' . $response->status() . ': ' . $response->body(),
      ];

    } catch (\Throwable $e) {
      \Log::error('PayFast refund query exception', [
        'pf_payment_id' => $pf_payment_id,
        'exception'     => get_class($e),
        'message'       => $e->getMessage(),
        'file'          => $e->getFile(),
        'line'          => $e->getLine(),
      ]);

      return [
        'success' => false,
        'data'    => null,
        'error'   => $e->getMessage(),
      ];
    }
  }

  /** Read the provider's refund ledger. This never creates or retries a refund. */
  public function refundHistory(string $pfPaymentId): array
  {
    $url = 'https://api.payfast.co.za/refunds/' . urlencode($pfPaymentId)
      . ($this->mode === 'sandbox' ? '?testing=true' : '');
    try {
      $response = Http::timeout(15)->withHeaders($this->buildApiHeaders())->get($url);
      return ['success' => $response->successful(), 'data' => $response->json(), 'http_status' => $response->status()];
    } catch (\Throwable) {
      // Do not persist response bodies or exception text containing credentials.
      return ['success' => false, 'data' => null, 'http_status' => null];
    }
  }

  /**
   * Query PayFast for the refund route and issue the refund using that route.
   *
   * Partial refunds can require a BANK_PAYOUT even when a full refund can be
   * returned to the original payment source. PayFast therefore requires the
   * query immediately before the refund and, for bank payouts, the buyer's
   * bank details in the signed request body.
   *
   * @param array<string, mixed> $bankDetails
   * @return array{success: bool, data: array|null, error: string|null}
   */
  public function refundUsingAvailableMethod(
    string $pf_payment_id,
    $amount,
    string $reason = 'Event withdrawal refund',
    array $bankDetails = [],
    ?int $expectedAvailableCents = null
  ): array {
    $amountCents = (int) round((float) $amount * 100);

    if ($amountCents <= 0) {
      return $this->refundFailure('Refund amount must be greater than zero.', failureCode: 'invalid_amount');
    }

    $query = $this->refundQuery($pf_payment_id);
    if (!$query['success']) {
      return $this->refundFailure('PayFast refund query failed: ' . ($query['error'] ?? 'Unknown error.'), $query['data'], 'query_failed');
    }

    $queryData = $this->refundQueryData($query['data'] ?? []);
    $status = strtoupper((string) ($queryData['status'] ?? 'NOT_AVAILABLE'));

    if ($status !== 'REFUNDABLE') {
      $errors = array_filter((array) ($queryData['errors'] ?? []), 'is_string');
      $detail = $errors !== [] ? ' ' . implode(' ', $errors) : '';

      return $this->refundFailure("PayFast refund status is {$status}.{$detail}", $query['data'], 'not_refundable');
    }

    $availableCents = (int) ($queryData['amount_available_for_refund'] ?? 0);
    if ($expectedAvailableCents !== null && ($availableCents !== $expectedAvailableCents
      || (int) ($queryData['amount_original'] ?? 0) !== $expectedAvailableCents)) {
      return $this->refundFailure('PayFast refund evidence changed after reconciliation. No refund was submitted.', $query['data'], 'provider_evidence_changed');
    }
    if ($availableCents <= 0 || $amountCents > $availableCents) {
      return $this->refundFailure('The requested refund exceeds the amount PayFast reports as available.', $query['data'], 'insufficient_refundable_amount');
    }

    $methodKey = $amountCents === $availableCents ? 'refund_full' : 'refund_partial';
    $method = strtoupper((string) ($queryData[$methodKey]['method'] ?? 'NOT_AVAILABLE'));

    if ($method === 'NOT_AVAILABLE') {
      return $this->refundFailure('PayFast does not offer a refund method for the requested amount.', $query['data'], 'method_unavailable');
    }

    $extraBody = [];
    if ($method === 'BANK_PAYOUT') {
      $extraBody = $this->payfastBankBody($bankDetails, (array) ($queryData['bank_names'] ?? []));
      if (isset($extraBody['error'])) {
        return $this->refundFailure((string) $extraBody['error'], $query['data'], 'bank_details_required');
      }
    } elseif ($method !== 'PAYMENT_SOURCE') {
      return $this->refundFailure("Unsupported PayFast refund method: {$method}.", $query['data'], 'method_unavailable');
    }

    return $this->refund($pf_payment_id, $amount, $reason, $extraBody);
  }

  /** Return money only to its original payment source; never substitute a bank payout. */
  public function refundToOriginalSource(string $pfPaymentId, float $amount, string $reason): array
  {
    $cents = (int) round($amount * 100);
    $query = $this->refundQuery($pfPaymentId);
    $data = $this->refundQueryData($query['data'] ?? []);
    $available = (int) ($data['amount_available_for_refund'] ?? 0);
    $route = $cents === $available ? 'refund_full' : 'refund_partial';
    if (($query['success'] ?? false) !== true || strtoupper((string) ($data['status'] ?? '')) !== 'REFUNDABLE'
      || $cents <= 0 || $cents > $available || strtoupper((string) ($data[$route]['method'] ?? '')) !== 'PAYMENT_SOURCE') {
      return $this->refundFailure('PayFast does not currently support this exact refund to the original payment source. No refund was submitted.') + ['dispatched' => false];
    }
    return $this->refund($pfPaymentId, $amount, $reason);
  }

  /** @param array<string, mixed> $data */
  private function refundQueryData(array $data): array
  {
    $candidate = $data['data']['response'] ?? $data['data'] ?? $data['response'] ?? $data;

    return is_array($candidate) ? $candidate : [];
  }

  /**
   * @param array<string, mixed> $bankDetails
   * @param array<int, mixed> $availableBanks
   * @return array<string, mixed>
   */
  private function payfastBankBody(array $bankDetails, array $availableBanks): array
  {
    $holder = trim((string) ($bankDetails['bank_account_holder'] ?? $bankDetails['account_holder'] ?? ''));
    $bankInput = trim((string) ($bankDetails['bank_name'] ?? ''));
    $branchCode = trim((string) ($bankDetails['bank_branch_code'] ?? $bankDetails['branch_code'] ?? ''));
    $accountNumber = trim((string) ($bankDetails['bank_account_number'] ?? $bankDetails['account_number'] ?? ''));
    $accountType = strtolower(trim((string) ($bankDetails['bank_account_type'] ?? $bankDetails['account_type'] ?? '')));

    if ($holder === '' || $bankInput === '' || $branchCode === '' || $accountNumber === '' || $accountType === '') {
      return ['error' => 'PayFast requires complete bank details for this refund.'];
    }

    if (!preg_match('/^\d{4,6}$/', $branchCode)) {
      return ['error' => 'The bank branch code must contain 4 to 6 digits.'];
    }

    if (!preg_match('/^\d{5,12}$/', $accountNumber)) {
      return ['error' => 'The bank account number must contain 5 to 12 digits.'];
    }

    $accountType = match ($accountType) {
      'current', 'cheque', 'business' => 'current',
      'savings' => 'savings',
      default => '',
    };

    if ($accountType === '') {
      return ['error' => 'PayFast supports only current or savings bank accounts.'];
    }

    $bankName = $this->payfastBankName($bankInput, $availableBanks);
    if ($bankName === null) {
      return ['error' => 'The selected bank is not available for this PayFast refund.'];
    }

    return [
      'bank_account_holder' => $holder,
      'bank_name' => $bankName,
      // Keep these as digit strings so leading zeroes are not discarded.
      'bank_branch_code' => $branchCode,
      'bank_account_number' => $accountNumber,
      'bank_account_type' => $accountType,
    ];
  }

  /** @param array<int, mixed> $availableBanks */
  private function payfastBankName(string $bankInput, array $availableBanks): ?string
  {
    $normalise = static fn (string $value): string => preg_replace('/[^A-Z0-9]/', '', strtoupper($value)) ?? '';
    $needle = $normalise($bankInput);

    $aliases = [
      'FIRSTNATIONALBANK' => 'FNB',
      'STANDARD BANK' => 'STANDARD',
      'CAPITEC BANK' => 'CAPITEC',
      'AFRICAN BANK' => 'AFRICAN',
      'TYME BANK' => 'TYME',
      'DISCOVERY BANK' => 'DISCOVERY',
      'BIDVEST BANK' => 'BIDVEST',
    ];
    $needle = $normalise($aliases[strtoupper($bankInput)] ?? $bankInput);

    foreach ($availableBanks as $bank) {
      if (!is_array($bank)) {
        continue;
      }

      $code = trim((string) ($bank['bank_name'] ?? ''));
      $label = trim((string) ($bank['label'] ?? ''));
      if ($code !== '' && in_array($needle, [$normalise($code), $normalise($label)], true)) {
        return $code;
      }
    }

    return null;
  }

  /** @param array<string, mixed>|null $data */
  private function refundFailure(string $error, ?array $data = null, string $failureCode = 'method_unavailable'): array
  {
    // This helper is used only before POST /refunds/:id. A failure after that
    // boundary must never claim that money could not have moved.
    return ['success' => false, 'data' => $data, 'error' => $error, 'dispatched' => false, 'failure_code' => $failureCode];
  }

  /**
   * Issue a refund via PayFast Refunds API.
   *
   * @param string $pf_payment_id
   * @param float|string $amount
   * @param string $reason
   * @return array{success: bool, data: array|null, error: string|null}
   */
  public function refund(string $pf_payment_id, $amount, string $reason = 'Event withdrawal refund', array $extraBody = []): array
  {
    return app(\App\Domain\Refunds\Services\IndividualProviderRefundGuard::class)->dispatch($pf_payment_id, (float) $amount,
      fn () => $this->sendRefundRequest($pf_payment_id, $amount, $reason, $extraBody));
  }

  private function sendRefundRequest(string $pf_payment_id, $amount, string $reason, array $extraBody): array
  {
    // PayFast requires amount in CENTS (integer), not rands
    $amountCents = (int) round((float) $amount * 100);

    $testing = $this->mode === 'sandbox';
    // pf_payment_id goes in the URL path: POST /refunds/{id}
    $apiUrl = 'https://api.payfast.co.za/refunds/' . urlencode($pf_payment_id)
      . ($testing ? '?testing=true' : '');

    // Body must NOT include merchant_id/merchant_key (those go in headers only)
    $body = array_merge([
      'amount'           => $amountCents,
      'reason'           => $reason,
      'notify_buyer'     => 1,
      'notify_merchant'  => 0,
    ], $extraBody);

    // Signature must cover both headers AND body params (alphabetically sorted)
    $headers = $this->buildApiHeaders($body);

    try {
      $response = Http::timeout(15)
        ->withHeaders($headers)
        ->post($apiUrl, $body);

      \Log::info('PayFast refund response', [
        'pf_payment_id' => $pf_payment_id,
        'amount_cents'  => $amountCents,
        'status'        => $response->status(),
        'body'          => $response->body(),
      ]);

      if ($response->successful()) {
        return [
          'success' => true,
          'data'    => $response->json(),
          'error'   => null,
        ];
      }

      app(PaymentFailureReporter::class)->report('payfast.refund', [
        'pf_payment_id' => $pf_payment_id,
        'amount_cents' => $amountCents,
        'http_status' => $response->status(),
        'response_body' => \Illuminate\Support\Str::limit($response->body(), 4000, '...'),
        'reason' => 'PayFast refund API returned a non-success response',
      ]);

      return [
        'success' => false,
        'data'    => $response->json(),
        'error'   => 'HTTP ' . $response->status() . ': ' . $response->body(),
      ];

    } catch (\Throwable $e) {
      \Log::error('PayFast refund exception', [
        'pf_payment_id' => $pf_payment_id,
        'amount_cents'  => $amountCents,
        'error'         => $e->getMessage(),
      ]);

      return [
        'success' => false,
        'data'    => null,
        'error'   => $e->getMessage(),
      ];
    }
  }
}
