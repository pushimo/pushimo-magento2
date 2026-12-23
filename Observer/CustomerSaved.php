<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Observer;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Event;
use Psr\Log\LoggerInterface;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Notifier;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\Model\Text;

/**
 * A customer created an account.
 */
class CustomerSaved extends AbstractObserver
{
    /**
     * @param LoggerInterface $logger
     * @param Notifier $notifier
     * @param Settings $settings
     * @param Text $text
     * @param State $state
     */
    public function __construct(
        LoggerInterface $logger,
        private readonly Notifier $notifier,
        private readonly Settings $settings,
        private readonly Text $text,
        private readonly State $state
    ) {
        parent::__construct($logger);
    }

    /**
     * @inheritdoc
     */
    protected function listen(Event $event): void
    {
        $customer = $event->getData('customer_data_object');
        if (!$customer instanceof CustomerInterface
            || $event->getData('orig_customer_data_object') !== null
            || $this->state->getAreaCode() === Area::AREA_ADMINHTML // Created by the shop itself.
        ) {
            return;
        }
        $websiteId = (int) $customer->getWebsiteId();
        if (!$this->notifier->wants(Alerts::CUSTOMER_NEW, $websiteId)) {
            return;
        }
        $this->notifier->push(new Message(
            Alerts::CUSTOMER_NEW,
            $websiteId,
            $this->text->t($websiteId, 'New customer account'),
            $this->settings->get('customer_details', $websiteId)
                ? $customer->getFirstname() . ' ' . $customer->getLastname()
                : $this->text->t($websiteId, 'A customer created an account in your shop.'),
            (string) $customer->getId()
        ));
    }
}
