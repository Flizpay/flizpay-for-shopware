<?php
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use FLIZpay\FlizpayForShopware\Core\Api\FlizpayConfigController;
use FLIZpay\FlizpayForShopware\Service\{
    FlizpayApi,
    FlizpayApiService,
    FlizpaySentryReporter,
    FlizpayWidgetService,
    FlizpayWebhookService,
};
use FLIZpay\FlizpayForShopware\Handler\FlizpayPaymentHandler;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\{
    Criteria,
    EntitySearchResult,
};
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\{
    OrderTransactionEntity,
    OrderTransactionCollection,
    OrderTransactionStateHandler,
};
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\Checkout\Cart\Price\Struct\{CartPrice, CalculatedPrice};
use Shopware\Core\Checkout\Cart\Tax\Struct\{
    CalculatedTaxCollection,
    TaxRuleCollection,
};
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PaymentRegressionTest extends TestCase
{
    private function configuration(array &$values): SystemConfigService
    {
        $config = $this->createStub(SystemConfigService::class);
        $config
            ->method("get")
            ->willReturnCallback(function ($key) use (&$values) {
                return $values[$key] ?? null;
            });
        $config
            ->method("getString")
            ->willReturnCallback(function ($key) use (&$values) {
                return (string) ($values[$key] ?? "");
            });
        $config
            ->method("getBool")
            ->willReturnCallback(function ($key) use (&$values) {
                return (bool) ($values[$key] ?? false);
            });
        $config
            ->method("set")
            ->willReturnCallback(function ($key, $value) use (&$values): void {
                $values[$key] = $value;
            });
        return $config;
    }

    private function setState(
        OrderTransactionEntity $transaction,
        string $name,
    ): void {
        $state = new StateMachineStateEntity();
        $state->setTechnicalName($name);
        $transaction->setStateMachineState($state);
    }

    private function order(bool $multiple = false): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(str_repeat("a", 32));
        $order->setAmountTotal(100);
        $order->setCustomFields([]);
        $order->setLanguage(null);
        $order->setPrice(
            new CartPrice(
                100,
                100,
                100,
                new CalculatedTaxCollection(),
                new TaxRuleCollection(),
                "tax-free",
            ),
        );
        $customer = new OrderCustomerEntity();
        $customer->setEmail("audit@example.com");
        $customer->setFirstName("Audit");
        $customer->setLastName("Fixture");
        $order->setOrderCustomer($customer);
        $currency = new CurrencyEntity();
        $currency->setIsoCode("EUR");
        $order->setCurrency($currency);
        $transactions = [];
        foreach ($multiple ? ["b", "c"] : ["c"] as $character) {
            $transaction = new OrderTransactionEntity();
            $transaction->setId(str_repeat($character, 32));
            $transaction->setPaymentMethodId(
                str_repeat($character === "b" ? "d" : "e", 32),
            );
            $transaction->setOrder($order);
            $method = new PaymentMethodEntity();
            $method->setHandlerIdentifier(
                $character === "c"
                    ? FlizpayPaymentHandler::class
                    : "another-handler",
            );
            $transaction->setPaymentMethod($method);
            $transaction->setCustomFields([]);
            $transaction->setAmount(
                new CalculatedPrice(
                    100,
                    100,
                    new CalculatedTaxCollection(),
                    new TaxRuleCollection(),
                ),
            );
            $this->setState($transaction, "open");
            $transactions[] = $transaction;
        }
        $order->setTransactions(new OrderTransactionCollection($transactions));
        return $order;
    }

    private function repository(object $entity, string $name): EntityRepository
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository
            ->method("search")
            ->willReturn(
                new EntitySearchResult(
                    $name,
                    1,
                    new EntityCollection([$entity]),
                    null,
                    new Criteria(),
                    Context::createDefaultContext(),
                ),
            );
        return $repository;
    }

    private function webhook(
        OrderEntity $order,
        ?OrderTransactionStateHandler $handler = null,
    ): FlizpayWebhookService {
        $values = [
            "FlizpayForShopware.config.webhookKey" => "audit-webhook-key",
        ];
        $repository = $this->repository($order, "order");
        $written = $this->createStub(EntityWrittenContainerEvent::class);
        $repository
            ->method("update")
            ->willReturnCallback(function ($updates) use ($order, $written) {
                foreach ($updates as $update) {
                    if (isset($update["customFields"])) {
                        $order->setCustomFields($update["customFields"]);
                    }
                    if (isset($update["price"])) {
                        $order->setAmountTotal($update["price"]["totalPrice"]);
                    }
                    foreach ($update["transactions"] ?? [] as $transaction) {
                        $order
                            ->getTransactions()
                            ->get($transaction["id"])
                            ->setAmount(
                                new CalculatedPrice(
                                    $transaction["amount"]["unitPrice"],
                                    $transaction["amount"]["totalPrice"],
                                    new CalculatedTaxCollection(),
                                    new TaxRuleCollection(),
                                ),
                            );
                    }
                }
                return $written;
            });
        if ($handler === null) {
            $handler = $this->createStub(OrderTransactionStateHandler::class);
            $handler
                ->method("paid")
                ->willReturnCallback(function ($id) use ($order): void {
                    $this->setState(
                        $order->getTransactions()->get($id),
                        "paid",
                    );
                });
        }
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method("trans")->willReturn("FLIZ discount");
        return new FlizpayWebhookService(
            $this->configuration($values),
            $repository,
            $handler,
            new NullLogger(),
            $this->createStub(FlizpaySentryReporter::class),
            $translator,
            "6.7.15.1",
            new LockFactory(new InMemoryStore()),
        );
    }

    private function deliver(
        FlizpayWebhookService $service,
        OrderEntity $order,
        float $amount = 100,
        array $overrides = [],
    ): object {
        $payload = json_encode(
            array_replace_recursive(
                [
                    "transactionId" => "audit-fliz-transaction",
                    "reference" => "audit-fliz-reference",
                    "metadata" => ["orderId" => $order->getId()],
                    "status" => "completed",
                    "originalAmount" => "100.00",
                    "amount" => number_format($amount, 2, ".", ""),
                    "currency" => "EUR",
                ],
                $overrides,
            ),
        );
        $request = Request::create(
            "/flizpay/webhook",
            "POST",
            [],
            [],
            [],
            [
                "HTTP_X_FLIZ_SIGNATURE" => hash_hmac(
                    "sha256",
                    $payload,
                    "audit-webhook-key",
                ),
            ],
            $payload,
        );
        return $service->handleWebhook(
            $request,
            Context::createDefaultContext(),
        );
    }

    public function testSinglePaymentControlSettlesCorrectly(): void
    {
        $order = $this->order();
        self::assertSame(
            200,
            $this->deliver($this->webhook($order), $order)->getStatusCode(),
        );
        self::assertSame(
            "paid",
            $order
                ->getTransactions()
                ->last()
                ->getStateMachineState()
                ->getTechnicalName(),
        );
    }

    public function testWebhookSettlesOnlyTheFlizPayment(): void
    {
        $order = $this->order(true);
        $this->setState($order->getTransactions()->first(), "cancelled");
        self::assertSame(
            200,
            $this->deliver($this->webhook($order), $order)->getStatusCode(),
        );
        self::assertSame(
            "cancelled",
            $order
                ->getTransactions()
                ->first()
                ->getStateMachineState()
                ->getTechnicalName(),
        );
        self::assertSame(
            "paid",
            $order
                ->getTransactions()
                ->last()
                ->getStateMachineState()
                ->getTechnicalName(),
        );
    }

    public function testRetryAfterSettlementFailureFinishesPaymentWithoutDiscountingTwice(): void
    {
        $order = $this->order();
        $handler = $this->createStub(OrderTransactionStateHandler::class);
        $attempts = 0;
        $handler
            ->method("paid")
            ->willReturnCallback(function ($id) use (&$attempts, $order): void {
                if (++$attempts === 1) {
                    throw new RuntimeException(
                        "Injected transient state-write failure",
                    );
                }
                $this->setState($order->getTransactions()->get($id), "paid");
            });
        $service = $this->webhook($order, $handler);
        self::assertSame(
            500,
            $this->deliver($service, $order, 95)->getStatusCode(),
        );
        self::assertSame(
            200,
            $this->deliver($service, $order, 95)->getStatusCode(),
        );
        self::assertSame(95.0, $order->getAmountTotal());
        self::assertSame(
            "paid",
            $order
                ->getTransactions()
                ->last()
                ->getStateMachineState()
                ->getTechnicalName(),
        );
        self::assertSame(
            95.0,
            $order->getTransactions()->last()->getAmount()->getTotalPrice(),
        );
    }

    public function testReturnBeforeWebhookLeavesPaymentPending(): void
    {
        $order = $this->order();
        $transaction = $order->getTransactions()->last();
        $values = [];
        $handler = new FlizpayPaymentHandler(
            $this->createStub(FlizpayApiService::class),
            new NullLogger(),
            $this->configuration($values),
            $this->repository($transaction, "order_transaction"),
            $this->createStub(FlizpaySentryReporter::class),
            new LockFactory(new InMemoryStore()),
        );
        $payment = new PaymentTransactionStruct($transaction->getId());
        $caught = null;
        try {
            $handler->finalize(
                new Request(),
                $payment,
                Context::createDefaultContext(),
            );
        } catch (PaymentException $exception) {
            $caught = $exception;
        }
        self::assertNull($caught);
        $this->deliver($this->webhook($order), $order);
        $handler->finalize(
            new Request(),
            $payment,
            Context::createDefaultContext(),
        );
        self::assertSame(
            "paid",
            $transaction->getStateMachineState()->getTechnicalName(),
        );
    }

    public function testErrorReportingExcludesRawRequestAndExceptionValues(): void
    {
        $values = [
            "FlizpayForShopware.config.apiKey" => "audit-key",
            "FlizpayForShopware.config.enableLogging" => false,
        ];
        $reporter = new FlizpaySentryReporter($this->configuration($values));
        $_SERVER["REQUEST_URI"] = "/checkout?audit_sensitive=fixture";
        $_SERVER["QUERY_STRING"] = "audit_sensitive=fixture";
        $payload = (new ReflectionMethod($reporter, "buildPayload"))->invoke(
            $reporter,
            new RuntimeException("audit exception fixture"),
            [],
            "error",
        );
        self::assertTrue(
            (new ReflectionMethod($reporter, "shouldReport"))->invoke(
                $reporter,
            ),
        );
        self::assertStringNotContainsString("fixture", json_encode($payload));
    }

    public function testAnOldAttemptCannotSettleTheCurrentAttempt(): void
    {
        $order = $this->order();
        $transaction = $order->getTransactions()->last();
        $transaction->setCustomFields([
            "flizpay_payment" => [
                "id" => "new-attempt",
                "reference" => "new-reference",
            ],
        ]);
        $response = $this->deliver($this->webhook($order), $order, 100, [
            "metadata" => [
                "shopwareTransactionId" => $transaction->getId(),
                "shopwarePaymentAttemptId" => "old-attempt",
            ],
        ]);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame(
            "open",
            $transaction->getStateMachineState()->getTechnicalName(),
        );
    }

    public function testAProcessingNotificationDoesNotFailThePayment(): void
    {
        $order = $this->order();
        self::assertSame(
            200,
            $this->deliver($this->webhook($order), $order, 100, [
                "status" => "processing",
            ])->getStatusCode(),
        );
        self::assertSame(
            "open",
            $order
                ->getTransactions()
                ->last()
                ->getStateMachineState()
                ->getTechnicalName(),
        );
    }

    public function testARepeatedStartResumesThePaymentAndACancelledPaymentCanBeRetried(): void
    {
        $order = $this->order();
        $transaction = $order->getTransactions()->last();
        $repository = $this->repository($transaction, "order_transaction");
        $repository
            ->method("update")
            ->willReturnCallback(function ($updates) use ($transaction) {
                $transaction->setCustomFields($updates[0]["customFields"]);
                return $this->createStub(EntityWrittenContainerEvent::class);
            });
        $values = [
            "FlizpayForShopware.config.apiKey" => "local-test-key",
            "FlizpayForShopware.config.webhookAlive" => true,
        ];
        $api = $this->createStub(FlizpayApiService::class);
        $status = "pending";
        $api->method("fetch_transaction")->willReturnCallback(function () use (
            &$status,
        ) {
            return ["status" => $status];
        });
        $api->method("get_return_url")->willReturn(
            "https://shop.example/flizpay/return",
        );
        $api->method("create_transaction")->willReturnCallback(
            fn($order, $source, $url, $transactionId, $attemptId) => [
                "redirectUrl" => "https://checkout.example/" . $attemptId,
                "reference" => $attemptId,
            ],
        );
        $handler = new FlizpayPaymentHandler(
            $api,
            new NullLogger(),
            $this->configuration($values),
            $repository,
            $this->createStub(FlizpaySentryReporter::class),
            new LockFactory(new InMemoryStore()),
        );
        $first = $handler->pay(
            new Request(),
            new PaymentTransactionStruct(
                $transaction->getId(),
                "https://shop.example/finalize?token=first",
            ),
            Context::createDefaultContext(),
            null,
        );
        $second = $handler->pay(
            new Request(),
            new PaymentTransactionStruct(
                $transaction->getId(),
                "https://shop.example/finalize?token=second",
            ),
            Context::createDefaultContext(),
            null,
        );
        self::assertSame($first->getTargetUrl(), $second->getTargetUrl());
        self::assertSame(
            "https://shop.example/finalize?token=second",
            $transaction->getCustomFields()["flizpay_payment"]["returnUrl"],
        );
        $status = "canceled";
        $third = $handler->pay(
            new Request(),
            new PaymentTransactionStruct(
                $transaction->getId(),
                "https://shop.example/finalize?token=third",
            ),
            Context::createDefaultContext(),
            null,
        );
        self::assertNotSame($first->getTargetUrl(), $third->getTargetUrl());
    }

    public function testErrorReportingCanBeDisabled(): void
    {
        $values = [
            "FlizpayForShopware.config.apiKey" => "local-test-key",
            "FlizpayForShopware.config.enableErrorReporting" => false,
        ];
        $reporter = new FlizpaySentryReporter($this->configuration($values));
        $history = [];
        $stack = \GuzzleHttp\HandlerStack::create(
            new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(200),
            ]),
        );
        $stack->push(\GuzzleHttp\Middleware::history($history));
        (new ReflectionProperty($reporter, "client"))->setValue(
            $reporter,
            new \GuzzleHttp\Client(["handler" => $stack]),
        );
        $reporter->report(new RuntimeException("sensitive fixture"));
        self::assertSame([], $history);
    }

    public function testRetryRepairsThePaymentAmountFromAnAlreadyAppliedLegacyDiscount(): void
    {
        $order = $this->order();
        $order->setAmountTotal(95);
        $order->setPrice(
            new CartPrice(
                95,
                95,
                95,
                new CalculatedTaxCollection(),
                new TaxRuleCollection(),
                "tax-free",
            ),
        );
        $order->setCustomFields(["flizpay_discount_applied" => 5]);
        self::assertSame(
            200,
            $this->deliver($this->webhook($order), $order, 95)->getStatusCode(),
        );
        self::assertSame(95.0, $order->getAmountTotal());
        self::assertSame(
            95.0,
            $order->getTransactions()->last()->getAmount()->getTotalPrice(),
        );
        self::assertSame(
            "paid",
            $order
                ->getTransactions()
                ->last()
                ->getStateMachineState()
                ->getTechnicalName(),
        );
    }

    public function testTheReturnRouteUsesTheLatestShopwareTokenAndRejectsAnOldAttempt(): void
    {
        $transaction = $this->order()->getTransactions()->last();
        $transaction->setCustomFields([
            "flizpay_payment" => [
                "id" => str_repeat("d", 32),
                "returnUrl" => "https://shop.example/finalize?token=latest",
            ],
        ]);
        $controller = new \FLIZpay\FlizpayForShopware\Storefront\Controller\FlizpayReturnController(
            $this->repository($transaction, "order_transaction"),
        );
        $context = $this->createStub(
            \Shopware\Core\System\SalesChannel\SalesChannelContext::class,
        );
        $context
            ->method("getContext")
            ->willReturn(Context::createDefaultContext());
        self::assertSame(
            "https://shop.example/finalize?token=latest",
            $controller
                ->paymentReturn(
                    $transaction->getId(),
                    str_repeat("d", 32),
                    $context,
                )
                ->getTargetUrl(),
        );
        $this->expectException(
            \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class,
        );
        $controller->paymentReturn(
            $transaction->getId(),
            str_repeat("e", 32),
            $context,
        );
    }
}
