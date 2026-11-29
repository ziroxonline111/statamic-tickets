<?php

namespace KareliaLabs\Tickets;

use Statamic\Facades\Site;

/**
 * The buyer's language: the one of the site the event page was on. The ticket
 * form posts to /!/statamic-tickets/..., which always belongs to the default
 * site, so the language comes from the event's own entry, and is kept on the
 * order for the ticket page and the email (which Stripe's webhook may send).
 */
final class Language
{
    public static function of(?string $site): ?string
    {
        return $site ? Site::get($site)?->lang() : null;
    }

    /** Switches this request to the site's language. Without a site, nothing changes. */
    public static function use(?string $site): void
    {
        if ($lang = self::of($site)) {
            app()->setLocale($lang);
        }
    }
}
