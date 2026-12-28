<?php
declare(strict_types=1);

namespace App\Tests\NewsReview\Infrastructure\ApiPlatform;

use App\NewsReview\Infrastructure\ApiPlatform\State\VettedAccountCollectionProvider;
use App\NewsReview\Infrastructure\ApiPlatform\State\VettedAccountProcessor;
use App\NewsReview\Infrastructure\Database\DbalVettedAccountStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A resource naming a provider the container does not hold answers 404 to an
 * authenticated caller, with the route present and the class on disk. Nothing
 * about that reads as a wiring fault, so it is asserted here.
 */
final class VettedAccountWiringTest extends KernelTestCase
{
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
}
