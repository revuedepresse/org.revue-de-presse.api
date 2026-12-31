<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Mail;

use App\Newsletter\Domain\Repository\MailDeliveryLog;
use App\Newsletter\Domain\ValueObject\MailDelivery;
use App\Newsletter\Domain\ValueObject\MailOutcome;
use App\Newsletter\Domain\ValueObject\MailPurpose;
use App\Newsletter\Infrastructure\Logging\AddressMasker;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * Records what the transport said about every message this application sends.
 *
 * Before this existed there was no answer to "did that mail go out?". The
 * newsletter leaves through someone else's server, so the host's mail log
 * knows nothing, and the subscriber row recorded only that a token had been
 * minted — a subscriber stuck at `pending` looked identical whether the
 * confirmation was never sent or merely never clicked.
 *
 * Listening to the transport rather than wrapping each call means a sending
 * path added later is recorded without anyone remembering to.
 */
final class MailDeliveryRecorder implements EventSubscriberInterface
{
    public function __construct(
        private readonly MailDeliveryLog $log,
        private readonly ClockInterface $clock,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            SentMessageEvent::class => 'onSent',
            FailedMessageEvent::class => 'onFailed',
        ];
    }

    public function onSent(SentMessageEvent $event): void
    {
        $sent = $event->getMessage();
        $original = $sent->getOriginalMessage();

        $this->log->record(new MailDelivery(
            outcome: MailOutcome::Sent,
            purpose: $this->purposeOf($original),
            recipientHash: $this->recipientHash($original, $sent->getEnvelope()->getRecipients()),
            messageId: $sent->getMessageId() ?: null,
            remoteQueueId: self::queueIdFrom($sent->getDebug()),
            edition: $this->headerOf($original, 'X-Rdp-Edition'),
            error: null,
            occurredAt: $this->now(),
        ));
    }

    public function onFailed(FailedMessageEvent $event): void
    {
        $message = $event->getMessage();

        $this->log->record(new MailDelivery(
            outcome: MailOutcome::Failed,
            purpose: $this->purposeOf($message),
            recipientHash: $this->recipientHash($message, []),
            messageId: null,
            remoteQueueId: null,
            edition: $this->headerOf($message, 'X-Rdp-Edition'),
            // The message of the exception only: its trace can carry the
            // address and the token, and this row is kept to be read.
            error: mb_substr(AddressMasker::mask($event->getError()->getMessage()), 0, 500),
            occurredAt: $this->now(),
        ));
    }

    /**
     * The queue identifier the receiving server answered with, if it gave one.
     *
     * This is the single most useful thing in the whole exchange: it is what
     * the other side will ask for when a message has to be traced, and it
     * exists nowhere else once the connection closes.
     */
    public static function queueIdFrom(string $debug): ?string
    {
        if ($debug === '') {
            return null;
        }

        // "250 2.0.0 Ok: queued as 4jn9Md0v6CzMcx", and the shapes other
        // servers use for the same sentence.
        if (preg_match('/\b250[^\r\n]*?\bqueued as\s+([^\s\r\n]+)/i', $debug, $m) === 1) {
            return rtrim($m[1], '.');
        }

        if (preg_match('/\b250\s+(?:2\.0\.0\s+)?([A-Za-z0-9._-]{8,})\b/', $debug, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private function purposeOf(RawMessage $message): MailPurpose
    {
        return MailPurpose::fromHeader($this->headerOf($message, MailPurpose::HEADER));
    }

    private function headerOf(RawMessage $message, string $name): ?string
    {
        if (!$message instanceof Message) {
            return null;
        }

        $header = $message->getHeaders()->get($name);

        return $header?->getBodyAsString() ?: null;
    }

    /**
     * @param list<\Symfony\Component\Mime\Address> $envelopeRecipients
     */
    private function recipientHash(RawMessage $message, array $envelopeRecipients): string
    {
        $address = null;

        if ($message instanceof Message) {
            $to = $message->getHeaders()->get('To');
            $addresses = method_exists($to, 'getAddresses') ? $to->getAddresses() : [];
            $address = $addresses[0]->getAddress() ?? null;
        }

        if ($address === null && $envelopeRecipients !== []) {
            $address = $envelopeRecipients[0]->getAddress();
        }

        // The same normalisation EmailAddress applies, so this joins to the
        // subscriber row rather than sitting beside it unmatched.
        return hash('sha256', strtolower(trim((string) $address)));
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }
}
