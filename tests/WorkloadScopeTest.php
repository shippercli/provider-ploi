<?php

declare(strict_types=1);

require_once __DIR__.'/FakePloiApi.php';

function ploiNetworkRule(int $port): object
{
    return new class($port) {
        public function __construct(private readonly int $port) {}

        public function name(): string { return 'metrics'; }

        public function port(): int { return $this->port; }

        public function type(): string { return 'tcp'; }

        public function ruleType(): string { return 'allow'; }

        public function fromIp(): ?string { return null; }
    };
}

test('applies and removes network rules declared through the CLI project configuration', function (): void {
    $api = new FakePloiApi;
    $provider = $api->provider();
    $project = ploiFixture(['name' => 'api', 'networkRules' => ['metrics' => ploiNetworkRule(9100)]]);
    $profile = ploiFixture(['name' => 'production', 'domain' => 'api.example.com']);

    expect($provider->plan($project, $profile)['actions'])->toContain('Create or reuse network rule: metrics')
        ->and($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($api->values('servers/1/network-rules', 'port'))->toBe([9100])
        ->and($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($api->values('servers/1/network-rules', 'port'))->toBe([9100])
        ->and($provider->destroy($project, $profile))->toBeTrue($provider->getLastError())
        ->and($api->values('servers/1/network-rules', 'port'))->toBe([]);
});

test('workload cleanup never crosses profiles whose names share a prefix', function (): void {
    $api = new FakePloiApi;
    $project = ploiFixture([
        'name' => 'shop',
        'cron' => ['schedule' => ploiWorkload('php /srv/{site}/artisan schedule:run')],
        'daemons' => ['horizon' => ploiWorkload('php /srv/{site}/artisan horizon')],
        'networkRules' => ['metrics' => ploiNetworkRule(9100)],
    ]);
    $regional = ploiFixture(['name' => 'prod-eu', 'domain' => 'eu.example.com']);
    $primary = ploiFixture(['name' => 'prod', 'domain' => 'example.com']);
    $provider = $api->provider();
    expect($provider->apply($project, $regional))->toBeTrue($provider->getLastError());
    $before = [$api->records['servers/1/crontabs'], $api->records['servers/1/daemons'], $api->records['servers/1/network-rules']];

    expect($provider->apply($project, $primary))->toBeTrue($provider->getLastError())
        ->and($api->records['servers/1/crontabs'])->toHaveCount(2)
        ->and($provider->destroy($project, $primary))->toBeTrue($provider->getLastError())
        ->and([$api->records['servers/1/crontabs'], $api->records['servers/1/daemons'], $api->records['servers/1/network-rules']])->toBe($before);
});

test('previews of one profile keep separate workloads on a shared server', function (): void {
    $api = new FakePloiApi;
    $project = ploiFixture([
        'name' => 'shop',
        'cron' => ['schedule' => ploiWorkload('php /srv/{site}/artisan schedule:run')],
    ]);
    $first = ploiFixture(['name' => 'preview', 'domain' => 'pr-1.example.com']);
    $second = ploiFixture(['name' => 'preview', 'domain' => 'pr-2.example.com']);
    $provider = $api->provider();

    expect($provider->apply($project, $first))->toBeTrue($provider->getLastError())
        ->and($provider->apply($project, $second))->toBeTrue($provider->getLastError())
        ->and($api->records['servers/1/crontabs'])->toHaveCount(2);

    // Orphan cleanup receives the unresolved profile domain and must use the observed site instead.
    $site = array_search('pr-1.example.com', $api->values('servers/1/sites', 'domain'), true);
    $siteId = $api->values('servers/1/sites', 'id')[$site];
    $template = ploiFixture(['name' => 'preview', 'domain' => 'pr-${GITHUB_PR_NUMBER}.example.com']);
    expect($provider->deleteSiteWithDatabases($project, $template, $siteId))->toBeTrue($provider->getLastError())
        ->and($api->values('servers/1/crontabs', 'command'))->toHaveCount(1)
        ->and($api->values('servers/1/crontabs', 'command')[0])->toContain('pr-2.example.com');
});

test('workload names that slugify alike are reconciled independently', function (): void {
    $api = new FakePloiApi;
    $project = ploiFixture(['name' => 'shop', 'cron' => [
        'nightly_report' => ploiWorkload('php report.php'),
        'nightly-report' => ploiWorkload('php other.php'),
    ]]);
    $profile = ploiFixture(['name' => 'production', 'domain' => 'example.com']);
    $provider = $api->provider();
    foreach (range(1, 2) as $_) {
        expect($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
            ->and($api->records['servers/1/crontabs'])->toHaveCount(2);
    }
});

test('upgrades a workload with the previous marker only when its command matches', function (): void {
    $api = new FakePloiApi;
    $collection = 'servers/1/crontabs';
    $api->add($collection, ['id' => 7, 'command' => 'php artisan schedule:run # shippercli-managed-shop-prod-schedule', 'frequency' => 'daily', 'user' => 'ploi']);
    $api->add($collection, ['id' => 8, 'command' => 'php artisan horizon # shippercli-managed-shop-prod-eu-horizon', 'frequency' => 'daily', 'user' => 'ploi']);
    $project = ploiFixture(['name' => 'shop', 'cron' => ['schedule' => ploiWorkload('php artisan schedule:run')]]);
    $profile = ploiFixture(['name' => 'prod', 'domain' => 'example.com']);
    $provider = $api->provider();

    expect($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($api->records[$collection])->toHaveCount(2)->toHaveKey(8)->not->toHaveKey(7)
        ->and($provider->destroy($project, $profile))->toBeTrue($provider->getLastError())
        ->and(array_keys($api->records[$collection]))->toBe([8]);
});
