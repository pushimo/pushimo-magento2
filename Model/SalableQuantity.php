<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface;

/**
 * Quantity that can still be sold, from Magento's Multi Source Inventory.
 *
 * Many shops remove those modules, so they are looked up when needed and not required in the constructor.
 */
class SalableQuantity
{
    /**
     * @param Manager $moduleManager
     * @param ObjectManagerInterface $objectManager
     */
    public function __construct(
        private readonly Manager $moduleManager,
        private readonly ObjectManagerInterface $objectManager
    ) {
    }

    /**
     * Quantity left, or null when Multi Source Inventory is not used.
     *
     * @param string $sku
     * @param int $websiteId
     * @return float|null
     */
    public function get(string $sku, int $websiteId): ?float
    {
        if (!$this->moduleManager->isEnabled('Magento_InventorySales')) {
            return null;
        }
        $stockId = (int) $this->objectManager->get(StockByWebsiteIdResolverInterface::class)->execute($websiteId)->getStockId();

        return $this->objectManager->get(GetProductSalableQtyInterface::class)->execute($sku, $stockId);
    }
}
