<?php

declare(strict_types=1);

namespace ShipperCli\ProviderPloi\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use ShipperCli\ProviderPloi\PloiApiClient;
use ShipperCli\ProviderPloi\PloiProvider;

/** Stateful in-memory Ploi API, so tests exercise the real SDK and keep state between applies. */
final class FakePloiApi
{
    /** @var array<string, array<int, array<string, mixed>>> Records by collection path, such as servers/1/crontabs. */
    public array $records = [];

    /** @var array<int, string> Environment content by site ID. */
    public array $environments = [];

    /** @var list<string> Requests as "METHOD path". */
    public array $requests = [];

    /** @var array<string, int> HTTP status to return for a "METHOD path" request. */
    public array $failures = [];

    private int $nextId = 100;

    public function __construct()
    {
        $this->add('servers', ['id' => 1, 'name' => 'web', 'status' => 'active']);
    }

    /** @param array<string, mixed> $record */
    public function add(string $collection, array $record): int
    {
        $id = $record['id'] ?? $this->nextId++;
        $this->records[$collection][$id] = ['id' => $id] + $record;

        return $id;
    }

    /** @return list<mixed> */
    public function values(string $collection, string $field): array
    {
        return array_column($this->records[$collection] ?? [], $field);
    }

    /** @param array<string, mixed> $config */
    public function provider(array $config = []): PloiProvider
    {
        $provider = new PloiProvider($config + ['api_key' => 'token', 'server_id' => '1']);
        $http = new Client(['base_uri' => 'https://ploi.test/api/', 'handler' => $this->handle(...)]);
        (new \ReflectionProperty(PloiProvider::class, 'client'))->setValue($provider, new PloiApiClient('token', $http));

        return $provider;
    }

    private function handle(RequestInterface $request): PromiseInterface
    {
        $method = $request->getMethod();
        $path = substr($request->getUri()->getPath(), strlen('/api/'));
        $this->requests[] = $method.' '.$path;
        $status = $this->failures[$method.' '.$path] ?? 200;
        $body = json_decode((string) $request->getBody(), true) ?? [];
        $result = $status === 200 ? $this->respond($method, $path, $body) : [];

        return Create::promiseFor(new Response($result === null ? 404 : $status, [], json_encode($result ?? [], JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    private function respond(string $method, string $path, array $body): ?array
    {
        if (preg_match('#^servers/\d+/sites/(\d+)/(env|deploy|repository|log|php-version|deploy/script)$#', $path, $match) === 1) {
            $site = (int) $match[1];
            if ($match[2] === 'env') {
                if ($method === 'PATCH') {
                    $this->environments[$site] = $body['content'];
                }

                return ['data' => ['content' => $this->environments[$site] ?? '']];
            }

            return $match[2] === 'deploy' ? ['message' => 'Deployment has been started'] : ['data' => []];
        }
        if (preg_match('#^(.+)/(\d+)$#', $path, $match) === 1) {
            [, $collection, $id] = $match;
            $record = $this->records[$collection][(int) $id] ?? null;
            if ($record !== null && $method === 'DELETE') {
                unset($this->records[$collection][(int) $id]);
                if ($collection === 'servers') {
                    return ['data' => ['status' => 'destroying'] + $record];
                }

                return ['message' => 'Deleted'];
            }

            return $record === null ? null : ['data' => $record];
        }
        if ($method === 'POST') {
            if (isset($body['root_domain'])) {
                $body += ['domain' => $body['root_domain'], 'status' => 'active'];
            }
            if (isset($body['site_id'])) {
                $body['site'] = ['id' => $body['site_id']];
            }

            return ['data' => $this->records[$path][$this->add($path, $body)]];
        }

        return ['data' => array_values($this->records[$path] ?? []), 'meta' => ['current_page' => 1, 'last_page' => 1]];
    }
}

/** @param array<string, mixed> $values Accessor results by method name. */
function ploiFixture(array $values): object
{
    return new class($values) {
        /** @param array<string, mixed> $values */
        public function __construct(private readonly array $values) {}

        public function name(): string { return $this->values['name']; }

        public function branch(): string { return $this->values['branch'] ?? 'main'; }

        public function get(string $key): mixed { return $this->values[$key] ?? null; }

        /** @return array<string, mixed> */
        public function repository(): array { return ['provider' => 'github', 'name' => 'acme/api']; }

        /** @return array<string, object> */
        public function databases(): array { return $this->values['databases'] ?? []; }

        /** @return array<string, object> */
        public function cron(): array { return $this->values['cron'] ?? []; }

        /** @return array<string, object> */
        public function daemons(): array { return $this->values['daemons'] ?? []; }

        /** @return array<string, object> */
        public function networkRules(): array { return $this->values['networkRules'] ?? []; }

        /** Shipper CLI records only these sections; network rules are never reported here. */
        public function hasSection(string $section): bool
        {
            return in_array($section, ['databases', 'queues', 'cron', 'daemons'], true) && array_key_exists($section, $this->values);
        }
    };
}

function ploiWorkload(string $command): object
{
    return new class($command) {
        public function __construct(private readonly string $command) {}

        public function command(): string { return $this->command; }
    };
}
