<?php declare(strict_types=1);

namespace FLIZpay\FlizpayForShopware\Core\Api;

use FLIZpay\FlizpayForShopware\Service\FlizpayApiService;
use FLIZpay\FlizpayForShopware\Service\FlizpayWidgetService;
use FLIZpay\FlizpayForShopware\Service\FlizpaySentryReporter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ["_routeScope" => ["api"]])]
class FlizpayConfigController extends AbstractController
{
    private SystemConfigService $systemConfigService;
    private FlizpayApiService $flizpayApiService;
    private LoggerInterface $logger;
    private FlizpaySentryReporter $sentryReporter;
    private FlizpayWidgetService $widgetService;

    public function __construct(
        SystemConfigService $systemConfigService,
        FlizpayApiService $flizpayApiService,
        LoggerInterface $logger,
        FlizpaySentryReporter $sentryReporter,
        FlizpayWidgetService $widgetService,
    ) {
        $this->systemConfigService = $systemConfigService;
        $this->flizpayApiService = $flizpayApiService;
        $this->logger = $logger;
        $this->sentryReporter = $sentryReporter;
        $this->widgetService = $widgetService;
    }

    /**
     * What the settings page needs to preview on-site messages with the real hosted script.
     */
    #[
        Route(
            path: "/api/_action/flizpay/widget-preview",
            name: "api.action.flizpay.widget_preview",
            defaults: ["_routeScope" => ["api"]],
            methods: ["GET"],
        ),
    ]
    public function widgetPreview(Request $request): JsonResponse
    {
        $salesChannelId = $request->query->get("salesChannelId") ?: null;

        return new JsonResponse([
            "scriptUrl" => $this->widgetService->getScriptUrl(),
            "publicId" => $this->widgetService->ensurePublicId($salesChannelId, true),
        ]);
    }

    /**
     * Configure payment gateway - called when admin saves settings
     * Follows WooCommerce plugin flow: generate_webhook_url -> get_webhook_key -> fetch_public_id
     */
    #[
        Route(
            path: "/api/_action/flizpay/configure-payment-gateway",
            name: "api.action.flizpay.configure_payment_gateway",
            defaults: ["_routeScope" => ["api"]],
            methods: ["POST"],
        ),
    ]
    public function configurePaymentGateway(
        Request $request,
        Context $context,
    ): JsonResponse {
        $this->logger->info("=== START: configurePaymentGateway ===");
        $previousConnection = [];

        try {
            $data = json_decode($request->getContent(), true);
            $apiKey = $data["apiKey"] ?? null;
            $salesChannelId = $data["salesChannelId"] ?? null;

            $this->logger->info("Received configuration request", [
                "hasApiKey" => !empty($apiKey),
                "apiKeyLength" => strlen($apiKey ?? ""),
                "salesChannelId" => $salesChannelId,
            ]);

            if (empty($apiKey)) {
                $this->logger->error("API key is missing from request");
                return new JsonResponse(
                    [
                        "success" => false,
                        "message" => "API key is required",
                    ],
                    400,
                );
            }

            foreach (["apiKey", "webhookKey", "webhookUrl", "webhookAlive"] as $key) {
                $previousConnection[$key] = $this->systemConfigService->get(
                    "FlizpayForShopware.config." . $key,
                    $salesChannelId,
                );
            }
            $apiKeyChanged = $apiKey !== $previousConnection["apiKey"];
            $hasWebhookKey = !empty($previousConnection["webhookKey"]);

            if (
                !$apiKeyChanged &&
                $hasWebhookKey &&
                $previousConnection["webhookAlive"] &&
                $previousConnection["webhookUrl"] ===
                    $this->flizpayApiService->get_webhook_url()
            ) {
                $this->logger->info("Connection unchanged, keeping it verified");
                return new JsonResponse([
                    "success" => true,
                    "message" => "Connection unchanged.",
                    "data" => [
                        "webhookUrl" => $previousConnection["webhookUrl"],
                        "webhookAlive" => true,
                        "requiresWebhookTest" => false,
                        "publicId" => $this->widgetService->ensurePublicId(
                            $salesChannelId,
                        ),
                    ],
                ]);
            }

            // Temporarily save API key for API calls
            $this->logger->info("Saving API key to config");
            $this->systemConfigService->set(
                "FlizpayForShopware.config.apiKey",
                $apiKey,
                $salesChannelId,
            );

            // Reset webhook status - safety measure like WordPress
            $this->logger->info("Resetting webhookAlive to false");
            $this->systemConfigService->set(
                "FlizpayForShopware.config.webhookAlive",
                false,
                $salesChannelId,
            );

            try {
                $this->logger->debug(
                    "Calling flizpayApiService->generate_webhook_url()",
                );
                $webhookResult = $this->flizpayApiService->generate_webhook_url();
                $this->logger->debug("generate_webhook_url() returned", [
                    "webhookResult" => $webhookResult,
                    "isEmpty" => empty($webhookResult),
                ]);

                if (empty($webhookResult)) {
                    throw new \RuntimeException(
                        "Failed to register webhook URL with Flizpay",
                    );
                }

                $webhookUrl = $webhookResult["webhookUrl"];
                $businessId = $webhookResult["businessId"] ?? null;

                $this->logger->info("Saving webhook URL to config", [
                    "webhookUrl" => $webhookUrl,
                ]);
                $this->systemConfigService->set(
                    "FlizpayForShopware.config.webhookUrl",
                    $webhookUrl,
                    $salesChannelId,
                );

                if ($businessId) {
                    $this->systemConfigService->set(
                        "FlizpayForShopware.config.businessId",
                        $businessId,
                        $salesChannelId,
                    );
                }
            } catch (\Exception $e) {
                $this->logger->error("Failed to register webhook URL", [
                    "error" => $e->getMessage(),
                    "trace" => $e->getTraceAsString(),
                ]);

                $this->sentryReporter->report($e, [
                    "step" => "generate_webhook_url",
                ]);

                $this->restorePreviousConnection(
                    $previousConnection,
                    $salesChannelId,
                );

                return new JsonResponse(
                    [
                        "success" => false,
                        "message" =>
                            "Failed to register webhook URL with Flizpay. Please check your API key.",
                        "error" => $e->getMessage(),
                    ],
                    401,
                );
            }

            if ($apiKeyChanged || !$hasWebhookKey) {
                try {
                    $this->logger->debug(
                        "Calling flizpayApiService->get_webhook_key()",
                    );
                    $webhookKey = $this->flizpayApiService->get_webhook_key();
                    $this->logger->debug("get_webhook_key() returned", [
                        "hasWebhookKey" => !empty($webhookKey),
                        "webhookKeyLength" => strlen($webhookKey ?? ""),
                    ]);

                    if (empty($webhookKey)) {
                        throw new \RuntimeException(
                            "Failed to retrieve webhook key from Flizpay",
                        );
                    }

                    $this->logger->info("Saving webhook key to config");
                    $this->systemConfigService->set(
                        "FlizpayForShopware.config.webhookKey",
                        $webhookKey,
                        $salesChannelId,
                    );
                } catch (\Exception $e) {
                    $this->logger->error("Failed to get webhook key", [
                        "error" => $e->getMessage(),
                        "trace" => $e->getTraceAsString(),
                    ]);

                    $this->sentryReporter->report($e, [
                        "step" => "get_webhook_key",
                    ]);

                    $this->restorePreviousConnection(
                        $previousConnection,
                        $salesChannelId,
                    );

                    return new JsonResponse(
                        [
                            "success" => false,
                            "message" =>
                                "Failed to authenticate with Flizpay API. Please check your API key.",
                            "error" => $e->getMessage(),
                        ],
                        401,
                    );
                }
            }

            // Step 3: Public id for on-site messaging (non-critical). A new key gets a fresh id.
            $this->systemConfigService->set("FlizpayForShopware.config.publicId", "", $salesChannelId);
            $publicId = $this->widgetService->ensurePublicId($salesChannelId);

            $this->logger->info("=== SUCCESS: All steps completed ===", [
                "webhookUrl" => $webhookUrl,
                "webhookAlive" => false,
                "requiresWebhookTest" => true,
            ]);

            return new JsonResponse([
                "success" => true,
                "message" =>
                    "Connection successful. Waiting for webhook verification...",
                "data" => [
                    "webhookUrl" => $webhookUrl,
                    "webhookAlive" => false, // Will be set to true by test webhook
                    "requiresWebhookTest" => true,
                    "publicId" => $publicId,
                ],
            ]);
        } catch (\Exception $e) {
            $this->logger->error(
                "=== FATAL ERROR: Unexpected error in configurePaymentGateway ===",
                [
                    "error" => $e->getMessage(),
                    "errorClass" => get_class($e),
                    "file" => $e->getFile(),
                    "line" => $e->getLine(),
                    "trace" => $e->getTraceAsString(),
                ],
            );

            $this->sentryReporter->report(
                $e,
                [
                    "step" => "configurePaymentGateway",
                ],
                "fatal",
            );

            $this->restorePreviousConnection(
                $previousConnection,
                $salesChannelId ?? null,
            );

            return new JsonResponse(
                [
                    "success" => false,
                    "message" => "An unexpected error occurred",
                    "error" => $e->getMessage(),
                ],
                500,
            );
        }
    }

    private function restorePreviousConnection(
        array $previousConnection,
        ?string $salesChannelId,
    ): void {
        foreach ($previousConnection as $key => $value) {
            $this->systemConfigService->set(
                "FlizpayForShopware.config." . $key,
                $value,
                $salesChannelId,
            );
        }
    }
}
