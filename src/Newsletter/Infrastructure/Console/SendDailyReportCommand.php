<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Console;

use App\Newsletter\Domain\Service\HighlightView;
use App\Newsletter\Domain\ValueObject\OpaqueToken;
use App\Newsletter\Domain\ValueObject\EmailAddress;
use App\Newsletter\Domain\Entity\Subscriber;
use Symfony\Component\Uid\Ulid;
use App\Newsletter\Domain\Repository\SubscriberRepository;
use App\Newsletter\Domain\Service\DailyHighlightsSource;
use App\Newsletter\Domain\Service\DailyReportRenderer;
use App\Newsletter\Domain\Service\PublishedEditions;
use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Domain\ValueObject\InvalidEdition;
use App\Newsletter\Infrastructure\Config\NewsletterConfig;
use App\Newsletter\Infrastructure\Logging\AddressMasker;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;
use Throwable;

#[AsCommand('newsletter:send-daily', 'Send the day\'s newsletter to active subscribers')]
final class SendDailyReportCommand extends Command
{
    public function __construct(
        private readonly SubscriberRepository $repo,
        private readonly DailyHighlightsSource $highlights,
        private readonly DailyReportRenderer $renderer,
        private readonly MailerInterface $mailer,
        private readonly NewsletterConfig $config,
        private readonly LockFactory $newsletterLockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly PublishedEditions $publishedEditions,
    ) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('date', null, InputOption::VALUE_REQUIRED, 'YYYY-MM-DD (default: yesterday in configured TZ)');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE);
        $this->addOption('edition', null, InputOption::VALUE_REQUIRED, 'fr|coop-medias|fr-coop-medias|us (default: every edition)');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'Send one preview to this address instead of the subscribers');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tz = new \DateTimeZone($this->config->timezone);
        $date = $input->getOption('date')
            ? new \DateTimeImmutable((string) $input->getOption('date'), $tz)
            : $this->clock->now()->setTimezone($tz)->modify('-1 day');
        $dateKey = $date->format('Y-m-d');

        try {
            $asked = $input->getOption('edition') !== null
                ? [Edition::fromForm($input->getOption('edition'))]
                : Edition::cases();
        } catch (InvalidEdition $e) {
            $io->error($e->getMessage());
            return Command::INVALID;
        }

        $previewTo = $input->getOption('to');
        if ($previewTo !== null && filter_var((string) $previewTo, FILTER_VALIDATE_EMAIL) === false) {
            $io->error(sprintf('%s is not an address a preview can be sent to.', (string) $previewTo));
            return 2;
        }

        $editions = $this->publishedEditions->only($asked);

        $skippedEditions = array_filter($asked, static fn (Edition $e): bool => !in_array($e, $editions, true));

        foreach ($skippedEditions as $skipped) {
            $io->note(sprintf('%s is not published yet; skipping it.', $skipped->value));
        }

        // Each edition is sent on its own: one with no highlights or failed
        // sends does not hold back the others. The worst outcome is the exit code.
        $exit = Command::SUCCESS;
        foreach ($editions as $edition) {
            $exit = max($exit, $this->sendEdition($edition, $date, $dateKey, (bool) $input->getOption('dry-run'), $io, $previewTo === null ? null : (string) $previewTo));
        }

        return $exit;
    }

    private function sendEdition(Edition $edition, \DateTimeImmutable $date, string $dateKey, bool $dryRun, SymfonyStyle $io, ?string $previewTo = null): int
    {
        $label = sprintf('%s %s', $dateKey, $edition->value);
        // A preview is one letter to one address: it holds nothing back from
        // the day's run and nothing of the day's run holds it back.
        $lock = $previewTo === null
            ? $this->newsletterLockFactory->createLock(sprintf('newsletter.daily.%s.%s', $dateKey, $edition->value))
            : null;
        if ($lock !== null && !$lock->acquire()) {
            $io->warning(sprintf('Lock held for %s — already sent today or another run is in flight.', $label));
            return 1;
        }

        try {
            try {
                $views = $this->highlights->fetchTop10($date, $edition);
            } catch (\Throwable $e) {
                $this->logger->error('newsletter highlights fetch failed', ['date' => $dateKey, 'edition' => $edition->value, 'error' => $e->getMessage()]);
                $io->error(sprintf('%s: highlights fetch failed: %s', $label, $e->getMessage()));
                return 2;
            }
            if (count($views) === 0) {
                $io->warning('No highlights for ' . $label);
                return 2;
            }

            if ($previewTo !== null) {
                return $this->sendPreview($previewTo, $edition, $views, $date, $label, $dryRun, $io);
            }

            $sent = 0; $failed = 0; $considered = 0; $skipped = 0;
            foreach ($this->repo->iterateActive(200, $edition) as $sub) {
                $considered++;

                // The lock above only serializes concurrent runs; this is what
                // keeps a re-run (manual catch-up, double cron) from mailing
                // the same issue to the same subscriber twice.
                if ($sub->hasReceivedIssue($date)) {
                    $skipped++;
                    if ($dryRun) {
                        $io->writeln(sprintf('dry-run: %s already sent to %s', $label, $sub->email()));
                    }
                    continue;
                }

                $email = $this->renderer->render($sub, $views, $date);

                if ($dryRun) {
                    $io->writeln(sprintf('dry-run: would send %s to %s', $edition->value, $sub->email()));
                    continue;
                }

                try {
                    $this->mailer->send($email);
                    $sub->markSent($this->clock->now(), $date);
                    $this->repo->save($sub);
                    $sent++;
                } catch (Throwable $e) {
                    $failed++;
                    $this->logger->error('newsletter send failed', ['subscriber_id' => (string) $sub->id(), 'edition' => $edition->value, 'error' => AddressMasker::mask($e->getMessage())]);
                }
            }

            $io->success(sprintf('%s: %d sent, %d failed, %d skipped (already sent), %d considered', $label, $sent, $failed, $skipped, $considered));
            return $failed > 0 ? 3 : 0;
        } finally {
            $lock?->release();
        }
    }

    /**
     * One letter, to one address, for someone to look at. It is addressed to
     * a subscriber that is never stored: the letter's shape is the stored
     * one's, so what the preview shows is what a subscriber would receive,
     * unsubscribe link and all.
     *
     * @param HighlightView[] $views
     */
    private function sendPreview(string $to, Edition $edition, array $views, \DateTimeImmutable $date, string $label, bool $dryRun, SymfonyStyle $io): int
    {
        if ($dryRun) {
            $io->writeln(sprintf('dry-run: would send a preview of %s to %s', $label, $to));

            return 0;
        }

        try {
            $this->mailer->send($this->renderer->render($this->previewSubscriber($to, $edition), $views, $date));
        } catch (Throwable $e) {
            $this->logger->error('newsletter preview failed', ['to' => AddressMasker::mask($to), 'error' => AddressMasker::mask($e->getMessage())]);
            $io->error(sprintf('%s: the preview could not be sent: %s', $label, $e->getMessage()));

            return 3;
        }

        $io->success(sprintf('%s: a preview went to %s', $label, $to));

        return 0;
    }

    private function previewSubscriber(string $to, Edition $edition): Subscriber
    {
        return Subscriber::enrol(
            new Ulid(),
            EmailAddress::fromString($to),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            $this->clock->now()->modify('+1 day'),
            OpaqueToken::fromRawBytes(random_bytes(32)),
            'rdp-api',
            $this->clock->now(),
            $edition,
        );
    }
}
