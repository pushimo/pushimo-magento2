<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Observer;

use Magento\Framework\Event;
use Magento\Newsletter\Model\Subscriber;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Notifier;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\Model\Text;

/**
 * Somebody subscribed to the newsletter. With double opt-in, this is after the confirmation.
 */
class SubscriberSaved extends AbstractObserver
{
    /**
     * @param LoggerInterface $logger
     * @param Notifier $notifier
     * @param Settings $settings
     * @param Text $text
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        LoggerInterface $logger,
        private readonly Notifier $notifier,
        private readonly Settings $settings,
        private readonly Text $text,
        private readonly StoreManagerInterface $storeManager
    ) {
        parent::__construct($logger);
    }

    /**
     * @inheritdoc
     */
    protected function listen(Event $event): void
    {
        $subscriber = $event->getData('subscriber');
        if (!$subscriber instanceof Subscriber
            || (int) $subscriber->getData('subscriber_status') !== Subscriber::STATUS_SUBSCRIBED
            || (!$subscriber->isStatusChanged() && $subscriber->getData('customer_id')) // Only the address was changed.
        ) {
            return;
        }
        $websiteId = (int) $this->storeManager->getStore((int) $subscriber->getData('store_id'))->getWebsiteId();
        if (!$this->notifier->wants(Alerts::CUSTOMER_NEWSLETTER, $websiteId)) {
            return;
        }
        $email = (string) $subscriber->getData('subscriber_email');
        $this->notifier->push(new Message(
            Alerts::CUSTOMER_NEWSLETTER,
            $websiteId,
            $this->text->t($websiteId, 'New newsletter subscriber'),
            $this->settings->get('customer_details', $websiteId) ? $email : '',
            hash('sha256', mb_strtolower($email))
        ));
    }
}
