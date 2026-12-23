<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Observer;

use Magento\Framework\Event;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\StatusFactory;
use Psr\Log\LoggerInterface;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Notifier;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\Model\Text;

/**
 * New order, order status change, and the stock of the products just ordered.
 */
class OrderSaved extends AbstractObserver
{
    /** Older orders are imports, not news. */
    private const NEW_FOR = 86400;

    /** @var array<int, true> Orders announced by this process: their first status is part of "New order" */
    private array $announced = [];

    /**
     * @param LoggerInterface $logger
     * @param Notifier $notifier
     * @param Settings $settings
     * @param Text $text
     * @param StatusFactory $statusFactory
     */
    public function __construct(
        LoggerInterface $logger,
        private readonly Notifier $notifier,
        private readonly Settings $settings,
        private readonly Text $text,
        private readonly StatusFactory $statusFactory
    ) {
        parent::__construct($logger);
    }

    /**
     * @inheritdoc
     */
    protected function listen(Event $event): void
    {
        $order = $event->getData('order');
        if (!$order instanceof Order || !$order->getId() || isset($this->announced[(int) $order->getId()])) {
            return;
        }
        $websiteId = (int) $order->getStore()->getWebsiteId();
        $isNew = $order->getOrigData('entity_id') === null;
        if ($isNew) {
            $this->checkStock($order, $websiteId);
        }

        // The customer is still paying on the page of a payment service. An abandoned payment is not an order.
        if ($order->getState() === Order::STATE_PENDING_PAYMENT) {
            return;
        }
        if ($isNew || $order->getOrigData('state') === Order::STATE_PENDING_PAYMENT) {
            $this->announced[(int) $order->getId()] = true;
            if ($order->getState() !== Order::STATE_CANCELED) {
                $this->pushNewOrder($order, $websiteId);
            }
            return;
        }
        if ($order->getStatus() !== $order->getOrigData('status')) {
            $this->pushStatus($order, $websiteId);
        }
    }

    /**
     * "New order: €89.00", then "#000000042 · 2 items". Titles are short: a phone cuts them after some 30 characters.
     *
     * @param Order $order
     * @param int $websiteId
     * @return void
     */
    private function pushNewOrder(Order $order, int $websiteId): void
    {
        $created = $order->getCreatedAt() ? (int) strtotime($order->getCreatedAt() . ' UTC') : time();
        if (!$this->notifier->wants(Alerts::ORDER_NEW, $websiteId)
            || time() - $created > self::NEW_FOR
            || (float) $order->getBaseGrandTotal() < $this->settings->get('min_total', $websiteId)
        ) {
            return;
        }
        $items = (int) $order->getTotalQtyOrdered();
        $this->notifier->push(new Message(
            Alerts::ORDER_NEW,
            $websiteId,
            $this->text->t($websiteId, 'New order: %1', $this->getTotal($order, $websiteId)),
            Message::join([
                '#' . $order->getIncrementId(),
                $this->getCustomerName($order, $websiteId),
                $items === 1 ? $this->text->t($websiteId, '1 item') : $this->text->t($websiteId, '%1 items', $items),
                $this->getPaymentTitle($order),
            ]),
            (string) $order->getId(),
            '#' . $order->getIncrementId()
        ));
    }

    /**
     * "Order #000000042: Complete"
     *
     * @param Order $order
     * @param int $websiteId
     * @return void
     */
    private function pushStatus(Order $order, int $websiteId): void
    {
        $status = (string) $order->getStatus();
        $chosen = $this->settings->get('statuses', $websiteId);
        if (!$this->notifier->wants(Alerts::ORDER_STATUS, $websiteId) || ($chosen && !in_array($status, $chosen, true))) {
            return;
        }
        $label = (string) ($this->statusFactory->create()->load($status)->getLabel() ?: $status);
        $this->notifier->push(new Message(
            Alerts::ORDER_STATUS,
            $websiteId,
            $this->text->t($websiteId, 'Order #%1: %2', $order->getIncrementId(), $this->text->t($websiteId, $label)),
            Message::join([$this->getCustomerName($order, $websiteId), $this->getTotal($order, $websiteId)]),
            implode(':', [$order->getId(), $status, gmdate('Ymd')])
        ));
    }

    /**
     * Let the background run look at the stock.
     *
     * @param Order $order
     * @param int $websiteId
     * @return void
     */
    private function checkStock(Order $order, int $websiteId): void
    {
        if (!$this->notifier->wants(Alerts::STOCK_LOW, $websiteId) && !$this->notifier->wants(Alerts::STOCK_OUT, $websiteId)) {
            return;
        }
        $quantities = [];
        foreach ($order->getAllItems() as $item) {
            // The parts of a configurable product or bundle have the stock, not the product itself.
            if (!$item->getHasChildren() && $item->getProductId()) {
                $ordered = (float) ($item->getQtyOrdered() ?: $item->getParentItem()?->getQtyOrdered());
                $quantities[(int) $item->getProductId()] = ($quantities[(int) $item->getProductId()] ?? 0) + $ordered;
            }
        }
        if ($quantities) {
            $this->notifier->checkStock($websiteId, (int) $order->getId(), $quantities);
        }
    }

    /**
     * Total in the currency the customer paid with.
     *
     * @param Order $order
     * @param int $websiteId
     * @return string
     */
    private function getTotal(Order $order, int $websiteId): string
    {
        return $this->text->price($websiteId, (float) $order->getGrandTotal(), (string) $order->getOrderCurrencyCode());
    }

    /**
     * Name of the customer, when the owner wants to see it.
     *
     * @param Order $order
     * @param int $websiteId
     * @return string|null
     */
    private function getCustomerName(Order $order, int $websiteId): ?string
    {
        if (!$this->settings->get('customer_details', $websiteId)) {
            return null;
        }
        $person = $order->getCustomerFirstname() ? $order : $order->getBillingAddress();

        return $person === $order
            ? trim($order->getCustomerFirstname() . ' ' . $order->getCustomerLastname())
            : trim($person?->getFirstname() . ' ' . $person?->getLastname());
    }

    /**
     * Payment method as shown at checkout.
     *
     * @param Order $order
     * @return string|null
     */
    private function getPaymentTitle(Order $order): ?string
    {
        $title = $order->getPayment()?->getAdditionalInformation('method_title');

        return is_string($title) ? $title : null;
    }
}
