<?php

namespace KareliaLabs\Tickets;

/**
 * Texts buyers and the door see (the ticket form, the ticket page, the email,
 * the calendar file and check-in answers), in the current language.
 *
 * They are looked up in Karelia Tickets' own lang/<locale>.json only, with the
 * site's own lang/<locale>.json first, so a site can change any line. Laravel's
 * __() would also use Statamic's Control Panel translations, where for example
 * "Free" means something else; and loading these files globally would change
 * those Control Panel texts for the whole site.
 *
 * A locale with a region reads its language's file (de_CH reads de.json), and
 * Norwegian set up as no or nn reads Bokmål. A line no file has stays in English,
 * with English plural rules.
 */
final class Lang
{
    /** @var array<string, array<string, array<string, string>>> source => locale => lines */
    private static array $lines = [];

    public static function get(string $key, array $replace = []): string
    {
        return self::replace(self::line($key)[0], $replace);
    }

    /** A line with forms for one and many ("1 ticket|:count tickets"), chosen by the rules of the language it is in. */
    public static function choice(string $key, int|float $count, array $replace = []): string
    {
        [$line, $locale] = self::line($key);
        $line = app('translator')->getSelector()->choose($line, $count, $locale);

        return self::replace($line, array_merge(['count' => $count], $replace));
    }

    /** Forget the lines read so far, e.g. after a lang file changed. */
    public static function flush(): void
    {
        self::$lines = [];
    }

    /** @return array{0: string, 1: string} the line and the locale it was found for */
    private static function line(string $key): array
    {
        foreach (self::locales(app()->getLocale()) as $locale) {
            $line = self::lines('site', $locale)[$key] ?? self::lines('addon', $locale)[$key] ?? null;

            if ($line !== null) {
                return [$line, $locale];
            }
        }

        return [$key, 'en'];
    }

    /** de_CH: de_CH, then de. no-NO: no-NO, no, then nb. */
    private static function locales(string $locale): array
    {
        $language = strtolower(preg_split('/[_-]/', $locale)[0]);
        $close = ['no' => 'nb', 'nn' => 'nb'][$language] ?? null;

        return array_values(array_unique(array_filter([$locale, $language, $close])));
    }

    private static function lines(string $source, string $locale): array
    {
        return self::$lines[$source][$locale] ??= self::read($source === 'site'
            ? lang_path($locale.'.json')
            : __DIR__.'/../lang/'.$locale.'.json');
    }

    private static function read(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $lines = json_decode((string) file_get_contents($path), true);

        return is_array($lines) ? array_filter($lines, 'is_string') : [];
    }

    private static function replace(string $line, array $replace): string
    {
        $pairs = [];

        foreach ($replace as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        // strtr tries the longest names first, so :name is never read as :n.
        return $pairs ? strtr($line, $pairs) : $line;
    }
}
