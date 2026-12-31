<?php
declare(strict_types=1);

namespace App\Newsletter\Infrastructure\Highlights;

use App\Newsletter\Domain\Service\DailyHighlightsSource;
use App\Newsletter\Domain\Service\HighlightView;
use App\Newsletter\Domain\ValueObject\Edition;
use App\Newsletter\Infrastructure\Text\TextCleaner;
use App\NewsReview\Domain\Publication\LinkCards;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;

final class SnapshotHighlightsFetcher implements DailyHighlightsSource
{
    public function __construct(
        private readonly SnapshotReader $snapshots,
        private readonly LinkCards $cards,
    ) {}

    public function fetchTop10(\DateTimeImmutable $date, Edition $edition = Edition::FrenchMedia): array
    {
        // Ranked by end of day, like the site; first-sighting where a day has
        // no end-of-day snapshot (French media ones start on 2025-03-04).
        $day = $date->format('Y-m-d');
        $list = PublisherList::from($edition->value);
        $raw = $this->snapshots->read($day, $list, Ranking::EndOfDay);
        if ($raw === []) {
            $raw = $this->snapshots->read($day, $list, Ranking::FirstSighting);
        }
        $top = array_slice($raw, 0, 10);
        $cards = $this->cards->of(array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['publication_id'] ?? ''),
            $top,
        ))));

        $views = [];
        foreach ($top as $i => $row) {
            $card = $cards[(string) ($row['publication_id'] ?? '')] ?? null;
            $views[] = new HighlightView(
                rank: sprintf('%02d', $i + 1),
                screen_name: (string) ($row['screen_name'] ?? $row['screenName'] ?? ''),
                avatar_url: $row['avatar_url'] ?? $row['avatarUrl'] ?? null,
                text: $this->cleanText((string) ($row['text'] ?? '')),
                date: $this->formatPublishedAt($row, $date, $edition->locale()),
                reposts: (int) ($row['reposts'] ?? 0),
                likes: (int) ($row['likes'] ?? 0),
                url: $this->postUrl($row),
                link_url: $card?->url,
                link_title: $card?->title === null ? null : $this->cleanText($card->title),
                link_host: $card?->host(),
                illustrations: $this->picturesOf($row),
            );
        }
        return $views;
    }

    /**
     * The pictures a row carries, read as they arrived rather than trusted:
     * a snapshot written before posts carried any has none, and a row whose
     * field is not a list of maps is read as carrying none.
     *
     * @param array<string, mixed> $row
     * @return list<array<string, mixed>>
     */
    private function picturesOf(array $row): array
    {
        $shown = $row['illustrations'] ?? null;
        if (!is_array($shown)) {
            return [];
        }

        return array_values(array_filter($shown, static fn ($picture): bool => is_array($picture)));
    }

    /**
     * The link the date carries. Snapshot rows address a post by its at://
     * URI, so the web URL is derived from it — the same derivation the site
     * uses, kept in one place rather than written twice.
     *
     * @param array<string, mixed> $row
     */
    private function postUrl(array $row): string
    {
        $explicit = $row['url'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            return $explicit;
        }

        $publicationId = (string) ($row['publication_id'] ?? '');
        $screenName    = (string) ($row['screen_name'] ?? '');
        if ($screenName === '' || !str_starts_with($publicationId, 'at://')) {
            // No anchor at all beats one that goes nowhere.
            return '';
        }

        $parts = explode('/', $publicationId);
        $rkey  = (string) end($parts);

        return $rkey === '' ? '' : 'https://bsky.app/profile/' . $screenName . '/post/' . $rkey;
    }

    /**
     * A post's own moment, not the issue's. Ten posts gathered across a day
     * were all stamped with the issue date, which made the time meaningless.
     *
     * @param array<string, mixed> $row
     */
    private function formatPublishedAt(array $row, \DateTimeImmutable $fallback, string $locale): string
    {
        $raw = $row['publicationDateTime'] ?? $row['date'] ?? null;
        $at  = $fallback;
        if (is_string($raw) && $raw !== '') {
            try {
                $at = new \DateTimeImmutable($raw);
            } catch (\Throwable) {
                $at = $fallback;
            }
        }

        $fmt = new \IntlDateFormatter(
            $locale,
            \IntlDateFormatter::LONG,
            is_string($raw) && $raw !== '' ? \IntlDateFormatter::SHORT : \IntlDateFormatter::NONE,
        );

        return (string) $fmt->format($at);
    }

    private function cleanText(string $raw): string
    {
        // Direction overrides can make a link read as another address.
        return preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', TextCleaner::clean($raw)) ?? '';
    }
}
