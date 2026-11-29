<?php

namespace KareliaLabs\Tickets\Tests;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use KareliaLabs\Tickets\Event;
use KareliaLabs\Tickets\Order;
use KareliaLabs\Tickets\OrderRepository;
use KareliaLabs\Tickets\Report;
use KareliaLabs\Tickets\TicketOffice;
use PHPUnit\Framework\Attributes\Test;

class IndexTest extends TestCase
{
    private function repo(): OrderRepository
    {
        return app(OrderRepository::class);
    }

    /** An order file the way 1.0 wrote it: no index next to it. */
    private function writeOldOrder(string $id, string $code, array $extra = []): void
    {
        $dir = $this->repo()->directory().'/orders';
        File::ensureDirectoryExists($dir);
        File::put("$dir/$id.json", json_encode(array_replace_recursive([
            'id' => $id, 'number' => '1500', 'token' => str_repeat('t', 40), 'status' => 'paid',
            'event' => ['id' => 'gig', 'title' => 'Summer Gig', 'date' => null, 'url' => null],
            'buyer' => ['name' => 'Old Buyer', 'email' => 'old@example.com'],
            'lines' => [['type' => 'std', 'name' => 'Standard', 'unit' => 2500, 'quantity' => 1]],
            'total' => 2500, 'currency' => 'EUR', 'stripe' => ['session' => 'cs_old_1', 'payment_intent' => 'pi_old_1'], 'comp' => false, 'awaiting' => false,
            'tickets' => [['code' => $code, 'type' => 'std', 'type_name' => 'Standard', 'name' => 'Old Buyer', 'status' => 'valid', 'checked_in_at' => null, 'checked_in_by' => null]],
            'created_at' => now()->subDay()->toIso8601String(), 'expires_at' => null, 'paid_at' => now()->subDay()->toIso8601String(), 'refunded_at' => null, 'site' => null,
        ], $extra)));
    }

    #[Test]
    public function orders_from_before_the_index_are_found_after_updating()
    {
        $this->makeEvent();
        $this->writeOldOrder('ord_01aaaaaaaaaaaaaaaaaaaaaaaa', 'K7MXQ2PA');
        $this->repo()->flush();

        $this->assertSame('ord_01aaaaaaaaaaaaaaaaaaaaaaaa', $this->repo()->findTicket('K7MXQ2PA')[0]->id());
        $this->assertTrue($this->repo()->codeExists('K7MXQ2PA'));
        $this->assertCount(1, $this->repo()->forEvent('gig'));
        $this->assertNotNull($this->repo()->findByStripeSession('cs_old_1'));
        $this->assertNotNull($this->repo()->findByPaymentIntent('pi_old_1'));
        $this->assertSame(2, Event::find('gig')->left('std'));
        $this->assertSame(1, app(Report::class)->recent(30)['tickets']);
        $this->assertSame('ok', app(TicketOffice::class)->checkIn('K7MXQ2PA', 'gig')['result']);
    }

    #[Test]
    public function new_orders_are_indexed_as_they_are_saved()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->makeEvent();

        $this->buy(['std' => 1])->assertStatus(303);
        $order = $this->lastOrder();
        $this->webhook($this->sessionEvent('checkout.session.completed', $order))->assertOk();
        $order = $this->lastOrder();

        $code = $order->tickets()[0]['code'];
        $this->repo()->flush();

        $this->assertSame($order->id(), $this->repo()->findTicket($code)[0]->id());
        $this->assertSame($order->id(), $this->repo()->findByStripeSession('cs_test_1')->id());
        $this->assertSame($order->id(), $this->repo()->findByPaymentIntent('pi_123')->id());
        $this->assertSame([$order->id()], $this->repo()->paidSince(now()->subHour())->map->id()->all());
    }

    #[Test]
    public function a_refund_made_in_stripe_finds_its_order_through_the_index()
    {
        $this->makeEvent();
        $this->writeOldOrder('ord_01bbbbbbbbbbbbbbbbbbbbbbbb', 'P9DFCRSC');
        $this->repo()->flush();

        $this->webhook(['id' => 'evt_r', 'type' => 'charge.refunded', 'livemode' => false, 'data' => ['object' => [
            'object' => 'charge', 'payment_intent' => 'pi_old_1', 'amount_refunded' => 2500,
        ]]])->assertOk();

        $this->assertSame(Order::REFUNDED, $this->lastOrder()->status());
    }

    #[Test]
    public function an_order_file_removed_by_hand_is_simply_not_found()
    {
        $this->makeEvent();
        $this->writeOldOrder('ord_01cccccccccccccccccccccccc', 'ABCD2345');
        $this->repo()->flush();
        $this->assertNotNull($this->repo()->findTicket('ABCD2345'));

        File::delete($this->repo()->directory().'/orders/ord_01cccccccccccccccccccccccc.json');
        $this->repo()->flush();

        $this->assertNull($this->repo()->findTicket('ABCD2345'));
        $this->assertCount(0, $this->repo()->forEvent('gig'));
        $this->assertSame('unknown', app(TicketOffice::class)->checkIn('ABCD2345', 'gig')['result']);
    }

    #[Test]
    public function answers_are_right_while_the_index_is_still_being_built()
    {
        $this->makeEvent();
        $this->writeOldOrder('ord_01ffffffffffffffffffffffff', 'QRST2345');
        $this->repo()->flush();

        // No time to index anything: lookups read the orders instead.
        $this->assertFalse($this->repo()->buildIndex(0.0));
        $this->assertFalse(is_file($this->repo()->directory().'/index/version'));
        $this->assertSame('ord_01ffffffffffffffffffffffff', $this->repo()->findTicket('QRST2345')[0]->id());
        $this->assertTrue($this->repo()->codeExists('QRST2345'));
        $this->assertSame(2, Event::find('gig')->left('std'));

        // The build carries on and finishes; the answers stay the same.
        $this->assertTrue($this->repo()->buildIndex());
        $this->repo()->flush();
        $this->assertTrue(is_file($this->repo()->directory().'/index/version'));
        $this->assertTrue(is_file($this->repo()->directory().'/index/codes/QRST2345'));
        $this->assertSame('ord_01ffffffffffffffffffffffff', $this->repo()->findTicket('QRST2345')[0]->id());
        $this->assertSame(2, Event::find('gig')->left('std'));
    }

    #[Test]
    public function the_index_command_builds_it_in_one_go()
    {
        $this->makeEvent();
        $this->writeOldOrder('ord_01gggggggggggggggggggggggg', 'VWXY2345');

        $this->artisan('statamic:tickets:index')->expectsOutputToContain('Indexed 1 order.')->assertSuccessful();

        $this->assertTrue(is_file($this->repo()->directory().'/index/codes/VWXY2345'));
    }

    #[Test]
    public function the_index_command_says_so_when_another_build_is_running()
    {
        $this->makeEvent();
        $this->writeOldOrder('ord_01hhhhhhhhhhhhhhhhhhhhhhhh', 'MNPQ2345');

        $lock = \Illuminate\Support\Facades\Cache::lock('karelia-tickets:index', 60);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('statamic:tickets:index', ['--wait' => 1])
                ->expectsOutputToContain('Another process is building the order index')
                ->assertFailed();
        } finally {
            $lock->release();
        }

        $this->artisan('statamic:tickets:index')->assertSuccessful();
        $this->assertTrue(is_file($this->repo()->directory().'/index/codes/MNPQ2345'));
    }

    #[Test]
    public function the_index_can_be_rebuilt_from_the_orders()
    {
        $this->makeEvent();
        $this->writeOldOrder('ord_01dddddddddddddddddddddddd', 'WXYZ6789');
        $this->repo()->findTicket('WXYZ6789');
        $this->writeOldOrder('ord_01eeeeeeeeeeeeeeeeeeeeeeee', 'HJKM2345', ['stripe' => ['session' => 'cs_old_2', 'payment_intent' => 'pi_old_2']]);

        $this->assertSame(2, $this->repo()->rebuildIndex());
        $this->assertNotNull($this->repo()->findTicket('HJKM2345'));
    }
}
