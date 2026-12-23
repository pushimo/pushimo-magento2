<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Setup;

use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;
use Pushimo\Notifications\Model\Connection;

/**
 * "bin/magento module:uninstall --remove-data": remove the settings, the history and the shop's API key.
 */
class Uninstall implements UninstallInterface
{
    /**
     * @param Connection $connection
     */
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @inheritdoc
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context): void
    {
        try {
            $this->connection->disconnectAll();
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
            // Without a connection to Pushimo the key can be deleted in the Pushimo dashboard.
        }
        foreach (['pushimo_notification', 'pushimo_setting'] as $table) {
            $setup->getConnection()->dropTable($setup->getTable($table));
        }
        $setup->getConnection()->delete($setup->getTable('cron_schedule'), ['job_code = ?' => 'pushimo_send']);
    }
}
