<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\Console;

use App\NewsReview\Domain\Snapshot\PublisherList;
use App\Tests\NewsReview\Infrastructure\Snapshot\PublisherListUrisFixture;
use App\NewsReview\Domain\EndOfDay\EndOfDayRebuilder;
use App\NewsReview\Infrastructure\Console\RankCurrentDayCommand;
use App\NewsReview\Infrastructure\EndOfDay\DbalEndOfDayRepository;
use App\Tests\NewsReview\Domain\EndOfDay\FakeInteractions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class RankCurrentDayCommandTest extends TestCase
{
    private const FRENCH_MEDIA = 'at://did:plc:hsvsr3edhbdymtjrg5cifbce/app.bsky.graph.list/3lbcwg7qq3z2h';
    private const DAY          = '2026-10-23';

    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE publication (id INTEGER PRIMARY KEY, document_id VARCHAR(255), screen_name VARCHAR(255), published_at DATETIME)');
        $this->db->executeStatement('CREATE TABLE weaving_user (usr_id INTEGER PRIMARY KEY, usr_twitter_username VARCHAR(255), usr_twitter_id VARCHAR(255))');
        $this->db->executeStatement('CREATE TABLE publishers_list (id INTEGER PRIMARY KEY, name VARCHAR(255), screen_name VARCHAR(255), deleted_at DATETIME)');
        $this->db->executeStatement("CREATE TABLE status_popularity (id CHAR(36) NOT NULL, status_id INTEGER, checked_at DATETIME NOT NULL, total_retweets INTEGER NOT NULL, total_favorites INTEGER NOT NULL, publication_id VARCHAR(255), measured_by VARCHAR(16) NOT NULL DEFAULT 'fetch')");

        // One publisher that posts often, two that post once.
        $publishers = ['prolific.example' => 3, 'steady.example' => 1, 'quiet.example' => 1];
        $user = 0;
        $post = 0;
        foreach ($publishers as $handle => $howMany) {
            ++$user;
            $this->db->executeStatement(sprintf("INSERT INTO weaving_user VALUES (%d, '%s', 'did:plc:%d')", $user, $handle, $user));
            $this->db->executeStatement(sprintf("INSERT INTO publishers_list VALUES (%d, '%s', 'did:plc:%d', NULL)", $user, self::FRENCH_MEDIA, $user));
            for ($n = 1; $n <= $howMany; ++$n) {
                ++$post;
                $this->db->executeStatement(sprintf(
                    "INSERT INTO publication VALUES (%d, 'at://%s/%d', '%s', '%s 08:00:00')",
                    $post,
                    $handle,
                    $n,
                    $handle,
                    self::DAY,
                ));
            }
        }
    }

    /**
     * The rule the settled ranking keeps: a publisher takes one place, however
     * viral its posts and however many it files. Publishing five times a day
     * must not buy five places.
     */
    public function test_gives_a_publisher_one_place_however_much_it_posts(): void
    {
        $display = $this->display([
            // The prolific publisher holds the three most reposted posts of the day.
            'at://prolific.example/1' => 90,
            'at://prolific.example/2' => 80,
            'at://prolific.example/3' => 70,
            'at://steady.example/1'   => 60,
            'at://quiet.example/1'    => 50,
        ]);

        // Once in the table, not once per post it filed: the handle also
        // appears inside its post's address, so rows are what is counted.
        $rows = array_filter(
            explode("\n", $display),
            static fn(string $line): bool => str_contains($line, 'prolific.example'),
        );

        self::assertCount(1, $rows, $display);
        self::assertStringContainsString('steady.example', $display);
        self::assertStringContainsString('quiet.example', $display);
    }

    public function test_keeps_the_publishers_best_post_not_its_first(): void
    {
        $display = $this->display([
            'at://prolific.example/1' => 10,
            'at://prolific.example/2' => 95,
            'at://prolific.example/3' => 20,
        ]);

        self::assertStringContainsString('at://prolific.example/2', $display);
        self::assertStringNotContainsString('at://prolific.example/1', $display);
    }

    public function test_says_the_homepage_would_still_show_the_day_before(): void
    {
        $display = $this->display(['at://steady.example/1' => 5]);

        // The console wraps the note, so the verdict table is what is asserted.
        self::assertStringContainsString('1 of 10', $display);
        self::assertStringContainsString('the day before', $display);
    }

    /**
     * One homepage per list, and they do not fill at the same rate: each is
     * answered on its own. Driven off the enum, so a list added later is
     * covered here without anyone remembering to add it.
     */
    public function test_reports_what_each_homepage_would_show(): void
    {
        $tester = $this->tester(['at://steady.example/1' => 5]);
        $tester->execute(['--day' => self::DAY, '--as-of' => self::DAY . ' 12:00']);
        $display = $tester->getDisplay();

        foreach (PublisherList::cases() as $list) {
            self::assertStringContainsString($list->value, $display);
        }

        self::assertStringContainsString('would show', $display);
        self::assertStringContainsString('the day before', $display);
    }

    public function test_refuses_a_time_before_the_day_began(): void
    {
        $tester = $this->tester([]);
        $status = $tester->execute(['--day' => self::DAY, '--as-of' => '2026-10-22 23:00']);

        self::assertSame(Command::INVALID, $status);
    }

    /** @param array<string, int> $reposts */
    private function display(array $reposts): string
    {
        $tester = $this->tester($reposts);
        $tester->execute(['--day' => self::DAY, '--as-of' => self::DAY . ' 12:00', '--list' => 'fr']);

        return $tester->getDisplay();
    }

    /** @param array<string, int> $reposts */
    private function tester(array $reposts): CommandTester
    {
        $at = new \DateTimeImmutable(self::DAY . ' 09:00:00', new \DateTimeZone('Europe/Paris'));

        $timelines = [];
        foreach ($reposts as $uri => $howMany) {
            $timelines[$uri] = [array_fill(0, $howMany, $at), array_fill(0, $howMany, $at)];
        }

        return new CommandTester(new RankCurrentDayCommand(
            new EndOfDayRebuilder(new FakeInteractions($timelines)),
            new DbalEndOfDayRepository($this->db, PublisherListUrisFixture::create()),
        ));
    }
}
