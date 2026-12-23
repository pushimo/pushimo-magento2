<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

/**
 * One page of the history.
 */
class History extends AbstractAjax
{
    public const ADMIN_RESOURCE = 'Pushimo_Notifications::view';

    /**
     * @inheritdoc
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    protected function run(int $websiteId): array
    {
        return $this->getParts('history');
    }
}
