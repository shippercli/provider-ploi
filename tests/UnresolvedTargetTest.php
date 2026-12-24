<?php

declare(strict_types=1);

use ShipperCli\ProviderPloi\Tests\FakePloiApi;
use function ShipperCli\ProviderPloi\Tests\ploiFixture;

require_once __DIR__.'/FakePloiApi.php';

/** @param array<string, mixed> $spec */
function unresolvedServerProfile(array $spec): object
{
    return new class($spec) {
        /** @param array<string, mixed> $spec */
        public function __construct(private readonly array $spec) {}

        public function name(): string { return 'preview'; }

        public function branch(): string { return 'main'; }

        public function get(string $key): mixed { return $key === 'domain' ? 'preview.example.com' : null; }

        public function server(): object
        {
            return new class($this->spec) {
                /** @param array<string, mixed> $spec */
                public function __construct(private readonly array $spec) {}

                public function mode(): string { return 'create'; }

                /** @return array<string, mixed> */
                public function spec(): array { return $this->spec; }
            };
        }
    };
}

test('refuses to plan or apply a target with an unresolved variable', function (object $profile, string $setting): void {
    $api = new FakePloiApi;
    $provider = $api->provider(['server_ready_poll_interval' => 0]);
    $project = ploiFixture(['name' => 'shop']);

    // "shipper validate" checks preview profiles outside pull request jobs.
    expect($provider->validate($project, $profile))->toBe([]);

    $plan = $provider->plan($project, $profile);
    expect($plan['blocked'])->toBeTrue()
        ->and($plan['actions'][0])->toContain($setting)->toContain('GITHUB_PR_NUMBER')
        ->and($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain($setting)->toContain('GITHUB_PR_NUMBER')
        ->and($api->requests)->toBe([]);
})->with([
    'domain' => fn (): array => [ploiFixture(['name' => 'preview', 'domain' => 'pr-${GITHUB_PR_NUMBER}.example.com']), 'domain'],
    'branch' => fn (): array => [ploiFixture(['name' => 'preview', 'domain' => 'a.example.com', 'branch' => 'pr/${GITHUB_PR_NUMBER}']), 'branch'],
    'server name' => fn (): array => [unresolvedServerProfile(['name' => 'api-${GITHUB_PR_NUMBER}', 'credential' => '4', 'region' => 'r', 'plan' => 'p']), 'server name'],
]);
