<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Connect;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Pushimo\Notifications\Model\Connection;
use Pushimo\Notifications\Model\ConnectionError;

/**
 * pushimo.com sends the store owner back here after "Connect to Pushimo", then we open the admin again.
 */
class Index implements HttpGetActionInterface
{
    /**
     * @param RequestInterface $request
     * @param ResultFactory $resultFactory
     * @param Connection $connection
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly ResultFactory $resultFactory,
        private readonly Connection $connection
    ) {
    }

    /**
     * Only the address that started in the admin, with its secret state, gets past the first check.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $request = $this->connection->takeState((string) $this->request->getParam('state'));
        if ($request === null) {
            $result = $this->resultFactory->create(ResultFactory::TYPE_RAW)
                ->setHttpResponseCode(403)
                ->setHeader('Content-Type', 'text/plain; charset=utf-8', true)
                ->setContents(__('This link has expired. Open Pushimo Notifications in your Magento admin and connect again.'));
        } else {
            $outcome = $this->connect($request['website']);
            $result = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT)
                ->setUrl($request['back'] . '?pushimo_result=' . rawurlencode($outcome));
        }

        return $result->setHeader('Cache-Control', 'no-store, private', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true);
    }

    /**
     * Get this shop's API key.
     *
     * @param int $websiteId
     * @return string "connected" or an error code
     */
    private function connect(int $websiteId): string
    {
        if ($this->request->getParam('error')) {
            return 'access_denied';
        }
        try {
            $this->connection->connectWithCode((string) $this->request->getParam('code'), $websiteId);
        } catch (ConnectionError $e) {
            return $e->reason;
        }

        return 'connected';
    }
}
