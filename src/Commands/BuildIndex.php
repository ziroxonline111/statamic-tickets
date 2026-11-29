<?php

namespace KareliaLabs\Tickets\Commands;

use Illuminate\Console\Command;
use KareliaLabs\Tickets\OrderRepository;
use Statamic\Console\RunsInPlease;

/**
 * Builds the order index in one go. It also builds itself a piece at a time
 * after responses, so this is only needed on big sites right after updating
 * from 1.0, or after order files were copied in by hand.
 */
class BuildIndex extends Command
{
    use RunsInPlease;

    protected $signature = 'statamic:tickets:index {--wait=60 : Seconds to wait if a build is already running}';

    protected $description = 'Build the Karelia Tickets order index, which finds tickets and orders without reading every order';

    public function handle(OrderRepository $orders): int
    {
        try {
            $count = $orders->rebuildIndex(max(1, (int) $this->option('wait')));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(trans_choice('Indexed :count order.|Indexed :count orders.', $count, ['count' => $count]));

        return self::SUCCESS;
    }
}
