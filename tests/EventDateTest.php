<?php

namespace KareliaLabs\Tickets\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Mail;
use KareliaLabs\Tickets\Event;
use KareliaLabs\Tickets\Mail\TicketsMail;
use KareliaLabs\Tickets\Order;
use KareliaLabs\Tickets\OrderRepository;
use KareliaLabs\Tickets\Report;
use KareliaLabs\Tickets\Urls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Facades\Antlers;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;

/** Tickets say when an event is in the site's timezone, like the site's own pages. */
class EventDateTest extends TestCase
{
    /**
     * The date field, what the entry stores, the date on the ticket, the start in the calendar
     * file, and the timezones of the server and the site.
     */
    public static function dates(): array
    {
        $day = ['time_enabled' => false];
        $time = ['time_enabled' => true];
        $range = ['mode' => 'range'];
        $stockholm = 'Europe/Stockholm';
        $newYork = 'America/New_York';

        return [
            // The server counts in UTC and the site has its own timezone, as Statamic recommends.
            'an evening' => [$time, '2037-12-01 18:30', 'Tuesday 1 December 2037, 19:30', ':20371201T183000Z', 'UTC', $stockholm],
            'a summer evening' => [$time, '2037-07-01 17:30', 'Wednesday 1 July 2037, 19:30', ':20370701T173000Z', 'UTC', $stockholm],
            'an evening that is the next day in UTC' => [$time, '2037-12-02 00:30', 'Tuesday 1 December 2037, 19:30', ':20371202T003000Z', 'UTC', $newYork],
            'an evening that is midnight in UTC' => [$time, '2037-12-02 00:00', 'Tuesday 1 December 2037, 19:00', ':20371202T000000Z', 'UTC', $newYork],
            'a day' => [$day, '2037-11-30 23:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $stockholm],
            'a day in New York' => [$day, '2037-12-01 05:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $newYork],
            'a day picked in Chicago for a site in New York' => [$day, '2037-12-01 06:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $newYork],
            'several days' => [$day + $range, ['start' => '2037-11-30 23:00', 'end' => '2037-12-02 23:00'], 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $stockholm],
            'several days with times' => [$time + $range, ['start' => '2037-12-01 17:00', 'end' => '2037-12-03 15:00'], 'Tuesday 1 December 2037, 18:00', ':20371201T170000Z', 'UTC', $stockholm],

            // The server has the site's timezone.
            'an evening, server in Stockholm' => [$time, '2037-12-01 19:30', 'Tuesday 1 December 2037, 19:30', ':20371201T183000Z', $stockholm],
            'a day, server in Stockholm' => [$day, '2037-12-01 00:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', $stockholm],
            'a time left at midnight' => [$time, '2037-12-01 00:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', $stockholm],

            // The site has no timezone, so its pages count in UTC.
            'an evening, no timezone' => [$time, '2037-12-01 18:30', 'Tuesday 1 December 2037, 18:30', ':20371201T183000Z'],
            'a day picked in New York, no timezone' => [$day, '2037-12-01 05:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201'],
            'a day picked in Honolulu, no timezone' => [$day, '2037-12-01 10:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201'],
            'the day after picked in Stockholm, no timezone' => [$day, '2037-12-01 23:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201'],
            'the day after picked in Moscow, no timezone' => [$day, '2037-12-01 21:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201'],

            // A time in a field that has none, e.g. from before it was switched off.
            'a real time in a day field, no timezone' => [$day, '2037-12-01 19:30', 'Tuesday 1 December 2037, 19:30', ':20371201T193000Z'],
            'a club night in a day field' => [$day, '2037-12-01 21:00', 'Tuesday 1 December 2037, 22:00', ':20371201T210000Z', 'UTC', $stockholm],
            'a club night in a day field, server in Stockholm' => [$day, '2037-12-01 22:00', 'Tuesday 1 December 2037, 22:00', ':20371201T210000Z', $stockholm],
            'a morning in a day field, server in Stockholm' => [$day, '2037-12-01 10:00', 'Tuesday 1 December 2037, 10:00', ':20371201T090000Z', $stockholm],

            // Dates that mean what they say.
            'a day stored without a time' => [$day + ['format' => 'Y-m-d'], '2037-12-01', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $newYork],
            'a day in a field with a time' => [$time, '2037-12-01', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $newYork],
            'a day written as midnight in a field with a time' => [$time, '2037-12-01 00:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $stockholm],
            'an evening the blueprint does not have' => [null, '2037-12-01 19:30', 'Tuesday 1 December 2037, 19:30', ':20371201T183000Z', 'UTC', $stockholm],
            'a day the blueprint does not have' => [null, '2037-12-01 00:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $newYork],
            'a day in a text field' => [['type' => 'text'], '1 December 2037', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', $stockholm],

            // The field's own format.
            'day/month/year' => [$day + ['format' => 'd/m/Y'], '05/12/2037', 'Saturday 5 December 2037', ';VALUE=DATE:20371205', 'UTC', $newYork],
            'day/month/year with a time' => [$time + ['format' => 'd/m/Y H:i'], '25/12/2037 18:30', 'Friday 25 December 2037, 19:30', ':20371225T183000Z', 'UTC', $stockholm],
            'a timestamp' => [$time + ['format' => 'U'], gmmktime(18, 30, 0, 12, 1, 2037), 'Tuesday 1 December 2037, 19:30', ':20371201T183000Z', 'UTC', $stockholm],
        ];
    }

    #[Test]
    #[DataProvider('dates')]
    public function tickets_say_when_the_event_is(?array $field, string|int|array $stored, string $date, string $calendar, string $server = 'UTC', ?string $site = null)
    {
        $this->timezones($server, $site);
        $this->dateField($field);
        $this->makeEvent(['start_date' => $stored]);

        $this->assertTicketsSay($date, $calendar);
    }

    #[Test]
    #[DataProvider('entryDates')]
    public function a_dated_entry_has_the_date_of_the_entry(bool $time, string $stored, string $date, string $calendar, string $server, ?string $site = null)
    {
        $this->timezones($server, $site);
        $field = ['handle' => 'date', 'field' => ['type' => 'date', 'time_enabled' => $time]];
        Events::listen(EntryBlueprintFound::class, fn ($found) => $found->blueprint->setContents(['tabs' => ['main' => ['sections' => [['fields' => [$field]]]]]]));
        Collection::make('events')->routes('/events/{slug}')->dated(true)->save();
        $this->makeEvent(['start_date' => null])->date(Carbon::parse($stored))->save();

        $this->assertTicketsSay($date, $calendar);
    }

    public static function entryDates(): array
    {
        return [
            'a day' => [false, '2037-12-01 00:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'Europe/Stockholm'],
            'an evening' => [true, '2037-12-01 19:30', 'Tuesday 1 December 2037, 19:30', ':20371201T183000Z', 'Europe/Stockholm'],
            'a day, server in UTC' => [false, '2037-11-30 23:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', 'Europe/Stockholm'],
            'an evening, server in UTC' => [true, '2037-12-01 18:30', 'Tuesday 1 December 2037, 19:30', ':20371201T183000Z', 'UTC', 'Europe/Stockholm'],
            'a day among evenings, server in UTC' => [true, '2037-12-01 00:00', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201', 'UTC', 'Europe/Stockholm'],
        ];
    }

    #[Test]
    #[DataProvider('sites')]
    public function tickets_never_say_another_day_or_time_than_the_page(string $server, ?string $site)
    {
        $this->timezones($server, $site);
        // Without this, `format` on a page shows the server's timezone.
        config(['statamic.system.localize_dates_in_modifiers' => true]);
        Events::listen(EntryBlueprintFound::class, fn ($found) => $found->blueprint
            ->ensureField('day', ['type' => 'date'])
            ->ensureField('time', ['type' => 'date', 'time_enabled' => true]));
        $entry = $this->makeEvent();

        foreach (['day', 'time'] as $field) {
            config(['statamic.tickets.date_field' => $field]);

            // "2037-12-01 00:00" is the day it says, also where the page shows the evening before.
            for ($hour = $site ? 1 : 0; $hour < 24; $hour++) {
                $entry->set($field, sprintf('2037-12-01 %02d:00', $hour));
                $page = (string) Antlers::parse("{{ $field format='l j F Y, H:i' }}", $entry->toAugmentedArray());
                $ticket = (new Event($entry))->dateLabel();

                $this->assertStringStartsWith($ticket, $page, "$field $hour:00");
                $this->assertTrue($field === 'day' || $ticket === $page || str_ends_with($page, '00:00'), "$field $hour:00");
            }
        }
    }

    public static function sites(): array
    {
        return [
            'no timezone' => ['UTC', null],
            'server in Stockholm' => ['Europe/Stockholm', null],
            'site in Stockholm' => ['UTC', 'Europe/Stockholm'],
            'site in New York' => ['UTC', 'America/New_York'],
        ];
    }

    #[Test]
    public function tickets_sold_before_1_1_2_get_the_right_date_too()
    {
        Mail::fake();
        config(['statamic.system.multisite' => true]);
        Site::setSites([
            'en' => ['name' => 'English', 'url' => 'http://localhost/', 'locale' => 'en_US'],
            'sv' => ['name' => 'Svenska', 'url' => 'http://localhost/sv/', 'locale' => 'sv_SE'],
        ]);
        $order = $this->soldBefore112();
        app(OrderRepository::class)->save($order->set('site', 'sv'));

        $this->assertTicketPage($order, 'tisdag 1 december 2037, 19:00', ':20371202T000000Z');

        // Sent again by staff who read English.
        app()->setLocale('en');
        $this->actingAs($this->super())->postJson(cp_route('karelia-tickets.resend', $order->id()))->assertOk();
        $mail = Mail::sent(TicketsMail::class)->last();
        $mail->assertSeeInHtml('>tisdag 1 december 2037, 19:00</p>', false)->assertSeeInText('tisdag 1 december 2037, 19:00');
        $this->assertSame('sv', $mail->locale);

        // The order itself is only read.
        $this->assertSame('2037-12-02T00:00:00+00:00', $this->lastOrder()->get('event.date'));
        $this->assertSame('Wednesday 2 December 2037', $this->lastOrder()->get('event.date_label'));
    }

    #[Test]
    #[DataProvider('soldWithoutTimezone')]
    public function tickets_follow_when_the_site_gets_its_timezone(array $field, string $stored, string $sold, string $before, string $after, string $calendar)
    {
        Mail::fake();
        $this->dateField($field);
        $this->makeEvent(['start_date' => $stored]);
        $this->buy(['guest' => 1]);
        $order = $this->lastOrder();
        $this->assertSame($sold, $order->get('event.date'));
        $this->assertSame($before, $order->get('event.date_label'));

        $this->timezones('UTC', 'Europe/Stockholm');
        $this->assertTicketPage($order, $after, $calendar);

        // The same order as 1.1.1 saved it.
        $order->set('event.starts_at', null)->set('event.date', Carbon::parse($stored)->toIso8601String());
        app(OrderRepository::class)->save($order);
        $this->assertTicketPage($order, $after, $calendar);
    }

    public static function soldWithoutTimezone(): array
    {
        return [
            'a day' => [['time_enabled' => false], '2037-11-30 23:00', '2037-11-30T00:00:00+00:00', 'Monday 30 November 2037', 'Tuesday 1 December 2037', ';VALUE=DATE:20371201'],
            'an evening' => [['time_enabled' => true], '2037-12-01 18:30', '2037-12-01T18:30:00+00:00', 'Tuesday 1 December 2037, 18:30', 'Tuesday 1 December 2037, 19:30', ':20371201T183000Z'],
        ];
    }

    #[Test]
    public function an_event_that_moved_keeps_the_date_its_tickets_were_bought_for()
    {
        Mail::fake();
        $order = $this->soldBefore112();
        Entry::find('gig')->set('start_date', '2038-12-02 00:00')->save();

        $this->assertTicketPage($order, 'Wednesday 2 December 2037', ';VALUE=DATE:20371202');

        Entry::find('gig')->delete();
        $this->assertTicketPage($order, 'Wednesday 2 December 2037', ';VALUE=DATE:20371202');
    }

    #[Test]
    public function a_date_that_was_right_stays_as_it_was_written()
    {
        Mail::fake();
        $this->timezones('Europe/Stockholm');
        $this->makeEvent();
        $this->buy(['guest' => 1]);
        $order = $this->lastOrder();
        $this->assertSame('2037-12-01T19:30:00+01:00', $order->get('event.date'));

        $this->assertSame($order, Event::withLocalDate($order));
    }

    #[Test]
    public function the_control_panel_shows_the_sites_time()
    {
        Mail::fake();
        $this->timezones('UTC', 'Europe/Stockholm');
        $this->dateField(['time_enabled' => true]);
        $this->makeEvent(['start_date' => '2037-12-01 18:30']);
        $this->actingAs($this->super());

        $this->travelTo('2037-12-01 17:05');
        $this->buy(['guest' => 1]);
        $this->travelTo('2037-12-01 18:10');
        $code = ['code' => $this->lastOrder()->tickets()[0]['code'], 'event' => 'gig'];
        $this->postJson(cp_route('karelia-tickets.check-in.store'), $code)->assertJson(['result' => 'ok']);
        $this->postJson(cp_route('karelia-tickets.check-in.store'), $code)->assertJson(['result' => 'already', 'checked_in_at' => '19:10']);

        $this->get(cp_route('karelia-tickets.index'))->assertInertia(fn ($page) => $page->where('events.0.date_label', 'Tuesday 1 December 2037, 19:30'));
        $this->get(cp_route('karelia-tickets.show', 'gig'))->assertInertia(fn ($page) => $page
            ->where('orders.0.created', '2037-12-01 18:05')
            ->where('attendees.0.checked_in_at', '2037-12-01 19:10'));
        $this->assertStringContainsString('"2037-12-01 19:10","2037-12-01 18:05"', $this->get(cp_route('karelia-tickets.export', 'gig'))->streamedContent());
    }

    #[Test]
    public function each_blueprint_has_its_own_date_field()
    {
        $this->timezones('UTC');
        $blueprint = fn ($handle, $time) => Blueprint::make($handle)->setNamespace('collections.events')
            ->setContents(['fields' => [['handle' => 'start_date', 'field' => ['type' => 'date', 'time_enabled' => $time]]]]);
        $blueprints = collect(['concert' => $blueprint('concert', true), 'exhibition' => $blueprint('exhibition', false)]);
        Blueprint::partialMock()->shouldReceive('in')->andReturnUsing(fn ($namespace) => $namespace === 'collections/events' ? $blueprints : collect());

        $this->makeEvent(['start_date' => '2037-11-30 23:00'], 'a')->blueprint('exhibition')->save();
        $this->makeEvent(['start_date' => '2037-11-30 23:00'], 'b')->blueprint('concert')->save();
        $this->makeEvent(['start_date' => '2037-11-30 23:00', 'blueprint' => 'exhibition'], 'c');

        $labels = app(Report::class)->events()->mapWithKeys(fn ($event) => [$event->id() => $event->dateLabel()])->sortKeys()->all();

        $this->assertSame([
            'a' => 'Monday 30 November 2037',
            'b' => 'Monday 30 November 2037, 23:00',
            'c' => 'Monday 30 November 2037',
        ], $labels);
    }

    /** Buys a ticket and reads its date in every place the buyer gets it. */
    private function assertTicketsSay(string $date, string $calendar): void
    {
        Mail::fake();
        $this->buy(['guest' => 1])->assertSessionHasNoErrors();
        $order = $this->lastOrder();

        $this->assertSame($date, $order->get('event.date_label'));
        $this->assertTicketPage($order, $date, $calendar);

        $mail = Mail::sent(TicketsMail::class)->sole();
        $mail->assertSeeInHtml('>'.$date.'</p>', false)->assertSeeInText($date);
    }

    private function assertTicketPage(Order $order, string $date, string $calendar): void
    {
        $this->get(Urls::order($order))->assertOk()->assertSee('<p class="when">'.$date.'</p>', false);
        $this->get(Urls::calendar($order))->assertOk()->assertSee('DTSTART'.$calendar."\r\n", false);
    }

    /** 1 December at 19:00 in New York, on an order as 1.1.1 saved it: midnight in UTC, so a day without a time. */
    private function soldBefore112(): Order
    {
        $this->timezones('UTC', 'America/New_York');
        $this->dateField(['time_enabled' => true]);
        $this->makeEvent(['start_date' => '2037-12-02 00:00']);
        $this->buy(['guest' => 1]);

        return app(OrderRepository::class)->save($this->lastOrder()
            ->set('event.starts_at', null)
            ->set('event.date', '2037-12-02T00:00:00+00:00')
            ->set('event.date_label', 'Wednesday 2 December 2037'));
    }

    private function super()
    {
        $user = User::make()->email('super@example.com')->makeSuper();
        $user->save();

        return $user;
    }
}
