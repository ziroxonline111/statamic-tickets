<?php

namespace KareliaLabs\Tickets\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use KareliaLabs\Tickets\Order;
use KareliaLabs\Tickets\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;

/** Sales stop at a ticket type's own "Sales end", and without one when the event is over. */
class SalesEndTest extends TestCase
{
    /** What the entry stores, its date field, the last second tickets are sold, and the server's and the site's timezones. */
    public static function events(): array
    {
        $day = ['time_enabled' => false];
        $time = ['time_enabled' => true];
        $days = ['mode' => 'range', 'time_enabled' => false];
        $times = ['mode' => 'range', 'time_enabled' => true];

        return [
            'a day' => ['2026-12-01 00:00', $day, '2026-12-01 23:59:59'],
            'a day stored without a time' => ['2026-12-01', $day + ['format' => 'Y-m-d'], '2026-12-01 23:59:59'],
            'a day in a field with a time' => ['2026-12-01', $time, '2026-12-01 23:59:59'],
            'a day in a field the blueprint does not have' => ['2026-12-01', null, '2026-12-01 23:59:59'],

            'a morning' => ['2026-12-01 10:00', $time, '2026-12-01 23:59:59'],
            'an evening' => ['2026-12-01 19:30', $time, '2026-12-02 01:29:59'],
            'a club night' => ['2026-12-01 23:00', $time, '2026-12-02 04:59:59'],

            'several days' => [['start' => '2026-12-01 00:00', 'end' => '2026-12-03 00:00'], $days, '2026-12-03 23:59:59'],
            'several days with times' => [['start' => '2026-12-01 18:00', 'end' => '2026-12-03 16:00'], $times, '2026-12-03 15:59:59'],
            'several days, the last without a time' => [['start' => '2026-12-01 18:00', 'end' => '2026-12-03 00:00'], $times, '2026-12-03 23:59:59'],
            'a range of one day' => [['start' => '2026-12-01 00:00', 'end' => '2026-12-01 00:00'], $days, '2026-12-01 23:59:59'],
            'a range that ends where it starts' => [['start' => '2026-12-01 10:00', 'end' => '2026-12-01 10:00'], $times, '2026-12-01 23:59:59'],
            'a range without an end' => [['start' => '2026-12-01 10:00', 'end' => null], $times, '2026-12-01 23:59:59'],

            // The Control Panel saves a day as midnight where the editor is.
            'a day picked in Stockholm, server in UTC' => ['2026-11-30 23:00', $day, '2026-12-01 23:59:59 Europe/Stockholm'],
            'a day picked in New York, server in UTC' => ['2026-12-01 05:00', $day, '2026-12-01 23:59:59 America/New_York'],
            'several days picked in Stockholm, server in UTC' => [['start' => '2026-11-30 23:00', 'end' => '2026-12-02 23:00'], $days, '2026-12-03 23:59:59 Europe/Stockholm'],

            'a day stored without a time, site in New York' => ['2026-12-01', $day + ['format' => 'Y-m-d'], '2026-12-01 23:59:59 America/New_York', 'UTC', 'America/New_York'],
            'a morning, site in New York' => ['2026-12-01 15:00', $time, '2026-12-01 23:59:59 America/New_York', 'UTC', 'America/New_York'],
            // 19:00 in New York is midnight in UTC, and still a time.
            'an evening, site in New York' => ['2026-12-02 00:00', $time, '2026-12-02 00:59:59 America/New_York', 'UTC', 'America/New_York'],
            'a morning, server in Stockholm' => ['2026-12-01 10:00', $time, '2026-12-01 23:59:59 Europe/Stockholm', 'Europe/Stockholm'],
            'the day the clocks go back' => ['2026-10-25 00:00', $day, '2026-10-25 23:59:59 Europe/Stockholm', 'Europe/Stockholm'],
        ];
    }

    #[Test]
    #[DataProvider('events')]
    public function without_a_sales_end_tickets_are_sold_until_the_event_is_over(string|array $date, ?array $field, string $lastSecond, string $server = 'UTC', ?string $site = null)
    {
        $this->timezones($server, $site);
        $this->dateField($field);
        $this->makeEvent(['start_date' => $date]);

        $this->assertSoldUntil($lastSecond);
    }

    #[Test]
    public function a_dated_entry_without_a_date_field_follows_the_entry_date()
    {
        $this->timezones('Europe/Stockholm');
        Collection::make('events')->routes('/events/{slug}')->dated(true)->save();

        // Statamic keeps the date in UTC, whatever timezone the server has.
        $entry = $this->makeEvent(['start_date' => null]);
        $entry->date(Carbon::parse('2026-12-01'))->save();
        $this->assertSame('2026-11-30 23:00 UTC', $entry->date()->format('Y-m-d H:i T'));

        $this->assertSoldUntil('2026-12-01 23:59:59');
    }

    #[Test]
    public function a_dated_entry_with_a_time_counts_the_evening()
    {
        $this->timezones('Europe/Stockholm');
        Collection::make('events')->routes('/events/{slug}')->dated(true)->save();
        $date = ['handle' => 'date', 'field' => ['type' => 'date', 'time_enabled' => true]];
        Events::listen(EntryBlueprintFound::class, fn ($found) => $found->blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [$date]]]]]]));

        $entry = $this->makeEvent(['start_date' => null]);
        $entry->date(Carbon::parse('2026-12-01 19:30'))->save();
        $this->assertTrue($entry->blueprint()->field('date')->get('time_enabled'));

        $this->assertSoldUntil('2026-12-02 01:29:59');
    }

    #[Test]
    public function a_filled_in_sales_end_decides_before_and_after_the_event()
    {
        Mail::fake();
        $this->makeEvent([
            'start_date' => '2026-12-01',
            'ticket_types' => [
                ['id' => 'early', 'name' => 'Early bird', 'price' => 0, 'sales_end' => '2026-11-01 12:00'],
                ['id' => 'std', 'name' => 'Standard', 'price' => 0],
                ['id' => 'rec', 'name' => 'Recording', 'price' => 0, 'sales_end' => '2026-12-24 12:00'],
            ],
        ]);

        $this->travelTo('2026-11-01 11:59:59');
        $this->assertSame('early std rec', $this->typesOnSale());

        $this->travelTo('2026-11-01 12:00:00');
        $this->assertSame('std rec', $this->typesOnSale());

        // The event is over, but the recording is sold on.
        $this->travelTo('2026-12-02');
        $this->assertSame('rec', $this->typesOnSale());
        $this->assertSame('yes', $this->tag('on_sale'));

        $html = $this->renderTag('{{ tickets:form }}');
        $this->assertStringContainsString('name="quantity[rec]"', $html);
        $this->assertStringNotContainsString('name="quantity[std]"', $html);
        $this->assertStringContainsString('<small>Sales have ended</small>', $html);

        $this->buy(['std' => 1])->assertSessionHasErrors(['tickets' => 'Sales for Standard have ended.'], null, 'tickets');
        $this->buy(['rec' => 1])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->orders());

        $this->travelTo('2026-12-24 12:00:00');
        $this->buy(['rec' => 1])->assertSessionHasErrors(['tickets' => 'Sales for Recording have ended.'], null, 'tickets');
        $this->assertCount(1, $this->orders());
    }

    #[Test]
    public function a_sales_end_that_cannot_be_read_counts_as_empty()
    {
        $this->makeEvent([
            'start_date' => '2026-12-01',
            'ticket_types' => [['id' => 'guest', 'name' => 'Guest list', 'price' => 0, 'sales_end' => 'soon']],
        ]);

        $this->assertSoldUntil('2026-12-01 23:59:59');
    }

    #[Test]
    #[DataProvider('noDates')]
    public function an_event_without_a_date_keeps_selling(mixed $date)
    {
        Mail::fake();
        $this->makeEvent(['start_date' => $date]);

        $this->travelTo('2040-01-01');

        $this->assertSame('yes', $this->tag('on_sale'));
        $this->buy(['guest' => 1])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->orders());
    }

    public static function noDates(): array
    {
        return [
            'none' => [null],
            'empty' => [''],
            'text' => ['To be announced'],
            'an empty range' => [['start' => null, 'end' => null]],
        ];
    }

    #[Test]
    public function a_purchase_is_refused_once_the_event_is_over()
    {
        $this->fakeStripe();
        $this->makeEvent(['start_date' => '2026-12-01']);

        // The buyer had the form open since the day before.
        $this->travelTo('2026-12-02');

        $this->buy(['std' => 1])->assertRedirect('/events/gig')->assertSessionHasErrors(['tickets' => 'Sales for Standard have ended.'], null, 'tickets');
        $this->buy(['guest' => 1])->assertRedirect('/events/gig')->assertSessionHasErrors(['tickets' => 'Sales for Guest list have ended.'], null, 'tickets');

        $this->assertCount(0, $this->orders());
        Http::assertNothingSent();
    }

    #[Test]
    public function a_translated_page_stops_too_in_its_own_language()
    {
        config(['statamic.system.multisite' => true]);
        Site::setSites([
            'en' => ['name' => 'English', 'url' => 'http://localhost/', 'locale' => 'en_US'],
            'sv' => ['name' => 'Svenska', 'url' => 'http://localhost/sv/', 'locale' => 'sv_SE'],
        ]);
        Collection::make('events')->routes('/events/{slug}')->sites(['en', 'sv'])->save();
        $this->makeEvent(['start_date' => '2026-12-01']);
        Entry::find('gig')->makeLocalization('sv')->id('gig-sv')->slug('gig-sv')->data(['title' => 'Sommarspelning'])->save();

        $this->travelTo('2026-12-02');

        $this->buy(['guest' => 1], ['event' => 'gig-sv'])->assertSessionHasErrors(['tickets' => 'Försäljningen av Guest list har avslutats.'], null, 'tickets');
        $this->assertCount(0, $this->orders());
    }

    #[Test]
    public function a_checkout_started_in_time_gets_its_tickets_when_it_is_paid_after_the_event()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->makeEvent(['start_date' => '2026-12-01']);

        $this->travelTo('2026-12-01 23:55');
        $this->buy(['std' => 2])->assertStatus(303);

        $this->travelTo('2026-12-02 00:05');
        $this->webhook($this->sessionEvent('checkout.session.completed', $this->lastOrder()))->assertOk();

        $this->assertSame(Order::PAID, $this->lastOrder()->status());
        $this->assertCount(2, $this->lastOrder()->tickets());
    }

    #[Test]
    public function an_event_that_is_over_says_sales_have_ended_and_not_sold_out()
    {
        $this->makeEvent(['start_date' => '2026-12-01']);
        $this->travelTo('2026-12-02');

        $html = $this->renderTag('{{ tickets:form }}');
        $this->assertStringContainsString('<p class="kt-closed">Sales have ended</p>', $html);
        $this->assertStringNotContainsString('Sold out', $html);
        $this->assertStringNotContainsString('<form', $html);

        $this->assertSame('no', $this->tag('on_sale'));
        $this->assertSame('no', $this->tag('sold_out'));

        $pair = $this->renderTag('{{ tickets:form }}[{{ if on_sale }}on sale{{ elseif sold_out }}sold out{{ else }}ended{{ /if }}{{ types }} {{ id }}:{{ if sales_ended }}ended{{ /if }}{{ if on_sale }}on sale{{ /if }}{{ /types }}]{{ /tickets:form }}');
        $this->assertStringContainsString('[ended std:ended guest:ended]', $pair);
    }

    #[Test]
    public function an_event_that_sold_every_ticket_still_says_sold_out_afterwards()
    {
        $this->makeEvent([
            'start_date' => '2026-12-01',
            'ticket_types' => [['id' => 'std', 'name' => 'Standard', 'price' => 10, 'quantity' => 0]],
        ]);
        $this->travelTo('2026-12-02');

        $this->assertStringContainsString('<p class="kt-closed">Sold out</p>', $this->renderTag('{{ tickets:form }}'));
        $this->assertSame('yes', $this->tag('sold_out'));
        $this->assertSame('no', $this->tag('on_sale'));
    }

    #[Test]
    public function the_control_panel_calls_an_event_past_when_it_is_over_not_after_its_first_day()
    {
        $user = User::make()->email('super@example.com')->makeSuper();
        $user->save();
        $this->actingAs($user);

        $this->dateField(['mode' => 'range', 'time_enabled' => false]);
        $this->makeEvent(['start_date' => ['start' => '2026-12-01 00:00', 'end' => '2026-12-03 00:00']]);

        $this->travelTo('2026-12-03 12:00');
        $this->get(cp_route('karelia-tickets.index'))->assertInertia(fn ($page) => $page->where('events.0.past', false));
        $this->get(cp_route('karelia-tickets.check-in'))->assertInertia(fn ($page) => $page->has('events', 1));

        $this->travelTo('2026-12-04');
        $this->get(cp_route('karelia-tickets.index'))->assertInertia(fn ($page) => $page->where('events.0.past', true));
        $this->get(cp_route('karelia-tickets.check-in'))->assertInertia(fn ($page) => $page->has('events', 0));

        // Free tickets can still be added by hand.
        $this->postJson(cp_route('karelia-tickets.complimentary', 'gig'), ['type' => 'std', 'quantity' => 1, 'name' => 'Press Desk', 'email' => 'press@example.com', 'send' => false])->assertOk();
        $this->assertCount(1, $this->lastOrder()->tickets());
    }

    #[Test]
    public function a_list_of_events_does_not_look_up_the_date_field_of_each_one()
    {
        $this->makeEvent(['start_date' => '2020-01-01 19:30'], 'old');
        $this->makeEvent(['start_date' => '2037-12-01 19:30'], 'new');
        Blink::flush();

        $lookups = 0;
        Events::listen(EntryBlueprintFound::class, function () use (&$lookups) {
            $lookups++;
        });

        $report = app(Report::class);
        $past = $report->events()->mapWithKeys(fn ($event) => [$event->id() => $report->summary($event)['past']])->all();

        $this->assertSame(['new' => false, 'old' => true], $past);
        $this->assertSame(0, $lookups);
    }

    /** Buys in the last second, and tries again one second later. */
    private function assertSoldUntil(string $lastSecond): void
    {
        Mail::fake();

        $this->travelTo(Carbon::parse($lastSecond));
        $this->assertSame('yes', $this->tag('on_sale'), 'The tag stops too early.');
        $this->buy(['guest' => 1])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->orders(), 'The purchase was refused too early.');

        $this->travel(1)->seconds();
        $this->assertSame('no', $this->tag('on_sale'), 'The tag goes on after the event.');
        $this->buy(['guest' => 1])->assertSessionHasErrors(['tickets' => 'Sales for Guest list have ended.'], null, 'tickets');
        $this->assertCount(1, $this->orders(), 'A ticket was sold after the event.');
    }

    private function timezones(string $server, ?string $site = null): void
    {
        config(['app.timezone' => $server, 'statamic.system.display_timezone' => $site]);
        date_default_timezone_set($server);
        $this->beforeApplicationDestroyed(fn () => date_default_timezone_set('UTC'));
    }

    /** The date field in the site's blueprint, or none. */
    private function dateField(?array $config): void
    {
        if ($config !== null) {
            Events::listen(EntryBlueprintFound::class, fn ($found) => $found->blueprint->ensureField('start_date', ['type' => 'date'] + $config));
        }
    }

    private function typesOnSale(): string
    {
        return trim($this->renderTag('{{ tickets:types }}{{ if on_sale }}{{ id }} {{ /if }}{{ /tickets:types }}'));
    }

    private function tag(string $name): string
    {
        return $this->renderTag('{{ if {tickets:'.$name.'} }}yes{{ else }}no{{ /if }}');
    }

    /** Renders a template as an Antlers view, with the event as the page. */
    private function renderTag(string $template): string
    {
        $dir = storage_path('framework/testing/karelia-tickets-views');
        File::ensureDirectoryExists($dir);
        $name = 'sales'.md5($template);
        file_put_contents($dir.'/'.$name.'.antlers.html', $template);
        view()->addLocation($dir);

        return (string) view($name, ['id' => 'gig'])->render();
    }
}
