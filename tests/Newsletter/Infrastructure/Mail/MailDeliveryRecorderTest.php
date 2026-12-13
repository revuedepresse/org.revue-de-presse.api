<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Mail;

use App\Newsletter\Domain\Repository\MailDeliveryLog;
use App\Newsletter\Domain\ValueObject\MailDelivery;
use App\Newsletter\Domain\ValueObject\MailOutcome;
use App\Newsletter\Domain\ValueObject\MailPurpose;
use App\Newsletter\Infrastructure\Mail\MailDeliveryRecorder;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** What the fake log lets a test read back. */
interface RecordedDeliveries
{
    /** @return list<MailDelivery> */
    public function recorded(): array;
}

final class MailDeliveryRecorderTest extends TestCase
{
    public function test_it_reads_the_queue_identifier_the_receiving_server_answered_with(): void
    {
        // The one handle the other side will ask for when a message has to be
        // traced, and it exists nowhere once the connection closes.
        $debug = "< 250 2.0.0 Ok: queued as 4jn9Md0v6CzMcx\r\n";

        self::assertSame('4jn9Md0v6CzMcx', MailDeliveryRecorder::queueIdFrom($debug));
    }

    public function test_it_reads_a_queue_identifier_without_the_usual_sentence(): void
    {
        self::assertSame('B7A3C19F22', MailDeliveryRecorder::queueIdFrom("< 250 B7A3C19F22\r\n"));
    }

    public function test_it_reports_no_queue_identifier_rather_than_inventing_one(): void
    {
        self::assertNull(MailDeliveryRecorder::queueIdFrom(''));
        self::assertNull(MailDeliveryRecorder::queueIdFrom("< 220 smtp.example.com ready\r\n"));
    }

    public function test_a_sent_message_is_recorded_with_its_reason_and_recipient(): void
    {
        $log = $this->collector();
        $recorder = new MailDeliveryRecorder($log, $this->clockAt('2026-12-13 12:00:00'));

        $email = (new Email())
            ->from('contact@example.org')
            ->to('Reader <Someone@Example.COM>')
            ->subject('Confirmez votre adresse')
            ->text('.');
        $email->getHeaders()->addTextHeader(MailPurpose::HEADER, MailPurpose::Confirmation->value);
        $email->getHeaders()->addTextHeader('X-Rdp-Edition', 'fr-coop-medias');

        $sent = new SentMessage($email, new Envelope(new Address('contact@example.org'), [new Address('someone@example.com')]));
        $sent->appendDebug("< 250 2.0.0 Ok: queued as ABCDEF123456\r\n");

        $recorder->onSent(new SentMessageEvent($sent));

        self::assertCount(1, $log->recorded());
        $row = $log->recorded()[0];
        self::assertSame(MailOutcome::Sent, $row->outcome);
        self::assertSame(MailPurpose::Confirmation, $row->purpose);
        self::assertSame('fr-coop-medias', $row->edition);
        self::assertSame('ABCDEF123456', $row->remoteQueueId);
        self::assertNull($row->error);
    }

    public function test_the_recipient_is_stored_as_the_hash_the_subscriber_table_uses(): void
    {
        // Never a second, unencrypted copy of everybody's address — and the
        // same normalisation, or the row would not join to its subscriber.
        $log = $this->collector();
        $recorder = new MailDeliveryRecorder($log, $this->clockAt('2026-12-13 12:00:00'));

        $email = (new Email())->from('contact@example.org')->to('  Someone@Example.COM  ')->text('.');
        $sent = new SentMessage($email, new Envelope(new Address('contact@example.org'), [new Address('someone@example.com')]));

        $recorder->onSent(new SentMessageEvent($sent));

        self::assertSame(hash('sha256', 'someone@example.com'), $log->recorded()[0]->recipientHash);
    }

    public function test_a_message_with_no_stated_reason_is_recorded_as_unknown(): void
    {
        $log = $this->collector();
        $recorder = new MailDeliveryRecorder($log, $this->clockAt('2026-12-13 12:00:00'));

        $email = (new Email())->from('contact@example.org')->to('someone@example.com')->text('.');
        $sent = new SentMessage($email, new Envelope(new Address('contact@example.org'), [new Address('someone@example.com')]));

        $recorder->onSent(new SentMessageEvent($sent));

        self::assertSame(MailPurpose::Unknown, $log->recorded()[0]->purpose);
        self::assertNull($log->recorded()[0]->edition);
    }

    public function test_a_failure_is_recorded_with_the_reason_it_gave(): void
    {
        $log = $this->collector();
        $recorder = new MailDeliveryRecorder($log, $this->clockAt('2026-12-13 12:00:00'));

        $email = (new Email())->from('contact@example.org')->to('someone@example.com')->text('.');
        $email->getHeaders()->addTextHeader(MailPurpose::HEADER, MailPurpose::DailyReport->value);

        $recorder->onFailed(new FailedMessageEvent($email, new RuntimeException('Connection could not be established')));

        self::assertCount(1, $log->recorded());
        self::assertSame(MailOutcome::Failed, $log->recorded()[0]->outcome);
        self::assertSame(MailPurpose::DailyReport, $log->recorded()[0]->purpose);
        self::assertSame('Connection could not be established', $log->recorded()[0]->error);
        self::assertNull($log->recorded()[0]->remoteQueueId);
    }

    public function test_a_long_failure_reason_is_truncated_before_it_is_stored(): void
    {
        // An exception message can carry the address and the token; this row
        // is kept to be read, and the column has a width.
        $log = $this->collector();
        $recorder = new MailDeliveryRecorder($log, $this->clockAt('2026-12-13 12:00:00'));

        $email = (new Email())->from('contact@example.org')->to('someone@example.com')->text('.');
        $recorder->onFailed(new FailedMessageEvent($email, new RuntimeException(str_repeat('x', 900))));

        self::assertSame(500, mb_strlen((string) $log->recorded()[0]->error));
    }

    private function collector(): MailDeliveryLog&RecordedDeliveries
    {
        return new class implements MailDeliveryLog, RecordedDeliveries {
            /** @var list<MailDelivery> */
            private array $recorded = [];

            public function record(MailDelivery $delivery): void
            {
                $this->recorded[] = $delivery;
            }

            public function recorded(): array
            {
                return $this->recorded;
            }
        };
    }

    private function clockAt(string $when): ClockInterface
    {
        return new class($when) implements ClockInterface {
            public function __construct(private readonly string $when) {}

            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable($this->when);
            }
        };
    }
}
