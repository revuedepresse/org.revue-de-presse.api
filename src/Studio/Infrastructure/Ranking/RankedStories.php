<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Ranking;

use App\Newsletter\Infrastructure\Text\TextCleaner;
use App\NewsReview\Domain\Publication\LinkCards;
use App\NewsReview\Domain\Snapshot\CurrentDayReader;
use App\NewsReview\Domain\Snapshot\PublisherList;
use App\NewsReview\Domain\Snapshot\Ranking;
use App\NewsReview\Domain\Snapshot\SnapshotReader;
use App\Studio\Domain\Period;
use App\Studio\Domain\Story;
use Psr\Clock\ClockInterface;

final class RankedStories
{
    private const PLACES = 10;

    public function __construct(
        private readonly SnapshotReader $settled,
        private readonly CurrentDayReader $running,
        private readonly LinkCards $cards,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return list<Story> */
    public function of(Period $period, PublisherList $list): array
    {
        $stories = [];
        foreach ($period->days as $day) {
            foreach ($this->rows($day, $list) as $row) {
                $uri = (string) ($row['publication_id'] ?? '');
                if (str_starts_with($uri, 'at://') && !isset($stories[$uri])) {
                    $stories[$uri] = ['day' => $day, 'outlet' => (string) ($row['screen_name'] ?? '')];
                }
            }
        }

        $cards = $this->cards->of(array_keys($stories));

        return array_map(
            static fn (string $uri, array $seen): Story => new Story(
                $uri,
                $seen['outlet'],
                $seen['day'],
                ($cards[$uri] ?? null)?->url,
                ($cards[$uri] ?? null)?->title === null ? null : TextCleaner::clean($cards[$uri]->title),
            ),
            array_keys($stories),
            array_values($stories),
        );
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $day, PublisherList $list): array
    {
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        if ($day === $today) {
            return array_slice($this->running->read($day, $list), 0, self::PLACES);
        }

        $read = $this->settled->read($day, $list, Ranking::EndOfDay);
        if ($read === []) {
            $read = $this->settled->read($day, $list, Ranking::FirstSighting);
        }
        $rows = is_array($read['statuses'] ?? null) ? $read['statuses'] : $read;

        return array_slice(array_values(array_filter($rows, is_array(...))), 0, self::PLACES);
    }
}
