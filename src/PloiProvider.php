<?php

declare(strict_types=1);

namespace ShipperCli\ProviderPloi;

use Ploi\Ploi;
use ShipperCli\Contracts\DeploymentLogsProviderInterface;
use ShipperCli\Contracts\DeploymentProviderInterface;
use ShipperCli\Contracts\DeploymentStatusProviderInterface;
use ShipperCli\Contracts\ProviderCapabilitiesInterface;

class PloiProvider implements DeploymentLogsProviderInterface, DeploymentProviderInterface, DeploymentStatusProviderInterface, ProviderCapabilitiesInterface
{
    private const MANAGED_SERVER_PREFIX = 'shipper';

    private const LOG_FETCH_DELAY_SECONDS = 5;

    private const MAX_ERROR_LOG_ENTRIES = 10;

    /** @var array<string, mixed> */
    private readonly array $config;

    private ?Ploi $client = null;

    private ?ServerLifecycleClientInterface $serverLifecycleClient;

    private string $lastError = '';

    private int $lastServerId = 0;

    private int $lastSiteId = 0;

    /** @var array<string, string> */
    private array $generatedEnvironment = [];

    private bool $configurationApplied = false;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [], ?ServerLifecycleClientInterface $serverLifecycleClient = null)
    {
        $this->config = $config;
        $this->serverLifecycleClient = $serverLifecycleClient;
    }

    public function getName(): string
    {
        return 'ploi';
    }

    public function capabilities(): array
    {
        return [
            'app_deploy' => ['state' => 'supported'],
            'server_lifecycle' => ['state' => 'partial', 'notes' => 'Server creation and ownership-safe cleanup follow the Ploi API structure and require live account verification.'],
            'domain_management' => ['state' => 'supported'],
            'ssl' => ['state' => 'supported'],
            'databases' => ['state' => 'supported'],
            'profiles' => ['state' => 'supported'],
            'background_workloads' => ['state' => 'supported'],
            'env' => ['state' => 'supported'],
            'observability' => ['state' => 'partial', 'limitations' => ['Deployment and error logs are available, but application metrics are not exposed through the provider.']],
            'rollback' => ['state' => 'unsupported'],
            'previews' => ['state' => 'partial', 'limitations' => ['The CLI orphan-cleanup flow removes owned preview sites, configured databases attached to those sites, and managed workloads when the profile is named preview and its domain contains ${GITHUB_PR_NUMBER}. Cleanup verifies ownership and database association; it does not clean up preview resources for arbitrary domain patterns.']],
        ];
    }

    public function validate(object $project, object $profile): array
    {
        $errors = [];
        try {
            $this->databaseEnvironmentPrefixes($project);
            $this->assertUniqueResolvedDatabaseNames($project, $profile);
            $this->configuredDatabasePasswords($project, $profile);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $errors[] = $exception->getMessage();
        }

        if (\array_key_exists('reconcile_databases', $this->config) && ! \is_bool($this->config['reconcile_databases'])) {
            $errors[] = 'Ploi reconcile_databases must be true or false';
        }

        $apiKey = $this->config['api_key'] ?? null;
        if (! \is_string($apiKey) || $apiKey === '') {
            $errors[] = 'Ploi API key is required';
        } elseif (\preg_match('/\$\{[A-Z_][A-Z0-9_]*\}/', $apiKey) === 1) {
            $errors[] = 'Ploi API key contains an unresolved environment variable';
        }

        $server = $this->extractServerLifecycle($profile);
        if ($server === null) {
            $serverId = $this->config['server_id'] ?? null;
            if ((! \is_string($serverId) && ! \is_int($serverId)) || (string) $serverId === '') {
                $errors[] = 'Ploi server ID is required';
            } elseif (! \ctype_digit((string) $serverId)) {
                $errors[] = 'Ploi server ID must contain only digits';
            }
        } else {
            if (($server['mode'] ?? null) === 'create' && \method_exists($project, 'phpVersion')
                && \is_string($project->phpVersion()) && $project->phpVersion() !== ''
                && \is_array($server['spec'] ?? null) && ! \array_key_exists('php_version', $server['spec'])) {
                $server['spec']['php_version'] = $project->phpVersion();
            }
            $errors = [...$errors, ...$this->validateServerLifecycle($server)];
        }

        $domain = $this->profileValue($profile, 'domain');
        if (! \is_string($domain) || $domain === '') {
            $errors[] = 'Domain is required for profile';
        }

        $repository = $this->projectRepository($project);
        $repoProvider = $repository['provider'] ?? null;
        if (! \is_string($repoProvider) || $repoProvider === '') {
            $errors[] = 'Repository provider is required';
        }

        $repoName = $repository['name'] ?? null;
        if (! \is_string($repoName) || $repoName === '') {
            $errors[] = 'Repository name is required';
        }

        $networkRules = \method_exists($project, 'networkRules') ? $project->networkRules() : [];
        if (\is_array($networkRules)) {
            foreach ($networkRules as $name => $rule) {
                if (! \is_object($rule)) {
                    continue;
                }

                $ruleName = \method_exists($rule, 'name') ? (string) $rule->name() : (string) $name;
                $port = \method_exists($rule, 'port') ? (int) $rule->port() : 0;
                $type = \method_exists($rule, 'type') ? \strtolower((string) $rule->type()) : '';
                $ruleType = \method_exists($rule, 'ruleType') ? \strtolower((string) $rule->ruleType()) : '';
                if ($ruleName === '') {
                    $errors[] = "Ploi configured network rule {$name} requires a name";
                }
                if ($port < 1 || $port > 65535) {
                    $errors[] = "Ploi configured network rule {$name} port must be between 1 and 65535";
                }
                if (! \in_array($type, ['tcp', 'udp'], true)) {
                    $errors[] = "Ploi configured network rule {$name} type must be tcp or udp";
                }
                if (! \in_array($ruleType, ['allow', 'deny'], true)) {
                    $errors[] = "Ploi configured network rule {$name} rule_type must be allow or deny";
                }
            }
        }

        $redirects = \method_exists($project, 'redirects') ? $project->redirects() : [];
        if (\is_array($redirects)) {
            foreach ($redirects as $name => $redirect) {
                if (! \is_object($redirect) || ! $this->redirectEnabled($redirect)) {
                    continue;
                }

                $from = \method_exists($redirect, 'from') ? $redirect->from() : '';
                $to = \method_exists($redirect, 'to') ? $redirect->to() : '';
                if (! \is_string($from) || $from === '' || ! \is_string($to) || $to === '') {
                    $errors[] = "Ploi configured redirect {$name} requires non-empty from and to values";
                }

                $type = \method_exists($redirect, 'type') ? $redirect->type() : 301;
                if ($this->redirectType($type) === null) {
                    $errors[] = "Ploi configured redirect {$name} has an unsupported type; use 301, 302, permanent, or redirect";
                }
            }
        }

        foreach (['cron' => 'cron jobs', 'daemons' => 'daemons'] as $method => $label) {
            foreach ($this->configuredWorkloads($project, $method) as $name => $workload) {
                if ($this->workloadEnabled($workload) && $this->workloadString($workload, 'command') === '') {
                    $errors[] = "Ploi configured {$label} entry {$name} requires a non-empty command";
                }
            }
        }

        $phpVersion = \method_exists($project, 'phpVersion') ? $project->phpVersion() : '';
        if (\is_string($phpVersion) && $phpVersion !== '') {
            if (\preg_match('/^\d+\.\d+$/', $phpVersion) !== 1) {
                $errors[] = 'Ploi configured php_version must use the major.minor format';
            }
        }

        $nginxConfig = \method_exists($project, 'nginxConfig') ? $project->nginxConfig() : '';
        if (! \is_string($nginxConfig)) {
            $errors[] = 'Ploi configured nginx_config must be a string';
        }

        return $errors;
    }

    public function plan(object $project, object $profile): array
    {
        $this->assertUniqueResolvedDatabaseNames($project, $profile);
        $this->configuredDatabasePasswords($project, $profile);
        $server = $this->extractServerLifecycle($profile);
        $serverId = $server !== null && ($server['mode'] ?? null) === 'create' ? null : $this->getServerId($profile);
        $actions = [];

        if ($server !== null && ($server['mode'] ?? null) === 'create') {
            $serverName = $this->displayServerName($server);
            $managedServerName = $this->managedServerName($project, $profile, $server);
            $actions[] = 'Create server: '.$serverName;
            $actions[] = 'Mark created server as managed: '.$managedServerName;

            $cleanup = $server['cleanup'] ?? null;
            if (\is_string($cleanup) && $cleanup !== '') {
                $actions[] = 'Cleanup policy for created server: '.$cleanup;
            }
        } else {
            $actions[] = 'Use existing server: '.$serverId;
        }

        $domain = $this->profileValue($profile, 'domain');
        $repository = $this->projectRepository($project);
        $branch = $this->profileBranch($profile);
        $repoProvider = \is_string($repository['provider'] ?? null) ? $repository['provider'] : 'unknown';
        $repoName = \is_string($repository['name'] ?? null) ? $repository['name'] : 'unknown';

        $blocked = null;
        $siteIdForPlan = null;
        if ($serverId !== null) {
            try {
                $siteForPlan = null;
                foreach ($this->siteInventory($this->getClient()->server((int) $serverId)->sites()) as $candidate) {
                    if (! \is_string($candidate->domain ?? null) || ! \is_int($candidate->id ?? null) || $candidate->id < 1) {
                        throw new \RuntimeException('Ploi site inventory contains an invalid identity.');
                    }
                    if ($this->domainsMatch($candidate->domain, $domain)) {
                        $this->assertSiteOwnership($project, $profile, (int) $serverId, $candidate->id);
                        $siteForPlan = $candidate;
                        $siteIdForPlan = $candidate->id;
                    }
                }
                if ($siteForPlan !== null) {
                    $this->planDatabaseActions($actions, $this->getClient()->server((int) $serverId), $siteIdForPlan, $project, $profile);
                }
            } catch (\Throwable) {
                $blocked = 'Unable to verify matching Ploi site and database ownership. Check API access and review the project/profile markers before deployment.';
            }
        }

        if ($blocked === null) {
            $actions[] = 'Create or find site for domain: '.(\is_string($domain) ? $domain : '');
            $actions[] = "Install repository: {$repoProvider}:{$repoName} ({$branch})";
        }

        if ($serverId === null || $siteIdForPlan === null) foreach ($this->projectDatabases($project) as $database) {
            $dbName = $this->interpolateDatabaseName(
                $this->databaseValue($database, 'name'),
                $this->projectName($project),
                $this->profileName($profile),
            );
            $dbUser = $this->interpolateDatabaseName(
                $this->databaseValue($database, 'user'),
                $this->projectName($project),
                $this->profileName($profile),
            );
            $actions[] = "Create or find database: {$dbName} (user: {$dbUser}, type: ".$this->databaseValue($database, 'type').')';
        }

        $actions[] = 'Deploy site via Ploi API';
        $actions[] = 'Run deployment script';

        foreach (['queues' => 'queue worker', 'cron' => 'cron job', 'daemons' => 'daemon'] as $method => $label) {
            foreach ($this->configuredWorkloads($project, $method) as $name => $workload) {
                if ($this->workloadEnabled($workload)) {
                    $actions[] = 'Create or reuse '.$label.': '.(string) $name;
                }
            }
        }

        $note = $server !== null && ($server['mode'] ?? null) === 'create'
            ? 'This may provision a new Ploi server and create a real deployment.'
            : 'This will create a real deployment on Ploi server '.$serverId;

        return [
            'provider' => $this->getName(),
            'project' => $this->projectName($project),
            'profile' => $this->profileName($profile),
            'branch' => $branch,
            'path' => $this->projectPath($project),
            'server_mode' => $server['mode'] ?? 'existing',
            'server_id' => $server !== null && ($server['mode'] ?? null) === 'create' ? null : $serverId,
            'server_cleanup' => $server['cleanup'] ?? null,
            'server_spec' => $server['spec'] ?? [],
            'domain' => \is_string($domain) ? $domain : '',
            'repository' => "{$repoProvider}:{$repoName}",
            'web_directory' => $this->projectWebDirectory($project),
            'project_root' => $this->projectRoot($project),
            'blocked' => $blocked !== null,
            'actions' => $blocked === null ? $actions : ['BLOCKED: '.$blocked],
            'note' => $blocked === null ? $note : 'No deployment actions are authorized by this plan.',
        ];
    }

    public function apply(object $project, object $profile): bool
    {
        $this->lastError = '';
        $this->generatedEnvironment = [];
        $this->configurationApplied = false;
        $serverId = 0;

        try {
            $this->assertUniqueResolvedDatabaseNames($project, $profile);
            $this->configuredDatabasePasswords($project, $profile);
            $serverId = $this->resolveServerIdForProfile($project, $profile, true);
            $serverLifecycle = $this->extractServerLifecycle($profile);
            if (($serverLifecycle['mode'] ?? null) === 'create') {
                $this->waitForServerReady($serverId);
            }
            $domain = $this->profileValue($profile, 'domain');

            if (! \is_string($domain) || $domain === '') {
                $this->lastError = 'Domain is empty or invalid';

                return false;
            }

            $client = $this->getClient();
            $server = $client->server($serverId);
            $repository = $this->projectRepository($project);
            $branch = $this->profileBranch($profile);
            $repoProvider = \is_string($repository['provider'] ?? null) ? $repository['provider'] : '';
            $repoName = \is_string($repository['name'] ?? null) ? $repository['name'] : '';

            $existingSite = null;
            foreach ($this->siteInventory($server->sites()) as $site) {
                if (\property_exists($site, 'domain') && $this->domainsMatch($site->domain, $domain)) {
                    $existingSite = $site;
                    break;
                }
            }

            if ($existingSite === null) {
                $response = $server->sites()->create(
                    $domain,
                    $this->projectWebDirectory($project),
                    $this->projectRoot($project),
                );
                $responseData = $response->getJson()->data ?? null;
                if ($responseData === null || ! \property_exists($responseData, 'id')) {
                    $this->lastError = 'Failed to create site: Invalid response from Ploi API';

                    return false;
                }

                $siteId = (int) $responseData->id;
                $site = $server->sites($siteId);
            } else {
                if (! \property_exists($existingSite, 'id')) {
                    $this->lastError = 'Existing site found but has no ID';

                    return false;
                }

                $siteId = (int) $existingSite->id;
                $this->assertSiteOwnership($project, $profile, $serverId, $siteId);
            }

            $server->sites($siteId)->repository()->install($repoProvider, $branch, $repoName);

            $this->lastServerId = $serverId;
            $this->lastSiteId = $siteId;
            $this->generatedEnvironment = ['SHIPPERCLI_OWNERSHIP' => $this->siteOwnershipMarker($project, $profile)];

            if (! $this->applyDatabases($server, $siteId, $project, $profile)) {
                return false;
            }

            $configuration = $this->postApply($project, $profile);
            if (! $configuration['success']) {
                $this->lastError = $configuration['message'];

                return false;
            }

            $site = $server->sites($siteId);
            $this->startDeployment($site);

            $timeout = $this->getDeploymentTimeout();
            $pollInterval = 5;
            $deadline = \hrtime(true) / 1_000_000_000 + $timeout;

            while (\hrtime(true) / 1_000_000_000 < $deadline) {
                $response = $server->sites($siteId)->get()->getJson();
                if (\hrtime(true) / 1_000_000_000 >= $deadline) {
                    break;
                }
                $state = $this->deploymentSiteState($response, $serverId, $siteId);
                if ($state === 'pending') {
                    $remaining = $deadline - \hrtime(true) / 1_000_000_000;
                    if ($remaining > 0) {
                        \usleep((int) (\min($pollInterval, $remaining) * 1_000_000));
                    }
                    continue;
                }

                if ($state === 'failed') {
                    $this->lastError = 'Deployment failed on Ploi server (status: deploy-failed)';
                    \sleep(self::LOG_FETCH_DELAY_SECONDS);
                    $logs = $this->getDeploymentLogs($serverId, $siteId);
                    if ($logs !== []) {
                        $this->lastError .= "\nRecent logs:\n".\implode("\n", \array_slice($logs, 0, self::MAX_ERROR_LOG_ENTRIES));
                    }

                    return false;
                }

                $workloads = $this->applyWorkloads($project, $profile);
                if (! ($workloads['success'] ?? false)) {
                    $this->lastError = (string) ($workloads['message'] ?? 'Failed to configure Ploi workloads');

                    return false;
                }

                $this->deleteUndeclaredDatabases($server, $siteId, $project, $profile);

                return true;
            }

            $this->lastError = "Deployment timeout after {$timeout} seconds. Deployment may still be running on Ploi.";

            return false;
        } catch (\Throwable $e) {
            $this->lastError = 'Deployment error: '.$e->getMessage().' (Type: '.\get_class($e).')';

            return false;
        }
    }

    private function startDeployment(object $site): void
    {
        try {
            $response = $site->deployment()->deploy()->getJson();
            if (! \is_object($response) || ($response->errors ?? []) !== []
                || ! \in_array($response->error ?? null, [null, '', false], true)
                || (\property_exists($response, 'success') && $response->success !== true)
                || ($response->message ?? null) !== 'Deployment has been started') {
                throw new \RuntimeException('Unconfirmed deployment.');
            }
        } catch (\Throwable) {
            throw new \RuntimeException('Ploi did not confirm the deployment trigger.');
        }
    }

    private function deploymentSiteState(mixed $response, int $serverId, int $siteId): string
    {
        $site = \is_object($response) ? ($response->data ?? null) : null;
        if (! \is_object($response) || ($response->errors ?? []) !== []
            || ! \in_array($response->error ?? null, [null, '', false], true)
            || (\property_exists($response, 'success') && $response->success !== true)
            || ! \is_object($site) || $this->positiveResourceId($site->id ?? null) !== $siteId
            || (\property_exists($site, 'server_id') && $this->positiveResourceId($site->server_id) !== $serverId)
            || ! \is_string($site->status ?? null)
            || (\property_exists($site, 'deploying') && ! \is_bool($site->deploying))) {
            throw new \RuntimeException('Ploi returned an invalid deployment site response.');
        }
        if ($site->status === 'deploy-failed') return 'failed';
        if ($site->status === 'active') return ($site->deploying ?? false) ? 'pending' : 'ready';
        if (\in_array($site->status, ['created', 'building', 'deploying', 'repository-installing',
            'repository-uninstalling', 'wordpress-installing', 'wordpress-uninstalling',
            'nextcloud-installing', 'nextcloud-uninstalling', 'statamic-installing',
            'statamic-uninstalling', 'octobercms-installing', 'octobercms-uninstalling',
            'clone-in-progress', 'staging-production-syncing'], true)) return 'pending';

        throw new \RuntimeException('Ploi returned an invalid deployment site response.');
    }

    /** @return array<string, string> */
    private function databaseEnvironmentPrefixes(object $project): array
    {
        $databases = $this->projectDatabases($project) !== []
            ? $this->projectDatabases($project) : [];
        $configured = $this->config['database_environment_prefixes'] ?? [];
        if (! \is_array($configured)) {
            throw new \InvalidArgumentException('Ploi database_environment_prefixes must be a map of database names to environment prefixes.');
        }
        $prefixes = [];
        foreach ($databases as $database) {
            if (! \is_object($database) || ! \method_exists($database, 'name')) {
                throw new \InvalidArgumentException('Ploi database declarations require a name.');
            }
            $type = \method_exists($database, 'type') ? $database->type() : 'mysql';
            if (! \in_array($type, ['mysql', 'mariadb', 'postgres', 'postgresql', 'pgsql'], true)) {
                throw new \InvalidArgumentException('Ploi database declarations require mysql, mariadb or PostgreSQL.');
            }
            $name = $database->name();
            $prefix = $configured[$name] ?? (\count($databases) === 1 ? 'DB' : null);
            if (! \is_string($prefix) || \preg_match('/\A[A-Z_][A-Z0-9_]*\z/', $prefix) !== 1) {
                throw new \InvalidArgumentException("Ploi database {$name} requires a valid database_environment_prefixes entry when multiple databases are declared.");
            }
            if (isset($prefixes[$name]) || \in_array($prefix, $prefixes, true)) {
                throw new \InvalidArgumentException('Ploi database names and environment prefixes must be unique.');
            }
            $prefixes[$name] = $prefix;
        }

        return $prefixes;
    }

    private function assertUniqueResolvedDatabaseNames(object $project, object $profile): void
    {
        $names = [];
        foreach ($this->projectDatabases($project) as $database) {
            $name = $this->interpolateDatabaseName($this->databaseValue($database, 'name'),
                $this->projectName($project), $this->profileName($profile));
            if (\in_array($name, $names, true)) {
                throw new \InvalidArgumentException('Resolved Ploi database names must be unique.');
            }
            $names[] = $name;
        }
    }

    /** @return array<string, mixed> */
    private function parseCompleteEnvironment(string $content): array
    {
        $probe = '__SHIPPER_ENV_END_'.\bin2hex(\random_bytes(16));
        $values = \Dotenv\Dotenv::parse($content."\n".$probe."=1\n");
        if (($values[$probe] ?? null) !== '1') {
            throw new \RuntimeException('Application environment input is incomplete.');
        }
        unset($values[$probe]);
        return $values;
    }

    /** @return array<string, string> */
    private function configuredDatabasePasswords(object $project, object $profile): array
    {
        $configured = $this->configuredEnvironment($project, $profile);
        $passwords = [];
        foreach ($this->databaseEnvironmentPrefixes($project) as $prefix) {
            $key = $prefix.'_PASSWORD';
            if (! \array_key_exists($key, $configured)) {
                continue;
            }
            if (! \is_string($configured[$key]) || $configured[$key] === '') {
                throw new \InvalidArgumentException('Explicit Ploi database passwords must be nonempty strings.');
            }
            $passwords[$key] = $configured[$key];
        }
        return $passwords;
    }

    private function applyDatabases(object $server, int $siteId, object $project, object $profile): bool
    {
        $this->assertUniqueResolvedDatabaseNames($project, $profile);
        $prefixes = $this->databaseEnvironmentPrefixes($project);
        $configuredPasswords = $this->configuredDatabasePasswords($project, $profile);
        foreach ($this->projectDatabases($project) as $database) {
            $dbName = $this->interpolateDatabaseName(
                $this->databaseValue($database, 'name'),
                $this->projectName($project),
                $this->profileName($profile),
            );
            $dbUser = $this->interpolateDatabaseName(
                $this->databaseValue($database, 'user'),
                $this->projectName($project),
                $this->profileName($profile),
            );

            $exists = false;
            $prefix = $prefixes[$this->databaseValue($database, 'name')];

            foreach ($this->databaseInventory($server->databases()) as $db) {
                if (\property_exists($db, 'name') && $db->name === $dbName) {
                    $linkedSite = $db->site ?? null;
                    if (! \is_object($linkedSite) || ! \property_exists($linkedSite, 'id') || $this->positiveResourceId($linkedSite->id) !== $siteId) {
                        $this->lastError = "Existing Ploi database {$dbName} is not attached to site {$siteId}; the Ploi API only accepts site_id when creating a database";

                        return false;
                    }

                    try {
                        [, $existing] = $this->readSiteEnvironment($server->sites($siteId)->environment());
                        $available = [...$existing, ...$this->configuredEnvironment($project, $profile)];
                    } catch (\Throwable) {
                        $this->lastError = 'Cannot parse the existing Ploi site environment; review its connection settings before reusing a database.';

                        return false;
                    }
                    if (($available[$prefix.'_DATABASE'] ?? null) !== $dbName
                        || ($available[$prefix.'_USERNAME'] ?? null) !== $dbUser
                        || ! \is_string($available[$prefix.'_PASSWORD'] ?? null) || $available[$prefix.'_PASSWORD'] === ''
                        || ! \is_string($available[$prefix.'_HOST'] ?? null) || $available[$prefix.'_HOST'] === '') {
                        $this->lastError = "Existing Ploi database {$dbName} requires matching {$prefix} connection settings and a password in the application environment.";

                        return false;
                    }
                    $stateKey = $this->databaseOwnershipKey($dbName);
                    $scopeMarker = $this->databaseOwnershipMarker($project, $profile, $dbName);
                    // Deleting an undeclared database leaves an empty marker behind.
                    $storedState = ($existing[$stateKey] ?? '') === '' ? null : $existing[$stateKey];
                    if ($storedState !== null && ! \in_array($storedState, ['created:'.$scopeMarker, 'adopted:'.$scopeMarker], true)) {
                        $this->lastError = "Existing Ploi database {$dbName} has conflicting Shipper ownership evidence; review it before deployment.";

                        return false;
                    }
                    if ($storedState === null) {
                        if (! $this->databaseAdoptionAuthorized($project, $profile, $dbName)) {
                            $this->lastError = "Existing Ploi database {$dbName} is not marked as Shipper-created; exact-scope adoption consent is required.";

                            return false;
                        }
                        $this->generatedEnvironment[$stateKey] = 'adopted:'.$scopeMarker;
                        $this->deliverDatabaseEnvironment($server, $siteId);
                    }
                    $exists = true;
                    break;
                }
            }

            if (! $exists) {
                $prefix = $prefixes[$this->databaseValue($database, 'name')];
                $password = $configuredPasswords[$prefix.'_PASSWORD'] ?? $this->generateDatabasePassword();
                try {
                    $created = $server->databases()->create($dbName, $dbUser, $password, null, $siteId)->getJson();
                } catch (\Throwable) {
                    throw new \RuntimeException('Ploi did not confirm the requested database creation identity.');
                }
                $record = \is_object($created) ? ($created->data ?? null) : null;
                if (! \is_object($created) || ($created->errors ?? []) !== []
                    || ! \in_array($created->error ?? null, [null, '', false], true)
                    || (\property_exists($created, 'success') && $created->success !== true)
                    || ! \is_object($record) || $this->positiveResourceId($record->id ?? null) === null
                    || ($record->name ?? null) !== $dbName
                    || (\property_exists($record, 'site') && (! \is_object($record->site)
                        || $this->positiveResourceId($record->site->id ?? null) !== $siteId))) {
                    throw new \RuntimeException('Ploi did not confirm the requested database creation identity.');
                }
                $prefix = $prefixes[$this->databaseValue($database, 'name')];
                $this->generatedEnvironment = [...$this->generatedEnvironment,
                    $this->databaseOwnershipKey($dbName) => 'created:'.$this->databaseOwnershipMarker($project, $profile, $dbName),
                    $prefix.'_HOST' => (string) ($this->config['database_host'] ?? '127.0.0.1'),
                    $prefix.'_DATABASE' => $dbName,
                    $prefix.'_USERNAME' => $dbUser,
                    $prefix.'_PASSWORD' => $password,
                ];
                $this->deliverDatabaseEnvironment($server, $siteId);
            }
        }
        return true;
    }

    private function reconcilesDatabases(): bool
    {
        return ($this->config['reconcile_databases'] ?? false) === true;
    }

    /**
     * Databases that Shipper created for this site and that are no longer declared, as ID => name.
     *
     * @param array<int, object> $inventory
     * @param array<string, string> $environment
     * @return array<int, string>
     */
    private function undeclaredDatabases(array $inventory, array $environment, int $siteId, object $project, object $profile): array
    {
        $declared = \array_map(fn (object $database): string => $this->interpolateDatabaseName(
            $this->databaseValue($database, 'name'),
            $this->projectName($project),
            $this->profileName($profile),
        ), $this->projectDatabases($project));
        $undeclared = [];
        foreach ($inventory as $database) {
            if (! \in_array($database->name, $declared, true)
                && $this->positiveResourceId($database->site->id ?? null) === $siteId
                && ($environment[$this->databaseOwnershipKey($database->name)] ?? null)
                    === 'created:'.$this->databaseOwnershipMarker($project, $profile, $database->name)) {
                $undeclared[(int) $database->id] = $database->name;
            }
        }

        return $undeclared;
    }

    /** Runs after a successful deployment, when the application no longer uses the previous connection. */
    private function deleteUndeclaredDatabases(object $server, int $siteId, object $project, object $profile): void
    {
        if (! $this->reconcilesDatabases()) {
            return;
        }
        [, $environment] = $this->readSiteEnvironment($server->sites($siteId)->environment());
        foreach ($this->undeclaredDatabases($this->databaseInventory($server->databases()), $environment, $siteId, $project, $profile) as $id => $name) {
            try {
                $this->deleteDatabaseAndVerify($server, $id, $name);
                // A database created later under this name must not count as Shipper-created.
                $this->generatedEnvironment[$this->databaseOwnershipKey($name)] = '';
                $this->deliverDatabaseEnvironment($server, $siteId);
            } catch (\Throwable $exception) {
                throw new \RuntimeException("The deployment finished, but removing the undeclared Ploi database {$name} failed: ".$exception->getMessage(), previous: $exception);
            }
        }
    }

    /** @return array{string, array<string, string>} */
    private function readSiteEnvironment(object $environment): array
    {
        $response = $environment->get()->getJson();
        if (! \is_object($response) || ($response->errors ?? []) !== []
            || ! \in_array($response->error ?? null, [null, '', false], true)
            || (\property_exists($response, 'success') && $response->success !== true)
            || ! \is_string($response->data->content ?? null)) {
            throw new \RuntimeException('Unreadable Ploi database environment.');
        }

        return [$response->data->content, $this->parseCompleteEnvironment($response->data->content)];
    }

    private function deliverDatabaseEnvironment(object $server, int $siteId): void
    {
        try {
            $environment = $server->sites($siteId)->environment();
            [$content] = $this->readSiteEnvironment($environment);
            $environment->update($this->mergeEnvironment($content, $this->generatedEnvironment));
            [, $stored] = $this->readSiteEnvironment($environment);
            foreach ($this->generatedEnvironment as $key => $value) {
                if (($stored[$key] ?? null) !== $value) {
                    throw new \RuntimeException('Connection readback mismatch.');
                }
            }
        } catch (\Throwable) {
            throw new \RuntimeException('Ploi did not confirm storage of the created database connection; provisioning stopped.');
        }
    }

    public function destroy(object $project, object $profile): bool
    {
        $this->lastError = '';

        try {
            $this->assertUniqueResolvedDatabaseNames($project, $profile);
            $serverConfig = $this->extractServerLifecycle($profile);
            if ($serverConfig !== null && ($serverConfig['mode'] ?? null) === 'create') {
                $serverId = $this->resolveServerIdForProfile($project, $profile);
                $removeServer = ($serverConfig['cleanup'] ?? null) === 'destroy';
                if ($serverId > 0 && ! $this->deleteProfileSiteAndDatabases($project, $profile, $serverId, $removeServer)) {
                    return false;
                }

                return $this->destroyCreatedServer($project, $profile, $serverConfig);
            }

            $server = $this->getClient()->server((int) $this->getServerId($profile));
            $domain = $this->profileValue($profile, 'domain');
            if (! \is_string($domain) || $domain === '') {
                $this->lastError = 'Domain is empty or invalid';

                return false;
            }

            $existingSite = null;
            foreach ($this->siteInventory($server->sites()) as $site) {
                if (\property_exists($site, 'domain') && $this->domainsMatch($site->domain, $domain)) {
                    $existingSite = $site;
                    break;
                }
            }

            if ($existingSite === null) {
                return true;
            }

            if (! \property_exists($existingSite, 'id')) {
                $this->lastError = 'Site found but has no ID';

                return false;
            }

            $siteId = (int) $existingSite->id;
            return $this->deleteSiteAndDatabases(
                $project,
                $profile,
                (int) $this->getServerId($profile),
                $siteId,
            );
        } catch (\Throwable $e) {
            $this->lastError = 'Destroy error: '.$e->getMessage().' (Type: '.\get_class($e).')';

            return false;
        }
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    /** @return array<int, array{site_id: int, domain: string}> */
    public function listSites(object $project, object $profile): array
    {
        $serverId = $this->resolveServerIdForProfile($project, $profile);
        if ($serverId <= 0) {
            return [];
        }

        $sites = [];
        foreach ($this->siteInventory($this->getClient()->server($serverId)->sites()) as $site) {
            if (\property_exists($site, 'id') && \property_exists($site, 'domain')) {
                try {
                    $this->assertSiteOwnership($project, $profile, $serverId, (int) $site->id);
                } catch (\Throwable) {
                    continue;
                }
                $sites[] = ['site_id' => (int) $site->id, 'domain' => (string) $site->domain];
            }
        }

        return $sites;
    }

    public function deleteSiteWithDatabases(object $project, object $profile, int $siteId): bool
    {
        $serverId = $this->resolveServerIdForProfile($project, $profile);

        return $serverId > 0 && $this->deleteSiteAndDatabases($project, $profile, $serverId, $siteId);
    }

    /**
     * Apply optional configuration after the deployment target exists.
     *
     * @return array{success: bool, message: string, logs: array<int, string>}
     */
    public function postApply(object $project, object $profile): array
    {
        if ($this->lastServerId <= 0 || $this->lastSiteId <= 0) {
            return ['success' => false, 'message' => 'Ploi deployment target is unavailable for post-apply configuration', 'logs' => []];
        }

        if ($this->configurationApplied) {
            return [
                'success' => true,
                'message' => 'Ploi post-apply configuration completed',
                'logs' => $this->deploymentLogs($this->lastServerId, $this->lastSiteId),
            ];
        }

        $operations = [
            fn (): array => $this->applyAliases($profile),
            fn (): array => $this->applyDeployScript($project, $profile),
            fn (): array => $this->applyEnvironment($project, $profile),
            fn (): array => $this->applySsl($project, $profile),
            fn (): array => $this->applyPhpVersion($project),
            fn (): array => $this->applyNginxConfig($project),
            fn (): array => $this->applyRedirects($project),
            fn (): array => $this->applyNetworkRules($project, $profile),
        ];

        foreach ($operations as $run) {
            $operation = $run();
            if (! ($operation['success'] ?? false)) {
                $message = $operation['message'] ?? 'Ploi post-apply configuration failed';

                return [
                    'success' => false,
                    'message' => \is_string($message) ? $message : 'Ploi post-apply configuration failed',
                    'logs' => $this->deploymentLogs($this->lastServerId, $this->lastSiteId),
                ];
            }
        }

        $this->configurationApplied = true;

        return [
            'success' => true,
            'message' => 'Ploi post-apply configuration completed',
            'logs' => $this->deploymentLogs($this->lastServerId, $this->lastSiteId),
        ];
    }

    public function status(object $project, object $profile): array
    {
        $serverId = $this->resolveServerIdForProfile($project, $profile);
        if ($serverId <= 0) {
            return ['provider' => 'ploi', 'state' => 'not_found', 'server_id' => null, 'site' => null];
        }

        $site = $this->findSite($serverId, $this->profileDomain($profile));
        $observed = $site->status ?? null;
        $state = $site === null ? 'not_found' : (\is_string($observed)
            && \preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/i', $observed) === 1 ? $observed : 'unknown');

        return [
            'provider' => 'ploi',
            'state' => $state,
            'server_id' => $serverId,
            'site' => $site === null ? null : (object) [
                'id' => $this->positiveResourceId($site->id ?? null),
                'domain' => $site->domain,
                'status' => $state,
            ],
        ];
    }

    public function logs(object $project, object $profile, int $lines = 100): array
    {
        $serverId = $this->resolveServerIdForProfile($project, $profile);
        $site = $this->findSite($serverId, $this->profileDomain($profile));
        if ($site === null || ! \property_exists($site, 'id')) {
            return [];
        }

        return \array_slice($this->deploymentLogs($serverId, (int) $site->id), -$lines);
    }

    /** @return array{success: bool, message: string} */
    /** @return array{success: bool, message: string} */
    protected function applyWorkloads(object $project, object $profile): array
    {
        foreach ([
            $this->applyQueues($project, $profile),
            $this->applyCron($project, $profile),
            $this->applyDaemons($project, $profile),
        ] as $operation) {
            if (! ($operation['success'] ?? false)) {
                return [
                    'success' => false,
                    'message' => (string) ($operation['message'] ?? 'Failed to configure Ploi workloads'),
                ];
            }
        }

        return ['success' => true, 'message' => 'Ploi workloads configured successfully'];
    }

    protected function applyAliases(object $profile): array
    {
        $aliases = \method_exists($profile, 'aliases') ? $profile->aliases() : [];
        if (! \is_array($aliases) || $aliases === []) {
            return ['success' => true, 'message' => 'No aliases to configure'];
        }

        try {
            $aliasResource = $this->getClient()->server($this->lastServerId)->sites($this->lastSiteId)->alias();
            $data = $aliasResource->get()->getJson()->data ?? [];
            $existing = [];
            foreach (\is_array($data) ? $data : [] as $alias) {
                if (\is_string($alias)) {
                    $existing[] = $alias;
                } elseif (\is_object($alias) && \property_exists($alias, 'domain')) {
                    $existing[] = (string) $alias->domain;
                }
            }
            $missing = \array_values(\array_diff(\array_filter($aliases, '\is_string'), $existing));
            if ($missing !== []) {
                $aliasResource->create($missing);
            }

            return ['success' => true, 'message' => 'Aliases configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to configure domain aliases: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyDeployScript(object $project, object $profile): array
    {
        $profileScript = \method_exists($profile, 'deployScript') ? $profile->deployScript() : null;
        $projectScript = \method_exists($project, 'deployScript') ? $project->deployScript() : '';
        $script = \is_string($profileScript) && $profileScript !== '' ? $profileScript : (\is_string($projectScript) ? $projectScript : '');
        if ($script === '') {
            return ['success' => true, 'message' => 'No deploy script to configure'];
        }

        $script = \str_replace(['{site}', '{branch}'], [$this->profileDomain($profile), $this->profileBranch($profile)], $script);

        try {
            $this->getClient()->server($this->lastServerId)->sites($this->lastSiteId)->deployment()->updateDeployScript($script);

            return ['success' => true, 'message' => 'Deploy script configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to configure deploy script: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyEnvironment(object $project, object $profile): array
    {
        $variables = [...$this->configuredEnvironment($project, $profile), ...$this->generatedEnvironment];
        if ($variables === []) {
            return ['success' => true, 'message' => 'No environment variables to configure'];
        }

        try {
            $environment = $this->getClient()->server($this->lastServerId)->sites($this->lastSiteId)->environment();
            [$existing] = $this->readSiteEnvironment($environment);
            $environment->update($this->mergeEnvironment($existing, $variables));
            [, $stored] = $this->readSiteEnvironment($environment);
            foreach ($variables as $key => $value) {
                if (\is_scalar($value) && ($stored[$key] ?? null) !== (string) $value) {
                    throw new \RuntimeException('Environment readback mismatch.');
                }
            }


            return ['success' => true, 'message' => 'Environment variables configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Ploi did not confirm the requested environment configuration.'];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applySsl(object $project, object $profile): array
    {
        $ssl = \method_exists($project, 'ssl') ? $project->ssl() : null;
        if (! \is_object($ssl) || ! \method_exists($ssl, 'enabled') || ! $ssl->enabled()) {
            return ['success' => true, 'message' => 'SSL not enabled'];
        }

        $type = \method_exists($ssl, 'type') ? $ssl->type() : 'letsencrypt';
        $forceHttps = \method_exists($ssl, 'forceHttps') && $ssl->forceHttps();

        try {
            $domain = $this->profileDomain($profile);
            $certificates = $this->getClient()->server($this->lastServerId)->sites($this->lastSiteId)->certificates();
            $exists = false;
            foreach ($this->paginatedData($certificates) as $certificate) {
                $certificateDomain = $certificate->domain ?? ($certificate->certificate ?? null);
                if (\is_string($certificateDomain) && $certificateDomain === $domain) {
                    $exists = true;
                    break;
                }
            }
            if (! $exists) {
                $certificates->create($domain, \is_string($type) ? $type : 'letsencrypt', $forceHttps);
            }

            return ['success' => true, 'message' => 'SSL certificate created successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to create SSL certificate: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyPhpVersion(object $project): array
    {
        $phpVersion = \method_exists($project, 'phpVersion') ? $project->phpVersion() : '';
        if (! \is_string($phpVersion) || $phpVersion === '') {
            return ['success' => true, 'message' => 'No PHP version to configure'];
        }

        try {
            $server = $this->getClient()->server($this->lastServerId);
            $available = $server->phpVersions()->getJson()->data ?? [];
            $availableVersions = [];
            foreach (\is_array($available) ? $available : [] as $version) {
                if (\is_string($version)) {
                    $availableVersions[] = $version;
                } elseif (\is_object($version)) {
                    foreach (['version', 'name', 'value'] as $property) {
                        if (\property_exists($version, $property) && \is_string($version->{$property})) {
                            $availableVersions[] = $version->{$property};
                            break;
                        }
                    }
                }
            }
            if ($availableVersions === [] || ! \in_array($phpVersion, $availableVersions, true)) {
                return ['success' => false, 'message' => "Ploi server does not advertise PHP version {$phpVersion}"];
            }

            $site = $server->sites($this->lastSiteId);
            $siteData = $site->get()->getJson()->data ?? null;
            $current = \is_object($siteData) && \property_exists($siteData, 'php_version')
                ? $siteData->php_version
                : null;
            if ((string) $current === $phpVersion) {
                return ['success' => true, 'message' => 'PHP version already configured'];
            }

            $site->phpVersion($phpVersion);

            return ['success' => true, 'message' => 'PHP version configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to configure PHP version: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyNginxConfig(object $project): array
    {
        $nginxConfig = \method_exists($project, 'nginxConfig') ? $project->nginxConfig() : '';
        if (! \is_string($nginxConfig) || $nginxConfig === '') {
            return ['success' => true, 'message' => 'No NGINX configuration to apply'];
        }

        try {
            $configuration = $this->getClient()->server($this->lastServerId)->sites($this->lastSiteId)->nginxConfiguration();
            $current = $configuration->get()->getJson()->data->content ?? null;
            if (\is_string($current) && $current === $nginxConfig) {
                return ['success' => true, 'message' => 'NGINX configuration already applied'];
            }

            $configuration->update($nginxConfig);

            return ['success' => true, 'message' => 'NGINX configuration applied successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to apply NGINX configuration: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyRedirects(object $project): array
    {
        $redirects = \method_exists($project, 'redirects') ? $project->redirects() : [];
        if (! \is_array($redirects) || $redirects === []) {
            return ['success' => true, 'message' => 'No redirects to configure'];
        }

        try {
            $resource = $this->getClient()->server($this->lastServerId)->sites($this->lastSiteId)->redirects();
            $existing = $this->paginatedData($resource);

            foreach ($redirects as $name => $redirect) {
                if (! \is_object($redirect) || ! $this->redirectEnabled($redirect)) {
                    continue;
                }

                $from = \method_exists($redirect, 'from') ? $redirect->from() : '';
                $to = \method_exists($redirect, 'to') ? $redirect->to() : '';
                $typeValue = \method_exists($redirect, 'type') ? $redirect->type() : 301;
                $type = $this->redirectType($typeValue);
                if (! \is_string($from) || ! \is_string($to) || $from === '' || $to === '' || $type === null) {
                    return ['success' => false, 'message' => "Invalid Ploi redirect configuration: {$name}"];
                }

                $matched = false;
                foreach ($existing as $existingRedirect) {
                    $existingFrom = $existingRedirect->redirect_from ?? null;
                    if ($existingFrom !== $from) {
                        continue;
                    }

                    $existingTo = $existingRedirect->redirect_to ?? null;
                    $existingType = $this->redirectType($existingRedirect->type ?? null);
                    if ($existingTo === $to && $existingType === $type) {
                        $matched = true;
                        break;
                    }

                    return ['success' => false, 'message' => "Ploi already has a conflicting redirect for {$from}; refusing to modify an unmanaged redirect"];
                }

                if (! $matched) {
                    $resource->create($from, $to, $type);
                }
            }

            return ['success' => true, 'message' => 'Redirects configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to configure redirects: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyNetworkRules(object $project, object $profile): array
    {
        if (! $this->workloadSectionDeclared($project, 'networkRules')) {
            return ['success' => true, 'message' => 'No network rules to configure'];
        }

        $rules = $this->configuredNetworkRules($project);
        try {
            $server = $this->getClient()->server($this->lastServerId);
            $resource = $server->networkRules();
            $existing = $this->paginatedData($resource);
            $prefix = $this->networkRuleMarkerPrefix($project, $profile);
            $handled = [];

            foreach ($rules as $name => $rule) {
                if (! \is_object($rule)) {
                    continue;
                }

                $marker = $this->networkRuleMarker($project, $profile, (string) $name);
                $handled[$marker] = true;
                $matches = \array_values(\array_filter($existing, fn (object $existingRule): bool => $this->networkRuleHasMarker($existingRule, $marker)));
                $enabled = ! \method_exists($rule, 'enabled') || (bool) $rule->enabled();
                if (! $enabled) {
                    foreach ($matches as $existingRule) {
                        $this->deleteNetworkRule($server, $existingRule);
                    }
                    continue;
                }

                $port = (int) $rule->port();
                $type = \strtolower((string) $rule->type());
                $ruleType = \strtolower((string) $rule->ruleType());
                $fromIp = \method_exists($rule, 'fromIp') ? $rule->fromIp() : null;
                $managedName = $this->networkRuleName($rule, $marker);
                $matching = null;
                foreach ($matches as $existingRule) {
                    $existingType = $existingRule->type ?? null;
                    $existingFromIp = $existingRule->from_ip_address ?? ($existingRule->from_ip ?? null);
                    $typeMatches = $existingType === null || \strtolower((string) $existingType) === $type;
                    $fromIpMatches = $existingFromIp === null || (string) $existingFromIp === (string) $fromIp;
                    if (($existingRule->name ?? null) === $managedName
                        && (int) ($existingRule->port ?? 0) === $port
                        && $typeMatches
                        && \strtolower((string) ($existingRule->rule_type ?? '')) === $ruleType
                        && $fromIpMatches) {
                        $matching = $existingRule;
                        break;
                    }
                }

                if ($matching !== null) {
                    foreach ($matches as $existingRule) {
                        if ($existingRule !== $matching) {
                            $this->deleteNetworkRule($server, $existingRule);
                        }
                    }
                    continue;
                }

                foreach ($matches as $existingRule) {
                    $this->deleteNetworkRule($server, $existingRule);
                }
                $resource->create($managedName, $port, $type, $fromIp, $ruleType);
            }

            foreach ($existing as $existingRule) {
                $marker = $this->networkRuleMarkerFromName($existingRule->name ?? null, $prefix);
                if ($marker !== null && ! isset($handled[$marker])) {
                    $this->deleteNetworkRule($server, $existingRule);
                }
            }

            return ['success' => true, 'message' => 'Network rules configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to configure network rules: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyQueues(object $project, object $profile): array
    {
        if (! $this->workloadSectionDeclared($project, 'queues')) {
            return ['success' => true, 'message' => 'No queue workers configured'];
        }

        try {
            $site = $this->getClient()->server($this->lastServerId)->sites($this->lastSiteId);
            $resource = $site->queues();
            $existing = $this->paginatedData($resource);
            $existingByKey = [];
            foreach ($existing as $worker) {
                $key = $this->queueKey($worker->connection ?? '', $worker->queue ?? '');
                $existingByKey[$key][] = $worker;
            }

            $handledKeys = [];
            $queues = $this->configuredWorkloads($project, 'queues');
            foreach ($queues as $queue) {
                $connection = $this->workloadString($queue, 'connection', 'database');
                $name = $this->workloadString($queue, 'queue', 'default');
                $key = $this->queueKey($connection, $name);
                $handledKeys[$key] = true;
                $matches = $existingByKey[$key] ?? [];

                if (! $this->workloadEnabled($queue)) {
                    foreach ($matches as $worker) {
                        $this->deleteQueueWorkload($site, $worker);
                    }
                    continue;
                }

                $maximumSeconds = $this->workloadInt($queue, 'maxSeconds', 60);
                $sleep = $this->workloadInt($queue, 'sleep', 30);
                $processes = $this->workloadInt($queue, 'processes', 1);
                $maximumTries = $this->workloadInt($queue, 'maxTries', 1);
                $matchingWorker = null;
                foreach ($matches as $worker) {
                    if ((int) ($worker->maximum_seconds ?? -1) === $maximumSeconds
                        && (int) ($worker->sleep ?? -1) === $sleep
                        && (int) ($worker->processes ?? -1) === $processes
                        && (int) ($worker->maximum_tries ?? -1) === $maximumTries) {
                        $matchingWorker = $worker;
                        break;
                    }
                }

                if ($matchingWorker !== null) {
                    foreach ($matches as $worker) {
                        if ($worker !== $matchingWorker) {
                            $this->deleteQueueWorkload($site, $worker);
                        }
                    }
                    continue;
                }

                foreach ($matches as $worker) {
                    $this->deleteQueueWorkload($site, $worker);
                }

                $resource->create($connection, $name, $maximumSeconds, $sleep, $processes, $maximumTries);
            }

            foreach ($existingByKey as $key => $workers) {
                if (! isset($handledKeys[$key])) {
                    foreach ($workers as $worker) {
                        $this->deleteQueueWorkload($site, $worker);
                    }
                }
            }

            return ['success' => true, 'message' => 'Queue workers configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to configure queue workers: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyCron(object $project, object $profile): array
    {
        if (! $this->workloadSectionDeclared($project, 'cron')) {
            return ['success' => true, 'message' => 'No cron jobs configured'];
        }

        try {
            $server = $this->getClient()->server($this->lastServerId);
            $resource = $server->cronjobs();
            $existing = $this->paginatedData($resource);
            $prefix = $this->workloadMarkerPrefix($project, $profile);
            $handledMarkers = [];
            $cron = $this->configuredWorkloads($project, 'cron');
            foreach ($cron as $name => $job) {
                $marker = $this->workloadMarker($project, $profile, (string) $name);
                $handledMarkers[$marker] = true;
                $matches = \array_values(\array_filter($existing, fn (object $existingJob): bool => $this->extractWorkloadMarker($existingJob->command ?? null, $prefix) === $marker));

                if (! $this->workloadEnabled($job)) {
                    foreach ($matches as $existingJob) {
                        $this->deleteCronWorkload($server, $existingJob);
                    }
                    continue;
                }

                $command = \str_replace('{site}', $this->profileDomain($profile), $this->workloadString($job, 'command'));
                $managedCommand = \rtrim($command).$marker;
                $frequency = $this->workloadString($job, 'frequency', 'daily');
                $user = $this->workloadString($job, 'user', 'ploi');
                $matchingJob = null;
                foreach ($matches as $existingJob) {
                    if (($existingJob->command ?? null) === $managedCommand
                        && ($existingJob->frequency ?? null) === $frequency
                        && ($existingJob->user ?? null) === $user) {
                        $matchingJob = $existingJob;
                        break;
                    }
                }

                if ($matchingJob !== null) {
                    foreach ($matches as $existingJob) {
                        if ($existingJob !== $matchingJob) {
                            $this->deleteCronWorkload($server, $existingJob);
                        }
                    }
                    continue;
                }

                foreach ($matches as $existingJob) {
                    $this->deleteCronWorkload($server, $existingJob);
                }

                $resource->create($managedCommand, $frequency, $user);
            }

            foreach ($existing as $existingJob) {
                $marker = $this->extractWorkloadMarker($existingJob->command ?? null, $prefix);
                if ($marker !== null && ! isset($handledMarkers[$marker])) {
                    $this->deleteCronWorkload($server, $existingJob);
                }
            }

            return ['success' => true, 'message' => 'Cron jobs configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to configure cron jobs: '.$exception->getMessage()];
        }
    }

    /** @return array{success: bool, message: string} */
    protected function applyDaemons(object $project, object $profile): array
    {
        if (! $this->workloadSectionDeclared($project, 'daemons')) {
            return ['success' => true, 'message' => 'No daemons configured'];
        }

        try {
            $server = $this->getClient()->server($this->lastServerId);
            $resource = $server->daemons();
            $existing = $this->paginatedData($resource);
            $prefix = $this->workloadMarkerPrefix($project, $profile);
            $handledMarkers = [];
            $daemons = $this->configuredWorkloads($project, 'daemons');
            foreach ($daemons as $name => $daemon) {
                $marker = $this->workloadMarker($project, $profile, (string) $name);
                $handledMarkers[$marker] = true;
                $matches = \array_values(\array_filter($existing, fn (object $existingDaemon): bool => $this->extractWorkloadMarker($existingDaemon->command ?? null, $prefix) === $marker));

                if (! $this->workloadEnabled($daemon)) {
                    foreach ($matches as $existingDaemon) {
                        $this->deleteDaemonWorkload($server, $existingDaemon);
                    }
                    continue;
                }

                $command = \str_replace('{site}', $this->profileDomain($profile), $this->workloadString($daemon, 'command'));
                $managedCommand = \rtrim($command).$marker;
                $directory = \str_replace('{site}', $this->profileDomain($profile), $this->workloadString($daemon, 'directory'));
                $user = $this->workloadString($daemon, 'user', 'ploi');
                $processes = $this->workloadInt($daemon, 'processes', 1);
                $matchingDaemon = null;
                foreach ($matches as $existingDaemon) {
                    if (($existingDaemon->command ?? null) === $managedCommand
                        && ($existingDaemon->user ?? $existingDaemon->system_user ?? null) === $user
                        && (int) ($existingDaemon->processes ?? -1) === $processes
                        && ($existingDaemon->directory ?? null) === ($directory !== '' ? $directory : null)) {
                        $matchingDaemon = $existingDaemon;
                        break;
                    }
                }

                if ($matchingDaemon !== null) {
                    foreach ($matches as $existingDaemon) {
                        if ($existingDaemon !== $matchingDaemon) {
                            $this->deleteDaemonWorkload($server, $existingDaemon);
                        }
                    }
                    continue;
                }

                foreach ($matches as $existingDaemon) {
                    $this->deleteDaemonWorkload($server, $existingDaemon);
                }

                $resource->create($managedCommand, $user, $processes, $directory !== '' ? $directory : null);
            }

            foreach ($existing as $existingDaemon) {
                $marker = $this->extractWorkloadMarker($existingDaemon->command ?? null, $prefix);
                if ($marker !== null && ! isset($handledMarkers[$marker])) {
                    $this->deleteDaemonWorkload($server, $existingDaemon);
                }
            }

            return ['success' => true, 'message' => 'Daemons configured successfully'];
        } catch (\Throwable $exception) {
            return ['success' => false, 'message' => 'Failed to configure daemons: '.$exception->getMessage()];
        }
    }

    private function redirectEnabled(object $redirect): bool
    {
        return ! \method_exists($redirect, 'enabled') || (bool) $redirect->enabled();
    }

    private function redirectType(mixed $type): ?string
    {
        if (\is_int($type)) {
            return match ($type) {
                301 => 'permanent',
                302 => 'redirect',
                default => null,
            };
        }

        if (! \is_string($type)) {
            return null;
        }

        return match (\strtolower(\trim($type))) {
            '301', 'permanent' => 'permanent',
            '302', 'redirect' => 'redirect',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function configuredWorkloads(object $project, string $method): array
    {
        $workloads = \method_exists($project, $method) ? $project->{$method}() : [];

        return \is_array($workloads) ? $workloads : [];
    }

    private function workloadSectionDeclared(object $project, string $section): bool
    {
        if (method_exists($project, 'hasSection')) {
            return (bool) $project->hasSection($section);
        }

        return method_exists($project, $section);
    }

    private function workloadEnabled(mixed $workload): bool
    {
        return ! \is_object($workload) || ! \method_exists($workload, 'enabled') || $workload->enabled();
    }

    private function workloadString(mixed $workload, string $method, string $default = ''): string
    {
        return \is_object($workload) && \method_exists($workload, $method)
            ? (string) $workload->{$method}()
            : $default;
    }

    private function workloadInt(mixed $workload, string $method, int $default): int
    {
        return \is_object($workload) && \method_exists($workload, $method)
            ? (int) $workload->{$method}()
            : $default;
    }

    private function workloadMarker(object $project, object $profile, string $name): string
    {
        return $this->workloadMarkerPrefix($project, $profile).$this->slugify($name);
    }

    private function workloadMarkerPrefix(object $project, object $profile): string
    {
        return ' # shippercli-managed-'.$this->slugify($this->projectName($project)).'-'.$this->slugify($this->profileName($profile)).'-';
    }

    private function extractWorkloadMarker(mixed $command, string $prefix): ?string
    {
        if (! \is_string($command)) {
            return null;
        }

        $pattern = '/'.\preg_quote($prefix, '/').'([a-z0-9-]+)(?=\s*$)/';
        if (\preg_match($pattern, $command, $matches) !== 1) {
            return null;
        }

        return $prefix.$matches[1];
    }

    private function removeManagedWorkloads(object $server, object $project, object $profile): void
    {
        $prefix = $this->workloadMarkerPrefix($project, $profile);
        foreach (['cronjobs' => 'cron', 'daemons' => 'daemons'] as $method => $configurationMethod) {
            if (! $this->workloadSectionDeclared($project, $configurationMethod)) {
                continue;
            }
            $resource = $server->{$method}();
            foreach ($this->paginatedData($resource) as $workload) {
                if ($this->extractWorkloadMarker($workload->command ?? null, $prefix) === null) {
                    continue;
                }
                if (! \property_exists($workload, 'id') || ! \is_numeric($workload->id)) {
                    throw new \RuntimeException('Ploi workload resource is missing an ID and cannot be removed');
                }
                $server->{$method}((int) $workload->id)->delete();
            }
        }

        if ($this->workloadSectionDeclared($project, 'networkRules')) {
            $networkRules = $server->networkRules();
            $networkPrefix = $this->networkRuleMarkerPrefix($project, $profile);
            foreach ($this->paginatedData($networkRules) as $rule) {
                if ($this->networkRuleMarkerFromName($rule->name ?? null, $networkPrefix) === null) {
                    continue;
                }
                $this->deleteNetworkRule($server, $rule);
            }
        }
    }

    /** @return array<string, mixed> */
    private function configuredNetworkRules(object $project): array
    {
        $rules = \method_exists($project, 'networkRules') ? $project->networkRules() : [];

        return \is_array($rules) ? $rules : [];
    }

    private function networkRuleMarker(object $project, object $profile, string $name): string
    {
        return $this->networkRuleMarkerPrefix($project, $profile).$this->slugify($name);
    }

    private function networkRuleMarkerPrefix(object $project, object $profile): string
    {
        return 'shippercli-managed-'.$this->slugify($this->projectName($project)).'-'.$this->slugify($this->profileName($profile)).'-';
    }

    private function networkRuleName(object $rule, string $marker): string
    {
        $name = \method_exists($rule, 'name') ? (string) $rule->name() : $marker;

        return $name.' ['.$marker.']';
    }

    private function networkRuleHasMarker(object $rule, string $marker): bool
    {
        return \str_contains((string) ($rule->name ?? ''), '['.$marker.']');
    }

    private function networkRuleMarkerFromName(mixed $name, string $prefix): ?string
    {
        if (! \is_string($name)) {
            return null;
        }

        $pattern = '/\['.\preg_quote($prefix, '/').'([a-z0-9-]+)\]$/';
        if (\preg_match($pattern, $name, $matches) !== 1) {
            return null;
        }

        return $prefix.$matches[1];
    }

    private function deleteNetworkRule(object $server, object $rule): void
    {
        if (! \property_exists($rule, 'id') || ! \is_numeric($rule->id)) {
            throw new \RuntimeException('Ploi network rule resource is missing an ID and cannot be reconciled');
        }

        $server->networkRules((int) $rule->id)->delete();
    }

    private function queueKey(mixed $connection, mixed $queue): string
    {
        return (string) $connection."\0".(string) $queue;
    }

    private function deleteQueueWorkload(object $site, object $workload): void
    {
        if (! \property_exists($workload, 'id') || ! \is_numeric($workload->id)) {
            throw new \RuntimeException('Ploi workload resource is missing an ID and cannot be reconciled');
        }

        $site->queues((int) $workload->id)->delete();
    }

    private function deleteCronWorkload(object $server, object $workload): void
    {
        if (! \property_exists($workload, 'id') || ! \is_numeric($workload->id)) {
            throw new \RuntimeException('Ploi workload resource is missing an ID and cannot be reconciled');
        }

        $server->cronjobs((int) $workload->id)->delete();
    }

    private function deleteDaemonWorkload(object $server, object $workload): void
    {
        if (! \property_exists($workload, 'id') || ! \is_numeric($workload->id)) {
            throw new \RuntimeException('Ploi workload resource is missing an ID and cannot be reconciled');
        }

        $server->daemons((int) $workload->id)->delete();
    }

    /** @param array<string, mixed> $variables */
    private function mergeEnvironment(string $content, array $variables): string
    {
        foreach ($variables as $key => $value) {
            if (! \is_string($key) || \preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key) !== 1) {
                throw new \InvalidArgumentException('Invalid environment variable name.');
            }
            if (! \is_scalar($value)) {
                continue;
            }
            $value = (string) $value;
            if ($value === '' || \preg_match('/[\s#=\\\\"\x27$]/', $value) === 1) {
                $value = '"'.\str_replace(
                    ['\\', '"', '$', "\r", "\n"],
                    ['\\\\', '\\"', '\\$', '\\r', '\\n'],
                    $value,
                ).'"';
            }
            $line = $key.'='.$value;
            // Match a complete assignment, including an existing quoted multiline value.
            $pattern = '/^(?:export[ \t]+)?'.\preg_quote($key, '/').'[ \t]*=[ \t]*(?:"(?:\\\\.|[^"\\\\])*"|\x27[^\x27]*\x27|[^\r\n]*)[^\r\n]*(?:\r?\n|$)/m';
            if (\preg_match($pattern, $content) === 1) {
                $content = (string) \preg_replace_callback($pattern, static fn (): string => $line."\n", $content);
            } else {
                $content = \rtrim($content, "\r\n")."\n".$line."\n";
            }
        }

        return $content;
    }

    /** @return array<string, mixed> */
    private function configuredEnvironment(object $project, object $profile): array
    {
        $variables = [];
        foreach ([$project, $profile] as $source) {
            $environment = \method_exists($source, 'environment') ? $source->environment() : null;
            $values = \is_object($environment) && \method_exists($environment, 'variables') ? $environment->variables() : [];
            if (\is_array($values)) $variables = [...$variables, ...$values];
        }

        return $variables;
    }

    private function profileDomain(object $profile): string
    {
        $domain = $this->profileValue($profile, 'domain');

        return \is_string($domain) ? $domain : '';
    }

    private function findSite(int $serverId, string $domain): ?object
    {
        foreach ($this->siteInventory($this->getClient()->server($serverId)->sites()) as $site) {
            if (! \is_string($site->domain ?? null) || ! \is_int($site->id ?? null) || $site->id < 1) {
                throw new \RuntimeException('Ploi site inventory contains an invalid identity.');
            }
            if ($this->domainsMatch($site->domain, $domain)) {
                return $site;
            }
        }

        return null;
    }

    private function domainsMatch(mixed $first, mixed $second): bool
    {
        return \is_string($first) && \is_string($second)
            && \strtolower($first) === \strtolower($second);
    }

    /** @return array<int, string> */
    protected function deploymentLogs(int $serverId, int $siteId): array
    {
        return $this->getDeploymentLogs($serverId, $siteId);
    }

    protected function getClient(): Ploi
    {
        if ($this->client === null) {
            $apiKey = $this->config['api_key'] ?? '';
            \assert(\is_string($apiKey));
            $this->client = new PloiApiClient($apiKey);
        }

        return $this->client;
    }

    private function getServerId(object $profile): string
    {
        $server = $this->extractServerLifecycle($profile);
        $serverId = $server['id'] ?? ($this->config['server_id'] ?? '');

        return (string) $serverId;
    }

    /**
     * @return array{mode:string,id?:mixed,cleanup?:mixed,ttl?:mixed,spec?:array<string,mixed>}|null
     */
    private function extractServerLifecycle(object $profile): ?array
    {
        if (\method_exists($profile, 'server')) {
            $server = $profile->server();
            if (\is_object($server) && \method_exists($server, 'mode')) {
                $spec = \method_exists($server, 'spec') ? $server->spec() : [];

                return [
                    'mode' => (string) $server->mode(),
                    'id' => \method_exists($server, 'id') ? $server->id() : null,
                    'cleanup' => \method_exists($server, 'cleanup') ? $server->cleanup() : null,
                    'ttl' => \method_exists($server, 'ttl') ? $server->ttl() : null,
                    'spec' => \is_array($spec) ? $spec : [],
                ];
            }
        }

        return null;
    }

    /**
     * @param array{mode:string,id?:mixed,cleanup?:mixed,ttl?:mixed,spec?:array<string,mixed>} $server
     * @return array<int,string>
     */
    private function validateServerLifecycle(array $server): array
    {
        $errors = [];
        $mode = $server['mode'] ?? '';

        if (! \in_array($mode, ['existing', 'create'], true)) {
            $errors[] = 'Ploi infrastructure.server.mode must be either existing or create';

            return $errors;
        }

        if ($mode === 'existing') {
            $serverId = $server['id'] ?? null;
            if ((! \is_string($serverId) && ! \is_int($serverId)) || (string) $serverId === '') {
                $errors[] = 'Ploi existing server mode requires infrastructure.server.id';
            } elseif (! \ctype_digit((string) $serverId)) {
                $errors[] = 'Ploi infrastructure.server.id must contain only digits';
            }
        }

        if ($mode === 'create') {
            $spec = \is_array($server['spec'] ?? null) ? $server['spec'] : [];
            $name = $spec['name'] ?? null;
            if (! \is_string($name) || $name === '') {
                $errors[] = 'Ploi create server mode requires infrastructure.server.spec.name';
            }

            $credential = $spec['credential'] ?? ($spec['provider_id'] ?? ($spec['provider'] ?? null));
            if ((! \is_string($credential) && ! \is_int($credential)) || (string) $credential === '' || ! \ctype_digit((string) $credential)) {
                $errors[] = 'Ploi create server mode requires infrastructure.server.spec.credential (or provider_id/provider) as digits';
            }

            $region = $spec['region'] ?? null;
            if (! \is_string($region) || $region === '') {
                $errors[] = 'Ploi create server mode requires infrastructure.server.spec.region';
            }

            $plan = $spec['plan'] ?? ($spec['size'] ?? null);
            if (! \is_string($plan) || $plan === '') {
                $errors[] = 'Ploi create server mode requires infrastructure.server.spec.plan (or size)';
            }

            $allowedOptions = [
                'type' => ['server', 'load-balancer', 'database-server', 'redis-server'],
                'database_type' => ['none', 'mysql', 'mysql84', 'mysql9', 'mariadb', 'mariadb114', 'postgresql', 'postgresql14', 'postgresql15', 'postgresql16', 'postgresql17', 'postgresql18'],
                'webserver_type' => ['nginx', 'nginx-docker'],
                'php_version' => ['none', '5.6', '7.0', '7.1', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5'],
                'os_type' => ['ubuntu-24-04-lts', 'ubuntu-26-04-lts', 'debian-12', 'debian-13'],
                'ip_type' => ['ipv4', 'ipv6', 'ipv4-ipv6', 'ipv6-ipv4'],
            ];
            foreach ($allowedOptions as $field => $values) {
                if (\array_key_exists($field, $spec)
                    && (! \is_string($spec[$field]) || ! \in_array($spec[$field], $values, true))) {
                    $errors[] = 'Ploi infrastructure.server.spec.'.$field.' must be one of: '.\implode(', ', $values);
                }
            }
            if (\array_key_exists('install_monitoring', $spec) && ! \is_bool($spec['install_monitoring'])) {
                $errors[] = 'Ploi infrastructure.server.spec.install_monitoring must be a boolean';
            }
        }

        $cleanup = $server['cleanup'] ?? null;
        if ($cleanup !== null && $cleanup !== '' && ! \in_array($cleanup, ['destroy', 'retain', 'manual'], true)) {
            $errors[] = 'Ploi infrastructure.server.cleanup must be one of destroy, retain, or manual';
        }

        return $errors;
    }

    protected function resolveServerIdForProfile(object $project, object $profile, bool $createIfMissing = false): int
    {
        $server = $this->extractServerLifecycle($profile);
        if ($server === null || ($server['mode'] ?? null) === 'existing') {
            $serverId = (int) $this->getServerId($profile);
            if ($serverId <= 0) {
                throw new \RuntimeException('Ploi existing server ID is missing or invalid');
            }

            $this->getServerLifecycleClient()->get($serverId);

            return $serverId;
        }

        $managedName = $this->managedServerName($project, $profile, $server);
        $existingServerId = $this->findServerIdByName($managedName);
        if ($existingServerId !== null) {
            return $existingServerId;
        }

        return $createIfMissing ? $this->createServerFromLifecycle($project, $profile, $server) : 0;
    }

    private function findServerIdByName(string $name): ?int
    {
        if ($name === '') {
            return null;
        }

        $match = null;
        $seenIds = [];
        foreach ($this->getServerLifecycleClient()->list() as $server) {
            $rawId = \is_object($server) ? ($server->id ?? null) : null;
            $id = (\is_int($rawId) || \is_string($rawId))
                ? \filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            $serverName = \is_object($server) ? ($server->name ?? null) : null;
            if ($id === false || isset($seenIds[$id]) || ! \is_string($serverName)
                || $serverName === '' || \trim($serverName) !== $serverName) {
                throw new \RuntimeException('Ploi server discovery received an invalid or duplicate identity');
            }
            $seenIds[$id] = true;
            if ($serverName === $name) {
                if ($match !== null) {
                    throw new \RuntimeException('Ploi server discovery found multiple servers with the managed name');
                }
                $match = $id;
            }
        }
        return $match;
    }

    /**
     * @param array{mode:string,id?:mixed,cleanup?:mixed,ttl?:mixed,spec?:array<string,mixed>} $server
     */
    private function createServerFromLifecycle(object $project, object $profile, array $server): int
    {
        $spec = \is_array($server['spec'] ?? null) ? $server['spec'] : [];
        if (! \array_key_exists('php_version', $spec) && \method_exists($project, 'phpVersion')
            && \is_string($project->phpVersion()) && $project->phpVersion() !== '') {
            $spec['php_version'] = $project->phpVersion();
        }
        $errors = $this->validateServerLifecycle([...$server, 'spec' => $spec]);
        if ($errors !== []) {
            throw new \RuntimeException(\implode('; ', $errors));
        }
        $name = $this->managedServerName($project, $profile, $server);
        $credential = (int) ($spec['credential'] ?? ($spec['provider_id'] ?? ($spec['provider'] ?? 0)));
        $region = \is_string($spec['region'] ?? null) ? $spec['region'] : '';
        $plan = \is_string($spec['plan'] ?? ($spec['size'] ?? null)) ? ($spec['plan'] ?? $spec['size']) : '';

        unset($spec['name'], $spec['credential'], $spec['provider_id'], $spec['provider'], $spec['region'], $spec['plan'], $spec['size']);

        return $this->getServerLifecycleClient()->create($name, $credential, $region, $plan, $spec);
    }

    /**
     * @param array{mode:string,id?:mixed,cleanup?:mixed,ttl?:mixed,spec?:array<string,mixed>} $server
     */
    private function destroyCreatedServer(object $project, object $profile, array $server): bool
    {
        $cleanup = $server['cleanup'] ?? null;
        if ($cleanup === null || $cleanup === '' || $cleanup === 'retain' || $cleanup === 'manual') {
            return true;
        }

        if ($cleanup !== 'destroy') {
            $this->lastError = 'Unsupported cleanup policy for Ploi server lifecycle: '.$cleanup;

            return false;
        }

        $managedName = $this->managedServerName($project, $profile, $server);
        $serverId = $this->findServerIdByName($managedName);
        if ($serverId !== null) {
            $serverClient = $this->getClient()->server($serverId);
            if ($this->databaseInventory($serverClient->databases()) !== []) {
                $this->lastError = 'Refusing to destroy Ploi server while databases remain.';

                return false;
            }

            $this->getServerLifecycleClient()->delete($serverId);

            return true;
        }

        $displayName = $this->displayServerName($server);
        if ($displayName !== $managedName && $this->findServerIdByName($displayName) !== null) {
            $this->lastError = 'Refusing to delete unmanaged server: '.$displayName;

            return false;
        }

        return true;
    }

    private function deleteProfileSiteAndDatabases(object $project, object $profile, int $serverId, bool $removeServer): bool
    {
        $domain = $this->profileDomain($profile);
        foreach ($this->siteInventory($this->getClient()->server($serverId)->sites()) as $site) {
            if (\property_exists($site, 'domain') && $this->domainsMatch($site->domain, $domain) && \property_exists($site, 'id')) {
                return $this->deleteSiteAndDatabases($project, $profile, $serverId, (int) $site->id, $removeServer);
            }
        }

        return true;
    }

    private function deleteSiteAndDatabases(object $project, object $profile, int $serverId, int $siteId, bool $removeServer = false): bool
    {
        try {
            $this->assertSiteOwnership($project, $profile, $serverId, $siteId);
        } catch (\Throwable $exception) {
            $this->lastError = $exception->getMessage();

            return false;
        }
        $server = $this->getClient()->server($serverId);
        $databaseErrors = [];
        $databases = $this->databaseInventory($server->databases());
        $deletions = [];

        foreach ($this->projectDatabases($project) as $database) {
            $dbName = $this->interpolateDatabaseName(
                $this->databaseValue($database, 'name'),
                $this->projectName($project),
                $this->profileName($profile),
            );

            foreach ($databases as $existingDatabase) {
                if (! \property_exists($existingDatabase, 'name') || $existingDatabase->name !== $dbName || ! \property_exists($existingDatabase, 'id')) {
                    continue;
                }

                try {
                    $this->assertDatabaseSiteAssociation($existingDatabase, $siteId, $dbName);
                    [, $values] = $this->readSiteEnvironment($server->sites($siteId)->environment());
                    $ownership = $values[$this->databaseOwnershipKey($dbName)] ?? null;
                    $marker = $this->databaseOwnershipMarker($project, $profile, $dbName);
                    if ($ownership === 'adopted:'.$marker) {
                        throw new \RuntimeException("database {$dbName} is adopted and must be retained");
                    }
                    if ($ownership !== 'created:'.$marker) {
                        throw new \RuntimeException("ownership state cannot be proven for database {$dbName}");
                    }
                    $deletions[(int) $existingDatabase->id] = $dbName;
                } catch (\Throwable $exception) {
                    $databaseErrors[] = "Failed to delete database {$dbName}: ".$exception->getMessage();
                }
                break;
            }
        }

        if ($databaseErrors !== []) {
            $this->lastError = \implode("\n", $databaseErrors);

            return false;
        }

        if ($this->reconcilesDatabases()) {
            try {
                [, $values] = $this->readSiteEnvironment($server->sites($siteId)->environment());
                $deletions += $this->undeclaredDatabases($databases, $values, $siteId, $project, $profile);
            } catch (\Throwable $exception) {
                $this->lastError = $exception->getMessage();

                return false;
            }
        }

        foreach ($databases as $existingDatabase) {
            if (! isset($deletions[(int) $existingDatabase->id])
                && ($removeServer || (string) ($existingDatabase->site->id ?? '') === (string) $siteId)) {
                $this->lastError = "Refusing Ploi cleanup because a database outside its ownership scope would be affected: {$existingDatabase->name}. If Shipper created it and it is no longer declared, set reconcile_databases: true to delete it.";

                return false;
            }
        }

        foreach ($deletions as $databaseId => $databaseName) {
            try {
                $this->deleteDatabaseAndVerify($server, $databaseId, $databaseName);
            } catch (\Throwable $exception) {
                $this->lastError = "Failed to delete database {$databaseName}: ".$exception->getMessage();

                return false;
            }
        }

        try {
            $this->removeManagedWorkloads($server, $project, $profile);
            foreach ($this->databaseInventory($server->databases()) as $database) {
                if ((string) ($database->site->id ?? '') === (string) $siteId) {
                    throw new \RuntimeException('A database is still attached to the Ploi site.');
                }
            }
            $this->deleteSiteAndVerify($server, $siteId);
        } catch (\Throwable $exception) {
            $databaseErrors[] = "Failed to delete site {$siteId}: ".$exception->getMessage();
        }

        if ($databaseErrors !== []) {
            $this->lastError = \implode("\n", $databaseErrors);

            return false;
        }

        return true;
    }

    private function deleteSiteAndVerify(object $server, int $id): void
    {
        $domain = null;
        foreach ($this->siteInventory($server->sites()) as $site) {
            if ($site->id === $id) $domain = $site->domain;
        }
        if ($domain === null) return;

        $json = $server->sites($id)->delete()->getJson();
        $message = $json->message ?? null;
        if (! \is_object($json) || ($json->errors ?? []) !== []
            || ! \in_array($json->error ?? null, [null, '', false], true)
            || (\property_exists($json, 'success') && $json->success !== true)
            || ! \is_string($message) || \trim($message) === ''
            || \str_contains(\strtolower($message), 'error') || \str_contains(\strtolower($message), 'failed')) {
            throw new \RuntimeException('Ploi site deletion returned an invalid or contradictory response.');
        }
        foreach ($this->siteInventory($server->sites()) as $site) {
            if ($site->id === $id || \strcasecmp($site->domain, $domain) === 0) {
                throw new \RuntimeException('Ploi site deletion remains unconfirmed; a matching identity is still visible. Recheck before retrying.');
            }
        }
    }

    private function deleteDatabaseAndVerify(object $server, int $id, string $name): void
    {
        // The documented successful database DELETE response has an empty body.
        $json = $server->databases($id)->delete()->getJson();
        if ($json !== null && (! \is_object($json) || ($json->errors ?? []) !== []
            || ! \in_array($json->error ?? null, [null, '', false], true)
            || (\property_exists($json, 'success') && $json->success !== true))) {
            throw new \RuntimeException('Ploi database deletion returned an invalid or contradictory response.');
        }
        foreach ($this->databaseInventory($server->databases()) as $database) {
            if ($this->positiveResourceId($database->id) === $id || $database->name === $name) {
                throw new \RuntimeException('Ploi database deletion remains unconfirmed; a matching identity is still visible. Recheck before retrying.');
            }
        }
    }

    private function positiveResourceId(mixed $value): ?int
    {
        $id = (\is_int($value) || (\is_string($value) && \preg_match('/^[1-9][0-9]*$/D', $value) === 1))
            ? \filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        return $id === false ? null : $id;
    }

    /** @return array<int, object> */
    private function databaseInventory(object $resource): array
    {
        $databases = $this->paginatedData($resource);
        $ids = [];
        $names = [];
        foreach ($databases as $database) {
            $id = $this->positiveResourceId($database->id ?? null);
            $name = $database->name ?? null;
            if ($id === null || ! \is_string($name) || $name === '' || \trim($name) !== $name
                || isset($ids[$id]) || isset($names[$name])) {
                throw new \RuntimeException('Ploi database inventory contains an invalid or duplicate identity.');
            }
            $ids[$id] = true;
            $names[$name] = true;
        }
        return $databases;
    }

    /** @return array<int, object> */
    private function siteInventory(object $resource): array
    {
        $sites = $this->paginatedData($resource);
        $ids = [];
        $domains = [];
        foreach ($sites as $site) {
            $id = $site->id ?? null;
            $domain = $site->domain ?? null;
            if (! \is_int($id) || $id < 1 || ! \is_string($domain) || $domain === ''
                || \trim($domain) !== $domain || isset($ids[$id]) || isset($domains[\strtolower($domain)])) {
                throw new \RuntimeException('Ploi site inventory contains an invalid or duplicate identity.');
            }
            $ids[$id] = true;
            $domains[\strtolower($domain)] = true;
        }
        return $sites;
    }

    /** @return array<int, object> */
    private function paginatedData(object $resource): array
    {
        if (! \method_exists($resource, 'page')) {
            throw new \RuntimeException('Ploi resource does not support pagination');
        }

        $items = [];
        $page = 1;
        $expectedLast = null;
        $hasTotal = null;
        $expectedTotal = null;
        do {
            $response = $resource->page($page, 50);
            if (! \is_object($response) || ! \method_exists($response, 'getJson')) {
                throw new \RuntimeException('Ploi returned an invalid paginated response');
            }

            $json = $response->getJson();
            if (! \is_object($json) || ($json->errors ?? []) !== []
                || ! \in_array($json->error ?? null, [null, '', false], true)
                || (\property_exists($json, 'success') && $json->success !== true)) {
                throw new \RuntimeException('Ploi returned an invalid or contradictory inventory response');
            }

            $data = $json->data ?? null;
            if (! \is_array($data) || ! \array_is_list($data)) {
                throw new \RuntimeException('Ploi returned invalid paginated resource data');
            }

            foreach ($data as $item) {
                if (! \is_object($item)) {
                    throw new \RuntimeException('Ploi returned an invalid paginated resource entry');
                }
            }
            $rawLastPage = $json->meta->last_page ?? null;
            $lastPage = (\is_int($rawLastPage) || \is_string($rawLastPage))
                ? \filter_var($rawLastPage, FILTER_VALIDATE_INT, ['options' => ['min_range' => $page]]) : false;
            if ($lastPage === false || ($expectedLast !== null && $lastPage !== $expectedLast)) {
                throw new \RuntimeException('Ploi returned invalid pagination metadata');
            }
            $expectedLast = $lastPage;
            $meta = $json->meta ?? null;
            if (! \is_object($meta)) {
                throw new \RuntimeException('Ploi returned invalid pagination metadata');
            }
            $reportsTotal = \property_exists($meta, 'total');
            if ($hasTotal !== null && $hasTotal !== $reportsTotal) {
                throw new \RuntimeException('Ploi returned changing pagination total metadata');
            }
            $hasTotal = $reportsTotal;
            if ($reportsTotal) {
                $total = (\is_int($meta->total) || \is_string($meta->total))
                    ? \filter_var($meta->total, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
                if ($total === false || ($expectedTotal !== null && $total !== $expectedTotal)) {
                    throw new \RuntimeException('Ploi returned invalid or changing pagination total metadata');
                }
                $expectedTotal = $total;
            }
            $currentPage = \property_exists($meta, 'current_page') ? $meta->current_page : $page;
            if ((\is_int($currentPage) || \is_string($currentPage))
                && \filter_var($currentPage, FILTER_VALIDATE_INT) === $page) {
                $items = [...$items, ...$data];
            } else {
                throw new \RuntimeException('Ploi returned a different pagination page than requested');
            }
            $page++;
        } while ($page <= $lastPage);

        if ($expectedTotal !== null && \count($items) !== $expectedTotal) {
            throw new \RuntimeException('Ploi returned an inventory that does not match its reported total');
        }

        return $items;
    }

    private function getServerLifecycleClient(): ServerLifecycleClientInterface
    {
        if ($this->serverLifecycleClient === null) {
            $this->serverLifecycleClient = new PloiServerLifecycleClient($this->getClient());
        }

        return $this->serverLifecycleClient;
    }

    /**
     * @param array{mode:string,id?:mixed,cleanup?:mixed,ttl?:mixed,spec?:array<string,mixed>} $server
     */
    private function displayServerName(array $server): string
    {
        $name = $server['spec']['name'] ?? 'unnamed-server';

        return \is_string($name) ? $name : 'unnamed-server';
    }

    /**
     * @param array{mode:string,id?:mixed,cleanup?:mixed,ttl?:mixed,spec?:array<string,mixed>} $server
     */
    private function assertDatabaseSiteAssociation(object $database, int $siteId, string $name): void
    {
        $site = $database->site ?? null;
        if (! \is_object($site) || ! \property_exists($site, 'id') || $this->positiveResourceId($site->id) !== $siteId) {
            throw new \RuntimeException("Refusing to delete Ploi database {$name}: its association with site {$siteId} cannot be proven");
        }
    }

    private function databaseOwnershipKey(string $name): string
    {
        return 'SHIPPERCLI_DATABASE_'.\strtoupper(\substr(\hash('sha256', $name), 0, 24));
    }

    private function databaseOwnershipMarker(object $project, object $profile, string $name): string
    {
        return \hash('sha256', \json_encode([$this->projectName($project), $this->profileName($profile), $name], JSON_THROW_ON_ERROR));
    }

    private function databaseAdoptionAuthorized(object $project, object $profile, string $name): bool
    {
        $entries = $this->profileValue($profile, 'ploi');
        $entries = \is_array($entries) ? ($entries['adopt_existing_databases'] ?? []) : [];
        if (! \is_array($entries)) throw new \InvalidArgumentException('Ploi adopt_existing_databases must be a list of exact project/profile/name identities.');
        foreach ($entries as $entry) {
            if (! \is_array($entry) || \array_diff(\array_keys($entry), ['project', 'profile', 'name']) !== []
                || ! \is_string($entry['project'] ?? null) || ! \is_string($entry['profile'] ?? null)
                || ! \is_string($entry['name'] ?? null)) {
                throw new \InvalidArgumentException('Ploi adopt_existing_databases entries require only string project, profile, and name fields.');
            }
            if ($entry['project'] === $this->projectName($project)
                && $entry['profile'] === $this->profileName($profile)
                && $entry['name'] === $name) return true;
        }
        return false;
    }

    private function planDatabaseActions(array &$actions, object $server, int $siteId, object $project, object $profile): void
    {
        $inventory = $this->databaseInventory($server->databases());
        [, $values] = $this->readSiteEnvironment($server->sites($siteId)->environment());
        foreach ($this->projectDatabases($project) as $database) {
            $name = $this->interpolateDatabaseName($this->databaseValue($database, 'name'), $this->projectName($project), $this->profileName($profile));
            $state = $values[$this->databaseOwnershipKey($name)] ?? null;
            $marker = $this->databaseOwnershipMarker($project, $profile, $name);
            $exists = false;
            foreach ($inventory as $item) {
                if (($item->name ?? null) !== $name) continue;
                $exists = true;
                $this->assertDatabaseSiteAssociation($item, $siteId, $name);
                if ($state === 'created:'.$marker || $state === 'adopted:'.$marker) {
                    $actions[] = 'Reuse '.$state.' Ploi database: '.$name;
                } elseif ($this->databaseAdoptionAuthorized($project, $profile, $name)) {
                    $actions[] = 'Adopt existing Ploi database: '.$name.' (site '.$siteId.')';
                } else {
                    throw new \RuntimeException('A configured Ploi database requires exact-scope adoption consent.');
                }
                break;
            }
            if (! $exists) $actions[] = 'Create Ploi database: '.$name;
        }
        foreach ($this->undeclaredDatabases($inventory, $values, $siteId, $project, $profile) as $name) {
            $actions[] = $this->reconcilesDatabases()
                ? 'Delete database and its data, no longer declared: '.$name
                : 'Keep database, no longer declared: '.$name.' (set reconcile_databases: true to delete it)';
        }
    }

    private function siteOwnershipMarker(object $project, object $profile): string
    {
        return \hash('sha256', \json_encode([
            $this->projectName($project),
            $this->profileName($profile),
        ], JSON_THROW_ON_ERROR));
    }

    protected function assertSiteOwnership(object $project, object $profile, int $serverId, int $siteId): void
    {
        try {
            [, $values] = $this->readSiteEnvironment($this->getClient()->server($serverId)->sites($siteId)->environment());
        } catch (\Throwable) {
            $values = [];
        }
        if (($values['SHIPPERCLI_OWNERSHIP'] ?? null) !== $this->siteOwnershipMarker($project, $profile)) {
            throw new \RuntimeException("Refusing to modify Ploi site {$siteId}: matching Shipper ownership evidence is missing");
        }
    }

    private function managedServerName(object $project, object $profile, array $server): string
    {
        $prefix = self::MANAGED_SERVER_PREFIX.'-'.$this->slugify($this->projectName($project)).'-'.$this->slugify($this->profileName($profile));

        return $prefix.'-'.$this->slugify($this->displayServerName($server));
    }

    private function slugify(string $value): string
    {
        $slug = \strtolower($value);
        $slug = (string) \preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = \trim($slug, '-');

        return $slug !== '' ? $slug : 'unnamed';
    }

    protected function waitForServerReady(int $serverId): void
    {
        $timeout = $this->getDeploymentTimeout();
        $pollInterval = $this->config['server_ready_poll_interval'] ?? 5;
        $pollInterval = \is_numeric($pollInterval) ? \max(0, (int) $pollInterval) : 5;
        $elapsed = 0;

        while ($elapsed <= $timeout) {
            $server = $this->getServerLifecycleClient()->get($serverId);
            $status = $server->status ?? ($server->server_status ?? null);
            if ((\is_string($status) && \in_array(\strtolower($status), ['active', 'ready', 'installed'], true))
                || ($server->installed ?? false) === true) {
                return;
            }

            if (\is_string($status) && \in_array(\strtolower($status), ['failed', 'error'], true)) {
                throw new \RuntimeException("Ploi server {$serverId} provisioning failed with status: {$status}");
            }

            if ($elapsed >= $timeout) {
                break;
            }

            if ($pollInterval > 0) {
                \sleep($pollInterval);
            }
            $elapsed += \max(1, $pollInterval);
        }

        throw new \RuntimeException("Ploi server {$serverId} did not become ready within {$timeout} seconds");
    }

    private function getDeploymentTimeout(): int
    {
        $timeout = $this->config['deployment_timeout'] ?? 60;

        return \is_int($timeout) || \is_numeric($timeout) ? (int) $timeout : 60;
    }

    /**
     * @return array<int,string>
     */
    private function getDeploymentLogs(int $serverId, int $siteId): array
    {
        try {
            $logsData = $this->getClient()->server($serverId)->sites($siteId)->logs()->getData();
            if (! \is_array($logsData)) {
                return [];
            }

            $logs = [];
            foreach ($logsData as $log) {
                if (\is_object($log) && \property_exists($log, 'description')) {
                    $logs[] = (string) $log->description;
                }
            }

            return $logs;
        } catch (\Throwable $e) {
            return ['Error fetching logs: '.$e->getMessage()];
        }
    }

    private function projectName(object $project): string
    {
        return \method_exists($project, 'name') ? (string) $project->name() : 'unknown';
    }

    private function projectPath(object $project): string
    {
        return \method_exists($project, 'path') ? (string) $project->path() : '.';
    }

    private function projectWebDirectory(object $project): string
    {
        return \method_exists($project, 'webDirectory') ? (string) $project->webDirectory() : '/public';
    }

    private function projectRoot(object $project): string
    {
        return \method_exists($project, 'projectRoot') ? (string) $project->projectRoot() : '/';
    }

    /**
     * @return array<string,mixed>
     */
    private function projectRepository(object $project): array
    {
        $repository = \method_exists($project, 'repository') ? $project->repository() : [];

        return \is_array($repository) ? $repository : [];
    }

    /**
     * @return array<int,object>
     */
    private function projectDatabases(object $project): array
    {
        $databases = \method_exists($project, 'databases') ? $project->databases() : [];

        return \is_array($databases) ? \array_values(\array_filter($databases, 'is_object')) : [];
    }

    private function profileName(object $profile): string
    {
        return \method_exists($profile, 'name') ? (string) $profile->name() : 'unknown';
    }

    private function profileBranch(object $profile): string
    {
        return \method_exists($profile, 'branch') ? (string) $profile->branch() : 'main';
    }

    private function profileValue(object $profile, string $key): mixed
    {
        return \method_exists($profile, 'get') ? $profile->get($key) : null;
    }

    private function databaseValue(object $database, string $method): string
    {
        return \method_exists($database, $method) ? (string) $database->{$method}() : '';
    }

    private function interpolateDatabaseName(string $name, string $projectName, string $profileName): string
    {
        $name = \str_replace('${PROJECT_NAME}', $projectName, $name);
        $name = \str_replace('${PROFILE}', $profileName, $name);

        $missingVariables = [];

        $name = (string) \preg_replace_callback(
            '/\$\{([A-Z_][A-Z0-9_]*)\}/',
            static function (array $matches) use (&$missingVariables): string {
                $value = \getenv($matches[1]);

                if ($value === false) {
                    $missingVariables[] = $matches[1];

                    return $matches[0];
                }

                return $value;
            },
            $name,
        );

        if ($missingVariables !== []) {
            $variables = \implode(', ', \array_unique($missingVariables));

            throw new \RuntimeException("Database identifier contains unresolved environment variable(s): {$variables}");
        }

        return $name;
    }

    private function generateDatabasePassword(): string
    {
        return \bin2hex(\random_bytes(16));
    }
}
