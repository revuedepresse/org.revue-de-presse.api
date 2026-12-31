<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Domain\Publisher;

use App\NewsReview\Domain\Publisher\AccountVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountVerdictTest extends TestCase
{
    public function test_an_ordinary_verdict_is_accepted(): void
    {
        self::assertSame('le.monde_fr', self::verdict([])->username);
    }

    /** @param array<string, mixed> $field */
    #[DataProvider('unusable')]
    public function test_an_unusable_field_is_refused(array $field): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::verdict($field);
    }

    public static function unusable(): array
    {
        return [
            'script address' => [['evidenceUrl' => 'javascript:alert(1)']],
            'address without a site' => [['evidenceUrl' => 'https:///about']],
            'markup in a username' => [['username' => '<b>lemonde</b>']],
            'endless reason' => [['reason' => str_repeat('x', 2001)]],
            'endless evidence' => [['evidence' => ['page' => str_repeat('x', 70000)]]],
            'no date' => [['lastPostedOn' => '2026-02-31']],
        ];
    }

    /** @param array<string, mixed> $field */
    private static function verdict(array $field): AccountVerdict
    {
        return new AccountVerdict(...$field + [
            'publisherHandle' => 'lemonde.fr',
            'username' => 'le.monde_fr',
            'official' => true,
            'evidenceUrl' => 'https://www.lemonde.fr/',
            'reason' => 'declared',
            'judgedBy' => 'a run',
            'lastPostedOn' => '2026-12-28',
            'evidence' => null,
        ]);
    }
}
