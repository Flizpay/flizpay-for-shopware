<?php declare(strict_types=1);

namespace FLIZpay\FlizpayForShopware\Service;

use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Exception\IllegalTransitionException;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use FLIZpay\FlizpayForShopware\FlizpayForShopware;
use FLIZpay\FlizpayForShopware\Service\FlizpaySentryReporter;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Handles FLIZpay webhook events including payment completion and discount application.
 *
 * The discount implementation follows below approach:
 * 1. Add a credit line item to show the discount (like WooCommerce's "Rabatt" row)
 * 2. Update the order total to reflect the final amount paid
 *
 * This ensures the customer sees a clear breakdown:
 * - Original product price (unchanged)
 * - FLIZpay discount (negative line item)
 * - Final total (reduced by the discount)
 */

class FlizpayWebhookService
{
    private const FLIZ_SIGNATURE_HEADER = "X-FLIZ-SIGNATURE";

    private SystemConfigService $systemConfig;
    private EntityRepository $orderRepository;
    private EntityRepository $orderLineItemRepository;
    private OrderTransactionStateHandler $transactionStateHandler;
    private LoggerInterface $logger;
    private FlizpaySentryReporter $sentryReporter;
    private TranslatorInterface $translator;
    private string $shopwareVersion;

    /**
     * Initialize webhook service
     *
     * @param $systemConfig
     * @param $orderRepository
     * @param $orderLineItemRepository
     * @param $transactionStateHandler
     * @param $logger
     * @param $sentryReporter
     * @param $translator
     * @param $shopwareVersion
     *
     * @since 1.0.0
     */
    public function __construct(
        SystemConfigService $systemConfig,
        EntityRepository $orderRepository,
        EntityRepository $orderLineItemRepository,
        OrderTransactionStateHandler $transactionStateHandler,
        LoggerInterface $logger,
        FlizpaySentryReporter $sentryReporter,
        TranslatorInterface $translator,
        string $shopwareVersion,
    ) {
        $this->systemConfig = $systemConfig;
        $this->orderRepository = $orderRepository;
        $this->orderLineItemRepository = $orderLineItemRepository;
        $this->transactionStateHandler = $transactionStateHandler;
        $this->logger = $logger;
        $this->sentryReporter = $sentryReporter;
        $this->translator = $translator;
        $this->shopwareVersion = $shopwareVersion;
    }

    /**
     * Webhook handler
     *
     * @param $request
     * @return JsonResponse
     *
     * @since 1.0.0
     */
    public function handleWebhook(
        Request $request,
        Context $context,
    ): JsonResponse
    {
        try {
            $payload = $request->getContent();
            $signature = $request->headers->get(self::FLIZ_SIGNATURE_HEADER);

            // Validate signature BEFORE decoding JSON
            if (!$this->validateSignature($payload, $signature)) {
                $this->logger->error("Invalid webhook signature", [
                    "signature" => $signature,
                    "payload_length" => strlen($payload),
                ]);
                return new JsonResponse(
                    ["error" => "Invalid signature"],
                    Response::HTTP_UNAUTHORIZED,
                );
            }

            $data = json_decode($payload, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->logger->error("Invalid JSON payload", [
                    "error" => json_last_error_msg(),
                ]);
                return new JsonResponse(
                    ["error" => "Invalid JSON"],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            return $this->routeWebhook($data, $context);
        } catch (\Exception $e) {
            $this->logger->error("Webhook processing failed", [
                "error" => $e->getMessage(),
                "trace" => $e->getTraceAsString(),
            ]);

            $this->sentryReporter->report($e);

            return new JsonResponse(
                ["error" => "Internal server error"],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }

    /**
     * Validates payload with signature header
     *
     * @param $payload - raw payload string
     * @param $signature - FLIZ signature header
     * @return bool
     *
     * @since 1.0.0
     *
     */
    private function validateSignature(
        string $payload,
        ?string $signature,
    ): bool {
        if (!$signature) {
            return false;
        }

        $webhookKey = $this->systemConfig->getString(
            "FlizpayForShopware.config.webhookKey",
        );

        if (!$webhookKey) {
            $this->logger->error("Webhook key not configured");
            return false;
        }

        // Payload is already a JSON string, use it directly for HMAC
        $expectedSignature = hash_hmac("sha256", $payload, $webhookKey);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Webhook router handler
     * Routes to a respective handler based on payload content
     *
     * @param $data
     * @return JsonResponse
     *
     * @since 1.0.0
     */
    private function routeWebhook(array $data, Context $context): JsonResponse
    {
        if (isset($data["test"])) {
            return $this->handleTest($data);
        }

        // `updateCashbackInfo` is FLIZpay's own field name for this event, so it stays as sent.
        if (isset($data["updateCashbackInfo"])) {
            return $this->handleDiscountInfo($data);
        }

        return $this->handlePaymentComplete($data, $context);
    }

    /**
     * Handle the legacy discount notification webhook.
     *
     * The shop no longer keeps a copy of the discount programs: <fliz-checkout> owns the offer
     * text and the webhook payload carries the applied discount per payment. The event is still
     * acknowledged so FLIZpay does not retry it, but nothing is persisted and it never reaches
     * payment settlement.
     *
     * @param array $data
     * @return JsonResponse
     *
     * @since 1.1.0
     */
    private function handleDiscountInfo(array $data): JsonResponse
    {
        $this->logger->info("Legacy discount notification received", [
            "data" => $data,
        ]);

        return new JsonResponse(
            [
                "success" => true,
                "message" => "Discount information acknowledged",
            ],
            Response::HTTP_OK,
        );
    }

    /**
     * Test store webhook handler
     *
     * @param $data
     * @return JsonResponse
     *
     * @since 1.0.0
     */
    private function handleTest(array $data): JsonResponse
    {
        $this->logger->info("Webhook test received", ["data" => $data]);

        // Set webhook as alive - connection verified!
        $this->systemConfig->set(
            "FlizpayForShopware.config.webhookAlive",
            true,
        );

        $this->logger->info(
            "Webhook connection verified - payment method enabled",
        );

        return new JsonResponse(
            [
                "success" => true,
                "alive" => true,
                "pluginVersion" => FlizpayForShopware::getVersion(),
                "platformVersion" => $this->shopwareVersion,
                "message" => "Test webhook received successfully",
                "timestamp" => time(),
            ],
            Response::HTTP_OK,
        );
    }

    /**
     * Payment complete handler
     *
     * @param $data
     * @return JsonResponse
     *
     * @since 1.0.0
     */
    public function handlePaymentComplete(
        array $data,
        Context $context,
    ): JsonResponse
    {
        // Log the complete webhook payload for debugging
        $this->logger->info("Payment webhook received", [
            "payload" => $data,
            "hasOriginalAmount" => isset($data["originalAmount"]),
            "hasAmount" => isset($data["amount"]),
            "originalAmount" => $data["originalAmount"] ?? "NOT_SET",
            "amount" => $data["amount"] ?? "NOT_SET",
        ]);

        if (!isset($data["metadata"]["orderId"]) || !isset($data["status"])) {
            $this->logger->error("Payment webhook missing required fields", [
                "hasOrderId" => isset($data["metadata"]["orderId"]),
                "hasStatus" => isset($data["status"]),
                "payload" => $data,
            ]);
            return new JsonResponse(["error" => "Missing orderId"], 400);
        }

        $orderId = $data["metadata"]["orderId"];
        $transactionId = $data["transactionId"] ?? null;
        try {
            $criteria = new Criteria([$orderId]);
            $criteria->addAssociation("transactions");
            $criteria->addAssociation("lineItems");
            // The discount line is labelled in the language the order was placed in.
            $criteria->addAssociation("language.locale");

            /** @var OrderEntity|null $order */
            $order = $this->orderRepository
                ->search($criteria, $context)
                ->first();

            if (!$order) {
                $this->logger->error("Order not found", [
                    "orderId" => $orderId,
                ]);
                return new JsonResponse(["error" => "Order not found"], 404);
            }

            $shopwareTransactionId =
                $data["metadata"]["shopwareTransactionId"] ?? null;
            $transaction = $shopwareTransactionId
                ? $order->getTransactions()->get($shopwareTransactionId)
                : $order->getTransactions()->first();

            if (!$transaction) {
                $this->logger->error("Transaction not found", [
                    "orderId" => $orderId,
                ]);
                return new JsonResponse(
                    ["error" => "Transaction not found"],
                    404,
                );
            }

            // Check payment status - only proceed with paid flow for completed payments
            $status = $data["status"];
            if ($status !== "completed") {
                $this->logger->info(
                    "Payment not completed, marking as failed",
                    [
                        "orderId" => $orderId,
                        "status" => $status,
                        "transactionId" => $transactionId,
                    ],
                );

                try {
                    $this->transactionStateHandler->fail(
                        $transaction->getId(),
                        $context,
                    );
                    $this->logger->info("Transaction marked as failed", [
                        "orderId" => $orderId,
                        "transactionId" => $transaction->getId(),
                        "status" => $status,
                    ]);
                } catch (IllegalTransitionException $e) {
                    $this->logger->info(
                        "Transaction already in target state, skipping state transition",
                        [
                            "orderId" => $orderId,
                            "transactionId" => $transaction->getId(),
                        ],
                    );
                }

                return new JsonResponse(["success" => true], Response::HTTP_OK);
            }

            // Idempotency guard: if the discount was already applied, this is a duplicate webhook
            $customFields = $order->getCustomFields() ?? [];
            if (!empty($customFields["flizpay_discount_applied"])) {
                $this->logger->info(
                    "Duplicate webhook detected, discount already applied",
                    [
                        "orderId" => $orderId,
                        "previousDiscount" =>
                            $customFields["flizpay_discount_applied"],
                    ],
                );
                return new JsonResponse(["success" => true], Response::HTTP_OK);
            }

            // Apply the discount BEFORE marking as paid, because the paid state
            // transition triggers Shopware's order confirmation email.
            // The email must include the updated totals with the discount applied.
            if (isset($data["originalAmount"]) && isset($data["amount"])) {
                $discount =
                    (float) $data["originalAmount"] - (float) $data["amount"];

                $this->logger->info("Discount fields present in webhook", [
                    "orderId" => $orderId,
                    "originalAmount" => $data["originalAmount"],
                    "amount" => $data["amount"],
                    "calculatedDiscount" => $discount,
                ]);

                if ($discount > 0) {
                    $this->logger->info("Applying discount to order", [
                        "orderId" => $orderId,
                        "discount" => $discount,
                    ]);

                    $this->applyDiscountToOrder(
                        $order,
                        $data,
                        $discount,
                        $context,
                    );
                } else {
                    $this->logger->warning("No discount detected", [
                        "orderId" => $orderId,
                        "originalAmount" => $data["originalAmount"],
                        "amount" => $data["amount"],
                        "discount" => $discount,
                    ]);
                }
            } else {
                $this->logger->warning(
                    "Discount fields missing from webhook payload",
                    [
                        "orderId" => $orderId,
                        "hasOriginalAmount" => isset($data["originalAmount"]),
                        "hasAmount" => isset($data["amount"]),
                        "payload" => $data,
                    ],
                );
            }

            // Mark as paid AFTER the discount is applied so the confirmation
            // email (triggered by this state change) reflects the correct total
            try {
                $this->transactionStateHandler->paid(
                    $transaction->getId(),
                    $context,
                );
                $this->logger->info("Transaction marked as paid", [
                    "orderId" => $orderId,
                    "transactionId" => $transaction->getId(),
                    "orderAmountTotal" => $order->getAmountTotal(),
                ]);
            } catch (IllegalTransitionException $e) {
                $this->logger->info(
                    "Transaction already paid, skipping state transition",
                    [
                        "orderId" => $orderId,
                        "transactionId" => $transaction->getId(),
                    ],
                );
            }

            $this->logger->info("Payment completed successfully", [
                "orderId" => $orderId,
                "transactionId" => $transactionId,
            ]);

            return new JsonResponse(["success" => true], Response::HTTP_OK);
        } catch (\Throwable $e) {
            $this->logger->error("Failed to process payment webhook", [
                "orderId" => $orderId,
                "error" => $e->getMessage(),
                "trace" => $e->getTraceAsString(),
            ]);

            $this->sentryReporter->report($e, [
                "orderId" => $orderId,
            ]);

            return new JsonResponse(
                ["error" => "Processing failed"],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }

    /**
     * Apply the FLIZpay discount to an order (matching WooCommerce behavior)
     *
     * This adds a credit/discount line item to show the FLIZ discount as a separate row
     * (like WooCommerce's "Rabatt" line), and updates the order total accordingly.
     * The original product prices remain unchanged - only a discount line is added.
     *
     * @param OrderEntity $order
     * @param array $data
     * @param float $discount
     * @param Context $context
     *
     * @since 1.1.0
     */
    private function applyDiscountToOrder(
        OrderEntity $order,
        array $data,
        float $discount,
        Context $context,
    ): void {
        $originalAmount = (float) $data["originalAmount"];
        $finalAmount = (float) $data["amount"];
        $currency = $data["currency"] ?? "EUR";

        // Calculate discount percentage
        $discountPercent = ($discount / $originalAmount) * 100;

        // Get the original price object to preserve tax information
        $originalPrice = $order->getPrice();
        $taxStatus = $originalPrice->getTaxStatus();

        // Distribute discount proportionally across all tax rates
        // e.g. if order is 60% at 7% VAT and 40% at 19% VAT,
        // the discount is split 60/40 between those rates
        $calculatedTaxes = $originalPrice->getCalculatedTaxes();
        $totalGross = $originalPrice->getTotalPrice();

        $perRateDiscounts = [];
        $totalDiscountNet = 0.0;
        $totalDiscountTax = 0.0;

        foreach ($calculatedTaxes as $tax) {
            $rate = $tax->getTaxRate();
            $ratePrice = $tax->getPrice();

            $proportion = $totalGross > 0 ? $ratePrice / $totalGross : 0;
            $rateDiscount = round($discount * $proportion, 2);

            if ($taxStatus === "gross" && $rate > 0) {
                $rateNet = round($rateDiscount / (1 + $rate / 100), 2);
                $rateTax = round($rateDiscount - $rateNet, 2);
            } elseif ($taxStatus === "net" && $rate > 0) {
                $rateNet = $rateDiscount;
                $rateTax = round(($rateDiscount * $rate) / 100, 2);
            } else {
                $rateNet = $rateDiscount;
                $rateTax = 0.0;
            }

            $perRateDiscounts[] = [
                "taxRate" => $rate,
                "discount" => $rateDiscount,
                "discountNet" => $rateNet,
                "discountTax" => $rateTax,
                "proportion" => $proportion,
            ];

            $totalDiscountNet += $rateNet;
            $totalDiscountTax += $rateTax;
        }

        // Fix rounding residual: independently rounded per-rate discounts
        // may not sum exactly to $discount (e.g. 9.99 instead of 10.00).
        // Assign the remainder to the last bucket to keep the price object consistent.
        if (count($perRateDiscounts) > 0) {
            $allocatedDiscount = array_sum(
                array_column($perRateDiscounts, "discount"),
            );
            $residual = round($discount - $allocatedDiscount, 2);

            if ($residual !== 0.0) {
                $this->logger->info(
                    "Rounding residual detected in discount distribution",
                    [
                        "orderId" => $order->getId(),
                        "discount" => $discount,
                        "allocatedDiscount" => $allocatedDiscount,
                        "residual" => $residual,
                        "appliedToBucket" =>
                            $perRateDiscounts[count($perRateDiscounts) - 1][
                                "taxRate"
                            ] . "%",
                    ],
                );

                $last = &$perRateDiscounts[count($perRateDiscounts) - 1];
                $oldNet = $last["discountNet"];
                $oldTax = $last["discountTax"];
                $last["discount"] += $residual;

                $rate = $last["taxRate"];
                if ($taxStatus === "gross" && $rate > 0) {
                    $last["discountNet"] = round(
                        $last["discount"] / (1 + $rate / 100),
                        2,
                    );
                    $last["discountTax"] = round(
                        $last["discount"] - $last["discountNet"],
                        2,
                    );
                } elseif ($taxStatus === "net" && $rate > 0) {
                    $last["discountNet"] = $last["discount"];
                    $last["discountTax"] = round(
                        ($last["discount"] * $rate) / 100,
                        2,
                    );
                } else {
                    $last["discountNet"] = $last["discount"];
                    $last["discountTax"] = 0.0;
                }

                $totalDiscountNet += $last["discountNet"] - $oldNet;
                $totalDiscountTax += $last["discountTax"] - $oldTax;
                unset($last);
            }
        }

        $this->logger->info("Applying discount to order", [
            "orderId" => $order->getId(),
            "originalAmount" => $originalAmount,
            "finalAmount" => $finalAmount,
            "discount" => $discount,
            "totalDiscountNet" => $totalDiscountNet,
            "totalDiscountTax" => $totalDiscountTax,
            "discountPercent" => $discountPercent,
            "perRateDiscounts" => $perRateDiscounts,
            "taxStatus" => $taxStatus,
        ]);

        // Get the next position number for the line item
        $lineItems = $order->getLineItems();
        $maxPosition = 0;
        if ($lineItems) {
            foreach ($lineItems as $lineItem) {
                if ($lineItem->getPosition() > $maxPosition) {
                    $maxPosition = $lineItem->getPosition();
                }
            }
        }

        // Build tax rules with rounding residual correction (must sum to 100%)
        $creditTaxRules = array_map(
            fn($r) => [
                "taxRate" => $r["taxRate"],
                "percentage" => round($r["proportion"] * 100, 2),
            ],
            $perRateDiscounts,
        );
        if (count($creditTaxRules) > 0) {
            $pctSum = array_sum(array_column($creditTaxRules, "percentage"));
            $pctResidual = round(100 - $pctSum, 2);

            if ($pctResidual !== 0.0) {
                $this->logger->info(
                    "Rounding residual detected in taxRules percentages",
                    [
                        "orderId" => $order->getId(),
                        "percentageSum" => $pctSum,
                        "residual" => $pctResidual,
                        "appliedToBucket" =>
                            $creditTaxRules[count($creditTaxRules) - 1][
                                "taxRate"
                            ] . "%",
                    ],
                );

                $creditTaxRules[count($creditTaxRules) - 1][
                    "percentage"
                ] += $pctResidual;
            }
        }

        // Create a credit line item for the discount (negative amount)
        // This matches WooCommerce's "Rabatt" display
        $creditLineItemId = Uuid::randomHex();
        $creditLineItem = [
            "id" => $creditLineItemId,
            "orderId" => $order->getId(),
            "identifier" => "flizpay-discount-" . $order->getId(),
            "referencedId" => null,
            "productId" => null,
            "quantity" => 1,
            "label" => $this->getDiscountLabel($order, $discountPercent),
            "type" => LineItem::CREDIT_LINE_ITEM_TYPE,
            "good" => false,
            "removable" => false,
            "stackable" => false,
            "position" => $maxPosition + 1,
            "states" => [],
            // Price with negative values for discount, split across tax rates
            "price" => [
                "unitPrice" => -$discount,
                "totalPrice" => -$discount,
                "quantity" => 1,
                "calculatedTaxes" => array_map(
                    fn($r) => [
                        "tax" => -$r["discountTax"],
                        "taxRate" => $r["taxRate"],
                        "price" => -$r["discount"],
                    ],
                    $perRateDiscounts,
                ),
                "taxRules" => $creditTaxRules,
            ],
            "payload" => [
                "flizpay_discount" => true,
                "discount_percent" => round($discountPercent, 2),
                "original_amount" => $originalAmount,
            ],
        ];

        // Add the credit line item
        $this->orderLineItemRepository->create([$creditLineItem], $context);

        // Update the order's total price
        // The new total is: original total + credit (negative discount)
        $originalNet = $originalPrice->getNetPrice();
        $originalTotal = $originalPrice->getTotalPrice();
        $originalPositionPrice = $originalPrice->getPositionPrice();

        // Calculate new totals (subtract discount)
        $newTotal = round($originalTotal - $discount, 2);
        $newNet = round($originalNet - $totalDiscountNet, 2);
        $newPositionPrice = round($originalPositionPrice - $discount, 2);

        // Recalculate taxes — reduce each rate's bucket by its share of the discount
        $newTaxesData = [];
        foreach ($calculatedTaxes as $tax) {
            $rate = $tax->getTaxRate();

            // Find matching per-rate discount
            $rateData = null;
            foreach ($perRateDiscounts as $rd) {
                if ($rd["taxRate"] === $rate) {
                    $rateData = $rd;
                    break;
                }
            }

            $newTaxesData[] = [
                "tax" => round(
                    $tax->getTax() - ($rateData["discountTax"] ?? 0),
                    2,
                ),
                "taxRate" => $rate,
                "price" => round(
                    $tax->getPrice() - ($rateData["discount"] ?? 0),
                    2,
                ),
            ];
        }

        // Build the new price object
        $newPriceData = [
            "netPrice" => $newNet,
            "totalPrice" => $newTotal,
            "positionPrice" => $newPositionPrice,
            "rawTotal" => $newTotal,
            "taxStatus" => $taxStatus,
            "calculatedTaxes" => $newTaxesData,
            "taxRules" => array_map(
                fn($rule) => [
                    "taxRate" => $rule->getTaxRate(),
                    "percentage" => $rule->getPercentage(),
                ],
                $originalPrice->getTaxRules()->getElements(),
            ),
        ];

        // Update the order with new price and custom fields
        $orderUpdateData = [
            [
                "id" => $order->getId(),
                "price" => $newPriceData,
                "customFields" => [
                    "flizpay_discount_applied" => $discount,
                    "flizpay_discount_percent" => round($discountPercent, 2),
                    "flizpay_discount_currency" => $currency,
                    "flizpay_original_amount" => $originalAmount,
                    "flizpay_credit_line_item_id" => $creditLineItemId,
                ],
            ],
        ];

        $this->orderRepository->update($orderUpdateData, $context);

        $this->logger->info("FLIZ Discount Applied", [
            "orderId" => $order->getId(),
            "creditLineItemId" => $creditLineItemId,
            "originalAmount" => $originalAmount,
            "finalAmount" => $finalAmount,
            "newTotal" => $newTotal,
            "newNet" => $newNet,
            "discount" => $discount,
            "discountPercent" => round($discountPercent, 2),
            "currency" => $currency,
        ]);
    }

    /**
     * The customer-facing label of the discount line, in the language the order was placed in.
     *
     * A locale without its own snippet set falls back to the shop's, which is how Shopware
     * resolves any other storefront snippet.
     *
     * @since 1.1.0
     */
    private function getDiscountLabel(
        OrderEntity $order,
        float $discountPercent,
    ): string {
        return $this->translator->trans(
            "flizpay.order.discountLineItem",
            ["%percent%" => (string) round($discountPercent)],
            null,
            $order->getLanguage()?->getLocale()?->getCode(),
        );
    }
}
