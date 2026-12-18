<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\Snapshot;

use App\NewsReview\Domain\EndOfDay\PostLinks;
use App\NewsReview\Domain\Model\HighlightDto;
use Psr\Log\LoggerInterface;

/**
 * Puts back the addresses Bluesky's display form cut short.
 *
 * A post whose address outruns the display length reaches us as
 * `www.youtube.com/watch?v=X0HY...`, which names no page: the characters are
 * not abbreviated, they are gone. They survive in the record's facets, which
 * are read back here, for the handful of posts a page actually shows.
 *
 * Bluesky being unreachable costs the links, never the page: the post is then
 * served exactly as it was stored.
 */
final class HighlightLinkRepair
{
    private const WAS_CUT = '~(?:https?://)?[\w.-]+\.[a-z]{2,}/[^\s]*?(?:\.\.\.|\x{2026})~iu';

    public function __construct(
        private readonly PostLinks $links,
        private readonly TruncatedLinkExpander $expander,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<HighlightDto> $highlights
     *
     * @return list<HighlightDto>
     */
    public function repair(array $highlights): array
    {
        $cut = [];
        foreach ($highlights as $highlight) {
            if ($highlight->publicationId !== '' && preg_match(self::WAS_CUT, $highlight->text) === 1) {
                $cut[] = $highlight->publicationId;
            }
        }

        if ($cut === []) {
            return $highlights;
        }

        try {
            $whole = $this->links->linksByUri(array_values(array_unique($cut)));
        } catch (\Throwable $exception) {
            $this->logger->warning('could not read back the addresses a post links to', [
                'error' => $exception->getMessage(),
                'posts' => count($cut),
            ]);

            return $highlights;
        }

        return array_map(
            function (HighlightDto $highlight) use ($whole): HighlightDto {
                $links = $whole[$highlight->publicationId] ?? [];
                if ($links === []) {
                    return $highlight;
                }

                $text = $this->expander->expand($highlight->text, $links);

                return $text === $highlight->text ? $highlight : new HighlightDto(
                    publicationId: $highlight->publicationId,
                    screenName:    $highlight->screenName,
                    avatarUrl:     $highlight->avatarUrl,
                    text:          $text,
                    reposts:       $highlight->reposts,
                    likes:         $highlight->likes,
                    replies:       $highlight->replies,
                    date:          $highlight->date,
                    url:           $highlight->url,
                );
            },
            $highlights,
        );
    }
}
