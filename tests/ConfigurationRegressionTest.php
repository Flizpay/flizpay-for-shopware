<?php declare(strict_types=1);

use FLIZpay\FlizpayForShopware\Core\Api\FlizpayConfigController;
use FLIZpay\FlizpayForShopware\Service\{
    FlizpayApi,
    FlizpayApiService,
    FlizpaySentryReporter,
    FlizpayWidgetService,
};
use GuzzleHttp\{Client, HandlerStack, Middleware};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

final class ConfigurationRegressionTest extends TestCase
{
    private array $values;
    private array $requests = [];
    private string|false $webhookBaseUrl;

    protected function setUp(): void
    {
        $this->webhookBaseUrl = getenv("FLIZPAY_WEBHOOK_BASE_URL");
        putenv("FLIZPAY_WEBHOOK_BASE_URL");
        $this->values = [
            "apiKey" => "working-key",
            "webhookKey" => "existing-webhook-key",
            "webhookUrl" => "https://shop.example/flizpay/webhook",
            "webhookAlive" => true,
        ];
    }

    protected function tearDown(): void
    {
        putenv(
            $this->webhookBaseUrl === false
                ? "FLIZPAY_WEBHOOK_BASE_URL"
                : "FLIZPAY_WEBHOOK_BASE_URL=" . $this->webhookBaseUrl,
        );
    }

    private function save(
        string $url,
        array $responses,
        string $key = "working-key",
    ): object {
        $config = $this->createStub(SystemConfigService::class);
        $read = fn($key) => $this->values[
            str_replace("FlizpayForShopware.config.", "", $key)
        ] ?? null;
        $config->method("get")->willReturnCallback($read);
        $config
            ->method("getString")
            ->willReturnCallback(fn($key) => (string) $read($key));
        $config
            ->method("getBool")
            ->willReturnCallback(fn($key) => (bool) $read($key));
        $config
            ->method("set")
            ->willReturnCallback(function ($key, $value): void {
                $this->values[
                    str_replace("FlizpayForShopware.config.", "", $key)
                ] = $value;
            });
        $sentry = $this->createStub(FlizpaySentryReporter::class);
        $api = new FlizpayApi($config, new NullLogger(), $sentry, "6.7.15.1");
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));
        (new ReflectionProperty($api, "httpClient"))->setValue(
            $api,
            new Client(["handler" => $stack]),
        );
        $router = $this->createStub(RouterInterface::class);
        $router->method("generate")->willReturn($url);
        $controller = new FlizpayConfigController(
            $config,
            new FlizpayApiService($api, $router),
            new NullLogger(),
            $sentry,
            $this->createStub(FlizpayWidgetService::class),
        );
        return $controller->configurePaymentGateway(
            Request::create(
                "/",
                "POST",
                [],
                [],
                [],
                [],
                json_encode(["apiKey" => $key]),
            ),
            Context::createDefaultContext(),
        );
    }

    public function testSavingAnUnchangedConnectionDoesNotRotateItsKey(): void
    {
        $response = $this->save($this->values["webhookUrl"], [
            new Response(409),
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(
            json_decode($response->getContent(), true)["data"]["webhookAlive"],
        );
        self::assertSame("working-key", $this->values["apiKey"]);
        self::assertSame([], $this->requests);
    }

    public function testDomainChangeReusesTheWebhookKey(): void
    {
        $url = "https://new-shop.example/flizpay/webhook";
        $response = $this->save($url, [
            new Response(
                200,
                [],
                json_encode(["data" => ["webhookUrl" => $url]]),
            ),
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($url, $this->values["webhookUrl"]);
        self::assertSame("existing-webhook-key", $this->values["webhookKey"]);
        self::assertSame(
            "/business/edit",
            $this->requests[0]["request"]->getUri()->getPath(),
        );
        self::assertFalse($this->values["webhookAlive"]);
    }

    public function testRejectedConfigurationKeepsTheWorkingCredentials(): void
    {
        $response = $this->save(
            "https://new-shop.example/flizpay/webhook",
            [new Response(409)],
            "new-key",
        );
        self::assertSame(502, $response->getStatusCode());
        self::assertSame("working-key", $this->values["apiKey"]);
        self::assertSame("existing-webhook-key", $this->values["webhookKey"]);
        self::assertSame(
            "https://shop.example/flizpay/webhook",
            $this->values["webhookUrl"],
        );
    }
}
