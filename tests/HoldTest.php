<?php

namespace KareliaLabs\Tickets\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use KareliaLabs\Tickets\Event;
use KareliaLabs\Tickets\Order;
use PHPUnit\Framework\Attributes\Test;

/**
 * A buyer who goes back from Stripe with the browser's back button, or changes
 * their mind about how many, starts a new checkout while the first still holds
 * their tickets.
 */
class HoldTest extends TestCase
{
    private ?string $session = null;

    /** Buys in the same browser as the earlier purchases of this test (the session cookie goes along). */
    private function buyInSameBrowser(array $quantities, array $buyer = []): TestResponse
    {
        if ($this->session) {
            $this->withCookie(config('session.cookie'), $this->session);
        }

        $response = $this->buy($quantities, $buyer);
        $this->session ??= $response->getCookie(config('session.cookie'))?->getValue();

        return $response;
    }

    private function order(string $id): Order
    {
        return $this->orders()->first(fn (Order $o) => $o->id() === $id);
    }

    #[Test]
    public function starting_again_replaces_your_own_unpaid_hold()
    {
        $this->fakeStripe();
        $this->makeEvent(); // Standard: 3 tickets

        $this->buyInSameBrowser(['std' => 3])->assertStatus(303);
        $first = $this->lastOrder();

        // Back to the event page, two this time.
        $this->buyInSameBrowser(['std' => 2])->assertStatus(303);

        $this->assertCount(2, $this->orders());
        $this->assertContains($this->order($first->id())->status(), [Order::CANCELLED, Order::EXPIRED], 'The first hold should be released.');
        $this->assertFalse($this->order($first->id())->holdsTickets());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/checkout/sessions/'.$first->get('stripe.session').'/expire'));

        $second = $this->orders()->first(fn (Order $o) => $o->id() !== $first->id());
        $this->assertSame(Order::PENDING, $second->status());
        $this->assertSame(1, Event::find('gig')->left('std'));
    }

    #[Test]
    public function the_same_email_in_another_browser_does_not_end_a_checkout()
    {
        $this->fakeStripe();
        $this->makeEvent();

        $this->buyInSameBrowser(['std' => 3])->assertStatus(303);
        $first = $this->lastOrder();

        // Someone who knows the address, without the buyer's browser session.
        $this->defaultCookies = [];
        $this->buy(['std' => 1])->assertSessionHasErrors('tickets', null, 'tickets');

        $this->assertCount(1, $this->orders());
        $this->assertSame(Order::PENDING, $this->order($first->id())->status());
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/expire'));
    }

    #[Test]
    public function an_old_checkout_that_was_paid_after_all_is_kept()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->makeEvent();

        $this->buyInSameBrowser(['std' => 1])->assertStatus(303);
        $first = $this->lastOrder();

        // The buyer paid in another tab just before starting again.
        $this->stripeSession = ['status' => 'complete', 'payment_status' => 'paid'];
        $this->buyInSameBrowser(['std' => 1])->assertStatus(303);

        $this->assertTrue($this->order($first->id())->isPaid());
        $this->assertCount(1, $this->order($first->id())->tickets());
        $this->assertCount(2, $this->orders());
        $this->assertSame(1, Event::find('gig')->left('std'));
    }

    #[Test]
    public function a_new_choice_that_does_not_fit_keeps_the_old_hold()
    {
        $this->fakeStripe();
        $this->makeEvent(['ticket_types' => [
            ['id' => 'std', 'name' => 'Standard', 'price' => 25, 'quantity' => 3, 'max_per_order' => 5],
        ]]);

        $this->buyInSameBrowser(['std' => 2])->assertStatus(303);
        $first = $this->lastOrder();

        $this->buyInSameBrowser(['std' => 4])->assertSessionHasErrors('tickets', null, 'tickets');

        $this->assertSame(Order::PENDING, $this->order($first->id())->status());
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/expire'));
    }

    #[Test]
    public function someone_else_cannot_take_tickets_another_buyer_holds()
    {
        $this->fakeStripe();
        $this->makeEvent();

        $this->buyInSameBrowser(['std' => 3])->assertStatus(303);
        $this->buyInSameBrowser(['std' => 1], ['email' => 'grace@example.com'])->assertSessionHasErrors('tickets', null, 'tickets');

        $this->assertCount(1, $this->orders());
        $this->assertSame(Order::PENDING, $this->lastOrder()->status());
    }

    #[Test]
    public function a_bank_payment_on_its_way_is_never_replaced()
    {
        $this->fakeStripe();
        $this->makeEvent();

        $this->buyInSameBrowser(['std' => 2])->assertStatus(303);
        $first = $this->lastOrder();
        $this->webhook($this->sessionEvent('checkout.session.completed', $first, ['payment_status' => 'unpaid']))->assertOk();
        $this->assertTrue($this->lastOrder()->isAwaitingPayment());

        $this->buyInSameBrowser(['std' => 1])->assertStatus(303);

        $this->assertTrue($this->order($first->id())->isAwaitingPayment());
        $this->assertSame(0, Event::find('gig')->left('std'));
    }

    #[Test]
    public function the_session_hash_is_only_kept_while_the_order_waits_for_payment()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->makeEvent();

        $this->buyInSameBrowser(['std' => 1])->assertStatus(303);
        $order = $this->lastOrder();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $order->get('holder'));

        $this->webhook($this->sessionEvent('checkout.session.completed', $order))->assertOk();

        $this->assertTrue($this->order($order->id())->isPaid());
        $this->assertArrayNotHasKey('holder', $this->order($order->id())->toArray());
    }

    #[Test]
    public function a_paid_order_is_never_touched()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->makeEvent();

        $this->buyInSameBrowser(['std' => 1])->assertStatus(303);
        $first = $this->lastOrder();
        $this->webhook($this->sessionEvent('checkout.session.completed', $first))->assertOk();

        $this->buyInSameBrowser(['std' => 1])->assertStatus(303);

        $this->assertTrue($this->order($first->id())->isPaid());
        $this->assertSame(1, Event::find('gig')->left('std'));
    }
}
