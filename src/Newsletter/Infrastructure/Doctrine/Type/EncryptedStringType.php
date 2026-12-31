<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Doctrine\Type;

use App\Newsletter\Infrastructure\Crypto\StaticEncryptionKey;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;

final class EncryptedStringType extends Type
{
    public const NAME = 'newsletter_encrypted_string';

    private static ?StaticEncryptionKey $key = null;

    public static function injectKey(StaticEncryptionKey $key): void
    {
        self::$key = $key;
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getBlobTypeDeclarationSQL($column);
    }

    public function getBindingType(): ParameterType
    {
        return ParameterType::LARGE_OBJECT;
    }

    public function convertToDatabaseValue($value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }
        if (self::$key === null) {
            throw new \LogicException('EncryptedStringType not initialised; call injectKey() at boot.');
        }
        return self::encrypt((string) $value, self::$key->next() ?? self::$key->primary());
    }

    public static function encrypt(string $plain, string $key): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, '', $nonce, $key);
    }

    /** Null when this key does not open the value. */
    public static function decrypt(string $raw, string $key): ?string
    {
        $nonce = substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        if (strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            return null;
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, '', $nonce, $key);

        return $plain === false ? null : $plain;
    }

    public function convertToPHPValue($value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }
        if (self::$key === null) {
            throw new \LogicException('EncryptedStringType not initialised; call injectKey() at boot.');
        }
        $raw = is_resource($value) ? stream_get_contents($value) : (string) $value;
        $plain = self::decrypt($raw, self::$key->primary());
        if ($plain === null && self::$key->next() !== null) {
            $plain = self::decrypt($raw, self::$key->next());
        }
        if ($plain === null) {
            throw new \RuntimeException('newsletter_encrypted_string: decryption failed');
        }
        return $plain;
    }
}
