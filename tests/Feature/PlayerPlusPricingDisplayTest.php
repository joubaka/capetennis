<?php

namespace Tests\Feature;

use App\Services\Performance\{PlayerPlusService, PlayerRatingAccess};
use Illuminate\Support\Facades\{Blade, Cache, Schema};
use Tests\TestCase;

class PlayerPlusPricingDisplayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Schema::shouldReceive('hasTable')->andReturn(true);
        foreach ([PlayerPlusService::PRICE_SETTING => 'invalid', PlayerPlusService::MONTHLY_PRICE_SETTING => 'invalid',
            PlayerPlusService::MONTHLY_ENABLED_SETTING => '0', PlayerRatingAccess::SETTING => '1',
            PlayerRatingAccess::COMING_SOON_SETTING => '1'] as $key => $value) {
            Cache::put('site_setting.'.$key, (object) ['value' => $value]);
        }
    }

    public function test_offers_show_only_available_plan_prices_and_distinguish_wallet_payment(): void
    {
        $html = Blade::render('<x-player-plus-benefits />');
        $this->assertStringNotContainsString('R69.00', $html);
        $this->assertStringContainsString('R699.00', $html);
        $this->assertStringNotContainsString('per player / month', $html);
        $this->assertStringContainsString('per player / year', $html);
        $this->assertStringContainsString('One cappuccino a month. A whole year of tennis insights.', $html);
        $this->assertStringContainsString('Equivalent to R58.25 per month, paid annually.', $html);
        $this->assertStringContainsString('PayFast plans renew automatically until cancelled', $html);
        $this->assertStringContainsString('Annual wallet payments are once off.', $html);
        $this->assertStringContainsString('Monthly purchases are currently unavailable.', $html);
    }

    public function test_paused_sales_hide_unpublished_prices_and_do_not_offer_checkout(): void
    {
        Cache::put('site_setting.'.PlayerRatingAccess::SETTING, (object) ['value' => '0']);
        $html = Blade::render('<x-player-plus-pricing />');
        $this->assertStringNotContainsString('R69.00', $html);
        $this->assertStringNotContainsString('R699.00', $html);
        $this->assertStringNotContainsString('Equivalent to', $html);
        $this->assertStringNotContainsString('cappuccino', $html);
        $this->assertStringContainsString('Pricing will be published when Player Plus launches.', $html);
        $this->assertStringNotContainsString('plans renew automatically', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function test_historical_purchase_keeps_its_saved_price_and_once_off_terms(): void
    {
        $html = Blade::render('<x-player-plus-benefits :price-cents="49900" plan="annual" />');
        $this->assertStringContainsString('R499.00', $html);
        $this->assertStringContainsString('no automatic renewal', $html);
        $this->assertStringNotContainsString('R699.00', $html);
        $this->assertStringNotContainsString('R69.00', $html);
    }

    public function test_offers_use_current_settings_without_repricing_existing_orders(): void
    {
        Cache::put('site_setting.'.PlayerPlusService::PRICE_SETTING, (object) ['value' => '79995']);
        Cache::put('site_setting.'.PlayerPlusService::MONTHLY_ENABLED_SETTING, (object) ['value' => '1']);
        $html = Blade::render('<x-player-plus-pricing />');
        $this->assertStringContainsString('R69.00', $html);
        $this->assertStringContainsString('R799.95', $html);
        $this->assertStringContainsString('Equivalent to R66.66 per month', $html);
        $this->assertStringNotContainsString('currently unavailable', $html);
        $html = Blade::render('<x-player-plus-benefits :price-cents="6900" plan="monthly" />');
        $this->assertStringContainsString('R69.00', $html);
        $this->assertStringContainsString('Monthly access', $html);
        $this->assertStringNotContainsString('R799.95', $html);
    }
}
