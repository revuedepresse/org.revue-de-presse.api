<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\Service;

use App\Newsletter\Domain\Entity\Subscriber;
use App\Newsletter\Infrastructure\Config\NewsletterConfig;
use App\Newsletter\Domain\ValueObject\MailPurpose;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class DailyReportRenderer
{
    public function __construct(
        private readonly NewsletterConfig $config,
        private readonly bool $showsPictures = false,
    ) {}

    /**
     * @param HighlightView[] $highlights
     */
    public function render(Subscriber $recipient, array $highlights, \DateTimeImmutable $date): Email
    {
        $edition = $recipient->edition();
        $spelledDate = $this->formatDate($date, $edition->locale());
        $unsubUrl = $this->config->unsubscribeUrlInLanguage($edition->language(), $recipient->unsubToken()->value());

        $email = (new TemplatedEmail())
            ->from(new Address($this->config->fromEmail, $this->config->fromName))
            ->to(new Address($recipient->email()->unmask()))
            ->subject($edition->subject($spelledDate))
            ->htmlTemplate('newsletter/daily-report.html.twig')
            ->textTemplate('newsletter/daily-report.text.twig')
            ->context([
                'date'            => $spelledDate,
                'highlights'      => $highlights,
                'shows_pictures'  => $this->showsPictures,
                'unsubscribe_url' => $unsubUrl,
                'subject'         => $edition->subject($spelledDate),
                'newsletter_name' => $edition->newsletterName(),
                'language'        => $edition->language(),
                'headline'        => $edition->headline($spelledDate),
                'full_review'     => $edition->fullReviewInvitation(),
                'site_url'        => $edition->siteUrl(),
                'subscription_notice' => $edition->subscriptionNotice(),
                'unsubscribe_label'   => $edition->unsubscribeLabel(),
                'unsubscribe_line'    => $edition->unsubscribeLine($unsubUrl),
            ]);

        $email->getHeaders()->addTextHeader('List-Unsubscribe', sprintf('<%s>', $unsubUrl));
        $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
        $email->getHeaders()->addTextHeader('Precedence', 'bulk');
        $email->getHeaders()->addTextHeader('X-Mailer', 'Revue-de-presse');

        // Why this message exists, and for which edition, so the delivery
        // record can say more than that something was sent to somebody.
        $email->getHeaders()->addTextHeader(MailPurpose::HEADER, MailPurpose::DailyReport->value);
        $email->getHeaders()->addTextHeader('X-Rdp-Edition', $recipient->edition()->value);

        return $email;
    }

    private function formatDate(\DateTimeImmutable $date, string $locale): string
    {
        $fmt = new \IntlDateFormatter($locale, \IntlDateFormatter::LONG, \IntlDateFormatter::NONE, $this->config->timezone);
        return $fmt->format($date);
    }
}
