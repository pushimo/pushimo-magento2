<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * A problem in Pushimo must never stop an order: every error ends here.
 */
abstract class AbstractObserver implements ObserverInterface
{
    /**
     * @param LoggerInterface $logger
     */
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * Listen without ever breaking the shop.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        try {
            $this->listen($observer->getEvent());
        } catch (\Throwable $e) {
            $this->logger->error('Pushimo: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * Turn the event into a notification.
     *
     * @param Event $event
     * @return void
     */
    abstract protected function listen(Event $event): void;
}
