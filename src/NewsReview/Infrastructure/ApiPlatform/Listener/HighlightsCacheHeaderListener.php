<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\ApiPlatform\Listener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class HighlightsCacheHeaderListener implements EventSubscriberInterface
{
    public function __construct(private readonly string $apiVersion)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onKernelResponse'];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request  = $event->getRequest();
        $response = $event->getResponse();

        $value = $request->attributes->get('_highlights_cache');
        if ($value === null) {
            return;
        }

        $response->headers->set('x-cache', (string) $value);
        $response->headers->set('x-api-version', $this->apiVersion);

        // A strictly-served payload names a day the request did not, so the
        // caller is told which one it got, and when it was computed.
        foreach (['_homepage_day' => 'x-homepage-day', '_homepage_computed_at' => 'x-homepage-computed-at'] as $attribute => $header) {
            $carried = $request->attributes->get($attribute);
            if ($carried !== null) {
                $response->headers->set($header, (string) $carried);
            }
        }
    }
}
