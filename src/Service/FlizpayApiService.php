<?php declare(strict_types=1);

namespace FLIZpay\FlizpayForShopware\Service;

use Shopware\Core\Checkout\Order\OrderEntity;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

class FlizpayApiService
{
    private FlizpayApi $client;
    private RouterInterface $router;

    public function __construct(FlizpayApi $client, RouterInterface $router)
    {
        $this->client = $client;
        $this->router = $router;
    }

    public function get_webhook_key(): ?string
    {
        $response = $this->client->dispatch(
            "generate_webhook_key",
            null,
            false,
        );

        return $response["webhookKey"] ?? null;
    }

    public function get_webhook_url(): string
    {
        // Generate absolute URL with HTTPS
        $webhookUrl = $this->router->generate(
            "frontend.flizpay.webhook", // route name
            [],
            UrlGeneratorInterface::ABSOLUTE_URL, // generates full URL with domain
        );

        // Ensure HTTPS
        $webhookUrl = str_replace("http://", "https://", $webhookUrl);

        // Check if there's a custom webhook base URL configured (for Tailscale/ngrok/etc)
        // This allows overriding localhost URLs that aren't accessible externally
        $customBaseUrl = getenv("FLIZPAY_WEBHOOK_BASE_URL") ?: null;
        if ($customBaseUrl) {
            // Replace the base URL but keep the path
            $path = parse_url($webhookUrl, PHP_URL_PATH);
            $webhookUrl = rtrim($customBaseUrl, "/") . $path;
        }

        return $webhookUrl;
    }

    public function generate_webhook_url(): ?array
    {
        $webhookUrl = $this->get_webhook_url();
        $response = $this->client->dispatch(
            "edit_business",
            ["webhookUrl" => $webhookUrl],
            false,
        );

        // Validate response like WordPress does
        $webhookUrlResponse = $response["webhookUrl"] ?? null;

        if ($webhookUrlResponse !== $webhookUrl) {
            // API didn't save the webhook URL correctly
            return null;
        }

        return [
            "webhookUrl" => $webhookUrlResponse,
            "businessId" => $response["id"] ?? null,
        ];
    }

    public function fetch_public_id(): ?string
    {
        $response = $this->client->dispatch("fetch_public_id", null, false);

        return !empty($response["publicId"]) ? (string) $response["publicId"] : null;
    }

    public function create_transaction(
        OrderEntity $order,
        string $source,
        string $returnUrl,
        string $transactionId,
        string $attemptId,
    ): ?array {
        $orderCustomer = $order->getOrderCustomer();

        if (!$orderCustomer) {
            throw new \RuntimeException("Order customer not found", 401);
        }

        $customer = [
            "email" => $orderCustomer->getEmail(),
            "firstName" => $orderCustomer->getFirstName(),
            "lastName" => $orderCustomer->getLastName(),
        ];

        $currency = $order->getCurrency();
        if (!$currency) {
            throw new \RuntimeException("Order currency not found");
        }

        $body = [
            "amount" => $order->getAmountTotal(),
            "currency" => $currency->getIsoCode(),
            "externalId" => $order->getId(),
            "successUrl" => $returnUrl,
            "failureUrl" => $returnUrl,
            "customer" => $customer,
            "source" => $source,
            "metadata" => [
                "shopwareTransactionId" => $transactionId,
                "shopwarePaymentAttemptId" => $attemptId,
            ],
        ];

        return $this->client->dispatch("create_transaction", $body, false, [
            "Idempotency-Key" => $attemptId,
        ]);
    }

    public function fetch_transaction(string $reference): ?array
    {
        return $this->client->dispatch("fetch_transaction", ["reference" => $reference], false);
    }

    public function get_return_url(string $transactionId, string $attemptId): string
    {
        return $this->router->generate("frontend.flizpay.return", [
            "transactionId" => $transactionId,
            "attemptId" => $attemptId,
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
