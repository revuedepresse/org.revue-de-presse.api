<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\ApiPlatform;

use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use App\NewsReview\Infrastructure\ApiPlatform\Resource\AccountVerdictBatch;
use App\NewsReview\Infrastructure\ApiPlatform\State\VettedAccountCollectionProvider;
use App\NewsReview\Infrastructure\ApiPlatform\State\VettedAccountProcessor;
use App\NewsReview\Infrastructure\Database\DbalVettedAccountStore;
use App\Tests\NewsReview\Infrastructure\Database\SocialAccountSqlite;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A resource naming a provider the container does not hold answers 404 to an
 * authenticated caller, with the route present and the class on disk. Nothing
 * about that reads as a wiring fault, so it is asserted here.
 */
final class VettedAccountWiringTest extends KernelTestCase
{
    use SocialAccountSqlite;

    public function test_the_routes_reach_a_provider_and_a_processor(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertInstanceOf(
            VettedAccountCollectionProvider::class,
            $container->get(VettedAccountCollectionProvider::class),
        );
        self::assertInstanceOf(
            VettedAccountProcessor::class,
            $container->get(VettedAccountProcessor::class),
        );
    }

    public function test_the_store_is_addressed_through_the_default_connection(): void
    {
        self::bootKernel();

        self::assertInstanceOf(
            DbalVettedAccountStore::class,
            self::getContainer()->get(DbalVettedAccountStore::class),
        );
    }

    public function test_both_operations_are_routed(): void
    {
        self::bootKernel();
        $routes = self::getContainer()->get('router')->getRouteCollection();

        foreach (['_api_/vetted-accounts_get_collection', '_api_/vetted-accounts_post'] as $name) {
            self::assertNotNull($routes->get($name), sprintf('route %s is missing', $name));
        }
    }

    public function test_the_collection_defaults_to_tiktok_when_no_platform_is_asked_for(): void
    {
        $store = new DbalVettedAccountStore($this->socialAccountDatabase());
        $processor = new VettedAccountProcessor($store, $this->createStub(\Symfony\Bundle\SecurityBundle\Security::class));
        $processor->process(self::batch('on_tiktok'), new Post());
        $processor->process(self::batch('on_threads', 'threads'), new Post());
        $provider = new VettedAccountCollectionProvider($store);

        $unasked = [...$provider->provide(new GetCollection())];
        $asked = [...$provider->provide(new GetCollection(), [], ['filters' => ['platform' => 'threads']])];

        self::assertSame(['on_tiktok'], array_column($unasked, 'username'));
        self::assertSame(['on_threads'], array_column($asked, 'username'));
    }

    public function test_a_platform_it_does_not_know_is_refused_by_name(): void
    {
        $connection = $this->socialAccountDatabase();
        $processor = new VettedAccountProcessor(new DbalVettedAccountStore($connection), $this->createStub(\Symfony\Bundle\SecurityBundle\Security::class));

        try {
            $processor->process(self::batch('someone', 'myspace'), new Post());
            self::fail('a batch for an unknown platform was accepted');
        } catch (BadRequestHttpException $refusal) {
            self::assertStringContainsString('"myspace"', $refusal->getMessage());
        }

        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM social_account'));
    }

    public function test_a_platform_that_is_not_a_single_name_is_refused(): void
    {
        $provider = new VettedAccountCollectionProvider(new DbalVettedAccountStore($this->socialAccountDatabase()));

        $this->expectException(BadRequestHttpException::class);
        $provider->provide(new GetCollection(), [], ['filters' => ['platform' => ['threads']]]);
    }

    #[DataProvider('namesNoPlatformGoesBy')]
    public function test_the_collection_refuses_a_platform_it_does_not_know_by_name(string $platform): void
    {
        $provider = new VettedAccountCollectionProvider(new DbalVettedAccountStore($this->socialAccountDatabase()));

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage(sprintf('unknown platform "%s"', $platform));
        $provider->provide(new GetCollection(), [], ['filters' => ['platform' => $platform]]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function namesNoPlatformGoesBy(): array
    {
        return [
            'misspelled'  => ['thread'],
            'capitalised' => ['Threads'],
            'empty'       => [''],
        ];
    }

    private static function batch(string $username, ?string $platform = null): AccountVerdictBatch
    {
        $batch = new AccountVerdictBatch();
        $batch->judgedBy = 'a run';
        $batch->verdicts = [[
            'publisherHandle' => 'one.example',
            'username'        => $username,
            'official'        => true,
            'evidenceUrl'     => 'https://one.example/about',
        ]];
        if ($platform !== null) {
            $batch->platform = $platform;
        }

        return $batch;
    }
}
