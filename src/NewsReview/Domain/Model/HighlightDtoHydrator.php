<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Model;

/**
 * Rebuilds DTOs from the arrays a cache holds. One implementation, because two
 * caches read the same rows back and a second copy of this would drift from
 * the first the day a field is added.
 */
final class HighlightDtoHydrator
{
    /**
     * @param  array<int, array<string, mixed>> $rows
     * @return array<int, HighlightDto>
     */
    public static function fromRows(array $rows): array
    {
        return array_map(
            static function (array $row): HighlightDto {
                $date = $row['date'] ?? null;
                if ($date instanceof \DateTimeImmutable) {
                    $dt = $date;
                } elseif (is_array($date) && isset($date['date'])) {
                    $dt = new \DateTimeImmutable((string) $date['date']);
                } else {
                    $dt = new \DateTimeImmutable((string) ($date ?? 'now'));
                }

                return new HighlightDto(
                    publicationId: (string) ($row['publicationId'] ?? ''),
                    screenName:    (string) ($row['screenName'] ?? ''),
                    avatarUrl:     isset($row['avatarUrl']) ? (string) $row['avatarUrl'] : null,
                    text:          (string) ($row['text'] ?? ''),
                    reposts:       (int) ($row['reposts'] ?? 0),
                    likes:         (int) ($row['likes'] ?? 0),
                    replies:       (int) ($row['replies'] ?? 0),
                    date:          $dt,
                    url:           (string) ($row['url'] ?? ''),
                    linkUrl:       isset($row['linkUrl']) ? (string) $row['linkUrl'] : null,
                    linkTitle:     isset($row['linkTitle']) ? (string) $row['linkTitle'] : null,
                    illustrations: is_array($row['illustrations'] ?? null) ? $row['illustrations'] : [],
                );
            },
            array_values($rows),
        );
    }
}
