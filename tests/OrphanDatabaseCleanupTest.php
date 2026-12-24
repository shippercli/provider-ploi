<?php

declare(strict_types=1);

require_once __DIR__.'/FakePloiApi.php';

function orphanDatabase(): object
{
    return new class {
        public function name(): string { return 'shop_${PROFILE}_${GITHUB_PR_NUMBER}'; }

        public function user(): string { return 'shop_${PROFILE}_${GITHUB_PR_NUMBER}'; }

        public function type(): string { return 'mysql'; }
    };
}

/** @return array{FakePloiApi, array<int, int>} Previews 41 and 42, deployed as their pull request jobs would. */
function deployedPreviews(object $project): array
{
    $api = new FakePloiApi;
    $sites = [];
    try {
        foreach ([41, 42] as $number) {
            putenv('GITHUB_PR_NUMBER='.$number);
            $provider = $api->provider();
            $profile = ploiFixture(['name' => 'preview', 'domain' => "pr-{$number}.example.com"]);
            expect($provider->apply($project, $profile))->toBeTrue($provider->getLastError());
            $sites[$number] = max($api->values('servers/1/sites', 'id'));
        }
    } finally {
        putenv('GITHUB_PR_NUMBER');
    }

    return [$api, $sites];
}

test('orphan cleanup removes the databases named after the pull request of the site', function (): void {
    $project = ploiFixture(['name' => 'shop', 'databases' => [orphanDatabase()]]);
    [$api, $sites] = deployedPreviews($project);
    $template = ploiFixture(['name' => 'preview', 'domain' => 'PR-${GITHUB_PR_NUMBER}.example.com']);
    $provider = $api->provider();

    expect(array_column($provider->listSites($project, $template), 'site_id'))->toBe(array_values($sites))
        ->and($provider->deleteSiteWithDatabases($project, $template, $sites[41]))->toBeTrue($provider->getLastError())
        ->and($api->values('servers/1/databases', 'name'))->toBe(['shop_preview_42'])
        ->and($api->values('servers/1/sites', 'id'))->toBe([$sites[42]])
        // The number belongs to that one site; ordinary commands still require the variable.
        ->and($provider->destroy($project, $template))->toBeFalse()
        ->and($provider->getLastError())->toContain('GITHUB_PR_NUMBER');
});

test('orphan cleanup refuses unresolved databases when the site does not match the preview domain', function (): void {
    $project = ploiFixture(['name' => 'shop', 'databases' => [orphanDatabase()]]);
    [$api, $sites] = deployedPreviews($project);
    $template = ploiFixture(['name' => 'preview', 'domain' => 'review-${GITHUB_PR_NUMBER}.example.com']);
    $provider = $api->provider();
    $deleted = null;
    try {
        $deleted = $provider->deleteSiteWithDatabases($project, $template, $sites[41]);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('GITHUB_PR_NUMBER');
    }

    expect($deleted)->not->toBeTrue()
        ->and($api->values('servers/1/databases', 'name'))->toBe(['shop_preview_41', 'shop_preview_42'])
        ->and($api->values('servers/1/sites', 'id'))->toBe(array_values($sites));
});
