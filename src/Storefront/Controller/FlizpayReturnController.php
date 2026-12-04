<?php declare(strict_types=1);

namespace FLIZpay\FlizpayForShopware\Storefront\Controller;

use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ["_routeScope" => ["storefront"]])]
class FlizpayReturnController extends StorefrontController
{
    public function __construct(
        private readonly EntityRepository $transactionRepository,
    ) {}

    #[Route(
        path: "/flizpay/return/{transactionId}/{attemptId}",
        name: "frontend.flizpay.return",
        requirements: [
            "transactionId" => "[a-f0-9]{32}",
            "attemptId" => "[a-f0-9]{32}",
        ],
        methods: ["GET"],
    )]
    public function paymentReturn(
        string $transactionId,
        string $attemptId,
        SalesChannelContext $context,
    ): RedirectResponse {
        $transaction = $this->transactionRepository
            ->search(new Criteria([$transactionId]), $context->getContext())
            ->first();
        $payment = $transaction?->getCustomFields()["flizpay_payment"] ?? null;
        if (!$payment || !hash_equals($payment["id"], $attemptId)) {
            throw $this->createNotFoundException();
        }
        return new RedirectResponse($payment["returnUrl"]);
    }
}
