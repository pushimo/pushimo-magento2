<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Observer;

use Magento\Framework\Event;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Psr\Log\LoggerInterface;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Notifier;
use Pushimo\Notifications\Model\Text;

/**
 * The customer clicked "Place Order" and it did not work, most often because the payment was refused.
 */
class CheckoutFailed extends AbstractObserver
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
        $quote = $event->getData('quote');
        if (!$quote instanceof Quote) {
            return;
        }
        $websiteId = (int) $quote->getStore()->getWebsiteId();
        if (!$this->notifier->wants(Alerts::ORDER_FAILED, $websiteId)) {
            return;
        }
        $error = $event->getData('exception');
        $total = $this->text->price($websiteId, (float) $quote->getGrandTotal(), (string) $quote->getQuoteCurrencyCode());
        $this->notifier->push(new Message(
            Alerts::ORDER_FAILED,
            $websiteId,
            $this->text->t($websiteId, 'Failed checkout: %1', $total),
            // A localized message was written for the customer. Anything else is technical and stays in the logs.
            $error instanceof LocalizedException
                ? Message::line($error->getMessage(), 200)
                : $this->text->t($websiteId, 'A customer could not place an order.'),
            $quote->getId() . ':' . gmdate('Ymd') // A customer who tries five cards is one alert.
        ));
    }
}
