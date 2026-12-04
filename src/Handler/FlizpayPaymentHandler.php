<?php declare(strict_types=1);

namespace FLIZpay\FlizpayForShopware\Handler;

use FLIZpay\FlizpayForShopware\Service\FlizpayApiService;
use FLIZpay\FlizpayForShopware\Service\FlizpaySentryReporter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Handles FLIZpay payment processing for Shopware checkout. (Asynchronous)
 *
 * This handler implements the redirect-based payment flow:
 * 1. Customer initiates checkout with FLIZpay payment method
 * 2. Handler creates a transaction via FLIZpay API and redirects to payment page
 * 3. Customer completes payment on FLIZpay's hosted page
 * 4. Customer is redirected back to the shop (finalize method)
 * 5. Webhook confirms actual payment status asynchronously
 *
 * Note: This handler does not support recurring payments or refunds.
 * Primary cart validation occurs in FlizpayCartValidator before order creation.
 */
class FlizpayPaymentHandler extends AbstractPaymentHandler
{
    /**
     * Initializes the payment handler with required services.
     *
     * @param FlizpayApiService $apiService Handles communication with the FLIZpay API
     * @param LoggerInterface $logger PSR-3 logger for debugging and error tracking
     * @param SystemConfigService $systemConfigService Provides access to plugin configuration (API key, webhook status)
     * @param EntityRepository $orderTransactionRepository Repository for fetching order transaction entities with associations
     */
    public function __construct(
        private readonly FlizpayApiService $apiService,
        private readonly LoggerInterface $logger,
        private readonly SystemConfigService $systemConfigService,
        private readonly EntityRepository $orderTransactionRepository,
        private readonly FlizpaySentryReporter $sentryReporter,
        private readonly LockFactory $lockFactory,
    ) {}

    public function supports(
        PaymentHandlerType $type,
        string $paymentMethodId,
        Context $context,
    ): bool {
        // This payment handler does not support recurring payments nor refunds
        return false;
    }

    /**
     * This method is called during checkout to process the payment.
     * Returns a RedirectResponse to the FLIZpay payment page.
     * After redirect, the finalize method will be called.
     *
     * Note: Primary validation happens in FlizpayCartValidator which runs
     * before order creation. This validation serves as a safety fallback.
     */
    public function pay(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context,
        ?Struct $validateStruct,
    ): ?RedirectResponse {
        $transactionId = $transaction->getOrderTransactionId();
        [, $order] = $this->fetchOrderTransaction($transactionId, $context);
        $lock = $this->lockFactory->createLock("flizpay-order-" . $order->getId(), 120);
        $lock->acquire(true);

        try {
            [$orderTransaction, $order] = $this->fetchOrderTransaction($transactionId, $context);
            if (!$this->systemConfigService->getBool("FlizpayForShopware.config.webhookAlive")
                || !$this->systemConfigService->getString("FlizpayForShopware.config.apiKey")) {
                throw PaymentException::asyncProcessInterrupted($transactionId, "FLIZpay is not configured.");
            }
            if ($order->getStateMachineState()?->getTechnicalName() === "cancelled") {
                throw PaymentException::asyncProcessInterrupted($transactionId, "The order is cancelled.");
            }
            foreach ($order->getTransactions() ?? [] as $otherTransaction) {
                if ($otherTransaction->getStateMachineState()?->getTechnicalName() === "paid") {
                    return new RedirectResponse($transaction->getReturnUrl());
                }
                if ($otherTransaction->getId() !== $transactionId) {
                    $otherPayment = $otherTransaction->getCustomFields()["flizpay_payment"] ?? null;
                    if ($otherPayment) {
                        $status = isset($otherPayment["reference"])
                            ? $this->apiService->fetch_transaction($otherPayment["reference"])["status"] ?? null
                            : null;
                        if (!in_array($status, ["failed", "canceled"], true)) {
                            throw PaymentException::asyncProcessInterrupted($transactionId, "Another FLIZpay payment for this order is still pending.");
                        }
                    }
                }
            }

            $payment = $orderTransaction->getCustomFields()["flizpay_payment"] ?? null;
            if (!empty($payment["reference"])) {
                $status = $this->apiService->fetch_transaction($payment["reference"])["status"] ?? null;
                if ($status === "completed") {
                    return new RedirectResponse($transaction->getReturnUrl());
                }
                if (in_array($status, ["failed", "canceled"], true)) {
                    $payment = null;
                } elseif (!in_array($status, ["pending", "processing"], true)) {
                    throw new \RuntimeException("Could not verify the existing FLIZpay payment.");
                }
            }
            $payment ??= ["id" => Uuid::randomHex()];
            $payment["returnUrl"] = $transaction->getReturnUrl();
            $this->savePayment($orderTransaction, $payment, $context);

            if (empty($payment["redirectUrl"])) {
                $created = $this->apiService->create_transaction(
                    $order,
                    "plugin",
                    $this->apiService->get_return_url($transactionId, $payment["id"]),
                    $transactionId,
                    $payment["id"],
                );
                if (empty($created["redirectUrl"]) || empty($created["reference"])) {
                    throw new \RuntimeException("Failed to create FLIZpay transaction.");
                }
                $payment["redirectUrl"] = $created["redirectUrl"];
                $payment["reference"] = $created["reference"];
                $this->savePayment($orderTransaction, $payment, $context);
            }

            return new RedirectResponse($payment["redirectUrl"]);
        } catch (\Throwable $exception) {
            $this->logger->error("FLIZpay payment failed", ["error" => $exception->getMessage()]);
            $this->sentryReporter->report($exception, ["transactionId" => $transactionId]);
            throw $exception;
        } finally {
            $lock->release();
        }
    }

    public function finalize(
        Request $request,
        PaymentTransactionStruct $transaction,
        Context $context,
    ): void {
        [$orderTransaction] = $this->fetchOrderTransaction($transaction->getOrderTransactionId(), $context);
        $state = $orderTransaction->getStateMachineState()?->getTechnicalName();
        $payment = $orderTransaction->getCustomFields()["flizpay_payment"] ?? null;
        $status = null;
        if ($state !== "paid" && !empty($payment["reference"])) {
            try {
                $status = $this->apiService->fetch_transaction($payment["reference"])["status"] ?? null;
            } catch (\Throwable $exception) {
                $this->sentryReporter->report($exception, ["transactionId" => $transaction->getOrderTransactionId()]);
            }
        }
        if (in_array($state, ["failed", "cancelled"], true) || in_array($status, ["failed", "canceled"], true)) {
            throw PaymentException::asyncFinalizeInterrupted($transaction->getOrderTransactionId(), "Payment was not completed. Please try again.");
        }
    }

    private function savePayment(OrderTransactionEntity $transaction, array $payment, Context $context): void
    {
        $this->orderTransactionRepository->update([[
            "id" => $transaction->getId(),
            "customFields" => array_merge($transaction->getCustomFields() ?? [], ["flizpay_payment" => $payment]),
        ]], $context);
    }

    /**
     * Fetch order transaction and order entities from the repository.
     *
     * @return array{0: OrderTransactionEntity, 1: OrderEntity}
     */
    private function fetchOrderTransaction(
        string $transactionId,
        Context $context,
    ): array {
        $criteria = new Criteria([$transactionId]);
        $criteria->addAssociation("order");
        $criteria->addAssociation("order.currency");
        $criteria->addAssociation("order.lineItems");
        $criteria->addAssociation("order.stateMachineState");
        $criteria->addAssociation("order.transactions.stateMachineState");
        $criteria->addAssociation("order.orderCustomer");
        $criteria->addAssociation("stateMachineState");

        $transaction = $this->orderTransactionRepository
            ->search($criteria, $context)
            ->first();
        \assert($transaction instanceof OrderTransactionEntity);

        $order = $transaction->getOrder();
        \assert($order instanceof OrderEntity);

        return [$transaction, $order];
    }
}
