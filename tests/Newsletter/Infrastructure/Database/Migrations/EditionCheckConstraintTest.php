<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Database\Migrations;

use App\Newsletter\Domain\ValueObject\Edition;
use PHPUnit\Framework\TestCase;

/**
 * The enrolment path writes Edition::value into newsletter_subscribers.edition,
 * which a CHECK constraint restricts to a list spelled out in the migrations.
 * The two have to name the same editions: an edition the enum offers and the
 * constraint refuses fails at INSERT, where the only answer left is a 500.
 *
 * Tests run on SQLite built by SchemaTool, so no test exercises that constraint
 * against a database. This one reads it out of the migrations instead.
 */
final class EditionCheckConstraintTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../../../../src/Newsletter/Infrastructure/Database/Migrations';

    private const CONSTRAINT = 'chk_newsletter_subscribers_edition';

    public function test_the_migrated_schema_admits_every_edition_the_code_can_enrol(): void
    {
        $admitted = self::editionsAdmittedAfterMigrating();

        $offered = array_map(static fn(Edition $edition): string => $edition->value, Edition::cases());
        sort($offered);

        self::assertSame($offered, $admitted);
    }

    /**
     * The editions the CHECK constraint allows once every up() has run, in
     * the order the migrations are applied.
     *
     * @return list<string> sorted, each once
     */
    private static function editionsAdmittedAfterMigrating(): array
    {
        $files = glob(self::MIGRATIONS . '/Version*.php');
        self::assertNotFalse($files, 'no migrations found');
        sort($files);

        $admitted = [];
        foreach ($files as $file) {
            $contents = file_get_contents($file);
            self::assertIsString($contents);

            $up = self::upBodyOf($contents);
            if (!str_contains($up, self::CONSTRAINT)) {
                continue;
            }

            $matched = preg_match_all(
                '/ADD CONSTRAINT ' . self::CONSTRAINT . " CHECK \(edition IN \(([^)]*)\)\)/",
                $up,
                $matches,
            );
            if ($matched === 0) {
                continue;
            }

            $last = end($matches[1]);
            $admitted = array_map(
                static fn(string $value): string => trim(trim($value), "'"),
                explode(',', $last),
            );
        }

        self::assertNotSame([], $admitted, 'no migration adds ' . self::CONSTRAINT);
        sort($admitted);

        return array_values(array_unique($admitted));
    }

    private static function upBodyOf(string $migration): string
    {
        $start = strpos($migration, 'function up(');
        if ($start === false) {
            return '';
        }

        $end = strpos($migration, 'function down(', $start);

        return $end === false ? substr($migration, $start) : substr($migration, $start, $end - $start);
    }
}
