<?php

namespace Tests\Unit;

use App\Models\CategoryEvent;
use App\Models\Event;
use App\Models\RegistrationOrder;
use App\Models\RegistrationOrderItems;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\RegistrationTermsConsent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RegistrationTermsConsentTest extends TestCase
{
    private function context(): array
    {
        Cache::put('site_setting.terms_conditions_content', new SiteSetting(['value' => '<p>General event terms.</p>']));
        $event = new Event(['start_date' => '2027-02-20', 'withdrawal_deadline' => '2027-02-12 17:00:00']);
        $division = (new CategoryEvent())->setRelation('event', $event);
        $item = (new RegistrationOrderItems())->forceFill(['id' => 31, 'player_id' => 2, 'category_event_id' => 5, 'item_price' => 100]);
        $item->setRelation('category_event', $division);
        $order = (new RegistrationOrder())->forceFill(['id' => 11, 'user_id' => 7])->setRelation('items', collect([$item]));
        $user = (new User())->forceFill(['id' => 7]);
        $request = Request::create('/checkout', 'POST', ['terms_accepted' => '1']);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));

        return [$request, $order, $event];
    }

    public function test_consent_carries_only_to_the_same_payer_order_and_session(): void
    {
        [$request, $order] = $this->context();
        $consent = app(RegistrationTermsConsent::class);
        $this->assertFalse($consent->accepted($request, $order));
        $consent->remember($request, $order);
        $request->request->remove('terms_accepted');
        $consent->validate($request, $order);
        $this->assertTrue($consent->accepted($request, $order));
        $otherOrder = clone $order;
        $otherOrder->id = 12;
        $this->assertFalse($consent->accepted($request, $otherOrder));
        $request->setUserResolver(fn () => (new User())->forceFill(['id' => 8]));
        $this->assertFalse($consent->accepted($request, $order));
        $request->setUserResolver(fn () => (new User())->forceFill(['id' => 7]));
        $request->session()->flush();
        $this->assertFalse($consent->accepted($request, $order));
    }

    public function test_changed_basket_or_event_deadline_requires_new_consent(): void
    {
        [$request, $order, $event] = $this->context();
        $consent = app(RegistrationTermsConsent::class);
        $consent->remember($request, $order);
        $order->wallet_reserved = 50;
        $this->assertTrue($consent->accepted($request, $order));
        $order->items->first()->item_price = 110;
        $this->assertFalse($consent->accepted($request, $order));
        $order->items->first()->item_price = 100;
        $event->withdrawal_deadline = '2027-02-10 17:00:00';
        $this->assertFalse($consent->accepted($request, $order));
    }

    public function test_changed_general_terms_require_new_consent(): void
    {
        [$request, $order] = $this->context();
        $consent = app(RegistrationTermsConsent::class);
        $consent->remember($request, $order);
        Cache::put('site_setting.terms_conditions_content', new SiteSetting(['value' => '<p>Revised terms.</p>']));
        $this->assertFalse($consent->accepted($request, $order));
    }

    public function test_expired_consent_requires_an_explicit_checkbox_again(): void
    {
        [$request, $order] = $this->context();
        $consent = app(RegistrationTermsConsent::class);
        $consent->remember($request, $order);
        $this->travel(31)->minutes();
        $this->assertFalse($consent->accepted($request, $order));
        $request->request->remove('terms_accepted');
        $request->request->set('previously_accepted', '1');
        $this->expectException(ValidationException::class);
        $consent->validate($request, $order);
    }

    public function test_terms_are_one_closed_disclosure_with_all_wording_preserved(): void
    {
        [$request, $order] = $this->context();
        $html = view('frontend.partials.registration-terms', ['refundTermsEvent' => $order->items->first()->category_event->event])->render();
        $this->assertSame(1, substr_count($html, '<details>'));
        $this->assertStringNotContainsString('<details open', $html);
        $this->assertStringContainsString('View terms and conditions', $html);
        $this->assertStringContainsString('General event terms.', $html);
        $this->assertStringContainsString('Registration, withdrawals and refunds', $html);
        $this->assertStringContainsString('12 Feb 2027 17:00', $html);
    }
}
