<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

use Magento\Backend\App\Action\Context;
use Magento\Framework\View\LayoutInterface;
use Pushimo\Notifications\Model\Connection;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * Save the options.
 */
class Options extends AbstractAjax
{
    /**
     * @param Context $context
     * @param Dashboard $view
     * @param LayoutInterface $layout
     * @param Settings $settings
     * @param Connection $connection
     */
    public function __construct(
        Context $context,
        Dashboard $view,
        LayoutInterface $layout,
        private readonly Settings $settings,
        private readonly Connection $connection
    ) {
        parent::__construct($context, $view, $layout);
    }

    /**
     * @inheritdoc
     */
    protected function run(int $websiteId): array
    {
        $devices = $this->settings->get('devices', $websiteId);
        $this->settings->save($this->getRequest()->getPostValue(), $websiteId);
        if ($this->settings->get('devices', $websiteId) !== $devices && $this->connection->hasHealthChecks($websiteId)) {
            // The alerts of Website Health Check come from Pushimo, which has to know the chosen devices.
            $this->connection->saveHealth($websiteId, []);
        }

        return ['message' => __('Saved')];
    }
}
