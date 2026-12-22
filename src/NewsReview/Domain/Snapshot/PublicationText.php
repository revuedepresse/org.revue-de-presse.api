<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

/**
 * A publication's text as the collector stored it: base64 over the quoted form.
 *
 * Stored snapshots carry that quoted form decoded one step, escapes and
 * surrounding quote included. Reading a post from the database has to stop at
 * the same step, or the running day would be shaped unlike every settled one.
 */
final class PublicationText
{
    public static function decode(?string $stored): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }

        $decoded = base64_decode($stored, true);
        if ($decoded === false || !mb_check_encoding($decoded, 'UTF-8')) {
            return $stored;
        }

        return $decoded;
    }
}
