<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Mail\WalletRefundConfirmationMail;
use App\Models\{CategoryEvent, Event, Player};
use App\Services\CavaliersNominationWalletRefund;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Log, Mail};

class CavaliersNominationWalletRefundController extends Controller
{
    public function preview(Request $request, Event $event, CategoryEvent $categoryEvent, Player $player, CavaliersNominationWalletRefund $service)
    {
        abort_unless($request->user()?->hasRole('super-user'), 403);
        $data = $request->validate(['reason' => 'required|string|max:2000', 'revision' => 'required|uuid', 'fingerprint' => 'required|string|size:64']);
        return response()->json($service->preview($request->user(), $event, $categoryEvent, $player, trim($data['reason']), $data['revision'], $data['fingerprint']));
    }

    public function confirm(Request $request, Event $event, CategoryEvent $categoryEvent, Player $player, CavaliersNominationWalletRefund $service)
    {
        abort_unless($request->user()?->hasRole('super-user'), 403);
        $data = $request->validate(['reason' => 'required|string|max:2000', 'preview_token' => 'required|string', 'confirmed' => 'accepted']);
        $result = $service->confirm($request->user(), $event, $categoryEvent, $player, trim($data['reason']), $data['preview_token']);
        $snapshot = $result['snapshot'];
        $mailQueued = true;
        try {
            Mail::to($snapshot['to'])->send((new WalletRefundConfirmationMail($result['registration'], $snapshot['reason'],
                $snapshot['payer_name'], $snapshot['cc'], $snapshot['reply_to'], $snapshot))->afterCommit());
        } catch (\Throwable) {
            $mailQueued = false;
            Log::warning('Cavaliers nomination refund confirmation could not be queued', ['entry_id' => $result['registration']->id]);
        }
        return response()->json(['message' => 'R'.number_format($snapshot['net'], 2).' credited to the original payer’s wallet. The entry is withdrawn and the player is marked declined. '
            .($mailQueued ? 'Confirmation email queued.' : 'The refund succeeded, but the confirmation email could not be queued. Contact the event admin.'), 'mail_queued' => $mailQueued]);
    }
}
