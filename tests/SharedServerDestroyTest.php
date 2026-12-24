<?php

declare(strict_types=1);

require_once __DIR__.'/FakePloiApi.php';

/** A create-mode server as reported by Shipper CLI. */
function sharedPreviewServer(): object
{
    return new class {
        public function mode(): string { return 'create'; }

        public function cleanup(): string { return 'destroy'; }

        /** @return array<string, string> */
        public function spec(): array { return ['name' => 'previews', 'credential' => '42', 'region' => 'fra1', 'plan' => 'small']; }
    };
}

function sharedPreviewProfile(string $domain): object
{
    return new class($domain) {
        public function __construct(private readonly string $domain) {}

        public function name(): string { return 'preview'; }

        public function branch(): string { return 'main'; }

        public function get(string $key): mixed { return $key === 'domain' ? $this->domain : null; }

        public function server(): object { return sharedPreviewServer(); }
    };
}

test('destroying one preview keeps a managed server that still hosts another site', function (): void {
    $api = new FakePloiApi;
    $api->add('servers', ['id' => 5, 'name' => 'shipper-shop-preview-previews', 'status' => 'active']);
    $project = ploiFixture(['name' => 'shop']);
    $provider = $api->provider(['server_ready_poll_interval' => 0]);
    foreach ([1, 2] as $number) {
        expect($provider->apply($project, sharedPreviewProfile("pr-{$number}.example.com")))->toBeTrue($provider->getLastError());
    }

    expect($provider->destroy($project, sharedPreviewProfile('pr-1.example.com')))->toBeFalse()
        ->and($provider->getLastError())->toContain('Refusing to destroy Ploi server while other sites remain')
        ->and($api->values('servers', 'id'))->toBe([1, 5])
        ->and($api->values('servers/5/sites', 'domain'))->toBe(['pr-2.example.com'])
        ->and($provider->destroy($project, sharedPreviewProfile('pr-2.example.com')))->toBeTrue($provider->getLastError())
        ->and($api->values('servers', 'id'))->toBe([1]);
});
