<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Http;

use App\Newsletter\Domain\Service\ConfirmationMailAllowance;
use App\Newsletter\Domain\Service\SubscriberEnroller;
use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\EmailAddress;
use App\Newsletter\Infrastructure\Logging\AddressMasker;
use App\Newsletter\Infrastructure\Mail\ConfirmationMailer;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enrols and mails once the response has left, so neither its content nor its
 * timing depends on whether the address was already subscribed.
 */
final class DeferredSignUps implements EventSubscriberInterface
{
    /** @var list<array{EmailAddress, list<Edition>}> */
    private array $pending = [];

    public function __construct(
        private readonly SubscriberEnroller $enroller,
        private readonly ConfirmationMailAllowance $allowance,
        private readonly ConfirmationMailer $mailer,
        private readonly LoggerInterface $newsletterLogger,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'process'];
    }

    /** @param list<Edition> $editions */
    public function defer(EmailAddress $email, array $editions): void
    {
        $this->pending[] = [$email, $editions];
    }

    public function process(): void
    {
        $signUps = $this->pending;
        $this->pending = [];

        foreach ($signUps as [$email, $editions]) {
            try {
                $this->signUp($email, $editions);
            } catch (\Throwable $e) {
                $this->newsletterLogger->error('newsletter sign-up failed', [
                    'email' => (string) $email,
                    'error' => AddressMasker::mask($e->getMessage()),
                ]);
            }
        }
    }

    /** @param list<Edition> $editions */
    private function signUp(EmailAddress $email, array $editions): void
    {
        $tokensByEdition = [];
        foreach ($editions as $edition) {
            $outcome = $this->enroller->enrol($email, SubscribeController::ENROLLED_BY, $edition);
            if ($outcome->confirmToken !== null && $this->allowance->take($email, $edition)) {
                $tokensByEdition[] = [$edition, $outcome->confirmToken->value()];
            }
        }

        if ($tokensByEdition !== []) {
            $this->mailer->sendForEditions($email, $tokensByEdition);
        }
    }
}
