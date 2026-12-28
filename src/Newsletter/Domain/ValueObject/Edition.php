<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\ValueObject;

/**
 * Which daily newsletter a subscription is to. Each edition is the top 10 of
 * one publisher list, so the values are the lists' (see PublisherList).
 *
 * An address subscribes to each edition separately: one row, one confirmation
 * and one unsubscribe link per edition.
 */
enum Edition: string
{
    case FrenchMedia = 'fr';
    case CoopMedias = 'coop-medias';
    // One letter, the top 10 of both lists together.
    case FrenchAndCoopMedias = 'fr-coop-medias';
    case UsMedia = 'us';

    public static function fromForm(mixed $value): self
    {
        if ($value === null || $value === '') {
            return self::FrenchMedia;
        }

        if (!is_string($value)) {
            throw new InvalidEdition('(non-string)');
        }

        return self::tryFrom($value) ?? throw new InvalidEdition($value);
    }

    /**
     * What a sign-up form asks for: one edition, "both", or a list of them.
     *
     * @return list<self> in declaration order, each once
     */
    public static function listFromForm(mixed $value): array
    {
        // Two letters, one per list.
        if ($value === 'both') {
            return [self::FrenchMedia, self::CoopMedias];
        }

        $asked = array_map(self::fromForm(...), is_array($value) ? array_values($value) : [$value]);

        return array_values(array_filter(self::cases(), static fn(self $edition): bool => in_array($edition, $asked, true)));
    }

    /** The language this edition's letter is written in, as BCP 47. */
    public function language(): string
    {
        return match ($this) {
            self::UsMedia => 'en',
            default => 'fr',
        };
    }

    /** The locale its dates are spelled in. */
    public function locale(): string
    {
        return match ($this) {
            self::UsMedia => 'en_US',
            default => 'fr_FR',
        };
    }

    /** "Vous êtes abonné·e à …" */
    public function newsletterName(): string
    {
        return match ($this) {
            self::FrenchMedia => "la lettre d'information des médias français",
            self::CoopMedias => "notre lettre d'information dédiée à Coop-médias (coop-medias.org)",
            self::FrenchAndCoopMedias => "la lettre d'information des médias français et de Coop-médias",
            self::UsMedia => 'our daily letter on the US media',
        };
    }

    /**
     * The line a letter opens with. The whole sentence, not a fragment: word
     * order differs between languages, so there is nothing to substitute into.
     */
    public function headline(string $date): string
    {
        return $this->language() === 'en'
            ? sprintf('Top 10 posts by US newsrooms, most reposted on Bluesky on %s', $date)
            : sprintf(
                'Top 10 des publications %s les plus relayées sur Bluesky le %s',
                $this->publishers(),
                $date,
            );
    }

    /** What the letter calls the site it came from, and where that is. */
    /**
     * Where the letter sends a reader for the full review.
     *
     * The French editions link to the site root, not to /fr-FR: the root
     * answers today and redirects to the prefixed address once the site's
     * edition-prefix work ships, so it is right on both sides of that
     * deploy. The US edition has no unprefixed address to fall back on and
     * needs none — it ships with its own prefix.
     */
    public function siteUrl(): string
    {
        return $this->language() === 'en'
            ? 'https://revue-de-presse.org/en-US'
            : 'https://revue-de-presse.org';
    }

    public function fullReviewInvitation(): string
    {
        return $this->language() === 'en' ? 'Read the full review:' : 'Voir la revue de presse complète :';
    }

    public function subscriptionNotice(): string
    {
        return $this->language() === 'en'
            ? sprintf('You are receiving this email because you subscribed to %s.', $this->newsletterName())
            : sprintf("Vous recevez ce courriel parce que vous êtes abonné·e à %s.", $this->newsletterName());
    }

    public function unsubscribeLabel(): string
    {
        return $this->language() === 'en' ? 'Unsubscribe' : 'Se désabonner';
    }

    /** The confirmation mail's wording, for the editions asked for at once. */
    public function confirmationSubject(): string
    {
        return $this->language() === 'en'
            ? 'Confirm your email address — Revue de presse'
            : 'Confirmez votre adresse e-mail — Revue de presse';
    }

    /** What joins two newsletter names in a sentence. */
    public function conjunction(): string
    {
        return $this->language() === 'en' ? ' and ' : ' et ';
    }

    /** The plain-text unsubscribe line, punctuated as its language wants. */
    public function unsubscribeLine(string $url): string
    {
        return $this->language() === 'en'
            ? sprintf('%s: %s', $this->unsubscribeLabel(), $url)
            : sprintf('%s : %s', $this->unsubscribeLabel(), $url);
    }

    /** "Top 10 des publications … les plus relayées sur Bluesky" */
    public function publishers(): string
    {
        return match ($this) {
            self::FrenchMedia => 'des médias français',
            self::CoopMedias => 'des médias de Coop-médias',
            self::FrenchAndCoopMedias => 'des médias français et de Coop-médias',
            self::UsMedia => 'by US newsrooms',
        };
    }

    public function subject(string $dateFr): string
    {
        return match ($this) {
            self::FrenchMedia => sprintf('Revue de presse — %s', $dateFr),
            self::CoopMedias => sprintf('Revue de presse Coop-médias — %s', $dateFr),
            self::FrenchAndCoopMedias => sprintf('Revue de presse, médias français et Coop-médias — %s', $dateFr),
            self::UsMedia => sprintf('Revue de presse — %s', $dateFr),
        };
    }
}
