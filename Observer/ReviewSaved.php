<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Observer;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Event;
use Magento\Framework\Model\AbstractModel;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Notifier;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\Model\Text;

/**
 * A customer wrote a product review.
 */
class ReviewSaved extends AbstractObserver
{
    /**
     * @param LoggerInterface $logger
     * @param Notifier $notifier
     * @param Settings $settings
     * @param Text $text
     * @param State $state
     * @param StoreManagerInterface $storeManager
     * @param Product $productResource
     */
    public function __construct(
        LoggerInterface $logger,
        private readonly Notifier $notifier,
        private readonly Settings $settings,
        private readonly Text $text,
        private readonly State $state,
        private readonly StoreManagerInterface $storeManager,
        private readonly Product $productResource
    ) {
        parent::__construct($logger);
    }

    /**
     * @inheritdoc
     */
    protected function listen(Event $event): void
    {
        $review = $event->getData('data_object');
        if (!$review instanceof AbstractModel
            || $review->getOrigData('review_id') !== null
            || $this->state->getAreaCode() === Area::AREA_ADMINHTML
        ) {
            return;
        }
        $storeId = (int) $review->getData('store_id');
        $websiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
        if (!$this->notifier->wants(Alerts::CUSTOMER_REVIEW, $websiteId)) {
            return;
        }
        $product = $this->productResource->getAttributeRawValue((int) $review->getData('entity_pk_value'), 'name', $storeId);
        $this->notifier->push(new Message(
            Alerts::CUSTOMER_REVIEW,
            $websiteId,
            $this->text->t($websiteId, 'New review: %1', is_string($product) ? Message::line($product, 150) : ''),
            $this->settings->get('customer_details', $websiteId)
                ? Message::line($review->getData('nickname') . ': ' . $review->getData('detail'), 200)
                : $this->text->t($websiteId, 'Open Marketing > Reviews in your admin to read and approve it.'),
            (string) $review->getId()
        ));
    }
}
