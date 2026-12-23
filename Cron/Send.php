<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Cron;

use Pushimo\Notifications\Model\DailySummary;
use Pushimo\Notifications\Model\Queue;
use Pushimo\Notifications\Model\Sender;

/**
 * Every minute: retries, quiet hours, summaries, and everything on servers that cannot send after a page.
 */
class Send
{
    /**
     * @param Queue $queue
     * @param Sender $sender
     * @param DailySummary $summary
     */
    public function __construct(
        private readonly Queue $queue,
        private readonly Sender $sender,
        private readonly DailySummary $summary
    ) {
    }

    /**
     * Run the job. With nothing to do it costs a few indexed reads.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->queue->recover();
        $this->summary->run();
        $this->sender->run(50);
        if (random_int(1, 60) === 1) {
            $this->queue->trim();
        }
    }
}
