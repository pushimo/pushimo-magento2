<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

use Magento\Backend\App\Action\Context;
use Magento\Framework\View\LayoutInterface;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * Let a website use the settings of all websites again.
 */
class Reset extends AbstractAjax
{
    /**
     * @param Context $context
     * @param Dashboard $view
     * @param LayoutInterface $layout
     * @param Settings $settings
     */
    public function __construct(
        Context $context,
        Dashboard $view,
        LayoutInterface $layout,
        private readonly Settings $settings
    ) {
        parent::__construct($context, $view, $layout);
    }

    /**
     * @inheritdoc
     */
    protected function run(int $websiteId): array
    {
        if ($websiteId > 0) {
            $this->settings->reset($websiteId);
        }

        return ['reload' => true];
    }
}
