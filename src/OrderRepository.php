<?php

namespace KareliaLabs\Tickets;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Orders as JSON files in storage/statamic/karelia-tickets/orders. Writes are
 * atomic (write to a temporary file, then rename), and order numbers come from
 * a counter that is only changed under a lock.
 *
 * A small index next to the orders finds a ticket code, a Stripe session or
 * payment, an event's orders and the orders paid on a day without reading
 * every order: one tiny file per key in storage/.../index. It only ever grows.
 * Before it, every purchase and check-in read all orders, which took seconds
 * once a site had sold a few thousand.
 *
 * After updating from 1.0 the index does not exist yet. Until it is complete,
 * lookups read the orders as before (so answers are always right), and it is
 * built a piece at a time after responses have been sent. On big sites,
 * `php please tickets:index` builds it in one go.
 */
class OrderRepository
{
    public const INDEX_VERSION = '1';

    /** Every order, when they have been read. */
    private ?array $memory = null;

    /** Orders read one by one. */
    private array $cache = [];

    /** Whether the index is complete; null until checked in this request. */
    private ?bool $complete = null;

    private bool $buildQueued = false;

    public function directory(): string
    {
        return rtrim((string) config('statamic.tickets.path', storage_path('statamic/karelia-tickets')), '/\\');
    }

    /** @return Collection<int, Order> newest first */
    public function all(): Collection
    {
        if ($this->memory === null) {
            $this->memory = [];

            foreach (File::glob($this->directory().'/orders/*.json') ?: [] as $file) {
                if ($order = $this->read($file)) {
                    $this->memory[$order->id()] = $order;
                }
            }
        }

        return $this->newestFirst(collect($this->memory));
    }

    public function find(string $id): ?Order
    {
        if (! preg_match('/^ord_[a-z0-9]{26}$/', $id)) {
            return null;
        }

        if ($this->memory !== null) {
            return $this->memory[$id] ?? null;
        }

        if (! array_key_exists($id, $this->cache)) {
            $this->cache[$id] = $this->read($this->directory().'/orders/'.$id.'.json');
        }

        return $this->cache[$id];
    }

    public function findByStripeSession(string $session): ?Order
    {
        $order = $this->indexComplete()
            ? $this->findIndexed('sessions', $session)
            : $this->all()->first(fn (Order $o) => $o->get('stripe.session') === $session);

        return $order && $order->get('stripe.session') === $session ? $order : null;
    }

    public function findByPaymentIntent(string $intent): ?Order
    {
        $order = $this->indexComplete()
            ? $this->findIndexed('intents', $intent)
            : $this->all()->first(fn (Order $o) => $o->paymentIntent() === $intent);

        return $order && $order->paymentIntent() === $intent ? $order : null;
    }

    /**
     * @param  string|array<int, string>  $eventIds  an event's id, or all its ids (Event::ids)
     * @return Collection<int, Order> newest first
     */
    public function forEvent(string|array $eventIds): Collection
    {
        $eventIds = array_map('strval', (array) $eventIds);

        $orders = $this->indexComplete()
            ? collect($this->indexedIds('events', $eventIds))->map(fn (string $id) => $this->find($id))
            : $this->all();

        return $this->newestFirst($orders->filter(fn (?Order $o) => $o && in_array($o->eventId(), $eventIds, true)));
    }

    /** Whether any order was ever placed for the event. */
    public function hasOrdersFor(string|array $eventIds): bool
    {
        $eventIds = array_map('strval', (array) $eventIds);

        return $this->indexComplete()
            ? $this->indexedIds('events', $eventIds) !== []
            : $this->all()->contains(fn (Order $o) => in_array($o->eventId(), $eventIds, true));
    }

    /** @return Collection<int, Order> orders paid since the given moment, newest first */
    public function paidSince(Carbon $since): Collection
    {
        $days = [];

        for ($day = $since->copy()->startOfDay(); $day->lte(now()->endOfDay()); $day->addDay()) {
            $days[] = $day->format('Y-m-d');
        }

        $orders = $this->indexComplete()
            ? collect($this->indexedIds('paid', $days))->map(fn (string $id) => $this->find($id))
            : $this->all();

        return $this->newestFirst($orders->filter(
            fn (?Order $o) => $o && $o->isPaid() && $o->get('paid_at') && Carbon::parse($o->get('paid_at'))->gte($since)
        ));
    }

    /** @return array{0: Order, 1: array}|null */
    public function findTicket(string $code): ?array
    {
        $code = Str::upper(trim($code));

        if (! $this->indexComplete()) {
            foreach ($this->all() as $order) {
                if ($ticket = $order->ticket($code)) {
                    return [$order, $ticket];
                }
            }

            return null;
        }

        $order = $this->findIndexed('codes', $code);
        $ticket = $order?->ticket($code);

        return $ticket ? [$order, $ticket] : null;
    }

    public function codeExists(string $code): bool
    {
        return $this->indexComplete()
            ? is_file($this->indexPath('codes', Str::upper($code)))
            : $this->findTicket($code) !== null;
    }

    public function save(Order $order): Order
    {
        $directory = $this->directory().'/orders';
        File::ensureDirectoryExists($directory);

        if (! $order->get('number')) {
            $order->set('number', $this->nextNumber());
        }

        // The browser session hash only tells a buyer's own hold apart while it waits for payment.
        if (! $order->isPending()) {
            unset($order->data['holder']);
        }

        $path = $directory.'/'.$order->id().'.json';
        $temp = $path.'.'.Str::random(6).'.tmp';
        // Broken characters become U+FFFD rather than an empty file, and a
        // failed encode stops here instead of overwriting the order.
        File::put($temp, json_encode($order->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));

        // The index first, then the order. If the process stops in between, the
        // index points at an order that is not there (or not yet changed), which
        // lookups simply do not find; never an order the index cannot see.
        $this->index($order);
        rename($temp, $path);

        $this->cache[$order->id()] = $order;

        if ($this->memory !== null) {
            $this->memory[$order->id()] = $order;
        }

        return $order;
    }

    /** Forget what was read, e.g. after another process may have written. */
    public function flush(): void
    {
        $this->memory = null;
        $this->cache = [];
        $this->complete = null;
    }

    /**
     * Goes through every order on disk again and completes the index, in one go.
     * In place: what is already indexed stays, so orders saved meanwhile keep
     * their entries. Returns how many orders there are.
     *
     * @throws \RuntimeException when another process is building the index right now
     */
    public function rebuildIndex(int $wait = 60): int
    {
        File::delete($this->indexDirectory().'/version');
        $this->flush();

        if (! $this->buildIndex(wait: $wait)) {
            throw new \RuntimeException('Another process is building the order index right now. Try again in a minute.');
        }

        return count(File::glob($this->directory().'/orders/*.json') ?: []);
    }

    /**
     * Indexes the orders on disk until done, or until the given number of
     * seconds is up; the next call carries on (what is indexed stays). Returns
     * true once the index is complete. Only one process builds at a time:
     * another waits up to $wait seconds, or gives up straight away.
     */
    public function buildIndex(?float $seconds = null, int $wait = 0): bool
    {
        // A build that stops half-way (a fatal error) frees the lock soon after.
        $lock = Cache::lock('karelia-tickets:index', $seconds === null ? 3600 : (int) ceil($seconds) + 30);

        try {
            $got = $wait > 0 ? $lock->block($wait) : $lock->get();
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            $got = false;
        }

        if (! $got) {
            return false;
        }

        try {
            if ($this->versionOk()) {
                return $this->complete = true;
            }

            $deadline = $seconds === null ? null : microtime(true) + $seconds;

            foreach (File::glob($this->directory().'/orders/*.json') ?: [] as $file) {
                if ($deadline !== null && microtime(true) > $deadline) {
                    return false;
                }

                if ($order = $this->read($file)) {
                    $this->index($order);
                }
            }

            File::ensureDirectoryExists($this->indexDirectory());
            File::put($this->indexDirectory().'/version', self::INDEX_VERSION);

            return $this->complete = true;
        } finally {
            $lock->release();
        }
    }

    private function read(string $file): ?Order
    {
        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) && isset($data['id']) ? new Order($data) : null;
    }

    private function newestFirst(Collection $orders): Collection
    {
        return $orders->sortByDesc(fn (Order $o) => $o->get('created_at'))->values();
    }

    // ----- Index ---------------------------------------------------------------

    private function indexDirectory(): string
    {
        return $this->directory().'/index';
    }

    /** A key's place in the index. Keys with other characters than letters, digits, _ and - are hashed. */
    private function indexPath(string $type, string $key): string
    {
        $safe = preg_match('/^[A-Za-z0-9_-]{1,100}$/', $key) ? $key : 'h-'.sha1($key);

        return $this->indexDirectory().'/'.$type.'/'.$safe;
    }

    private function findIndexed(string $type, string $key): ?Order
    {
        $path = $this->indexPath($type, $key);
        $id = is_file($path) ? trim((string) @file_get_contents($path)) : '';

        return $id !== '' ? $this->find($id) : null;
    }

    /** Order ids filed under one or more keys (folders of empty files named after the orders). */
    private function indexedIds(string $type, array $keys): array
    {
        $ids = [];

        foreach ($keys as $key) {
            foreach (File::glob($this->indexPath($type, $key).'/ord_*') ?: [] as $marker) {
                $ids[basename($marker)] = true;
            }
        }

        return array_keys($ids);
    }

    private function index(Order $order): void
    {
        $id = $order->id();

        $this->mark('events', $order->eventId(), $id);

        if ($paidAt = $order->get('paid_at')) {
            $this->mark('paid', Carbon::parse($paidAt)->format('Y-m-d'), $id);
        }

        foreach ($order->tickets() as $ticket) {
            $this->point('codes', Str::upper((string) ($ticket['code'] ?? '')), $id);
        }

        $this->point('sessions', (string) $order->get('stripe.session'), $id);
        $this->point('intents', (string) $order->paymentIntent(), $id);
    }

    /** Files the order under a key that holds many orders. */
    private function mark(string $type, string $key, string $id): void
    {
        $folder = $this->indexPath($type, $key);
        $marker = $folder.'/'.$id;

        if (! is_file($marker)) {
            File::ensureDirectoryExists($folder);
            File::put($marker, '');
        }
    }

    /** Points a key that belongs to one order at it. */
    private function point(string $type, string $key, string $id): void
    {
        if ($key === '') {
            return;
        }

        $path = $this->indexPath($type, $key);

        if (! is_file($path)) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, $id);
        }
    }

    /**
     * Whether lookups can use the index. While it is incomplete they read the
     * orders instead, and the build carries on after the response.
     */
    private function indexComplete(): bool
    {
        if ($this->complete === null) {
            $this->complete = $this->versionOk();

            if (! $this->complete && ! $this->buildQueued) {
                $this->buildQueued = true;
                app()->terminating(function () {
                    $this->buildQueued = false;
                    rescue(fn () => $this->buildIndex(20.0));
                });
            }
        }

        return $this->complete;
    }

    private function versionOk(): bool
    {
        $version = $this->indexDirectory().'/version';

        return is_file($version) && trim((string) @file_get_contents($version)) === self::INDEX_VERSION;
    }

    private function nextNumber(): string
    {
        $file = $this->directory().'/counter.txt';
        File::ensureDirectoryExists($this->directory());

        $handle = fopen($file, 'c+');
        flock($handle, LOCK_EX);
        $current = (int) trim((string) stream_get_contents($handle)) ?: 1000;
        $next = $current + 1;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) $next);
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        return (string) $next;
    }
}
