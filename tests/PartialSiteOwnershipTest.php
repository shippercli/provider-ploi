<?php

declare(strict_types=1);

require_once __DIR__.'/FakePloiApi.php';

test('a site whose first deployment failed stays manageable', function (string $request): void {
    $api = new FakePloiApi;
    $project = ploiFixture(['name' => 'shop']);
    $profile = ploiFixture(['name' => 'production', 'domain' => 'shop.example.com', 'aliases' => []]);
    $api->failures = [$request => 422];
    $provider = $api->provider();
    expect($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain('HTTP 422')->not->toContain('ownership')
        ->and($api->values('servers/1/sites', 'domain'))->toBe(['shop.example.com']);

    $api->failures = [];
    expect($api->provider()->apply($project, $profile))->toBeTrue()
        ->and($api->values('servers/1/sites', 'id'))->toBe([100]);

    $retry = $api->provider();
    expect($retry->destroy($project, $profile))->toBeTrue($retry->getLastError())
        ->and($api->values('servers/1/sites', 'id'))->toBe([]);
})->with(['repository installation' => 'POST servers/1/sites/100/repository']);

test('reports a created site whose ownership could not be recorded', function (): void {
    $api = new FakePloiApi;
    $api->failures = ['POST servers/1/sites/100/repository' => 422, 'GET servers/1/sites/100/env' => 500];
    $provider = $api->provider();
    expect($provider->apply(ploiFixture(['name' => 'shop']), ploiFixture(['name' => 'production', 'domain' => 'shop.example.com'])))->toBeFalse()
        ->and($provider->getLastError())->toContain('HTTP 422')
        ->toContain('Ploi site 100 was created without an ownership marker');
});

test('a failed deployment never marks an existing unowned site', function (): void {
    $api = new FakePloiApi;
    $api->add('servers/1/sites', ['id' => 9, 'domain' => 'shop.example.com', 'status' => 'active']);
    $provider = $api->provider();
    expect($provider->apply(ploiFixture(['name' => 'shop']), ploiFixture(['name' => 'production', 'domain' => 'shop.example.com'])))->toBeFalse()
        ->and($provider->getLastError())->toContain('matching Shipper ownership evidence is missing')
        ->and($api->environments)->toBe([]);
});
