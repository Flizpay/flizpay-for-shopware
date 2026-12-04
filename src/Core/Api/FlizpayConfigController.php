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
        $data = json_decode($request->getContent(), true);
        $apiKey = $data["apiKey"] ?? "";
        if (!is_string($apiKey) || $apiKey === "" || !empty($data["salesChannelId"])) {
            return new JsonResponse([
                "success" => false,
                "message" => "Configure the API key under All sales channels.",
            ], 400);
        }

        $prefix = "FlizpayForShopware.config.";
        $previousApiKey = $this->systemConfigService->getString($prefix . "apiKey");
        $webhookKey = $this->systemConfigService->getString($prefix . "webhookKey");
        $previousWebhookKey = $webhookKey;
        $webhookUrl = $this->flizpayApiService->get_webhook_url();
        $unchanged = $apiKey === $previousApiKey
            && $webhookKey !== ""
            && $webhookUrl === $this->systemConfigService->getString($prefix . "webhookUrl");
        $webhookAlive = $unchanged && $this->systemConfigService->getBool($prefix . "webhookAlive");

        try {
            if (!$webhookAlive) {
                $this->systemConfigService->set($prefix . "apiKey", $apiKey);
                $this->systemConfigService->set($prefix . "webhookAlive", false);
                if ($apiKey !== $previousApiKey || $webhookKey === "") {
                    $webhookKey = $this->flizpayApiService->get_webhook_key();
                    if (!$webhookKey) {
                        throw new \RuntimeException("Failed to retrieve the webhook key.");
                    }
                    $this->systemConfigService->set($prefix . "webhookKey", $webhookKey);
                }

                $result = $this->flizpayApiService->generate_webhook_url();
                if (!$result) {
                    throw new \RuntimeException("Failed to register the webhook URL.");
                }
                $this->systemConfigService->set($prefix . "webhookUrl", $result["webhookUrl"]);
                if (!empty($result["businessId"])) {
                    $this->systemConfigService->set($prefix . "businessId", $result["businessId"]);
                }
                if ($apiKey !== $previousApiKey) {
                    $this->systemConfigService->set($prefix . "publicId", "");
                }
            }

            return new JsonResponse([
                "success" => true,
                "data" => [
                    "webhookUrl" => $webhookUrl,
                    "webhookAlive" => $webhookAlive,
                    "requiresWebhookTest" => !$webhookAlive,
                    "publicId" => $this->widgetService->ensurePublicId(null),
                ],
            ]);
        } catch (\Throwable $exception) {
            $this->systemConfigService->set($prefix . "apiKey", $previousApiKey);
            if ($apiKey !== $previousApiKey) {
                $this->systemConfigService->set($prefix . "webhookKey", $previousWebhookKey);
            }
            $this->logger->error("FLIZpay configuration failed", ["error" => $exception->getMessage()]);
            $this->sentryReporter->report($exception, ["step" => "configurePaymentGateway"]);

            return new JsonResponse([
                "success" => false,
                "message" => "Connection failed. The previously saved API key has been kept.",
            ], 502);
        }
    }
}
