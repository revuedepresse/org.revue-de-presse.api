<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Http;

use App\Security\Infrastructure\Http\ClientAddressKey;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class PublicRateLimitListener
{
    public function __construct(
        private readonly RateLimiterFactory $newsletterPublicLimiter,
        private readonly RateLimiterFactory $newsletterUnsubscribePostLimiter,
        private readonly RateLimiterFactory $newsletterSubscribePostLimiter,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        // The router matches the decoded path, so the budget is chosen on it too.
        $path = rawurldecode($request->getPathInfo());
        if (!str_starts_with($path, '/newsletter/')) {
            return;
        }
        $factory = match (true) {
            $request->isMethod('POST') && str_contains($path, '/unsubscribe/') => $this->newsletterUnsubscribePostLimiter,
            $request->isMethod('POST') && $path === '/newsletter/subscribe' => $this->newsletterSubscribePostLimiter,
            default => $this->newsletterPublicLimiter,
        };

        try {
            $limit = $factory->create(ClientAddressKey::of($request))->consume();
        } catch (\Throwable $exception) {
            $this->logger->warning('rate-limit-fail-open', ['error' => $exception->getMessage()]);

            return;
        }

        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            $event->setResponse(new Response('Too Many Requests', 429, ['Retry-After' => (string) $retryAfter]));
        }
    }
}
