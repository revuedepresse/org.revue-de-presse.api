<?php
declare(strict_types=1);

namespace App\Newsletter\Domain\ValueObject;

final class EmailAddress
{
    /**
     * Reserved for documentation and testing by RFC 2606 and RFC 6761;
     * example.com/.net/.org also publish a null MX (RFC 7505).
     */
    private const RESERVED_DOMAINS = [
        'example.com',
        'example.net',
        'example.org',
        'example',
        'invalid',
        'localhost',
        'test',
    ];

    private function __construct(private readonly string $normalised)
    {
    }

    public static function fromString(string $raw): self
    {
        $normalised = strtolower(trim($raw));
        if ($normalised === '' || filter_var($normalised, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidEmailAddress(sprintf('not a valid email address: "%s"', $raw));
        }

        return new self($normalised);
    }

    public function value(): string
    {
        return $this->normalised;
    }

    public function unmask(): string
    {
        return $this->normalised;
    }

    /** Whether no mailbox can exist behind this address's domain. */
    public function hasReservedDomain(): bool
    {
        [, $domain] = explode('@', $this->normalised, 2);

        foreach (self::RESERVED_DOMAINS as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.' . $reserved)) {
                return true;
            }
        }

        return false;
    }

    public function hash(): string
    {
        return hash('sha256', $this->normalised);
    }

    /**
     * The mailbox this address delivers to, for counting mails: without its
     * +tag, and without the dots Gmail ignores. Never an identity.
     */
    public function mailboxHash(): string
    {
        [$local, $domain] = explode('@', $this->normalised, 2);
        $mailbox = explode('+', $local, 2)[0];

        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            $mailbox = str_replace('.', '', $mailbox);
            $domain = 'gmail.com';
        }

        return hash('sha256', $mailbox . '@' . $domain);
    }

    public function __toString(): string
    {
        [$local, $domain] = explode('@', $this->normalised, 2);
        $first = substr($local, 0, 1);

        return sprintf('%s***@%s', $first, $domain);
    }
}
