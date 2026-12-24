<?php

declare(strict_types=1);

use ShipperCli\ProviderPloi\Tests\FakePloiApi;
use function ShipperCli\ProviderPloi\Tests\ploiFixture;

require_once __DIR__.'/FakePloiApi.php';

test('the plan names every configuration apply changes without exposing values', function (): void {
    $variables = static fn (array $values): object => new class($values) {
        /** @param array<string, string> $values */
        public function __construct(private readonly array $values) {}

        /** @return array<string, string> */
        public function variables(): array { return $this->values; }
    };
    $project = new class($variables(['APP_KEY' => 'base64:project-secret', 'APP_URL' => 'https://example.com'])) {
        public function __construct(private readonly object $environment) {}

        public function name(): string { return 'shop'; }

        /** @return array<string, string> */
        public function repository(): array { return ['provider' => 'github', 'name' => 'acme/api']; }

        /** @return array<string, object> */
        public function databases(): array { return []; }

        public function environment(): object { return $this->environment; }

        public function deployScript(): string { return 'deploy --token=script-secret'; }

        public function phpVersion(): string { return '8.4'; }

        public function nginxConfig(): string { return 'server { # nginx-secret }'; }

        public function ssl(): object
        {
            return new class {
                public function enabled(): bool { return true; }
            };
        }

        /** @return array<string, object> */
        public function redirects(): array
        {
            $redirect = static fn (string $from, bool $enabled): object => new class($from, $enabled) {
                public function __construct(private readonly string $from, private readonly bool $enabled) {}

                public function from(): string { return $this->from; }

                public function to(): string { return '/new'; }

                public function enabled(): bool { return $this->enabled; }
            };

            return ['old' => $redirect('/old', true), 'off' => $redirect('/off', false)];
        }
    };
    $profile = new class($variables(['APP_ENV' => 'production', 'APP_URL' => 'https://shop.example.com'])) {
        public function __construct(private readonly object $environment) {}

        public function name(): string { return 'production'; }

        public function branch(): string { return 'main'; }

        public function get(string $key): mixed { return $key === 'domain' ? 'shop.example.com' : null; }

        /** @return list<string> */
        public function aliases(): array { return ['www.shop.example.com']; }

        public function environment(): object { return $this->environment; }
    };

    $plan = (new FakePloiApi)->provider()->plan($project, $profile);
    expect($plan['actions'])->toContain(
        'Add missing domain aliases: www.shop.example.com',
        'Update deployment script',
        'Set environment variables: APP_ENV, APP_KEY, APP_URL',
        'Ensure SSL certificate for: shop.example.com',
        'Set PHP version: 8.4',
        'Replace NGINX configuration',
        'Create or reuse redirect: /old -> /new',
    )->and(json_encode($plan))->not->toContain('secret')->not->toContain('/off');
});

test('the plan omits configuration that is not declared', function (): void {
    $plan = (new FakePloiApi)->provider()->plan(ploiFixture(['name' => 'shop']), ploiFixture(['name' => 'production', 'domain' => 'shop.example.com']));
    expect($plan['actions'])->toBe([
        'Use existing server: 1',
        'Create or find site for domain: shop.example.com',
        'Install repository: github:acme/api (main)',
        'Deploy site via Ploi API',
        'Run deployment script',
    ]);
});
