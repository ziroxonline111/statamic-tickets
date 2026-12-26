<?php

namespace KareliaLabs\Tickets;

use Illuminate\Support\Carbon;
use Statamic\Fields\Field;
use Statamic\Statamic;
use Statamic\Support\DateFormat;

/**
 * The start or the end of an event.
 *
 * Statamic keeps dates in the server's timezone and shows them in the site's, and so do
 * tickets. A day without a time is kept as a moment too, midnight where the editor is:
 * 1 December picked in Stockholm is "2026-11-30 23:00" on a server in UTC.
 */
final class EventDate
{
    /**
     * @param  Carbon  $start  the moment it begins
     * @param  Carbon  $local  what people read, in the site's timezone: midnight when there is no time to show
     * @param  bool  $isDay  a day without a time, which counts in full
     */
    private function __construct(
        public readonly Carbon $start,
        public readonly Carbon $local,
        public readonly bool $isDay,
    ) {}

    /** The date an entry has in this field, or null when there is none that can be read. */
    public static function read(mixed $value, ?Field $field): ?self
    {
        $field = $field?->type() === 'date' ? $field : null;
        $site = Statamic::displayTimezone();

        // Anything but a date field means what it says, e.g. "2026-12-01 19:30" in a text field.
        $date = self::parse($value, $field?->get('format'), $field ? config('app.timezone') : $site);

        if (! $date) {
            return null;
        }

        $local = $date->copy()->setTimezone($site);

        if (self::hasTime($value, $date, $field)) {
            // Nobody chose midnight on the server when it is early morning where the site is: it comes
            // from a date written without a time, e.g. in the file name "2026-12-01.gig.md".
            $isMidnight = $date->isStartOfDay() && $local->hour < 6;

            return new self($local, $isMidnight ? $local->copy()->startOfDay() : $local, false);
        }

        // "2026-12-01", or midnight on the server: that day where the site is.
        if ($date->isStartOfDay()) {
            $day = $date->copy()->shiftTimezone($site);

            return new self($day, $day, true);
        }

        // Midnight where the editor is can be hours from the site's, most often because the site has
        // no timezone and counts in UTC: that is 21:00 for Moscow and 10:00 for Honolulu. Other times
        // are real, e.g. "19:30" written by hand. The day stays the site's and is not moved to the
        // editor's: its pages say that one too, and an editor may have picked it to get them right.
        $isMidnight = $site === 'UTC' ? $local->hour >= 21 || $local->hour < 11 : $local->hour < 9;

        return new self($local, $isMidnight ? $local->copy()->startOfDay() : $local, true);
    }

    private static function parse(mixed $value, ?string $format, string $timezone): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        // In the field's own format first: without it, "05/12/2026" is read as 12 May.
        if ($format && (is_string($value) || is_int($value))
            && $date = rescue(fn () => Carbon::createFromFormat('!'.$format, (string) $value, $timezone), null, false)) {
            return $date;
        }

        return is_string($value) && $value !== '' ? rescue(fn () => Carbon::parse($value, $timezone), null, false) : null;
    }

    private static function hasTime(mixed $value, Carbon $date, ?Field $field): bool
    {
        if (is_string($value) && strlen($value) === 10) {
            return false;
        }

        return $field
            ? $field->get('time_enabled') && (! $field->get('format') || DateFormat::containsTime($field->get('format')))
            : ! $date->isStartOfDay();
    }
}
