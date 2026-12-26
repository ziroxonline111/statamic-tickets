# Changelog

## 1.1.2 (2026-12-26)

Fixes:

- **Tickets show dates in your site's timezone.** The ticket page, the email, `{{ date }}` in the ticket form and the Control Panel showed the event's date in the server's timezone instead. With a server in UTC and `display_timezone` set to Stockholm, an event at 19:30 said 18:30, and 1 December in a date field without a time said "30 November, 23:00". Now they show the site's time, and a day has no time, also in the calendar file. The times of orders and check-ins in the Control Panel and the attendee list follow too.
- An event in a dated collection without a date field of its own showed the entry date in UTC, also on a server in another timezone.
- Tickets already sold show the right date too, on their page and when you send them again. An event that has moved since keeps the date its tickets were bought for.
- A date field with its own format, such as `d/m/Y`, is read in that format. Before, 5 December (`05/12/2026`) was read as 12 May, and sales stopped after that day. Tickets already sold keep that date.

When upgrading: a site without a timezone counts in UTC, on its pages as well as on the tickets. If yours show the day before, or a time that is hours off, set `display_timezone` in `config/statamic/system.php` and turn on `localize_dates_in_modifiers` below it. That also corrects the tickets already sold. If you picked another day or time to get your pages right, change it back at the same time.

A date in a field that is not a date field, such as a text field or one your blueprint does not have, is now read in your site's timezone too. The ticket says the same as before, but the calendar file and the time sales stop can move by the hours between your site and the server.

## 1.1.1 (2026-12-26)

Fixes:

- **Sales stop when the event is over.** A ticket type with an empty "Sales end" was sold for as long as the event was published, also after the event. Now its sales stop by themselves: at the end of the day for an event with only a date, at the end of a date range, and for an event with a start time at the end of that day, or six hours after the start if that is later, so a club night is not cut off at midnight. Purchases are refused, `{{ tickets:on_sale }}` is false and the ticket form says "Sales have ended". A filled-in "Sales end" works as before, and an event without a date keeps selling.
- An event over several days is past in the Control Panel when it is over. Before, it was called past after its first day, and was missing from the check-in page and the dashboard widget on the other days.

When upgrading: ticket types you sell after the event, such as a recording, need a later "Sales end". The date that counts is the one on your tickets. In a dated collection where the events have no date field of their own, that is the entry date. If you published the views (`statamic-tickets-views`), copy the two new lines with "Sales have ended" in `form.blade.php` into yours. Without them your form stays on the page after the event, with nothing to choose.

## 1.1.0 (2026-11-29)

New:

- **The buyer's language.** The ticket form, the ticket page, the email and the calendar file come in the language of the event page. Swedish, German, French, Dutch, Spanish, Danish, Norwegian (Bokmål) and Finnish are included, and a site's own `lang/<locale>.json` can change any line. A language with a region, such as Swiss German, gets its language, and Norwegian set up as `no` or `nn` gets Bokmål. These texts are Karelia Tickets' own: they no longer pick up Statamic's Control Panel translations, and they never change the Control Panel's. Check-in answers, and the messages when a refund or cancellation is not allowed, follow the language chosen for the Control Panel. The order keeps the site the event page was on; before, it always got the default site, so pages and emails were in the default site's language.
- **Fast at any size.** An index next to the orders finds a ticket code, a payment or an event's orders without reading every order. Measured with 20,000 orders: a check-in took 3.7 s and now takes 7 ms, and confirming a payment took 7.6 s and now takes 35 ms. After updating, the index builds itself a piece at a time after responses, and answers stay right while it does; `php please tickets:index` builds it in one go on big sites.
- **Starting again.** A buyer who goes back from Stripe in the same browser (the back button, another quantity) replaces their own unpaid hold, instead of finding the tickets taken by themselves. The earlier Stripe Checkout is closed first, so it cannot be paid as well; if it was paid just before, it is kept. The old hold is only replaced when the new choice fits. The same email in another browser, holds of other buyers, bank payments on their way and paid orders are never touched. To know the browser, an order keeps a hash of the browser session while it waits for payment, and drops it once it is paid, cancelled or expired.
- **Check-in with the camera.** A code scanned while the previous check-in is still being sent is read on the next frame.
- **Ticket form contrast.** All text uses the site's own text colour, and colour is only used for borders and tints. Checked with axe (WCAG 2.1 AA) on the test site in light and dark mode, also with an error showing. Before, "Only 3 left" and the error text had fixed colours that failed that check. `--kt-flag` and `--kt-error` set those colours if you want them.

Fixes:

- Works on Statamic 6.20 to 6.29, as the requirements say. The settings page needed Statamic 6.30, so on earlier versions of Statamic 6 the site stopped with an error once the addon was installed.
- On a multi-site, every translation of an event now sells from the same tickets. Before, each language counted its own sales, so an event could be sold out once per site. The Control Panel lists a translated event once with all its orders, and a ticket bought on a translated page checks in at the event. Orders from 1.0.0 are counted too.
- On a site in another language than English, the ticket form could show Statamic's Control Panel words: on a Swedish site, a free ticket was priced "Fri" (as in a free field) instead of "Gratis".
- A name with broken characters (invalid UTF-8) no longer loses the order. Before, the order file was saved empty: the buyer got an error page, and a paid order got no tickets.
- The support address is support@karelialabs.com.

Nothing to do when upgrading. On a big site, `php please tickets:index` builds the new index in one go. If your site's language is one of the eight above, buyers now see the ticket form, page and email in that language instead of English; a line in your `lang/<locale>.json` keeps any text the way you want it. If you published the views (`statamic-tickets-views`), they keep the old English texts and colours: publish them again, or copy the changes into yours.

## 1.0.0 (2026-10-20)

First release.

- Ticket types per event with price, quantity, sales end and most per order, in a Tickets tab added to your events collection.
- `{{ tickets:form }}`: a ready-made ticket form, or your own markup with the tag pair.
- Payment with Stripe Checkout, straight to your own Stripe account. Signed webhooks, bank payments that arrive later, and closing abandoned sessions.
- Tickets held during checkout so nothing is sold twice.
- QR tickets on a printable page, emailed with the codes and a calendar file.
- Check-in on a phone with the camera or by code, with its own permission for door staff.
- Control Panel: sales per event and type, orders, attendee CSV, refunds through Stripe, free tickets, dashboard widget.
