<?php

declare(strict_types=1);

use Mockery as m;
use Ploi\Http\Response;
use Ploi\Ploi;
use Ploi\Resources\Alias;
use Ploi\Resources\Certificate;
use Ploi\Resources\Cronjob;
use Ploi\Resources\Daemon;
use Ploi\Resources\Database;
use Ploi\Resources\Deployment;
use Ploi\Resources\Environment;
use Ploi\Resources\NetworkRule;
use Ploi\Resources\NginxConfiguration;
use Ploi\Resources\Queue;
use Ploi\Resources\Redirect;
use Ploi\Resources\Repository;
use Ploi\Resources\Server;
use Ploi\Resources\Site;
use ShipperCli\ProviderPloi\PloiProvider;
use ShipperCli\ProviderPloi\PloiPlugin;
use ShipperCli\ProviderPloi\ServerLifecycleClientInterface;
use ShipperCli\Contracts\CapabilityManifest;

test('plugin exposes the ploi provider mapping', function (): void {
    expect((new PloiPlugin)->providers())->toBe(['ploi' => PloiProvider::class]);
});

test('provider declares capability states explicitly', function (): void {
    $capabilities = (new PloiProvider)->capabilities();

    expect($capabilities['app_deploy']['state'])->toBe('supported')
        ->and($capabilities['server_lifecycle']['state'])->toBe('partial')
        ->and($capabilities['previews']['limitations'][0])->toContain('orphan-cleanup flow')
        ->and($capabilities['previews']['limitations'][0])->toContain('${GITHUB_PR_NUMBER}')
        ->and($capabilities['background_workloads']['state'])->toBe('supported')
        ->and($capabilities['rollback']['state'])->toBe('unsupported');
});

test('provider capability manifest conforms to the shared contract', function (): void {
    expect(CapabilityManifest::from((new PloiProvider)->capabilities())->toArray())
        ->toBe((new PloiProvider)->capabilities());
});

function makePluginProject(): object
{
    return new class
    {
        public function name(): string
        {
            return 'api';
        }

        public function path(): string
        {
            return './api';
        }

        public function repository(): array
        {
            return [
                'provider' => 'github',
                'name' => 'ulties/shipper',
            ];
        }

        public function webDirectory(): string
        {
            return '/public';
        }

        public function projectRoot(): string
        {
            return '/';
        }

        public function databases(): array
        {
            return [];
        }
    };
}

function makePluginServer(array $spec = [], ?string $cleanup = null): object
{
    return new class($spec, $cleanup)
    {
        public function __construct(
            private readonly array $spec,
            private readonly ?string $cleanup,
        ) {}

        public function mode(): string
        {
            return 'create';
        }

        public function id(): ?string
        {
            return null;
        }

        public function cleanup(): ?string
        {
            return $this->cleanup;
        }

        public function ttl(): ?string
        {
            return '72h';
        }

        public function spec(): array
        {
            return $this->spec;
        }
    };
}

function makePluginProfile(?object $server = null): object
{
    return new class($server)
    {
        public function __construct(private readonly ?object $server) {}

        public function name(): string
        {
            return 'preview';
        }

        public function branch(): string
        {
            return 'feature/test';
        }

        public function get(string $key): mixed
        {
            return match ($key) {
                'domain' => 'preview.example.com',
                default => null,
            };
        }

        public function server(): ?object
        {
            return $this->server;
        }
    };
}

afterEach(function (): void {
    m::close();
});

test('provider package validates required create lifecycle fields', function (): void {
    $provider = new PloiProvider([
        'api_key' => 'token',
    ]);

    $errors = $provider->validate(
        makePluginProject(),
        makePluginProfile(makePluginServer([
            'name' => 'api-preview',
        ], 'destroy')),
    );

    expect($errors)->toContain('Ploi create server mode requires infrastructure.server.spec.credential (or provider_id/provider) as digits');
    expect($errors)->toContain('Ploi create server mode requires infrastructure.server.spec.region');
    expect($errors)->toContain('Ploi create server mode requires infrastructure.server.spec.plan (or size)');
});

test('provider package plan shows managed server lifecycle actions', function (): void {
    $provider = new PloiProvider([
        'api_key' => 'token',
    ]);

    $plan = $provider->plan(
        makePluginProject(),
        makePluginProfile(makePluginServer([
            'name' => 'api-pr-123',
            'credential' => '42',
            'region' => 'eu-west',
            'plan' => 'small',
        ], 'destroy')),
    );

    expect($plan['server_mode'])->toBe('create');
    expect($plan['server_id'])->toBeNull();
    expect($plan['actions'])->toContain('Create server: api-pr-123');
    expect($plan['actions'])->toContain('Mark created server as managed: shipper-api-preview-api-pr-123');
    expect($plan['actions'])->toContain('Cleanup policy for created server: destroy');
});

test('provider package resolves existing managed server by name', function (): void {
    $client = m::mock(Ploi::class);
    $serverResource = m::mock(Server::class);
    $firstResponse = m::mock(Response::class);
    $secondResponse = m::mock(Response::class);

    $firstResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 2],
    ]);
    $secondResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [
            (object) ['id' => 321, 'name' => 'shipper-api-preview-api-pr-123'],
        ],
        'meta' => (object) ['last_page' => 2],
    ]);

    $serverResource->shouldReceive('page')->with(1, 50)->once()->andReturn($firstResponse);
    $serverResource->shouldReceive('page')->with(2, 50)->once()->andReturn($secondResponse);
    $client->shouldReceive('server')->withNoArgs()->twice()->andReturn($serverResource);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        public function resolve(object $project, object $profile, bool $createIfMissing = false): int
        {
            return $this->resolveServerIdForProfile($project, $profile, $createIfMissing);
        }
    };

    $profile = makePluginProfile(makePluginServer([
        'name' => 'api-pr-123',
        'credential' => '42',
        'region' => 'eu-west',
        'plan' => 'small',
    ], 'destroy'));

    expect($provider->resolve(makePluginProject(), $profile, true))->toBe(321);
});

test('provider package verifies an existing server before deployment', function (): void {
    $lifecycleClient = new class implements ServerLifecycleClientInterface
    {
        public int $requestedServerId = 0;

        public function list(): array
        {
            return [];
        }

        public function get(int $serverId): object
        {
            $this->requestedServerId = $serverId;

            return (object) ['id' => $serverId, 'name' => 'production'];
        }

        public function create(string $name, int $credential, string $region, string $plan, array $options = []): int
        {
            throw new LogicException('Not used');
        }

        public function delete(int $serverId): void
        {
            throw new LogicException('Not used');
        }
    };
    $provider = new class($lifecycleClient) extends PloiProvider
    {
        public function __construct(ServerLifecycleClientInterface $lifecycleClient)
        {
            parent::__construct(['api_key' => 'token', 'server_id' => '123'], $lifecycleClient);
        }

        public function resolve(object $project, object $profile): int
        {
            return $this->resolveServerIdForProfile($project, $profile);
        }
    };

    expect($provider->resolve(makePluginProject(), makePluginProfile()))->toBe(123)
        ->and($lifecycleClient->requestedServerId)->toBe(123);
});

test('provider package fails clearly when an existing server cannot be loaded', function (): void {
    $lifecycleClient = new class implements ServerLifecycleClientInterface
    {
        public function list(): array
        {
            return [];
        }

        public function get(int $serverId): object
        {
            throw new RuntimeException("Ploi server {$serverId} was not found");
        }

        public function create(string $name, int $credential, string $region, string $plan, array $options = []): int
        {
            throw new LogicException('Not used');
        }

        public function delete(int $serverId): void
        {
            throw new LogicException('Not used');
        }
    };
    $provider = new class($lifecycleClient) extends PloiProvider
    {
        public function __construct(ServerLifecycleClientInterface $lifecycleClient)
        {
            parent::__construct(['api_key' => 'token', 'server_id' => '404'], $lifecycleClient);
        }

        public function resolve(object $project, object $profile): int
        {
            return $this->resolveServerIdForProfile($project, $profile);
        }
    };

    expect(fn (): int => $provider->resolve(makePluginProject(), makePluginProfile()))
        ->toThrow(RuntimeException::class, 'Ploi server 404 was not found');
});

test('provider package creates managed server when missing', function (): void {
    $client = m::mock(Ploi::class);
    $serverResource = m::mock(Server::class);
    $listResponse = m::mock(Response::class);
    $createResponse = m::mock(Response::class);

    $listResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 1],
    ]);
    $createResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => (object) ['id' => 654],
    ]);

    $serverResource->shouldReceive('page')->with(1, 50)->once()->andReturn($listResponse);
    $serverResource->shouldReceive('create')
        ->once()
        ->with('shipper-api-preview-api-pr-456', 42, 'eu-west', 'small', m::type('array'))
        ->andReturn($createResponse);

    $client->shouldReceive('server')->withNoArgs()->twice()->andReturn($serverResource);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        public function resolve(object $project, object $profile, bool $createIfMissing = false): int
        {
            return $this->resolveServerIdForProfile($project, $profile, $createIfMissing);
        }
    };

    $profile = makePluginProfile(makePluginServer([
        'name' => 'api-pr-456',
        'credential' => '42',
        'region' => 'eu-west',
        'plan' => 'small',
        'php_version' => '8.3',
    ], 'destroy'));

    expect($provider->resolve(makePluginProject(), $profile, true))->toBe(654);
});

test('provider package deletes managed created server on destroy cleanup', function (): void {
    $client = m::mock(Ploi::class);
    $listResource = m::mock(Server::class);
    $serverResource = m::mock(Server::class);
    $siteCollection = m::mock(Site::class);
    $siteResource = m::mock(Site::class);
    $databaseCollection = m::mock(Database::class);
    $listResponse = m::mock(Response::class);
    $siteListResponse = m::mock(Response::class);
    $databaseListResponse = m::mock(Response::class);
    $siteDeleteResponse = m::mock(Response::class);
    $deleteResponse = m::mock(Response::class);

    $listResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [
            (object) ['id' => 999, 'name' => 'shipper-api-preview-api-pr-999'],
        ],
        'meta' => (object) ['last_page' => 1],
    ]);
    $present = (object) ['data' => [(object) ['id' => 55, 'domain' => 'preview.example.com']], 'meta' => (object) ['last_page' => 1]];
    $siteListResponse->shouldReceive('getJson')->andReturn($present, $present,
        (object) ['data' => [], 'meta' => (object) ['last_page' => 1]]);
    $databaseListResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 1],
    ]);
    $siteDeleteResponse->shouldReceive('getJson')->andReturn((object) ['message' => 'Site deleted']);
    $deleteResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => (object) ['id' => 999, 'status' => 'destroying'],
    ]);

    $listResource->shouldReceive('page')->with(1, 50)->twice()->andReturn($listResponse);
    $siteCollection->shouldReceive('page')->with(1, 50)->times(3)->andReturn($siteListResponse);
    $databaseCollection->shouldReceive('page')->with(1, 50)->times(3)->andReturn($databaseListResponse);
    $siteResource->shouldReceive('delete')->once()->andReturn($siteDeleteResponse);
    $serverResource->shouldReceive('sites')->withNoArgs()->times(3)->andReturn($siteCollection);
    $serverResource->shouldReceive('databases')->withNoArgs()->times(3)->andReturn($databaseCollection);
    $serverResource->shouldReceive('sites')->with(55)->once()->andReturn($siteResource);
    $serverResource->shouldReceive('delete')->once()->andReturn($deleteResponse);
    $beforeDelete = m::mock(Response::class);
    $beforeDelete->shouldReceive('getJson')->andReturn((object) ['data' => (object) ['id' => 999, 'status' => 'active']]);
    $reads = 0;
    $serverResource->shouldReceive('get')->twice()->andReturnUsing(function () use (&$reads, $beforeDelete) {
        if ($reads++ === 0) return $beforeDelete;
        throw new \Ploi\Exceptions\Http\NotFound;
    });

    $client->shouldReceive('server')->withNoArgs()->twice()->andReturn($listResource);
    $client->shouldReceive('server')->with(999)->times(6)->andReturn($serverResource);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        // Ownership behavior is exercised separately; this fixture isolates its named operation.
        protected function assertSiteOwnership(object $project, object $profile, int $serverId, int $siteId): void {}

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }
    };

    $result = $provider->destroy(
        makePluginProject(),
        makePluginProfile(makePluginServer([
            'name' => 'api-pr-999',
            'credential' => '42',
            'region' => 'eu-west',
            'plan' => 'small',
        ], 'destroy')),
    );

    expect($result)->toBeTrue();
});

test('provider package refuses deleting unmanaged created server', function (): void {
    $client = m::mock(Ploi::class);
    $listResource = m::mock(Server::class);
    $listResponse = m::mock(Response::class);

    $listResponse->shouldReceive('getJson')->twice()->andReturn((object) [
        'data' => [
            (object) ['id' => 777, 'name' => 'api-pr-777'],
        ],
        'meta' => (object) ['last_page' => 1],
    ]);

    $listResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [
            (object) ['id' => 777, 'name' => 'api-pr-777'],
        ],
        'meta' => (object) ['last_page' => 1],
    ]);

    $listResource->shouldReceive('page')->with(1, 50)->times(3)->andReturn($listResponse);
    $client->shouldReceive('server')->withNoArgs()->times(3)->andReturn($listResource);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }
    };

    $result = $provider->destroy(
        makePluginProject(),
        makePluginProfile(makePluginServer([
            'name' => 'api-pr-777',
            'credential' => '42',
            'region' => 'eu-west',
            'plan' => 'small',
        ], 'destroy')),
    );

    expect($result)->toBeFalse();
    expect($provider->getLastError())->toBe('Refusing to delete unmanaged server: api-pr-777');
});

test('provider package runs post-apply capabilities without relying on the core Ploi class', function (): void {
    $provider = new class extends PloiProvider
    {
        /** @var array<int, string> */
        public array $operations = [];

        protected function applyAliases(object $profile): array
        {
            $this->operations[] = 'aliases';

            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyDeployScript(object $project, object $profile): array
        {
            $this->operations[] = 'deploy-script';

            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyEnvironment(object $project, object $profile): array
        {
            $this->operations[] = 'environment';

            return ['success' => true, 'message' => 'ok'];
        }

        protected function applySsl(object $project, object $profile): array
        {
            $this->operations[] = 'ssl';

            return ['success' => true, 'message' => 'ok'];
        }

        protected function deploymentLogs(int $serverId, int $siteId): array
        {
            return ['deployment complete'];
        }
    };
    $serverId = new ReflectionProperty(PloiProvider::class, 'lastServerId');
    $serverId->setValue($provider, 123);
    $siteId = new ReflectionProperty(PloiProvider::class, 'lastSiteId');
    $siteId->setValue($provider, 456);

    $result = $provider->postApply(makePluginProject(), makePluginProfile());

    expect($result)->toBe([
        'success' => true,
        'message' => 'Ploi post-apply configuration completed',
        'logs' => ['deployment complete'],
    ])->and($provider->operations)->toBe(['aliases', 'deploy-script', 'environment', 'ssl']);
});

test('provider package creates enabled redirects and skips disabled redirects', function (): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $site = m::mock(Site::class);
    $redirects = m::mock(Redirect::class);
    $response = m::mock(Response::class);
    $response->shouldReceive('getJson')->once()->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 1],
    ]);
    $redirects->shouldReceive('page')->with(1, 50)->once()->andReturn($response);
    $redirects->shouldReceive('create')->once()->with('/old', '/new', 'permanent');
    $site->shouldReceive('redirects')->once()->andReturn($redirects);
    $server->shouldReceive('sites')->with(456)->once()->andReturn($site);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        protected function applyAliases(object $profile): array
        {
            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyDeployScript(object $project, object $profile): array
        {
            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyEnvironment(object $project, object $profile): array
        {
            return ['success' => true, 'message' => 'ok'];
        }

        protected function applySsl(object $project, object $profile): array
        {
            return ['success' => true, 'message' => 'ok'];
        }

        protected function deploymentLogs(int $serverId, int $siteId): array
        {
            return [];
        }
    };

    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 456);

    $project = new class
    {
        public function redirects(): array
        {
            return [
                'enabled' => new class
                {
                    public function from(): string { return '/old'; }
                    public function to(): string { return '/new'; }
                    public function type(): int { return 301; }
                    public function enabled(): bool { return true; }
                },
                'disabled' => new class
                {
                    public function from(): string { return '/skip'; }
                    public function to(): string { return '/ignored'; }
                    public function type(): int { return 302; }
                    public function enabled(): bool { return false; }
                },
            ];
        }
    };

    expect($provider->postApply($project, new stdClass))
        ->toMatchArray(['success' => true, 'message' => 'Ploi post-apply configuration completed']);
});

test('provider package reconciles network rules with the core fromIp value', function (): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $networkRules = m::mock(NetworkRule::class);
    $response = m::mock(Response::class);
    $response->shouldReceive('getJson')->once()->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 1],
    ]);
    $networkRules->shouldReceive('page')->with(1, 50)->once()->andReturn($response);
    $networkRules->shouldReceive('create')
        ->once()
        ->with('http [shippercli-managed-api-preview-http]', 8080, 'tcp', '203.0.113.0/24', 'allow');
    $server->shouldReceive('networkRules')->withNoArgs()->once()->andReturn($networkRules);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        protected function applyAliases(object $profile): array
        {
            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyDeployScript(object $project, object $profile): array
        {
            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyEnvironment(object $project, object $profile): array
        {
            return ['success' => true, 'message' => 'ok'];
        }

        protected function applySsl(object $project, object $profile): array
        {
            return ['success' => true, 'message' => 'ok'];
        }

        protected function deploymentLogs(int $serverId, int $siteId): array
        {
            return [];
        }
    };

    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 456);

    $project = new class
    {
        public function name(): string { return 'api'; }

        public function networkRules(): array
        {
            return [
                'http' => new class
                {
                    public function name(): string { return 'http'; }
                    public function port(): int { return 8080; }
                    public function type(): string { return 'tcp'; }
                    public function ruleType(): string { return 'allow'; }
                    public function fromIp(): ?string { return '203.0.113.0/24'; }
                    public function enabled(): bool { return true; }
                },
            ];
        }
    };

    expect($provider->postApply($project, makePluginProfile()))
        ->toMatchArray(['success' => true, 'message' => 'Ploi post-apply configuration completed']);
});

test('provider package applies a supported PHP version only when it changes', function (): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $site = m::mock(Site::class);
    $versionsResponse = m::mock(Response::class);
    $siteResponse = m::mock(Response::class);
    $versionsResponse->shouldReceive('getJson')->once()->andReturn((object) [
        'data' => [(object) ['version' => '8.3'], (object) ['version' => '8.4']],
    ]);
    $siteResponse->shouldReceive('getJson')->once()->andReturn((object) [
        'data' => (object) ['php_version' => '8.3'],
    ]);
    $server->shouldReceive('phpVersions')->once()->andReturn($versionsResponse);
    $server->shouldReceive('sites')->with(456)->once()->andReturn($site);
    $site->shouldReceive('get')->once()->andReturn($siteResponse);
    $site->shouldReceive('phpVersion')->once()->with('8.4');
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        protected function applyAliases(object $profile): array { return ['success' => true, 'message' => 'ok']; }
        protected function applyDeployScript(object $project, object $profile): array { return ['success' => true, 'message' => 'ok']; }
        protected function applyEnvironment(object $project, object $profile): array { return ['success' => true, 'message' => 'ok']; }
        protected function applySsl(object $project, object $profile): array { return ['success' => true, 'message' => 'ok']; }
        protected function deploymentLogs(int $serverId, int $siteId): array { return []; }
    };

    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 456);

    $project = new class
    {
        public function phpVersion(): string { return '8.4'; }
    };

    expect($provider->postApply($project, new stdClass))
        ->toMatchArray(['success' => true, 'message' => 'Ploi post-apply configuration completed']);
});

test('provider package applies a changed complete NGINX configuration', function (): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $site = m::mock(Site::class);
    $configuration = m::mock(NginxConfiguration::class);
    $response = m::mock(Response::class);
    $response->shouldReceive('getJson')->once()->andReturn((object) [
        'data' => (object) ['content' => 'server { listen 80; }'],
    ]);
    $configuration->shouldReceive('get')->once()->andReturn($response);
    $configuration->shouldReceive('update')->once()->with('server { listen 443; }');
    $site->shouldReceive('nginxConfiguration')->once()->andReturn($configuration);
    $server->shouldReceive('sites')->with(456)->once()->andReturn($site);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        protected function applyAliases(object $profile): array { return ['success' => true, 'message' => 'ok']; }
        protected function applyDeployScript(object $project, object $profile): array { return ['success' => true, 'message' => 'ok']; }
        protected function applyEnvironment(object $project, object $profile): array { return ['success' => true, 'message' => 'ok']; }
        protected function applySsl(object $project, object $profile): array { return ['success' => true, 'message' => 'ok']; }
        protected function deploymentLogs(int $serverId, int $siteId): array { return []; }
    };

    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 456);

    $project = new class
    {
        public function nginxConfig(): string { return 'server { listen 443; }'; }
    };

    expect($provider->postApply($project, new stdClass))
        ->toMatchArray(['success' => true, 'message' => 'Ploi post-apply configuration completed']);
});

test('provider package lists sites across every page', function (): void {
    $lifecycleClient = m::mock(ServerLifecycleClientInterface::class);
    $lifecycleClient->shouldReceive('get')->with(123)->once()->andReturn((object) ['id' => 123]);
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $sites = m::mock(Site::class);
    $firstResponse = m::mock(Response::class);
    $secondResponse = m::mock(Response::class);
    $firstResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 2],
    ]);
    $secondResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) ['id' => 55, 'domain' => 'preview.example.com']],
        'meta' => (object) ['last_page' => 2],
    ]);
    $sites->shouldReceive('page')->with(1, 50)->once()->andReturn($firstResponse);
    $sites->shouldReceive('page')->with(2, 50)->once()->andReturn($secondResponse);
    $server->shouldReceive('sites')->withNoArgs()->once()->andReturn($sites);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);
    $provider = new class($client, $lifecycleClient) extends PloiProvider
    {
        public function __construct(
            private readonly Ploi $fakeClient,
            ServerLifecycleClientInterface $lifecycleClient,
        ) {
            parent::__construct(['api_key' => 'token', 'server_id' => '123'], $lifecycleClient);
        }

        // Ownership behavior is exercised separately; this fixture isolates its named operation.
        protected function assertSiteOwnership(object $project, object $profile, int $serverId, int $siteId): void {}

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }
    };

    expect($provider->listSites(makePluginProject(), makePluginProfile()))->toBe([
        ['site_id' => 55, 'domain' => 'preview.example.com'],
    ]);
});

test('unsafe database cleanup preserves the site', function (bool $associated): void {
    $lifecycleClient = m::mock(ServerLifecycleClientInterface::class);
    $lifecycleClient->shouldReceive('get')->with(123)->once()->andReturn((object) ['id' => 123]);
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $databases = m::mock(Database::class);
    $database = m::mock(Database::class);
    $site = m::mock(Site::class);
    $environment = m::mock(Environment::class);
    $site->shouldReceive('environment')->andReturn($environment);
    $marker = hash('sha256', json_encode(['api', 'preview', 'api_preview'], JSON_THROW_ON_ERROR));
    $key = 'SHIPPERCLI_DATABASE_'.strtoupper(substr(hash('sha256', 'api_preview'), 0, 24));
    $environment->shouldReceive('get->getJson')->andReturn((object) ['data' => (object) ['content' => "{$key}=created:{$marker}"]]);
    $firstResponse = m::mock(Response::class);
    $secondResponse = m::mock(Response::class);
    $siteDeleteResponse = m::mock(Response::class);
    $firstResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 2],
    ]);
    $secondResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) ['id' => 9, 'name' => 'api_preview', 'site' => (object) ['id' => $associated ? 55 : 999]]],
        'meta' => (object) ['last_page' => 2],
    ]);
    $siteDeleteResponse->shouldReceive('getJson')->andReturn((object) ['message' => 'Site deleted']);
    $databases->shouldReceive('page')->with(1, 50)->once()->andReturn($firstResponse);
    $databases->shouldReceive('page')->with(2, 50)->once()->andReturn($secondResponse);
    if ($associated) {
        $database->shouldReceive('delete')->once()->andThrow(new RuntimeException('permission denied'));
        $server->shouldReceive('databases')->with(9)->once()->andReturn($database);
    } else {
        $database->shouldNotReceive('delete');
    }
    $server->shouldReceive('sites')->with(55)->andReturn($site);
    $site->shouldNotReceive('delete');
    $server->shouldReceive('databases')->withNoArgs()->once()->andReturn($databases);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);
    $provider = new class($client, $lifecycleClient) extends PloiProvider
    {
        public function __construct(
            private readonly Ploi $fakeClient,
            ServerLifecycleClientInterface $lifecycleClient,
        ) {
            parent::__construct(['api_key' => 'token', 'server_id' => '123'], $lifecycleClient);
        }

        // Ownership behavior is exercised separately; this fixture isolates its named operation.
        protected function assertSiteOwnership(object $project, object $profile, int $serverId, int $siteId): void {}

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }
    };
    $project = new class
    {
        public function name(): string
        {
            return 'api';
        }

        public function databases(): array
        {
            return [new class
            {
                public function name(): string
                {
                    return '${PROJECT_NAME}_${PROFILE}';
                }

                public function user(): string
                {
                    return 'api';
                }

                public function type(): string
                {
                    return 'mysql';
                }
            }];
        }
    };

    expect($provider->deleteSiteWithDatabases($project, makePluginProfile(), 55))->toBeFalse()
        ->and($provider->getLastError())->toContain($associated ? 'permission denied' : 'association with site 55 cannot be proven');
})->with([true, false]);

test('create-mode retain cleanup deletes the profile site but retains the server', function (): void {
    $lifecycleClient = m::mock(ServerLifecycleClientInterface::class);
    $lifecycleClient->shouldReceive('list')->once()->andReturn([
        (object) ['id' => 999, 'name' => 'shipper-api-preview-api-pr-999'],
    ]);
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $siteCollection = m::mock(Site::class);
    $site = m::mock(Site::class);
    $databaseCollection = m::mock(Database::class);
    $siteListResponse = m::mock(Response::class);
    $databaseListResponse = m::mock(Response::class);
    $siteDeleteResponse = m::mock(Response::class);
    $present = (object) ['data' => [(object) ['id' => 55, 'domain' => 'preview.example.com']], 'meta' => (object) ['last_page' => 1]];
    $siteListResponse->shouldReceive('getJson')->andReturn($present, $present,
        (object) ['data' => [], 'meta' => (object) ['last_page' => 1]]);
    $databaseListResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 1],
    ]);
    $siteDeleteResponse->shouldReceive('getJson')->andReturn((object) ['message' => 'Site deleted']);
    $siteCollection->shouldReceive('page')->with(1, 50)->times(3)->andReturn($siteListResponse);
    $databaseCollection->shouldReceive('page')->with(1, 50)->twice()->andReturn($databaseListResponse);
    $site->shouldReceive('delete')->once()->andReturn($siteDeleteResponse);
    $server->shouldReceive('sites')->withNoArgs()->times(3)->andReturn($siteCollection);
    $server->shouldReceive('databases')->withNoArgs()->twice()->andReturn($databaseCollection);
    $server->shouldReceive('sites')->with(55)->once()->andReturn($site);
    $server->shouldNotReceive('delete');
    $client->shouldReceive('server')->with(999)->twice()->andReturn($server);
    $provider = new class($client, $lifecycleClient) extends PloiProvider
    {
        public function __construct(
            private readonly Ploi $fakeClient,
            ServerLifecycleClientInterface $lifecycleClient,
        ) {
            parent::__construct(['api_key' => 'token'], $lifecycleClient);
        }

        // Ownership behavior is exercised separately; this fixture isolates its named operation.
        protected function assertSiteOwnership(object $project, object $profile, int $serverId, int $siteId): void {}

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }
    };

    expect($provider->destroy(
        makePluginProject(),
        makePluginProfile(makePluginServer([
            'name' => 'api-pr-999',
            'credential' => '42',
            'region' => 'eu-west',
            'plan' => 'small',
        ], 'retain')),
    ))->toBeTrue();
});

test('existing-site apply refreshes repository and validates deployment polling', function (mixed $poll, bool $valid, bool $timedOut = false, bool $slowRead = false, bool $triggerSuccess = true): void {
    $operations = [];
    $lifecycleClient = m::mock(ServerLifecycleClientInterface::class);
    $lifecycleClient->shouldReceive('get')->with(123)->once()->andReturn((object) ['id' => 123, 'status' => 'active']);
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $siteCollection = m::mock(Site::class);
    $site = m::mock(Site::class);
    $repository = m::mock(Repository::class);
    $deployment = m::mock(Deployment::class);
    $installResponse = m::mock(Response::class);
    $deployResponse = m::mock(Response::class);
    $deployResponse->shouldReceive('getJson')->andReturn((object) ['message' => 'Deployment has been started', 'success' => $triggerSuccess]);
    $siteListResponse = m::mock(Response::class);
    $siteStatusResponse = m::mock(Response::class);
    $siteListResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) ['id' => 55, 'domain' => 'preview.example.com']],
        'meta' => (object) ['last_page' => 1],
    ]);
    $siteStatusResponse->shouldReceive('getJson')->andReturnUsing(function () use ($poll, $slowRead) {
        if ($slowRead) usleep(1_100_000);
        return $poll;
    });
    $siteCollection->shouldReceive('page')->with(1, 50)->once()->andReturn($siteListResponse);
    $repository->shouldReceive('install')->with('github', 'feature/test', 'ulties/shipper')->once()
        ->andReturnUsing(function () use (&$operations, $installResponse): Response {
            $operations[] = 'repository';

            return $installResponse;
        });
    $deployment->shouldReceive('deploy')->once()->andReturnUsing(function () use (&$operations, $deployResponse): Response {
        $operations[] = 'deploy';

        return $deployResponse;
    });
    $site->shouldReceive('repository')->once()->andReturn($repository);
    $site->shouldReceive('deployment')->once()->andReturn($deployment);
    $site->shouldReceive('get')->times($triggerSuccess ? 1 : 0)->andReturn($siteStatusResponse);
    $server->shouldReceive('sites')->withNoArgs()->once()->andReturn($siteCollection);
    $server->shouldReceive('sites')->with(55)->times($triggerSuccess ? 3 : 2)->andReturn($site);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);
    $provider = new class($client, $lifecycleClient, $operations) extends PloiProvider
    {
        /** @var array<int, string> */
        public array $operations;

        /** @param array<int, string> $operations */
        public function __construct(
            private readonly Ploi $fakeClient,
            ServerLifecycleClientInterface $lifecycleClient,
            array &$operations,
        ) {
            $this->operations = &$operations;
            parent::__construct([
                'api_key' => 'token',
                'server_id' => '123',
                'deployment_timeout' => 1,
            ], $lifecycleClient);
        }

        // Ownership behavior is exercised separately; this fixture isolates its named operation.
        protected function assertSiteOwnership(object $project, object $profile, int $serverId, int $siteId): void {}

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        protected function applyAliases(object $profile): array
        {
            $this->operations[] = 'aliases';

            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyDeployScript(object $project, object $profile): array
        {
            $this->operations[] = 'deploy-script';

            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyEnvironment(object $project, object $profile): array
        {
            $this->operations[] = 'environment';

            return ['success' => true, 'message' => 'ok'];
        }

        protected function applySsl(object $project, object $profile): array
        {
            $this->operations[] = 'ssl';

            return ['success' => true, 'message' => 'ok'];
        }

        protected function applyWorkloads(object $project, object $profile): array
        {
            $this->operations[] = 'workloads';
            return ['success' => true, 'message' => 'ok'];
        }

        protected function deploymentLogs(int $serverId, int $siteId): array
        {
            return ['old deployment failed'];
        }
    };

    $result = $provider->apply(makePluginProject(), makePluginProfile());

    expect($result)->toBe($valid)
        ->and($operations)->toBe([...['repository', 'aliases', 'deploy-script', 'environment', 'ssl', 'deploy'], ...($valid ? ['workloads'] : [])]);
    if ($valid) expect($provider->getLastError())->toBe('');
    else expect($provider->getLastError())->toContain(!$triggerSuccess ? 'Ploi did not confirm the deployment trigger.' : ($timedOut ? 'Deployment timeout after 1 seconds.' : 'Ploi returned an invalid deployment site response.'));
})->with([
    [(object) ['data' => (object) ['id' => 55, 'server_id' => 123, 'status' => 'active']], true],
    [(object) ['data' => (object) ['id' => 55, 'status' => 'active']], false, false, false, false],
    [(object) ['data' => (object) ['id' => 55, 'status' => 'deploying']], false, true],
    [(object) ['data' => (object) ['id' => 55, 'status' => 'active']], false, true, true],
    [(object) ['data' => (object) ['id' => 56, 'status' => 'active']], false],
    [(object) ['data' => (object) ['id' => 55, 'server_id' => 124, 'status' => 'active']], false],
    [(object) ['data' => (object) ['id' => 55]], false],
    [(object) ['data' => (object) ['id' => 55, 'status' => 'unexpected']], false],
    [(object) ['success' => false, 'data' => (object) ['id' => 55, 'status' => 'active']], false],
    [(object) ['data' => (object) ['id' => 55, 'status' => 'active', 'deploying' => 0]], false],
]);

test('create-mode readiness waits until the server becomes active', function (): void {
    $lifecycleClient = m::mock(ServerLifecycleClientInterface::class);
    $lifecycleClient->shouldReceive('get')->with(654)->twice()->andReturn(
        (object) ['id' => 654, 'status' => 'provisioning'],
        (object) ['id' => 654, 'status' => 'active'],
    );
    $provider = new class($lifecycleClient) extends PloiProvider
    {
        public function __construct(ServerLifecycleClientInterface $lifecycleClient)
        {
            parent::__construct([
                'api_key' => 'token',
                'deployment_timeout' => 2,
                'server_ready_poll_interval' => 0,
            ], $lifecycleClient);
        }

        public function waitUntilReady(int $serverId): void
        {
            $this->waitForServerReady($serverId);
        }
    };

    $provider->waitUntilReady(654);
    expect(true)->toBeTrue();
});

test('generated database credentials are merged into the site environment', function (bool $hasEnvironment): void {
    $capturedEnvironment = '';
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $site = m::mock(Site::class);
    $environment = m::mock(Environment::class);
    $getResponse = m::mock(Response::class);
    $updateResponse = m::mock(Response::class);
    $getResponse->shouldReceive('getJson')->andReturnUsing(function () use (&$capturedEnvironment) {
        return (object) ['data' => (object) ['content' => $capturedEnvironment ?? 'APP_ENV=production']];
    });
    $environment->shouldReceive('get')->twice()->andReturn($getResponse);
    $environment->shouldReceive('update')->once()->andReturnUsing(function (string $content) use (&$capturedEnvironment, $updateResponse): Response {
        $capturedEnvironment = $content;

        return $updateResponse;
    });
    $site->shouldReceive('environment')->once()->andReturn($environment);
    $server->shouldReceive('sites')->with(55)->once()->andReturn($site);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);
    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        public function applyGeneratedEnvironment(object $project, object $profile): array
        {
            return $this->applyEnvironment($project, $profile);
        }
    };
    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 55);
    (new ReflectionProperty(PloiProvider::class, 'generatedEnvironment'))->setValue($provider, [
        'DB_DATABASE' => 'api_preview',
        'DB_USERNAME' => 'api',
        'DB_PASSWORD' => 'generated-secret',
    ]);
    $emptyEnvironment = new class
    {
        public function mergeWith(object $other): object
        {
            return $this;
        }

        public function variables(): array
        {
            return [];
        }
    };
    $project = new class($emptyEnvironment)
    {
        public function __construct(private readonly object $environment) {}

        public function environment(): object
        {
            return $this->environment;
        }
    };
    $profile = new class($emptyEnvironment)
    {
        public function __construct(private readonly object $environment) {}

        public function environment(): object
        {
            return $this->environment;
        }
    };

    if (! $hasEnvironment) {
        $project = new class {};
        $profile = new class {};
    }

    expect($provider->applyGeneratedEnvironment($project, $profile)['success'])->toBeTrue()
        ->and($capturedEnvironment)->toContain('DB_DATABASE=api_preview')
        ->and($capturedEnvironment)->toContain('DB_USERNAME=api')
        ->and($capturedEnvironment)->toContain('DB_PASSWORD=generated-secret');
})->with([true, false]);

test('validation accepts a supported PHP version shape', function (): void {
    $project = new class
    {
        public function repository(): array
        {
            return ['provider' => 'github', 'name' => 'shippercli/cli'];
        }

        public function cron(): array
        {
            return [new stdClass];
        }

        public function phpVersion(): string
        {
            return '8.4';
        }
    };
    $provider = new PloiProvider(['api_key' => 'token', 'server_id' => '123']);

    expect($provider->validate($project, makePluginProfile()))
        ->not->toContain('Ploi provider does not yet support configured php_version');
});

test('validation rejects enabled cron jobs and daemons without commands', function (): void {
    $project = new class
    {
        public function cron(): array
        {
            return ['scheduler' => new class {
                public function command(): string { return ''; }
            }];
        }

        public function daemons(): array
        {
            return ['horizon' => new class {
                public function command(): string { return ''; }
            }];
        }
    };

    $errors = (new PloiProvider(['api_key' => 'token', 'server_id' => '123']))->validate($project, makePluginProfile());

    expect($errors)
        ->toContain('Ploi configured cron jobs entry scheduler requires a non-empty command')
        ->toContain('Ploi configured daemons entry horizon requires a non-empty command');
});

test('plan includes configured Ploi queue workers, cron jobs, and daemons', function (): void {
    $project = new class
    {
        public function name(): string { return 'api'; }
        public function path(): string { return './api'; }
        public function repository(): array { return ['provider' => 'github', 'name' => 'shippercli/cli']; }
        public function queues(): array { return ['emails' => (object) ['enabled' => fn (): bool => true]]; }
        public function cron(): array { return ['scheduler' => (object) ['enabled' => fn (): bool => true]]; }
        public function daemons(): array { return ['horizon' => (object) ['enabled' => fn (): bool => true]]; }
    };
    $provider = emptyInventoryPlanProvider();

    $plan = $provider->plan($project, makePluginProfile());

    expect($plan['actions'])
        ->toContain('Create or reuse queue worker: emails')
        ->toContain('Create or reuse cron job: scheduler')
        ->toContain('Create or reuse daemon: horizon');
});

test('queue reconciliation replaces drift and removes unconfigured workers', function (): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $site = m::mock(Site::class);
    $resource = m::mock(Queue::class);
    $existingWorker = (object) [
        'id' => 7,
        'connection' => 'database',
        'queue' => 'default',
        'maximum_seconds' => 60,
        'sleep' => 30,
        'processes' => 1,
        'maximum_tries' => 1,
    ];
    $removedWorker = (object) [
        'id' => 8,
        'connection' => 'redis',
        'queue' => 'old',
        'maximum_seconds' => 60,
        'sleep' => 30,
        'processes' => 1,
        'maximum_tries' => 1,
    ];
    $response = m::mock(Response::class);
    $response->shouldReceive('getJson')->once()->andReturn((object) [
        'data' => [$existingWorker, $removedWorker],
        'meta' => (object) ['last_page' => 1],
    ]);
    $resource->shouldReceive('page')->with(1, 50)->once()->andReturn($response);
    $resource->shouldReceive('create')->with('database', 'default', 60, 30, 3, 1)->once();
    $deleteResource = m::mock(Queue::class);
    $deleteResource->shouldReceive('delete')->twice()->andReturn(m::mock(Response::class));
    $site->shouldReceive('queues')->withNoArgs()->once()->andReturn($resource);
    $site->shouldReceive('queues')->with(7)->once()->andReturn($deleteResource);
    $site->shouldReceive('queues')->with(8)->once()->andReturn($deleteResource);
    $server->shouldReceive('sites')->with(55)->once()->andReturn($site);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        public function configureQueues(object $project, object $profile): array
        {
            return $this->applyQueues($project, $profile);
        }
    };
    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 55);

    $project = new class
    {
        public function name(): string { return 'api'; }
        public function queues(): array { return ['emails' => new class {
            public function connection(): string { return 'database'; }
            public function queue(): string { return 'default'; }
            public function processes(): int { return 3; }
        }]; }
    };

    expect($provider->configureQueues($project, makePluginProfile()))->toMatchArray(['success' => true]);
});

test('workload reconciliation removes stale marked cron jobs and daemons', function (): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $cronResource = m::mock(Cronjob::class);
    $daemonResource = m::mock(Daemon::class);
    $cronResponse = m::mock(Response::class);
    $daemonResponse = m::mock(Response::class);
    $cronResponse->shouldReceive('getJson')->once()->andReturn((object) [
        'data' => [(object) ['id' => 11, 'command' => 'php artisan schedule:run # shippercli-managed-api-preview-old']],
        'meta' => (object) ['last_page' => 1],
    ]);
    $daemonResponse->shouldReceive('getJson')->once()->andReturn((object) [
        'data' => [(object) ['id' => 12, 'command' => 'php artisan horizon # shippercli-managed-api-preview-old']],
        'meta' => (object) ['last_page' => 1],
    ]);
    $cronResource->shouldReceive('page')->with(1, 50)->once()->andReturn($cronResponse);
    $daemonResource->shouldReceive('page')->with(1, 50)->once()->andReturn($daemonResponse);
    $cronDelete = m::mock(Cronjob::class);
    $daemonDelete = m::mock(Daemon::class);
    $cronDelete->shouldReceive('delete')->once()->andReturn(m::mock(Response::class));
    $daemonDelete->shouldReceive('delete')->once()->andReturn(m::mock(Response::class));
    $server->shouldReceive('cronjobs')->withNoArgs()->once()->andReturn($cronResource);
    $server->shouldReceive('cronjobs')->with(11)->once()->andReturn($cronDelete);
    $server->shouldReceive('daemons')->withNoArgs()->once()->andReturn($daemonResource);
    $server->shouldReceive('daemons')->with(12)->once()->andReturn($daemonDelete);
    $client->shouldReceive('server')->with(123)->twice()->andReturn($server);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        public function configureCron(object $project, object $profile): array
        {
            return $this->applyCron($project, $profile);
        }

        public function configureDaemons(object $project, object $profile): array
        {
            return $this->applyDaemons($project, $profile);
        }
    };
    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 55);
    $project = new class
    {
        public function name(): string { return 'api'; }
        public function cron(): array { return []; }
        public function daemons(): array { return []; }
    };

    expect($provider->configureCron($project, makePluginProfile()))->toMatchArray(['success' => true])
        ->and($provider->configureDaemons($project, makePluginProfile()))->toMatchArray(['success' => true]);
});

test('post-apply invokes mocked workload provisioning in order', function (): void {
    $operations = [];
    $provider = new class($operations) extends PloiProvider
    {
        /** @var array<int, string> */
        private array $capturedOperations;

        /** @param array<int, string> $operations */
        public function __construct(array &$operations)
        {
            $this->capturedOperations =& $operations;

            parent::__construct(['api_key' => 'token', 'server_id' => '123']);
        }

        protected function applyQueues(object $project, object $profile): array
        {
            $this->capturedOperations[] = 'queues';

            return ['success' => true, 'message' => 'queues'];
        }

        protected function applyCron(object $project, object $profile): array
        {
            $this->capturedOperations[] = 'cron';

            return ['success' => true, 'message' => 'cron'];
        }

        protected function applyDaemons(object $project, object $profile): array
        {
            $this->capturedOperations[] = 'daemons';

            return ['success' => true, 'message' => 'daemons'];
        }

        public function configureWorkloads(object $project, object $profile): array
        {
            return $this->applyWorkloads($project, $profile);
        }
    };
    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 55);

    $result = $provider->configureWorkloads(makePluginProject(), makePluginProfile());

    expect($result['success'])->toBeTrue()
        ->and($operations)->toBe(['queues', 'cron', 'daemons']);
});

test('post-apply creates only missing aliases and passes force https to SSL', function (): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $site = m::mock(Site::class);
    $alias = m::mock(Alias::class);
    $certificate = m::mock(Certificate::class);
    $aliasResponse = m::mock(Response::class);
    $aliasCreateResponse = m::mock(Response::class);
    $certificateResponse = m::mock(Response::class);
    $certificateCreateResponse = m::mock(Response::class);
    $aliasResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) ['domain' => 'www.example.com']],
    ]);
    $certificateResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [],
        'meta' => (object) ['last_page' => 1],
    ]);
    $alias->shouldReceive('get')->once()->andReturn($aliasResponse);
    $alias->shouldReceive('create')->with(['api.example.com'])->once()->andReturn($aliasCreateResponse);
    $certificate->shouldReceive('page')->with(1, 50)->once()->andReturn($certificateResponse);
    $certificate->shouldReceive('create')->with('preview.example.com', 'letsencrypt', true)->once()->andReturn($certificateCreateResponse);
    $site->shouldReceive('alias')->once()->andReturn($alias);
    $site->shouldReceive('certificates')->once()->andReturn($certificate);
    $server->shouldReceive('sites')->with(55)->twice()->andReturn($site);
    $client->shouldReceive('server')->with(123)->twice()->andReturn($server);
    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        public function configureAliases(object $profile): array
        {
            return $this->applyAliases($profile);
        }

        public function configureSsl(object $project, object $profile): array
        {
            return $this->applySsl($project, $profile);
        }
    };
    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 55);
    $profile = new class
    {
        public function aliases(): array
        {
            return ['www.example.com', 'api.example.com'];
        }

        public function get(string $key): mixed
        {
            return $key === 'domain' ? 'preview.example.com' : null;
        }
    };
    $project = new class
    {
        public function ssl(): object
        {
            return new class
            {
                public function enabled(): bool
                {
                    return true;
                }

                public function type(): string
                {
                    return 'letsencrypt';
                }

                public function forceHttps(): bool
                {
                    return true;
                }
            };
        }
    };

    expect($provider->configureAliases($profile)['success'])->toBeTrue()
        ->and($provider->configureSsl($project, $profile)['success'])->toBeTrue();
});

test('post-apply skips SSL create when the domain already has a certificate', function (): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $site = m::mock(Site::class);
    $certificate = m::mock(Certificate::class);
    $response = m::mock(Response::class);
    $response->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) ['id' => 7, 'domain' => 'preview.example.com']],
        'meta' => (object) ['last_page' => 1],
    ]);
    $certificate->shouldReceive('page')->with(1, 50)->once()->andReturn($response);
    $certificate->shouldNotReceive('create');
    $site->shouldReceive('certificates')->once()->andReturn($certificate);
    $server->shouldReceive('sites')->with(55)->once()->andReturn($site);
    $client->shouldReceive('server')->with(123)->once()->andReturn($server);
    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }

        public function configureSsl(object $project, object $profile): array
        {
            return $this->applySsl($project, $profile);
        }
    };
    (new ReflectionProperty(PloiProvider::class, 'lastServerId'))->setValue($provider, 123);
    (new ReflectionProperty(PloiProvider::class, 'lastSiteId'))->setValue($provider, 55);
    $profile = new class
    {
        public function get(string $key): mixed
        {
            return $key === 'domain' ? 'preview.example.com' : null;
        }
    };
    $project = new class
    {
        public function ssl(): object
        {
            return new class
            {
                public function enabled(): bool
                {
                    return true;
                }

                public function type(): string
                {
                    return 'letsencrypt';
                }

                public function forceHttps(): bool
                {
                    return false;
                }
            };
        }
    };

    expect($provider->configureSsl($project, $profile)['success'])->toBeTrue();
});

test('existing-server plans verify ownership without writes', function (string $mode): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $sites = m::mock(Site::class);
    $client->shouldReceive('server')->with(123)->andReturn($server);
    $server->shouldReceive('sites')->withNoArgs()->once()->andReturn($sites);
    $sites->shouldNotReceive('create');
    $sites->shouldNotReceive('delete');
    if ($mode === 'error') {
        $sites->shouldReceive('page')->once()->andThrow(new RuntimeException('sensitive error'));
    } else {
        $siteDomain = $mode === 'uppercase' ? 'preview.example.com' : ($mode === 'new' ? null : 'preview.example.com');
        $sites->shouldReceive('page->getJson')->andReturn((object) ['data' => $siteDomain === null ? [] : [(object) ['id' => 55, 'domain' => $siteDomain]], 'meta' => (object) ['last_page' => 1]]);
        if ($mode !== 'new') {
            $server->shouldReceive('sites')->with(55)->zeroOrMoreTimes()->andReturn($sites);
            $marker = hash('sha256', json_encode(['api', 'preview'], JSON_THROW_ON_ERROR));
            $env = match ($mode) {
                'owned' => 'SHIPPERCLI_OWNERSHIP='.$marker,
                'malformed' => 'SHIPPERCLI_OWNERSHIP="unterminated',
                default => 'SHIPPERCLI_OWNERSHIP=another-scope',
            };
            $sites->shouldReceive('environment->get->getJson')->once()->andReturn((object) ['data' => (object) ['content' => $env]]);
            if ($mode === 'owned') {
                $dbs = m::mock(Database::class);
                $server->shouldReceive('databases')->once()->andReturn($dbs);
                $dbs->shouldReceive('page->getJson')->andReturn((object) ['data' => [], 'meta' => (object) ['last_page' => 1]]);
                $sites->shouldReceive('environment->get->getJson')->once()->andReturn((object) ['data' => (object) ['content' => $env]]);
            }
        }
    }
    $provider = new class($client) extends PloiProvider {
        public function __construct(private Ploi $fakeClient) { parent::__construct(['server_id' => '123']); }
        protected function getClient(): Ploi { return $this->fakeClient; }
    };
    $project = new class { public function name(): string { return 'api'; } };
    $profile = new class($mode === 'uppercase' ? 'PREVIEW.EXAMPLE.COM' : 'preview.example.com') {
        public function __construct(private string $domain) {}
        public function name(): string { return 'preview'; }
        public function get(string $key): mixed { return $key === 'domain' ? $this->domain : null; }
    };
    $plan = $provider->plan($project, $profile);
    expect($plan['blocked'])->toBe(! in_array($mode, ['new', 'owned'], true));
    if ($plan['blocked']) {
        expect($plan['actions'])->toHaveCount(1)
            ->and($plan['actions'][0])->toStartWith('BLOCKED:')
            ->not->toContain('sensitive error');
    }
    m::close();
})->with(['new', 'owned', 'uppercase', 'unowned', 'malformed', 'error']);

test('apply fails closed when an existing database site association cannot be proven', function (mixed $linkedId): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $sites = m::mock(Site::class);
    $site = m::mock(Site::class);
    $repository = m::mock(Repository::class);
    $databases = m::mock(Database::class);
    $serverResponse = m::mock(Response::class);
    $siteListResponse = m::mock(Response::class);
    $databaseListResponse = m::mock(Response::class);

    $serverResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => (object) ['id' => 123, 'status' => 'active'],
    ]);
    $siteListResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) ['id' => 55, 'domain' => 'preview.example.com']],
        'meta' => (object) ['last_page' => 1],
    ]);
    $databaseListResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) [
            'id' => 9,
            'name' => 'api_preview',
            'site' => (object) ['id' => $linkedId],
        ]],
        'meta' => (object) ['last_page' => 1],
    ]);

    $sites->shouldReceive('page')->with(1, 50)->once()->andReturn($siteListResponse);
    $databases->shouldReceive('page')->with(1, 50)->once()->andReturn($databaseListResponse);
    $repository->shouldReceive('install')->with('github', 'feature/test', 'ulties/shipper')->once();
    $site->shouldReceive('repository')->once()->andReturn($repository);
    $server->shouldReceive('sites')->withNoArgs()->once()->andReturn($sites);
    $server->shouldReceive('sites')->with(55)->once()->andReturn($site);
    $server->shouldReceive('databases')->withNoArgs()->once()->andReturn($databases);
    $server->shouldReceive('get')->once()->andReturn($serverResponse);
    $client->shouldReceive('server')->with(123)->twice()->andReturn($server);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token', 'server_id' => '123']);
        }

        // Keep this regression focused on database association after site ownership is established.
        protected function assertSiteOwnership(object $project, object $profile, int $serverId, int $siteId): void {}

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }
    };
    $project = new class
    {
        public function name(): string
        {
            return 'api';
        }

        public function repository(): array
        {
            return ['provider' => 'github', 'name' => 'ulties/shipper'];
        }

        public function databases(): array
        {
            return [new class
            {
                public function name(): string
                {
                    return 'api_preview';
                }

                public function user(): string
                {
                    return 'api';
                }

                public function type(): string
                {
                    return 'mysql';
                }
            }];
        }
    };
    $profile = new class
    {
        public function name(): string
        {
            return 'preview';
        }

        public function get(string $key): mixed
        {
            return $key === 'domain' ? 'preview.example.com' : null;
        }

        public function branch(): string
        {
            return 'feature/test';
        }
    };

    expect($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain('Existing Ploi database api_preview is not attached to site 55');
})->with([999, '55junk', 55.9, '55.9', '5.5e1', ' 55', '055']);

test('apply refuses an unmanaged or differently scoped Ploi site before mutations', function (string $content): void {
    $client = m::mock(Ploi::class);
    $server = m::mock(Server::class);
    $sites = m::mock(Site::class);
    $site = m::mock(Site::class);
    $repository = m::mock(Repository::class);
    $databases = m::mock(Database::class);
    $serverResponse = m::mock(Response::class);
    $siteListResponse = m::mock(Response::class);
    $databaseListResponse = m::mock(Response::class);

    $serverResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => (object) ['id' => 123, 'status' => 'active'],
    ]);
    $siteListResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) ['id' => 55, 'domain' => 'preview.example.com']],
        'meta' => (object) ['last_page' => 1],
    ]);
    $databaseListResponse->shouldReceive('getJson')->andReturn((object) [
        'data' => [(object) [
            'id' => 9,
            'name' => 'api_preview',
            'site' => (object) ['id' => 999],
        ]],
        'meta' => (object) ['last_page' => 1],
    ]);

    $sites->shouldReceive('page')->with(1, 50)->once()->andReturn($siteListResponse);
    $databases->shouldNotReceive('page');
    $repository->shouldNotReceive('install');
    $site->shouldReceive('environment->get->getJson')->andReturn((object) ['data' => (object) ['content' => $content]]);
    $site->shouldNotReceive('repository');
    $server->shouldReceive('sites')->withNoArgs()->once()->andReturn($sites);
    $server->shouldReceive('sites')->with(55)->once()->andReturn($site);
    $server->shouldNotReceive('databases');
    $server->shouldReceive('get')->once()->andReturn($serverResponse);
    $client->shouldReceive('server')->with(123)->times(3)->andReturn($server);

    $provider = new class($client) extends PloiProvider
    {
        public function __construct(private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token', 'server_id' => '123']);
        }

        protected function getClient(): Ploi
        {
            return $this->fakeClient;
        }
    };
    $project = new class
    {
        public function name(): string
        {
            return 'api';
        }

        public function repository(): array
        {
            return ['provider' => 'github', 'name' => 'ulties/shipper'];
        }

        public function databases(): array
        {
            return [new class
            {
                public function name(): string
                {
                    return 'api_preview';
                }

                public function user(): string
                {
                    return 'api';
                }

                public function type(): string
                {
                    return 'mysql';
                }
            }];
        }
    };
    $profile = new class
    {
        public function name(): string
        {
            return 'preview';
        }

        public function get(string $key): mixed
        {
            return $key === 'domain' ? 'preview.example.com' : null;
        }

        public function branch(): string
        {
            return 'feature/test';
        }
    };

    expect($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain('matching Shipper ownership evidence is missing');
})->with(['', 'APP_ENV=production', 'SHIPPERCLI_OWNERSHIP='.hash('sha256', json_encode(['other', 'preview'], JSON_THROW_ON_ERROR))]);

/** An in-memory Ploi site 55 that owns "old" and "main", adopted "shared", next to databases it does not own. */
function ploiReconciliationApi(): object
{
    return new class
    {
        /** @var array<int, array{string, int}> */
        public array $databases = [1 => ['main', 55], 2 => ['old', 55], 3 => ['elsewhere', 56]];

        public string $environment;

        /** @var list<string> */
        public array $calls = [];

        public bool $siteDeleted = false;

        public function __construct()
        {
            $this->environment = "DB_HOST=127.0.0.1\nDB_DATABASE=main\nDB_USERNAME=api\nDB_PASSWORD=secret\n"
                .'SHIPPERCLI_OWNERSHIP='.hash('sha256', json_encode(['api', 'production'], JSON_THROW_ON_ERROR));
            foreach (['main', 'old', 'elsewhere'] as $name) {
                $this->environment .= "\n".self::key($name).'=created:'.hash('sha256', json_encode(['api', 'production', $name], JSON_THROW_ON_ERROR));
            }
        }

        public static function key(string $name): string
        {
            return 'SHIPPERCLI_DATABASE_'.strtoupper(substr(hash('sha256', $name), 0, 24));
        }

        public function __invoke(\Psr\Http\Message\RequestInterface $request): \GuzzleHttp\Promise\PromiseInterface
        {
            $method = $request->getMethod();
            $path = (string) preg_replace('#^.*?servers/123/?#', '', $request->getUri()->getPath());
            $data = null;
            if ($method === 'GET' && $path === 'sites') {
                $data = $this->siteDeleted ? [] : [['id' => 55, 'domain' => 'app.example.test']];
            } elseif ($method === 'GET' && $path === 'databases') {
                $data = array_map(static fn (int $id, array $row): array => ['id' => $id, 'name' => $row[0], 'site' => ['id' => $row[1]]], array_keys($this->databases), $this->databases);
            } elseif ($path === 'sites/55') {
                if ($method === 'DELETE') {
                    $this->siteDeleted = true;

                    return $this->json(['message' => 'Site deleted']);
                }
                $data = ['id' => 55, 'domain' => 'app.example.test', 'status' => 'active'];
            } elseif ($path === 'sites/55/env') {
                if ($method !== 'GET') {
                    $this->environment = json_decode((string) $request->getBody(), true)['content'];
                }
                $data = ['content' => $this->environment];
            } elseif ($path === 'sites/55/deploy') {
                $this->calls[] = 'deploy';

                return $this->json(['message' => 'Deployment has been started']);
            } elseif ($method === 'DELETE' && preg_match('#^databases/(\d+)$#', $path, $matches) === 1) {
                $this->calls[] = 'delete '.$this->databases[(int) $matches[1]][0];
                unset($this->databases[(int) $matches[1]]);

                return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200));
            } elseif ($path === '') {
                $data = ['id' => 123, 'status' => 'active'];
            }

            return $this->json(['data' => $data ?? [], 'meta' => ['last_page' => 1]]);
        }

        private function json(array $body): \GuzzleHttp\Promise\PromiseInterface
        {
            return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200, [], json_encode($body, JSON_THROW_ON_ERROR)));
        }
    };
}

function ploiReconciliationProvider(object $api, bool $reconcile): PloiProvider
{
    $client = new \ShipperCli\ProviderPloi\PloiApiClient('token', new \GuzzleHttp\Client(['handler' => $api, 'base_uri' => 'https://ploi.io/api/']));

    return new class($reconcile, $client) extends PloiProvider
    {
        public function __construct(bool $reconcile, private readonly Ploi $fakeClient)
        {
            parent::__construct(['api_key' => 'token', 'server_id' => '123', 'reconcile_databases' => $reconcile]);
        }

        protected function getClient(): Ploi { return $this->fakeClient; }

        protected function resolveServerIdForProfile(object $project, object $profile, bool $createIfMissing = false): int { return 123; }

        protected function applyWorkloads(object $project, object $profile): array { return ['success' => true, 'message' => 'ok']; }
    };
}

function ploiReconciliationProject(): object
{
    return new class
    {
        public function name(): string { return 'api'; }
        public function repository(): array { return ['provider' => 'github', 'name' => 'example/api']; }
        public function databases(): array
        {
            return [new class
            {
                public function name(): string { return 'main'; }
                public function user(): string { return 'api'; }
            }];
        }
    };
}

function ploiReconciliationProfile(): object
{
    return new class
    {
        public function name(): string { return 'production'; }
        public function branch(): string { return 'main'; }
        public function get(string $key, mixed $default = null): mixed { return $key === 'domain' ? 'app.example.test' : $default; }
    };
}

test('undeclared Shipper-created databases are deleted by apply only when opted in', function (bool $reconcile): void {
    $api = ploiReconciliationApi();
    $provider = ploiReconciliationProvider($api, $reconcile);
    $project = ploiReconciliationProject();
    $profile = ploiReconciliationProfile();

    $plan = $provider->plan($project, $profile);
    expect(array_values(array_filter($plan['actions'], static fn (string $action): bool => str_contains($action, 'no longer declared'))))->toBe([$reconcile
        ? 'Delete database and its data, no longer declared: old'
        : 'Keep database, no longer declared: old (set reconcile_databases: true to delete it)']);
    expect($api->calls)->toBe([]);

    expect($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($api->calls)->toBe($reconcile ? ['deploy', 'delete old'] : ['deploy'])
        ->and(array_column($api->databases, 0))->toBe($reconcile ? ['main', 'elsewhere'] : ['main', 'old', 'elsewhere']);

    // A database recreated by hand under the old name is not Shipper's to delete.
    $api->databases[2] = ['old', 55];
    $api->calls = [];
    expect($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($api->calls)->toBe(['deploy']);
})->with([false, true]);

test('destroy deletes an undeclared database only when opted in', function (bool $reconcile): void {
    $api = ploiReconciliationApi();
    $provider = ploiReconciliationProvider($api, $reconcile);

    expect($provider->destroy(ploiReconciliationProject(), ploiReconciliationProfile()))->toBe($reconcile)
        ->and($api->calls)->toBe($reconcile ? ['delete main', 'delete old'] : [])
        ->and($api->siteDeleted)->toBe($reconcile);
    if (! $reconcile) {
        expect($provider->getLastError())->toContain('old', 'reconcile_databases');
    }
})->with([false, true]);

test('validation rejects a non-boolean reconcile_databases option', function (): void {
    $provider = new PloiProvider(['api_key' => 'token', 'server_id' => '123', 'reconcile_databases' => 'yes']);

    expect($provider->validate(ploiReconciliationProject(), ploiReconciliationProfile()))
        ->toContain('Ploi reconcile_databases must be true or false');
});
