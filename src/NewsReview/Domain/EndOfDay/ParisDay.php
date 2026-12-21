<?php
declare(strict_types=1);

namespace App\NewsReview\Domain\EndOfDay;

/**
 * A calendar day in Europe/Paris, and the moments its top 10 is cut off:
 * 22:00, when the nightly ranking runs, and midnight, when the day ends.
 * Times are UTC, as publications and measurements are stored.
 */
final class ParisDay
{
    /** @param array<string, \DateTimeImmutable>|null $measuredAt */
    private function __construct(
        private readonly \DateTimeImmutable $start,
        private readonly ?array $measuredAt = null,
    ) {
    }

    public static function of(string $date): self
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $paris);
        if ($start === false || $start->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a calendar date (YYYY-MM-DD).', $date));
        }

        return new self($start);
    }

    /**
     * The same day, measured once at a single instant rather than at the close
     * of business. A day still running has no 22:00 and no midnight to report,
     * only how it stands now.
     */
    public static function upTo(string $date, \DateTimeImmutable $asOf): self
    {
        $day = self::of($date);
        $at  = $asOf->setTimezone(new \DateTimeZone('UTC'));

        if ($at < $day->startsAt()) {
            throw new \InvalidArgumentException(
                sprintf('%s had not started at %s.', $date, $at->format(\DateTimeInterface::ATOM)),
            );
        }

        return new self($day->start, ['now' => $at > $day->endsAt() ? $day->endsAt() : $at]);
    }

    public function date(): string
    {
        return $this->start->format('Y-m-d');
    }

    public function startsAt(): \DateTimeImmutable
    {
        return $this->utc($this->start);
    }

    public function endsAt(): \DateTimeImmutable
    {
        return $this->utc($this->start->modify('+1 day'));
    }

    /** @return array<string, \DateTimeImmutable> */
    public function cutOffs(): array
    {
        if ($this->measuredAt !== null) {
            return $this->measuredAt;
        }

        return [
            '22:00' => $this->utc($this->start->setTime(22, 0)),
            'midnight' => $this->endsAt(),
        ];
    }

    private function utc(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone(new \DateTimeZone('UTC'));
    }
}
