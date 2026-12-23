<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

use Magento\Backend\App\Action\Context;
use Magento\Framework\View\LayoutInterface;
use Pushimo\Notifications\Model\Connection;
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * "Connect to Pushimo": send the owner to pushimo.com to approve this shop.
 */
class Start extends AbstractAjax
{
    /**
     * @param Context $context
     * @param Dashboard $view
     * @param LayoutInterface $layout
     * @param Connection $connection
     */
    public function __construct(
        Context $context,
        Dashboard $view,
        LayoutInterface $layout,
        private readonly Connection $connection
    ) {
        parent::__construct($context, $view, $layout);
    }

    /**
     * @inheritdoc
     */
    protected function run(int $websiteId): array
    {
        $back = $this->getUrl('pushimo/dashboard', $websiteId > 0 ? ['website' => $websiteId] : []);

        return ['redirect' => $this->connection->start($websiteId, $back)];
    }
}
