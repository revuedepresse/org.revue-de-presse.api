<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Http;

use App\Studio\Domain\StudioRefusal;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

#[AsEventListener(priority: 64)]
final class RefusalListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $refusal = $event->getThrowable();
        if (!$refusal instanceof StudioRefusal) {
            return;
        }

        $event->allowCustomResponseCode();
        $event->setResponse(new JsonResponse(
            ['code' => $refusal->reason],
            $refusal->status,
            ['Cache-Control' => 'no-store'],
        ));
    }
}
