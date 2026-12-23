<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Finds products that ran low or sold out because of an order.
 */
class Stock
{
    /**
     * @param Settings $settings
     * @param Notifier $notifier
     * @param Text $text
     * @param SalableQuantity $salableQuantity
     * @param ProductRepositoryInterface $products
     * @param StockRegistryInterface $stockRegistry
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Notifier $notifier,
        private readonly Text $text,
        private readonly SalableQuantity $salableQuantity,
        private readonly ProductRepositoryInterface $products,
        private readonly StockRegistryInterface $stockRegistry,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Compare the stock before and after an order.
     *
     * @param int $websiteId
     * @param array<int, float> $quantities Ordered quantity per product id
     * @return void
     */
    public function check(int $websiteId, array $quantities): void
    {
        $storeId = (int) $this->storeManager->getWebsite($websiteId)->getDefaultStore()?->getId();
        $day = $this->settings->getNow($websiteId)->format('Ymd');
        foreach ($quantities as $productId => $ordered) {
            $item = $this->stockRegistry->getStockItem($productId, $websiteId);
            if (!$item->getManageStock()) {
                continue;
            }
            try {
                $product = $this->products->getById($productId, false, $storeId);
            } catch (NoSuchEntityException) {
                continue;
            }
            $left = $this->salableQuantity->get($product->getSku(), $websiteId)
                ?? (float) $item->getQty() - (float) $item->getMinQty();
            $level = (float) $item->getNotifyStockQty();
            if ($item->getUseConfigNotifyStockQty() || $level <= 0) {
                $level = (float) $this->settings->get('low_stock', $websiteId);
            }
            $event = self::getEvent($left + (float) $ordered, $left, $level);
            if ($event === null) {
                continue;
            }
            $name = Message::line((string) $product->getName(), 150);
            $this->notifier->push(new Message(
                $event,
                $websiteId,
                $event === Alerts::STOCK_OUT
                    ? $this->text->t($websiteId, 'Out of stock: %1', $name)
                    : $this->text->t($websiteId, 'Low stock: %1', $name),
                Message::join([
                    $event === Alerts::STOCK_LOW ? $this->text->t($websiteId, '%1 left', (string) round($left, 2)) : null,
                    $product->getSku(),
                ]),
                $productId . ':' . $day
            ));
        }
    }

    /**
     * The alert for this change, if it crosses a level.
     *
     * @param float $before
     * @param float $after
     * @param float $level
     * @return string|null
     */
    public static function getEvent(float $before, float $after, float $level): ?string
    {
        if ($after <= 0) {
            return $before > 0 ? Alerts::STOCK_OUT : null;
        }

        return $after <= $level && $before > $level ? Alerts::STOCK_LOW : null;
    }
}
