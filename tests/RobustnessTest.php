<?php

namespace KareliaLabs\Tickets\Tests;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use KareliaLabs\Tickets\Event;
use KareliaLabs\Tickets\Order;
use KareliaLabs\Tickets\OrderRepository;
use KareliaLabs\Tickets\Urls;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

class RobustnessTest extends TestCase
{
    #[Test]
    public function an_order_is_kept_when_the_name_has_broken_characters()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->makeEvent();

        $response = $this->buy(['guest' => 1], ['name' => "Ada \xB1 Lovelace"]);

        $order = $this->lastOrder();
        $this->assertNotNull($order, 'The order file could not be read back.');
        $response->assertRedirect(Urls::order($order));
        $this->assertSame(Order::PAID, $order->status());
        $this->assertCount(1, $order->tickets());
        $this->assertTrue(mb_check_encoding($order->get('buyer.name'), 'UTF-8'));
        $this->assertStringStartsWith('Ada ', $order->get('buyer.name'));
        $this->assertStringEndsWith(' Lovelace', $order->get('buyer.name'));
        $this->get(Urls::order($order))->assertOk();

        foreach (File::glob(app(OrderRepository::class)->directory().'/orders/*.json') as $file) {
            $this->assertNotSame('', trim(File::get($file)));
        }
    }

    #[Test]
    public function a_paid_order_with_broken_characters_gets_its_tickets_from_the_webhook()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->makeEvent();

        $this->buy(['std' => 1], ['name' => "B\xE9atrice"])->assertStatus(303);
        $order = $this->lastOrder();
        $this->assertNotNull($order);

        $this->webhook($this->sessionEvent('checkout.session.completed', $order))->assertOk();

        $this->assertSame(Order::PAID, $this->lastOrder()->status());
        $this->assertCount(1, $this->lastOrder()->tickets());
    }

    #[Test]
    public function config_wins_over_the_settings_page_defaults_until_it_is_saved()
    {
        // The settings blueprint's defaults were read from config at boot; config changes after that still count.
        config(['statamic.tickets.currency' => 'SEK', 'statamic.tickets.collections' => ['shows']]);

        $this->assertSame('SEK', \KareliaLabs\Tickets\Settings::currency());
        $this->assertSame(['shows'], \KareliaLabs\Tickets\Settings::collections());
    }

    private function twoSites(): void
    {
        config(['statamic.system.multisite' => true]);
        Site::setSites([
            'en' => ['name' => 'English', 'url' => 'http://localhost/', 'locale' => 'en_US'],
            'sv' => ['name' => 'Svenska', 'url' => 'http://localhost/sv/', 'locale' => 'sv_SE'],
        ]);

        Collection::make('events')->routes('/events/{slug}')->sites(['en', 'sv'])->save();

        $this->makeEvent();
        $local = Entry::find('gig')->makeLocalization('sv')->id('gig-sv')->slug('gig-sv')->data(['title' => 'Sommarspelning']);
        $local->save();
    }

    #[Test]
    public function the_same_event_in_two_languages_shares_its_tickets()
    {
        $this->fakeStripe();
        $this->twoSites();

        $this->assertSame(3, Event::find('gig-sv')->left('std'));

        $this->buy(['std' => 3])->assertStatus(303);

        $this->assertSame(0, Event::find('gig')->left('std'));
        $this->assertSame(0, Event::find('gig-sv')->left('std'), 'The Swedish page still offers the tickets the English page sold.');

        // Another buyer on the Swedish page.
        $this->buy(['std' => 1], ['event' => 'gig-sv', 'email' => 'grace@example.com'])->assertSessionHasErrors('tickets', null, 'tickets');
        $this->assertCount(1, $this->orders());
    }

    #[Test]
    public function a_translated_event_is_listed_once_in_the_control_panel_with_all_its_orders()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->twoSites();

        $this->buy(['guest' => 1]);
        $this->buy(['guest' => 2], ['event' => 'gig-sv']);

        $report = app(\KareliaLabs\Tickets\Report::class);
        $events = $report->events();

        $this->assertCount(1, $events);
        $this->assertSame(3, $report->summary($events->first())['sold']);
    }

    #[Test]
    public function the_form_on_a_translated_page_sells_under_that_pages_title_and_link()
    {
        $this->fakeStripe();
        $this->twoSites();

        $page = Entry::find('gig-sv');

        foreach (['{{ tickets:form }}', '{{ tickets:form }}{{ title }}{{ /tickets:form }}'] as $template) {
            $this->assertMatchesRegularExpression('/name="event" value="gig-sv"/', $this->renderTag($template, $page), $template);
        }

        preg_match('/name="event" value="([^"]+)"/', $this->renderTag('{{ tickets:form }}', $page), $m);
        $this->buy(['std' => 1], ['event' => $m[1]])->assertStatus(303);

        $order = $this->lastOrder();
        $this->assertSame('Sommarspelning', $order->eventTitle());
        $this->assertStringContainsString('/sv/', (string) $order->get('event.url'));
        $this->assertSame('gig', $order->eventId(), 'Orders are kept under the original event, so all languages share the tickets.');
    }

    #[Test]
    public function an_order_from_1_0_0_that_names_a_translation_still_counts()
    {
        $this->twoSites();

        // 1.0.0 saved the translation's id on orders bought on a translated page.
        $order = Order::make(['id' => 'gig-sv', 'title' => 'Sommarspelning', 'date' => null, 'url' => null], ['name' => 'Old Order', 'email' => 'old@example.com'], [
            ['type' => 'std', 'name' => 'Standard', 'unit' => 2500, 'quantity' => 2],
        ], 'EUR');
        $order->set('status', Order::PAID)->set('tickets', [
            ['code' => 'K7MXQ2PA', 'type' => 'std', 'type_name' => 'Standard', 'name' => 'Old Order', 'status' => 'valid', 'checked_in_at' => null, 'checked_in_by' => null],
            ['code' => 'K7MXQ2PB', 'type' => 'std', 'type_name' => 'Standard', 'name' => 'Old Order', 'status' => 'valid', 'checked_in_at' => null, 'checked_in_by' => null],
        ]);
        app(OrderRepository::class)->save($order);

        $this->assertSame(1, Event::find('gig')->left('std'));
        $this->assertSame(1, Event::find('gig-sv')->left('std'));
        $this->assertSame('ok', app(\KareliaLabs\Tickets\TicketOffice::class)->checkIn('K7MXQ2PA', Event::find('gig')->id())['result']);
    }

    #[Test]
    public function a_ticket_bought_on_the_translated_page_checks_in_at_the_event()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->twoSites();

        $this->buy(['guest' => 1], ['event' => 'gig-sv']);
        $code = $this->lastOrder()->tickets()[0]['code'];

        $result = app(\KareliaLabs\Tickets\TicketOffice::class)->checkIn($code, Event::find('gig')->id());

        $this->assertSame('ok', $result['result']);
    }

    /** Renders a template as an Antlers view, with the entry as the page. */
    private function renderTag(string $template, $entry): string
    {
        $dir = storage_path('framework/testing/karelia-tickets-views');
        File::ensureDirectoryExists($dir);
        $name = 'robust'.md5($template);
        file_put_contents($dir.'/'.$name.'.antlers.html', $template);
        view()->addLocation($dir);

        return (string) view($name, ['id' => $entry->id(), 'title' => $entry->value('title')])->render();
    }
}
