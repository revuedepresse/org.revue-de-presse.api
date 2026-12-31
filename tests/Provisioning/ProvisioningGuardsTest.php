<?php
declare(strict_types=1);

namespace App\Tests\Provisioning;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Yaml\Yaml;

final class ProvisioningGuardsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function test_every_rate_limiter_keeps_its_locks_in_the_store_that_expires_them(): void
    {
        $limiters = self::yaml('config/packages/rate_limiter.yaml')['framework']['rate_limiter'];
        self::assertNotEmpty($limiters);
        foreach ($limiters as $name => $limiter) {
            self::assertSame('lock.rate_limiter.factory', $limiter['lock_factory'] ?? null, $name);
        }

        self::assertSame('app.redis.connection', self::yaml('config/packages/lock.yaml')['framework']['lock']['rate_limiter']);
    }

    public function test_site_instances_sharing_an_address_can_all_start_at_once(): void
    {
        $settings = self::yaml('config/packages/rate_limiter.yaml')['framework']['rate_limiter']['token_mint'];
        unset($settings['cache_pool'], $settings['lock_factory']);
        $limiter = (new RateLimiterFactory(['id' => 'token_mint'] + $settings, new InMemoryStorage()))->create('ip4:203.0.113.5');

        self::assertTrue($limiter->consume(50)->isAccepted());
        self::assertFalse($limiter->consume(50)->isAccepted(), 'one address must still be held back');
    }

    public function test_tokens_are_never_evicted_and_readings_always_can_be(): void
    {
        $services = self::yaml('provisioning/containers/docker-compose.yaml')['services'];
        foreach (['cache', 'highlights-cache'] as $store) {
            $services[$store]['command'] = implode(' ', $services[$store]['command']);
        }

        self::assertStringContainsString('--maxmemory-policy noeviction', $services['cache']['command']);
        self::assertStringContainsString('--maxmemory-policy allkeys-lru', $services['highlights-cache']['command']);
        foreach (['cache', 'highlights-cache'] as $store) {
            self::assertSame(1, preg_match('/--maxmemory (\d+)mb/', $services[$store]['command'], $cap), $store);
            self::assertLessThan((int) $services[$store]['mem_limit'], (int) $cap[1], $store);
        }
        self::assertStringEndsWith('-highlights-cache-1', $services['service']['environment']['HIGHLIGHTS_REDIS_HOST']);
        self::assertContains('highlights-cache', $services['service']['depends_on']);
    }

    public function test_both_stores_ask_for_the_password_when_there_is_one(): void
    {
        $services = self::yaml('provisioning/containers/docker-compose.yaml')['services'];

        foreach (['cache', 'highlights-cache'] as $store) {
            self::assertSame('${REDIS_PASSWORD:-}', $services[$store]['environment']['REDIS_PASSWORD'], $store);
            self::assertStringContainsString('requirepass', implode(' ', $services[$store]['command']), $store);
            self::assertStringNotContainsString('--requirepass', implode(' ', $services[$store]['command']), $store);
        }
        foreach (['app.cache.redis', 'app.redis.connection', 'app.cache.highlights'] as $client) {
            self::assertContains('%redis_password%', self::yaml('config/services.yaml')['services'][$client]['arguments'], $client);
        }
    }

    public function test_actions_and_images_are_pinned_to_exact_versions(): void
    {
        foreach (glob(self::ROOT . '/.github/workflows/*.yml') ?: [] as $workflow) {
            preg_match_all('/^\s*(?:- )?uses: (?!\.\/)(\S+)/m', (string) file_get_contents($workflow), $uses);
            foreach ($uses[1] as $action) {
                self::assertMatchesRegularExpression('/@[0-9a-f]{40}$/', $action, basename($workflow));
            }
        }
        foreach (['cache', 'highlights-cache'] as $store) {
            $image = self::yaml('provisioning/containers/docker-compose.yaml')['services'][$store]['image'];
            self::assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}$/', $image, $store);
        }
        preg_match_all('/--from=(\S+:\S+)/', (string) file_get_contents(self::ROOT . '/provisioning/containers/app/Dockerfile'), $copied);
        self::assertNotEmpty($copied[1]);
        foreach ($copied[1] as $image) {
            self::assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}$/', $image);
        }
    }

    public function test_the_pool_hands_that_setting_to_its_workers_and_answers_no_status_page(): void
    {
        $pool = (string) file_get_contents(self::ROOT . '/provisioning/containers/service/templates/www.conf.dist');

        self::assertMatchesRegularExpression('/^clear_env\s*=\s*no\s*$/m', $pool);
        self::assertDoesNotMatchRegularExpression('/^\s*(pm\.status_path|ping\.path)\s*=/m', $pool);
    }

    public function test_production_logs_are_quiet_and_capped(): void
    {
        $config = self::yaml('config/packages/prod/monolog.yaml');

        self::assertContains($config['parameters']['main_log_level'], ['notice', 'warning', 'error']);
        $json = $config['parameters'][trim($config['monolog']['handlers']['json'], '%')];
        self::assertSame('rotating_file', $json['type']);
        self::assertGreaterThan(0, $json['max_files']);
        self::assertSame('%main_log_level%', $json['level']);
        self::assertSame('%main_log_level%', $config['parameters']['monolog_flat_logging_handler']['level']);
    }

    public function test_the_operator_template_names_the_trust_settings(): void
    {
        $template = (string) file_get_contents(self::ROOT . '/.env.local.dist');

        self::assertMatchesRegularExpression('/^#?\s*TRUSTED_PROXIES=/m', $template);
        self::assertMatchesRegularExpression('/^#?\s*TRUSTED_HOSTS=/m', $template);
    }

    public function test_the_secrets_file_is_restricted_before_dependencies_run(): void
    {
        $script = (string) file_get_contents(self::ROOT . '/provisioning/containers/_scripts/deploy-requirements.sh');
        $assigned = strpos($script, 'service_uid="${SERVICE_UID');
        $restricted = strpos($script, 'chmod 0640 "${project_dir}/.env.local"');
        $composer = strpos($script, "\n    composer install");

        self::assertIsInt($assigned);
        self::assertIsInt($restricted);
        self::assertIsInt($composer);
        self::assertLessThan($composer, $restricted);
        self::assertSame($assigned, strpos($script, 'service_uid='), 'read before it is set');
        self::assertLessThan((int) strpos($script, '${service_uid}'), $assigned);
    }

    public function test_what_the_deployment_replaces_stays_the_code_owner_s(): void
    {
        $script = (string) file_get_contents(self::ROOT . '/provisioning/containers/_scripts/deploy-requirements.sh');

        foreach (['var/run', 'provisioning/containers/service/templates/www.conf'] as $replaced) {
            self::assertStringContainsString(
                sprintf('chown "${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}" "${project_dir}/%s"', $replaced),
                $script,
            );
        }
        self::assertStringNotContainsString('chown "${service_uid}', $script);
    }

    public function test_an_edit_to_the_deployment_s_steps_recompiles_nothing(): void
    {
        $recipe = (string) file_get_contents(self::ROOT . '/provisioning/containers/app/Dockerfile');
        $lastBuildStep = strrpos($recipe, "\nRUN ");
        $everyScript = strpos($recipe, './_scripts \\');

        self::assertIsInt($lastBuildStep);
        self::assertIsInt($everyScript);
        self::assertGreaterThan($lastBuildStep, $everyScript);
        self::assertStringNotContainsString('deploy-requirements.sh', substr($recipe, 0, $lastBuildStep));
    }

    public function test_an_install_never_reuses_the_scripts_of_an_earlier_container(): void
    {
        self::assertMatchesRegularExpression(
            '/^function install\(\) \{.*?--renew-anon-volumes.*?^\}/ms',
            (string) file_get_contents(self::ROOT . '/fun.sh'),
        );
    }

    public function test_the_debugger_is_only_built_on_request(): void
    {
        self::assertMatchesRegularExpression('/^ARG\s+BUILD_XDEBUG=0$/m', (string) file_get_contents(self::ROOT . '/provisioning/containers/app/Dockerfile'));
        self::assertSame(2, substr_count((string) file_get_contents(self::ROOT . '/fun.sh'), 'BUILD_XDEBUG=${BUILD_XDEBUG:-0}'));
    }

    #[DataProvider('directories')]
    public function test_cleaning_refuses_a_link_before_any_container_starts(string $kind, bool $cleaned): void
    {
        $base = sys_get_temp_dir() . '/guard-' . bin2hex(random_bytes(6));
        mkdir($base . '/real', 0700, true);
        symlink($base . '/real', $base . '/link');

        try {
            $process = new Process(['bash', '-c', 'source ./fun.sh; docker() { echo CONTAINER; }; set_file_permissions "$1"', 'guard', $base . '/' . $kind], self::ROOT);
            $process->run();

            self::assertSame($cleaned, $process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
            self::assertSame($cleaned, str_contains($process->getOutput(), 'CONTAINER'));
        } finally {
            unlink($base . '/link');
            rmdir($base . '/real');
            rmdir($base);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function directories(): array
    {
        return ['a directory of ours' => ['real', true], 'a symbolic link' => ['link', false]];
    }

    /** @return array<string, mixed> */
    private static function yaml(string $path): array
    {
        return Yaml::parseFile(self::ROOT . '/' . $path, Yaml::PARSE_CUSTOM_TAGS);
    }
}
