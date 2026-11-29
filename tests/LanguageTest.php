<?php

namespace KareliaLabs\Tickets\Tests;

use Illuminate\Support\Facades\Mail;
use KareliaLabs\Tickets\Lang;
use KareliaLabs\Tickets\Mail\TicketsMail;
use KareliaLabs\Tickets\Urls;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

class LanguageTest extends TestCase
{
    /** Everything a buyer (or the door) can see. A new line here needs a translation in every language. */
    private const BUYER_FACING = [
        'resources/views/form.blade.php',
        'resources/views/order.blade.php',
        'resources/views/emails/tickets.blade.php',
        'resources/views/emails/tickets-text.blade.php',
        'src/Calendar.php',
        'src/Mail/TicketsMail.php',
        'src/Http/Controllers/CheckoutController.php',
        'src/TicketOffice.php',
        'src/Order.php',
        'src/Tags/TicketsTag.php',
        'src/Money.php',
        'src/Event.php',
    ];

    private function sourceKeys(): array
    {
        $keys = [];

        foreach (self::BUYER_FACING as $file) {
            $source = file_get_contents(__DIR__.'/../'.$file);

            // Buyer texts go through Lang, never through the site-wide translator.
            $this->assertDoesNotMatchRegularExpression("/(?<![\\w>:$])(__|trans_choice)\\(/", $source, "$file uses __() or trans_choice().");

            preg_match_all("/Lang::(?:get|choice)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/s", $source, $m);

            foreach ($m[1] as $key) {
                $keys[stripslashes($key)] = true;
            }
        }

        ksort($keys);

        return array_keys($keys);
    }

    private function placeholders(string $text): array
    {
        preg_match_all('/:([a-z_]+)/', $text, $m);
        $found = array_unique($m[1]);
        sort($found);

        return $found;
    }

    #[Test]
    public function every_language_has_every_line_with_the_same_placeholders()
    {
        $keys = $this->sourceKeys();
        $files = glob(__DIR__.'/../lang/*.json');

        $this->assertCount(8, $files);

        foreach ($files as $file) {
            $lang = basename($file, '.json');
            $lines = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $have = array_keys($lines);
            sort($have);

            $this->assertSame($keys, $have, "$lang.json does not have exactly the buyer-facing lines.");

            foreach ($lines as $key => $line) {
                $this->assertNotSame('', trim($line), "$lang: empty line for \"$key\"");
                $this->assertSame(substr_count($key, '|'), substr_count($line, '|'), "$lang: plural forms differ for \"$key\"");
                $this->assertSame($this->placeholders($key), $this->placeholders($line), "$lang: placeholders differ for \"$key\"");
            }
        }
    }

    private function swedishSite(): void
    {
        config(['statamic.system.multisite' => true]);
        Site::setSites([
            'en' => ['name' => 'English', 'url' => 'http://localhost/', 'locale' => 'en_US'],
            'sv' => ['name' => 'Svenska', 'url' => 'http://localhost/sv/', 'locale' => 'sv_SE'],
        ]);

        Collection::make('events')->routes('/events/{slug}')->sites(['en', 'sv'])->save();
        $this->makeEvent();
        Entry::find('gig')->makeLocalization('sv')->id('gig-sv')->slug('gig-sv')->data(['title' => 'Sommarspelning'])->save();
    }

    #[Test]
    public function the_ticket_lines_are_not_loaded_for_the_whole_site()
    {
        app()->setLocale('sv');

        // Karelia Tickets says "Hämta biljetter", but only through its own Lang.
        $this->assertSame('Get tickets', __('Get tickets'));
        $this->assertSame('Hämta biljetter', Lang::get('Get tickets'));

        // Statamic's own Swedish line for "Free" is untouched, and not used by Tickets.
        $this->assertNotSame('Gratis', __('Free'));
        $this->assertSame('Gratis', Lang::get('Free'));
    }

    #[Test]
    public function regional_and_norwegian_locales_find_their_language()
    {
        $nb = json_decode(file_get_contents(__DIR__.'/../lang/nb.json'), true);
        $this->assertNotSame('Get tickets', $nb['Get tickets']);

        // Statamic offers Swiss German (de_CH) for the Control Panel.
        app()->setLocale('de_CH');
        $this->assertSame('Willkommen!', Lang::get('Welcome!'));

        // Norway is often set up as "no" or "nn"; Karelia Tickets has Bokmål.
        foreach (['no', 'nn', 'nb_NO', 'no-NO'] as $locale) {
            app()->setLocale($locale);
            $this->assertSame($nb['Get tickets'], Lang::get('Get tickets'), $locale);
        }
    }

    #[Test]
    public function a_language_without_a_file_gets_english_with_english_plurals()
    {
        // Japanese has one plural form, so its rules would always pick "ticket".
        app()->setLocale('ja');
        $line = 'Only :left :name ticket is left.|Only :left :name tickets are left.';

        $this->assertSame('Get tickets', Lang::get('Get tickets'));
        $this->assertSame('Only 2 Standard tickets are left.', Lang::choice($line, 2, ['left' => 2, 'name' => 'Standard']));
        $this->assertSame('Only 1 Standard ticket is left.', Lang::choice($line, 1, ['left' => 1, 'name' => 'Standard']));
    }

    #[Test]
    public function door_answers_follow_the_language_chosen_for_the_control_panel()
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->fakeStripe();
        $this->makeEvent();
        $this->buy(['guest' => 1]);
        $code = $this->lastOrder()->tickets()[0]['code'];

        $staff = \Statamic\Facades\User::make()->email('door@example.com')->makeSuper();
        $staff->setPreference('locale', 'de');
        $staff->save();

        $first = $this->actingAs($staff)->postJson(cp_route('karelia-tickets.check-in.store'), ['code' => $code])->assertOk();
        $this->assertSame('Willkommen!', $first->json('message'));

        $again = $this->actingAs($staff)->postJson(cp_route('karelia-tickets.check-in.store'), ['code' => $code])->assertOk();
        $this->assertSame('Bereits eingecheckt.', $again->json('message'));
    }

    #[Test]
    public function a_refused_refund_follows_the_control_panel_language_and_the_confirmation_stays_english()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->makeEvent();

        $office = \Statamic\Facades\User::make()->email('office@example.com')->makeSuper();
        $office->setPreference('locale', 'de');
        $office->save();

        // An order still waiting for payment cannot be refunded.
        $this->buy(['std' => 1]);
        $order = $this->lastOrder();
        $this->actingAs($office)->postJson(cp_route('karelia-tickets.refund', $order->id()))
            ->assertStatus(422)
            ->assertJson(['message' => 'Nur bezahlte Bestellungen können erstattet werden.']);

        // A paid order is refunded, not cancelled.
        $this->webhook($this->sessionEvent('checkout.session.completed', $order))->assertOk();
        $order = $this->lastOrder();
        $this->actingAs($office)->postJson(cp_route('karelia-tickets.cancel', $order->id()))
            ->assertStatus(422)
            ->assertJson(['message' => 'Erstatten Sie bezahlte Bestellungen stattdessen, damit der Käufer sein Geld zurückbekommt.']);

        // The confirmation is in English, like the add-on's Control Panel pages.
        $this->actingAs($office)->postJson(cp_route('karelia-tickets.refund', $order->id()))
            ->assertOk()
            ->assertJson(['message' => 'Order #'.$order->number().' was refunded. Its tickets no longer work.']);
    }

    #[Test]
    public function the_email_stripe_triggers_is_in_swedish_too()
    {
        config(['mail.default' => 'array']);
        $this->fakeStripe();
        $this->swedishSite();

        $this->buy(['std' => 1], ['event' => 'gig-sv'])->assertStatus(303);
        $order = $this->lastOrder();

        // The payment is confirmed by Stripe's webhook: a request without the buyer's page.
        app()->setLocale('en');
        $this->webhook($this->sessionEvent('checkout.session.completed', $order))->assertOk();

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();

        $this->assertSame('Dina biljetter: Sommarspelning', $email->getSubject());
        $this->assertStringContainsString('Öppna dina biljetter', $email->getHtmlBody());
        $this->assertStringContainsString('Evenemanget är bifogat som kalenderfil.', $email->getHtmlBody());
        $this->assertStringContainsString('Dina biljetter', $email->getTextBody());

        $ics = collect($email->getAttachments())->first()->getBody();
        $this->assertStringContainsString('biljetter. Dina biljetter:', str_replace("\r\n ", '', $ics));
    }

    #[Test]
    public function the_swedish_event_page_shows_the_form_in_swedish()
    {
        $this->fakeStripe();
        $this->swedishSite();

        $views = storage_path('framework/testing/karelia-tickets-site');
        \Illuminate\Support\Facades\File::ensureDirectoryExists($views);
        file_put_contents($views.'/layout.antlers.html', '{{ template_content }}');
        file_put_contents($views.'/default.antlers.html', '<h1>{{ title }}</h1>{{ tickets:form }}');
        view()->addLocation($views);

        $this->get('/sv/events/gig-sv')->assertOk()
            ->assertSee('Sommarspelning')
            ->assertSee('Fortsätt till betalning')
            ->assertSee('Ditt namn')
            ->assertSee('name="event" value="gig-sv"', false);

        $this->get('/events/gig')->assertOk()->assertSee('Continue to payment');
    }

    #[Test]
    public function a_buyer_on_the_swedish_page_gets_everything_in_swedish()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->swedishSite();

        $this->buy(['guest' => 2], ['event' => 'gig-sv']);

        $order = $this->lastOrder();
        $this->assertSame('sv', $order->get('site'));
        $this->assertSame('tisdag 1 december 2026, 19:30', $order->get('event.date_label'));

        app()->setLocale('en');
        $this->get(Urls::order($order))->assertOk()
            ->assertSee('Dina biljetter')
            ->assertSee('Klart! Här är dina 2 biljetter.')
            ->assertSee('lang="sv"', false);

        Mail::assertSent(TicketsMail::class, fn (TicketsMail $mail) => $mail->locale === 'sv');
    }

    #[Test]
    public function an_error_on_the_swedish_page_comes_back_in_swedish()
    {
        $this->fakeStripe();
        $this->swedishSite();

        $this->buy(['std' => 0, 'guest' => 0], ['event' => 'gig-sv']);

        $errors = session('errors')->getBag('tickets')->all();
        $this->assertContains('Välj minst en biljett.', $errors);
    }

    #[Test]
    public function the_english_page_stays_in_english()
    {
        Mail::fake();
        $this->fakeStripe();
        $this->swedishSite();

        $this->buy(['guest' => 1]);

        $order = $this->lastOrder();
        $this->assertSame('en', $order->get('site'));
        $this->get(Urls::order($order))->assertOk()->assertSee('Your tickets');
        Mail::assertSent(TicketsMail::class, fn (TicketsMail $mail) => $mail->locale === 'en');
    }

    #[Test]
    public function the_site_can_change_any_line_in_its_own_lang_file()
    {
        $file = lang_path('sv.json');
        $before = is_file($file) ? file_get_contents($file) : null;
        \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, json_encode(['Your tickets' => 'Era biljetter']));
        Lang::flush();

        try {
            app()->setLocale('sv');
            $this->assertSame('Era biljetter', Lang::get('Your tickets'));
            // Lines the site leaves out still come from Karelia Tickets.
            $this->assertSame('Biljett 2 av 3', Lang::get('Ticket :n of :count', ['n' => 2, 'count' => 3]));
        } finally {
            $before === null ? unlink($file) : file_put_contents($file, $before);
            Lang::flush();
        }
    }

    #[Test]
    public function the_control_panel_keeps_statamics_own_words()
    {
        // Statamic's Swedish file says "Fri" for "Free" (not a price). Karelia Tickets
        // must neither change that for the site, nor show it on the ticket form.
        app('translator')->addLines(['*.Free' => 'Fri'], 'sv');
        app()->setLocale('sv');

        $this->assertSame('Fri', __('Free'));
        $this->assertSame('Gratis', Lang::get('Free'));
        $this->assertSame('Bara 2 biljetter kvar av Standard.', Lang::choice('Only :left :name ticket is left.|Only :left :name tickets are left.', 2, ['left' => 2, 'name' => 'Standard']));
        $this->assertSame('Bara 1 biljett kvar av Standard.', Lang::choice('Only :left :name ticket is left.|Only :left :name tickets are left.', 1, ['left' => 1, 'name' => 'Standard']));
    }
}
