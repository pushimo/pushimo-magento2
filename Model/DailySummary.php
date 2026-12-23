<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;

/**
 * "Yesterday: 12 paid orders", once a day at the chosen hour.
 */
class DailySummary
{
    private const DAY = 'summary_day';

    /**
     * @param Settings $settings
     * @param Storage $storage
     * @param Notifier $notifier
     * @param Text $text
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Storage $storage,
        private readonly Notifier $notifier,
        private readonly Text $text,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Queue the summaries that are due.
     *
     * @return void
     */
    public function run(): void
    {
        foreach ($this->storeManager->getWebsites() as $website) {
            $websiteId = (int) $website->getId();
            if (!$this->notifier->wants(Alerts::REPORT_DAILY, $websiteId)) {
                continue;
            }
            $now = $this->settings->getNow($websiteId);
            $day = $now->modify('-1 day')->setTime(0, 0);
            if ((int) $now->format('G') < $this->settings->get('summary_hour', $websiteId)
                || $this->storage->getOwn(self::DAY, $websiteId) === $day->format('Y-m-d')
            ) {
                continue;
            }
            // Remembered first, so the numbers are read once a day and not every minute.
            $this->storage->set(self::DAY, $day->format('Y-m-d'), $websiteId);
            $this->notifier->push($this->getMessage($websiteId, $day));
        }
    }

    /**
     * Numbers of one day.
     *
     * @param int $websiteId
     * @param \DateTimeImmutable $day
     * @return Message
     */
    private function getMessage(int $websiteId, \DateTimeImmutable $day): Message
    {
        $utc = new \DateTimeZone('UTC');
        $from = $day->setTimezone($utc)->format('Y-m-d H:i:s');
        $to = $day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $db = $this->resource->getConnection();

        $orders = $db->fetchRow(
            $db->select()
                ->from($this->resource->getTableName('sales_order'), [
                    'count' => new \Zend_Db_Expr('COUNT(*)'),
                    'total' => new \Zend_Db_Expr('SUM(base_grand_total)'),
                ])
                ->where('store_id IN (?)', $this->storeManager->getWebsite($websiteId)->getStoreIds() ?: [0])
                ->where('state IN (?)', [Order::STATE_PROCESSING, Order::STATE_COMPLETE, Order::STATE_CLOSED])
                ->where('created_at >= ?', $from)
                ->where('created_at < ?', $to)
        );
        $customers = (int) $db->fetchOne(
            $db->select()
                ->from($this->resource->getTableName('customer_entity'), [new \Zend_Db_Expr('COUNT(*)')])
                ->where('website_id = ?', $websiteId)
                ->where('created_at >= ?', $from)
                ->where('created_at < ?', $to)
        );
        $count = (int) $orders['count'];
        $total = $this->text->price(
            $websiteId,
            (float) $orders['total'],
            $this->settings->getConfig('currency/options/base', $websiteId) ?: 'USD'
        );

        return new Message(
            Alerts::REPORT_DAILY,
            $websiteId,
            $count === 1
                ? $this->text->t($websiteId, 'Yesterday: 1 paid order')
                : $this->text->t($websiteId, 'Yesterday: %1 paid orders', $count),
            Message::join([
                $this->text->t($websiteId, 'Sales: %1', $total),
                $this->text->t($websiteId, 'New customers: %1', $customers),
            ]),
            $day->format('Ymd')
        );
    }
}
