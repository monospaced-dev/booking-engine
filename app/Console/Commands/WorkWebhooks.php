<?php

namespace App\Console\Commands;

use App\Actions\ExpireBookingHolds;
use App\Webhooks\DeliverWebhooks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The webhook worker: a long-running process, separate from the web app.
 * Each round it expires lapsed holds (so hold_expired events go out on time),
 * sends due deliveries, and once an hour deletes old events. It sleeps only
 * when a round found nothing to do.
 */
class WorkWebhooks extends Command
{
    protected $signature = 'webhooks:work
        {--once : Run a single round and exit}
        {--sleep=2 : Seconds to wait when there is nothing to do}';

    protected $description = 'Send webhook deliveries and expire lapsed holds';

    private bool $stopping = false;

    public function handle(DeliverWebhooks $deliver): int
    {
        if (extension_loaded('pcntl')) {
            // Finish the delivery in hand on SIGTERM (pod shutdown) instead of
            // dying mid-request and leaving it for a lease retry.
            $this->trap([SIGTERM, SIGINT], fn () => $this->stopping = true);
        }
        $lastPrune = 0;

        do {
            try {
                $busy = ExpireBookingHolds::sweep() + $deliver->runOnce();
                if (time() - $lastPrune >= 3600) {
                    $deliver->prune();
                    $lastPrune = time();
                }
            } catch (Throwable $e) {
                if ($this->option('once')) {
                    throw $e;
                }
                // A database blip shouldn't end the worker; log and try again.
                report($e);
                DB::disconnect();
                $busy = 0;
            }
            if ($this->option('once')) {
                break;
            }
            if ($busy === 0 && ! $this->stopping) {
                sleep(max(1, (int) $this->option('sleep')));
            }
        } while (! $this->stopping);

        return self::SUCCESS;
    }
}
