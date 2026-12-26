<?php

namespace KareliaLabs\Tickets;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Statamic\Contracts\Entries\Entry;
use Statamic\Facades\Blink;
use Statamic\Facades\Entry as Entries;
use Statamic\Fields\Field;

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

    /** The event's date in the site's timezone. A day without a time is midnight there. */
    public function date(): ?Carbon
    {
        return $this->starts()?->local->copy();
    }

    private function starts(): ?EventDate
    {
        // The settings are a file, so the field's name is read once.
        $handle = $this->dateField ??= Settings::dateField();
        $value = $this->entry->value($handle);
        $value = is_array($value) ? $value['start'] ?? null : $value;

        if ($value && $date = EventDate::read($value, $this->field($handle))) {
            return $date;
        }

        // Statamic keeps an entry's own date in UTC, also when the server is somewhere else.
        return $this->entry->hasDate()
            ? EventDate::read($this->entry->date()?->copy()->setTimezone(config('app.timezone')), $this->field('date'))
            : null;
    }

    /** The end of a date range. One that ends where it starts says no more than its start. */
    private function ends(EventDate $starts): ?EventDate
    {
        $value = $this->entry->value($this->dateField);
        $ends = is_array($value) && ! empty($value['end']) ? EventDate::read($value['end'], $this->field($this->dateField)) : null;

        return $ends?->start->gt($starts->start) ? $ends : null;
    }

    /** A field of the event's blueprint. A list can have hundreds of events, so each blueprint is asked once. */
    private function field(string $handle): ?Field
    {
        $entry = $this->entry->root();
        $collection = $entry->collection();
        // With several to choose from, an entry whose data does not name its blueprint counts by itself.
        $blueprint = $entry->get('blueprint') ?: ($collection->entryBlueprints()->count() > 1 ? $entry->id() : 'only');

        return Blink::once(
            "karelia-tickets-field-{$collection->handle()}-{$blueprint}-{$handle}",
            fn () => rescue(fn () => $entry->blueprint()->field($handle), null, false),
        );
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
        if (! $starts = $this->starts()) {
            return null;
        }

        $ends = $this->ends($starts);
        $last = ($ends ?? $starts)->start->copy();

        if (($ends ?? $starts)->isDay) {
            return $last->addDay();
        }

        return $ends && ! $last->isStartOfDay()
            ? $last
            : $last->copy()->addHours(6)->max($last->endOfDay());
    }

    /** Is the event over? One without a date never is. */
    public function isOver(): bool
    {
        $end = $this->endsAt();

        return $end !== null && ! $end->isFuture();
    }

    /**
     * The order with the event's date in the site's timezone. Orders from before 1.1.2 have it in the
     * server's, and a site can get its timezone after tickets are sold. An event that has moved keeps
     * the date its tickets were bought for.
     */
    public static function withLocalDate(Order $order, ?string $locale = null): Order
    {
        $bought = $order->get('event.starts_at') ?? $order->get('event.date');
        $event = $bought ? self::find($order->eventId()) : null;
        $date = $event?->date()?->toIso8601String();

        if (! $date || $date === $order->get('event.date')
            || ! rescue(fn () => $event->starts()->start->equalTo(Carbon::parse($bought)), false, false)) {
            return $order;
        }

        // A copy, so that showing an order never changes the one that is saved.
        return (clone $order)->set('event.date', $date)->set('event.date_label', $event->dateLabel($locale));
    }

    public function dateLabel(?string $locale = null): ?string
    {
        $date = $this->date();

        if (! $date) {
            return null;
        }

        $hasTime = $date->format('H:i') !== '00:00';

        return $date->locale($locale ?? app()->getLocale())->isoFormat($hasTime ? 'dddd D MMMM YYYY, HH:mm' : 'dddd D MMMM YYYY');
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
            'starts_at' => $this->starts()?->start->toIso8601String(),
            'url' => $this->url(),
        ];
    }
}
