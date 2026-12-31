<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Crypto;

/**
 * Seals the SHA-256 of an address with a secret before it is stored.
 *
 * A sealed value carries a prefix: sealing twice changes nothing, and rows
 * written before the key existed can be told apart. Without a key, hashes are
 * stored as they come.
 */
final class AddressHashKey
{
    public const SEAL = 'k1:';

    /** What fits the CHAR(64) columns beside the prefix: 244 bits. */
    private const DIGITS = 61;

    private readonly ?string $key;

    public function __construct(#[\SensitiveParameter] ?string $base64Key = null)
    {
        if ($base64Key === null || $base64Key === '') {
            $this->key = null;

            return;
        }

        $master = base64_decode($base64Key, true);
        if ($master === false || strlen($master) < 32) {
            throw new \RuntimeException('NEWSLETTER_ADDRESS_HASH_KEY must be base64-encoded 32+ bytes');
        }
        $this->key = hash_hkdf('sha256', $master, 32, 'newsletter-address-hash-v1');
    }

    public function isSet(): bool
    {
        return $this->key !== null;
    }

    public function seal(string $hash): string
    {
        if ($this->key === null || str_starts_with($hash, self::SEAL)) {
            return $hash;
        }

        return self::SEAL . substr(hash_hmac('sha256', $hash, $this->key), 0, self::DIGITS);
    }

    /**
     * Every form a row may hold this hash under.
     *
     * @return list<string>
     */
    public function storedForms(string $hash): array
    {
        return array_values(array_unique([$this->seal($hash), $hash]));
    }

    public function matches(string $stored, string $hash): bool
    {
        foreach ($this->storedForms($hash) as $form) {
            if (hash_equals($form, $stored)) {
                return true;
            }
        }

        return false;
    }
}
