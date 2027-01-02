<?php
declare(strict_types=1);

namespace App\Studio\Domain;

/**
 * The ranked days a video draws on: the chosen one and those just before it.
 */
final readonly class Period
{
    public const MOST_DAYS = 7;
    private const FIRST_DAY = '2025-03-04';
    private const PARIS = 'Europe/Paris';

    /** @param non-empty-list<string> $days the chosen day first */
    private function __construct(public array $days)
    {
    }

    public static function of(mixed $day, mixed $days, \DateTimeImmutable $now): self
    {
        $paris = new \DateTimeZone(self::PARIS);
        $chosen = is_string($day) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $paris) : false;
        $count = filter_var($days ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MOST_DAYS]]);
        if ($chosen === false || $chosen->format('Y-m-d') !== $day || $count === false
            || $day < self::FIRST_DAY || $day > $now->setTimezone($paris)->format('Y-m-d')) {
            throw new StudioRefusal('bad-day');
        }

        $kept = [$day];
        for ($back = 1; $back < $count; $back++) {
            $earlier = $chosen->modify(sprintf('-%d days', $back))->format('Y-m-d');
            if ($earlier >= self::FIRST_DAY) {
                $kept[] = $earlier;
            }
        }

        return new self($kept);
    }

    public function startsAt(): \DateTimeImmutable
    {
        return self::midnight($this->days[count($this->days) - 1]);
    }

    public function endsAt(): \DateTimeImmutable
    {
        return self::closes($this->days[0]);
    }

    /** Whether a post made at this moment still counts for that ranked day. */
    public static function counts(\DateTimeImmutable $at, string $day): bool
    {
        return $at >= self::midnight($day) && $at < self::closes($day);
    }

    private static function midnight(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone(self::PARIS));
    }

    private static function closes(string $day): \DateTimeImmutable
    {
        return self::midnight($day)->modify('+8 days');
    }
}
