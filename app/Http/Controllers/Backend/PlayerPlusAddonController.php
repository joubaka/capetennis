<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use App\Services\{PlayerPlusAddons, SettingsMutationService};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PlayerPlusAddonController extends Controller
{
    public function index(Request $request, PlayerPlusAddons $addons)
    {
        abort_unless($request->user()->hasRole('super-user'), 403);
        return view('backend.player-plus.addons', ['addons' => $addons->catalogue()]);
    }

    public function update(Request $request, SettingsMutationService $settings)
    {
        abort_unless($request->user()->hasRole('super-user'), 403);
        $data = $request->validate(['addon' => ['required', Rule::in(array_keys(PlayerPlusAddons::DEFINITIONS))], 'enabled' => ['required', 'in:0,1']]);
        $settings->apply($request->user(), [PlayerPlusAddons::settingKey($data['addon']) => ['value' => $data['enabled'], 'group' => SiteSetting::GROUP_GENERAL]]);
        return redirect()->route('superadmin.player-plus.addons')->with('success', 'Add-on preference saved. Server delivery permission and normal eligibility checks still apply.');
    }
}
