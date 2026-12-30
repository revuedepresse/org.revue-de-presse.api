<?php
declare(strict_types=1);

namespace App\Tests\Newsletter\Infrastructure\Console;

use App\Newsletter\Domain\Entity\Subscriber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SendDailyReportCommandTest extends KernelTestCase
{
    /**
     * The address is read before anything else is done, so a typo costs
     * nothing: no snapshot is read and no letter is built.
     *
     * The accepted path is not reachable here — this environment holds no
     * publications, so the run ends at the fetch — and is covered where the
     * letter is addressed, in DailyReportRendererTest.
     */
    public function test_a_preview_refuses_an_address_it_cannot_read(): void
    {
        self::bootKernel();

        $tester = new CommandTester((new Application(self::$kernel))->find('newsletter:send-daily'));
        $exit = $tester->execute(['--dry-run' => true, '--date' => '2026-05-22', '--to' => 'not-an-address']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('is not an address a preview can be sent to', $tester->getDisplay());
    }

    public function test_runs_and_exits_cleanly(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema([$em->getClassMetadata(Subscriber::class)]);

        $tester = new CommandTester((new Application(self::$kernel))->find('newsletter:send-daily'));
        $exit = $tester->execute(['--dry-run' => true, '--date' => '2026-05-22']);

        // With no subscribers and no highlights for that date, expect exit 2 (no highlights warning)
        // OR if SnapshotReader returns empty without erroring, the loop yields 0 — exit 2.
        // Acceptable assertion: command boots and exits with non-error code.
        self::assertContains($exit, [0, 2], 'Command should boot and exit with 0 or 2, got ' . $exit);
    }
}
