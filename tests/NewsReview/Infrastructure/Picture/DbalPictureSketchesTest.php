<?php

declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Picture;

use App\NewsReview\Domain\Picture\PictureSketch;
use App\NewsReview\Infrastructure\Database\Migrations\Version20270102000000;
use App\NewsReview\Infrastructure\Picture\DbalPictureSketches;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DbalPictureSketchesTest extends TestCase
{
    private Connection $connection;
    private DbalPictureSketches $sketches;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->sketches = new DbalPictureSketches($this->connection, new NullLogger());
    }

    public function test_a_sketch_is_kept_and_drawn_again_in_its_place(): void
    {
        $this->migrate();

        $this->sketches->keep('https://cdn.bsky.app/one', PictureSketch::fromCode('1fff'));
        $this->sketches->keep('https://cdn.bsky.app/one', PictureSketch::fromCode('1000'));
        $this->sketches->keep('https://cdn.bsky.app/two', PictureSketch::fromCode('1abc'));

        self::assertSame(
            ['https://cdn.bsky.app/one' => '1000'],
            $this->sketches->of(['https://cdn.bsky.app/one', 'https://cdn.bsky.app/unknown']),
        );
        self::assertSame([], $this->sketches->of([]));
    }

    public function test_a_day_is_still_read_before_the_sketches_have_a_table(): void
    {
        self::assertSame([], $this->sketches->of(['https://cdn.bsky.app/one']));
    }

    private function migrate(): void
    {
        $migration = new Version20270102000000($this->connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
