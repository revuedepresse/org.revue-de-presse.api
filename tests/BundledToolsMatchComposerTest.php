<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A .phar committed next to a Composer-managed tool must not contradict the
 * version composer.json asks for: whoever runs it gets that version, not the
 * one the project declares.
 */
final class BundledToolsMatchComposerTest extends TestCase
{
    private const ROOT = __DIR__ . '/..';

    /** @return iterable<string, array{string, string}> */
    public static function bundledPhars(): iterable
    {
        $composer = json_decode(
            (string) file_get_contents(self::ROOT . '/composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $declared = ($composer['require-dev'] ?? []) + ($composer['require'] ?? []);

        exec('cd ' . escapeshellarg(realpath(self::ROOT)) . ' && git ls-files "*.phar"', $tracked);

        foreach ($tracked as $phar) {
            $tool = basename($phar, '.phar');
            foreach ($declared as $package => $constraint) {
                if (str_ends_with($package, '/' . $tool)) {
                    yield $phar => [$phar, $constraint];
                }
            }
        }
    }

    #[DataProvider('bundledPhars')]
    public function testATrackedPharSatisfiesTheConstraintComposerDeclares(
        string $phar,
        string $constraint,
    ): void {
        $path = realpath(self::ROOT . '/' . $phar);
        self::assertIsString($path, sprintf('%s is tracked but absent', $phar));

        exec(sprintf('php %s --version 2>&1', escapeshellarg($path)), $output, $status);
        $printed = implode("\n", $output);

        self::assertSame(0, $status, sprintf(
            "%s does not run on this PHP, so nobody can use it:\n%s",
            $phar,
            $printed,
        ));

        self::assertSame(
            1,
            preg_match('/\b(\d+)\.(\d+)\.(\d+)/', $printed, $version),
            sprintf('%s printed no version: %s', $phar, $printed),
        );

        $major = (int) $version[1];
        self::assertSame(
            1,
            preg_match('/(\d+)/', $constraint, $wanted),
            sprintf('cannot read a major version out of %s', $constraint),
        );

        self::assertSame((int) $wanted[1], $major, sprintf(
            '%s is version %s, but composer.json asks for %s. Delete the phar and use the Composer-installed tool.',
            $phar,
            $version[0],
            $constraint,
        ));
    }
}
