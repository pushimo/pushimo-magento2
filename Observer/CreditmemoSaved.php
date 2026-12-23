<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Observer;

use Magento\Framework\Event;
use Magento\Sales\Model\Order\Creditmemo;
use Psr\Log\LoggerInterface;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Notifier;
use Pushimo\Notifications\Model\Text;

/**
 * Full or partial refund.
 */
class CreditmemoSaved extends AbstractObserver
{
    /**
     * @param LoggerInterface $logger
     * @param Notifier $notifier
     * @param Text $text
     */
    public function __construct(
        LoggerInterface $logger,
        private readonly Notifier $notifier,
        private readonly Text $text
    ) {
        parent::__construct($logger);
    }

    /**
     * @inheritdoc
     */
    protected function listen(Event $event): void
    {
        $refund = $event->getData('creditmemo');
        if (!$refund instanceof Creditmemo || $refund->getOrigData('entity_id') !== null) {
            return;
        }
        $order = $refund->getOrder();
        $websiteId = (int) $order->getStore()->getWebsiteId();
        if (!$this->notifier->wants(Alerts::ORDER_REFUND, $websiteId)) {
            return;
        }
        $total = $this->text->price($websiteId, (float) $refund->getGrandTotal(), (string) $refund->getOrderCurrencyCode());
        $this->notifier->push(new Message(
            Alerts::ORDER_REFUND,
            $websiteId,
            $this->text->t($websiteId, 'Refund: %1', $total),
            $this->text->t($websiteId, 'Order #%1', $order->getIncrementId()),
            (string) $refund->getId(),
            '#' . $order->getIncrementId()
        ));
    }
}
