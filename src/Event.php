<?php

namespace KareliaLabs\Tickets;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use Statamic\Statamic;

/**
 * An entry that sells tickets, with its ticket types and how many are left.
 */
final class Event
{
    private ?string $dateField = null;

    public function __construct(public Entry $entry) {}

    public static function find(?string $id): ?self
    {
        $entry = $id ? Entries::find($id) : null;

        return $entry && in_array($entry->collectionHandle(), Settings::collections(), true) ? new self($entry) : null;
    }

    /**
     * The original entry's id. On a multi-site, every translation of an event
     * sells from the same tickets, so orders and capacity use this id.
     */
    public function id(): string
    {
        return (string) $this->entry->root()->id();
    }

    /** The entry's own id, e.g. the translation the buyer is on. The ticket form posts this. */
    public function entryId(): string
    {
        return (string) $this->entry->id();
    }

    /** The original entry and all its translations. Orders from before 1.0.1 may name a translation. */
    public function ids(): array
    {
        $root = $this->entry->root();

        return collect([(string) $root->id()])
            ->merge($root->descendants()->map(fn ($entry) => (string) $entry->id())->values())
            ->unique()
            ->values()
            ->all();
    }

    /** The event as its original entry, e.g. for the Control Panel. */
    public function original(): self
    {
        return new self($this->entry->root());
    }

    public function title(): string
    {
        return (string) $this->entry->value('title');
    }

    public function selling(): bool
    {
        return (bool) $this->entry->value('tickets_enabled') && $this->entry->published() && $this->types() !== [];
    }

    /** The event's date as the entry stores it. The settings are a file, so the field's name is read once. */
    private function storedDate(): mixed
    {
        return $this->entry->value($this->dateField ??= Settings::dateField());
    }

    public function date(): ?Carbon
    {
        $value = $this->storedDate();

        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
            }
        }

        if (is_array($value) && isset($value['start'])) {
            try {
                return Carbon::parse($value['start']);
            } catch (\Throwable) {
            }
        }

        return $this->entry->hasDate() ? $this->entry->date() : null;
    }

    /** The end of a date range, or the event's only date. A range that ends where it starts says no more than its start. */
    private function lastDate(): ?Carbon
    {
        $start = $this->date();
        $value = $this->storedDate();
        $end = is_array($value) && ! empty($value['end']) ? rescue(fn () => Carbon::parse($value['end']), null, false) : null;

        return $start && $end?->gt($start) ? $end : $start;
    }

    /**
     * When the event is over, or null when it has no date.
     *
     * A range is over at its end, and a day without a time counts in full. A
     * start time alone does not say when the event ends: the rest of that day
     * counts, and at least six hours, so a club night is not cut off at midnight.
     */
    public function endsAt(): ?Carbon
    {
        $last = $this->lastDate();

        if (! $last) {
            return null;
        }

        $isRange = $last->gt($this->date());
        $value = $this->storedDate();
        $date = $last->copy()->setTimezone(config('app.timezone'));
        $zone = Statamic::displayTimezone();

        if ($this->isDay(is_array($value) ? $value[$isRange ? 'end' : 'start'] ?? null : $value)) {
            // "2026-12-01" is that day where the site is. The Control Panel saves midnight
            // where the editor is, e.g. "2026-11-30 23:00" on a server in UTC.
            return ($date->isStartOfDay() ? $date->shiftTimezone($zone) : $date->setTimezone($zone))->addDay();
        }

        $date->setTimezone($zone);

        return $isRange && ! $date->isStartOfDay()
            ? $date
            : $date->copy()->addHours(6)->max($date->endOfDay());
    }

    /** Is the stored date a day without a time? With nothing stored, the event has the entry's date. */
    private function isDay(mixed $stored): bool
    {
        $field = $this->entry->blueprint()->field($stored ? $this->dateField : 'date');

        return ($field?->type() === 'date' && ! $field->get('time_enabled'))
            || (is_string($stored) && strlen($stored) === 10);
    }

    /** Is the event over? One without a date never is. */
    public function isOver(): bool
    {
        $last = $this->lastDate();

        if (! $last || $last->isFuture()) {
            return false;
        }

        // Long gone. endsAt() looks up the date field, which is too slow for a list of hundreds of events.
        return $last->copy()->addDays(3)->isPast() || ! $this->endsAt()->isFuture();
    }

    public function dateLabel(): ?string
    {
        $date = $this->date();

        if (! $date) {
            return null;
        }

        $hasTime = $date->format('H:i') !== '00:00';

        return $date->locale(app()->getLocale())->isoFormat($hasTime ? 'dddd D MMMM YYYY, HH:mm' : 'dddd D MMMM YYYY');
    }

    public function note(): ?string
    {
        $note = trim((string) $this->entry->value('tickets_note'));

        return $note !== '' ? $note : Settings::ticketNote();
    }

    public function url(): ?string
    {
        return $this->entry->absoluteUrl();
    }

    /**
     * @return array<string, array{id: string, name: string, price: int, quantity: ?int, sales_end: ?Carbon, max_per_order: int, description: ?string}>
     */
    public function types(): array
    {
        $rows = $this->entry->value('ticket_types');
        $currency = Settings::currency();
        $types = [];

        foreach (is_iterable($rows) ? $rows : [] as $i => $row) {
            $row = is_array($row) ? $row : (method_exists($row, 'toArray') ? $row->toArray() : (array) $row);
            $name = trim((string) ($row['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $id = (string) ($row['id'] ?? '') ?: Str::slug($name).'-'.$i;
            $end = $row['sales_end'] ?? null;

            $types[$id] = [
                'id' => $id,
                'name' => $name,
                'price' => Money::toMinor($row['price'] ?? 0, $currency),
                'quantity' => is_numeric($row['quantity'] ?? null) ? (int) $row['quantity'] : null,
                'sales_end' => $end ? rescue(fn () => Carbon::parse(is_array($end) ? ($end['date'] ?? null).' '.($end['time'] ?? '') : (string) $end), null, false) : null,
                'max_per_order' => max(1, (int) ($row['max_per_order'] ?? 10) ?: 10),
                'description' => ($row['description'] ?? null) ?: null,
            ];
        }

        return $types;
    }

    public function type(string $id): ?array
    {
        return $this->types()[$id] ?? null;
    }

    /**
     * Tickets taken per type: paid, plus pending orders that still hold theirs.
     *
     * @param  string|array<int, string>|null  $except  orders that do not count
     */
    public function taken(string|array|null $except = null): array
    {
        $taken = [];
        $except = (array) $except;

        foreach (app(OrderRepository::class)->forEvent($this->ids()) as $order) {
            if (in_array($order->id(), $except, true) || ! $order->holdsTickets()) {
                continue;
            }

            foreach ($order->quantities() as $type => $quantity) {
                $taken[$type] = ($taken[$type] ?? 0) + $quantity;
            }
        }

        return $taken;
    }

    /** How many of a type can still be bought, or null for no limit. */
    public function left(string $typeId, string|array|null $except = null): ?int
    {
        $type = $this->type($typeId);

        if (! $type || $type['quantity'] === null) {
            return $type ? null : 0;
        }

        return max(0, $type['quantity'] - ($this->taken($except)[$typeId] ?? 0));
    }

    /** A type's own "Sales end" decides. Without one it is sold until the event is over. */
    public function onSale(array $type): bool
    {
        return $type['sales_end'] ? $type['sales_end']->isFuture() : ! $this->isOver();
    }

    /** Can any ticket be bought right now? */
    public function anyOnSale(): bool
    {
        foreach ($this->types() as $id => $type) {
            if ($this->onSale($type) && $this->left($id) !== 0) {
                return true;
            }
        }

        return false;
    }

    /** Is nothing left? Tickets left when the event is over are not sold out: their sales have ended. */
    public function soldOut(): bool
    {
        foreach ($this->types() as $id => $type) {
            if ((! $type['sales_end'] || $type['sales_end']->isFuture()) && $this->left($id) !== 0) {
                return false;
            }
        }

        return true;
    }

    public function summary(): array
    {
        return [
            'id' => $this->id(),
            'title' => $this->title(),
            'date' => $this->date()?->toIso8601String(),
            'url' => $this->url(),
        ];
    }
}
