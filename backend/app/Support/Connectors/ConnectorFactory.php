<?php

namespace App\Support\Connectors;

use App\Models\Integration;

/**
 * Builds the connector for an integration from config/connectors.php.
 *
 * Constructing connectors here rather than inside the job keeps FetchFeedbackJob
 * free of any per-platform knowledge: adding a platform is a config entry plus a
 * case below, and the ingestion path does not change.
 */
class ConnectorFactory
{
    /**
     * @throws ConnectorException when the platform has no connector or the
     *                            integration is missing a required setting
     */
    public function for(Integration $integration): PlatformConnector
    {
        $platform = (string) $integration->platform;
        $config = $this->config($platform);

        if ($config === null) {
            throw ConnectorException::of(ConnectorFailure::Misconfigured);
        }

        $settings = is_array($integration->settings) ? $integration->settings : [];

        foreach ($config['required_settings'] ?? [] as $key) {
            if (! isset($settings[$key]) || $settings[$key] === '') {
                throw ConnectorException::of(ConnectorFailure::Misconfigured);
            }
        }

        // Read once, into local variables that are handed to the connector
        // constructor and never stored anywhere else. Invariant I5: nothing
        // below puts a credential into an exception, a log line or a URL — the
        // only failure this can raise is the fixed Misconfigured sentence, which
        // says a key is missing without saying anything about its value.
        $credentials = is_array($integration->credentials) ? $integration->credentials : [];

        foreach ($config['required_credentials'] ?? [] as $key) {
            if (! isset($credentials[$key]) || ! is_string($credentials[$key]) || $credentials[$key] === '') {
                throw ConnectorException::of(ConnectorFailure::Misconfigured);
            }
        }

        $limits = new ConnectorLimits(
            maxPagesPerRun: (int) ($config['max_pages_per_run'] ?? 10),
            maxConsecutiveEmptyPages: (int) ($config['max_consecutive_empty_pages'] ?? 3),
        );

        return match ($config['connector'] ?? null) {
            FixtureConnector::class => new FixtureConnector(
                directory: $this->fixtureDirectory($settings),
                limits: $limits,
            ),
            ZendeskConnector::class => new ZendeskConnector(
                subdomain: $this->subdomain($settings),
                email: (string) $credentials['email'],
                apiToken: (string) $credentials['api_token'],
                baseUrlTemplate: (string) ($config['base_url'] ?? 'https://{subdomain}.zendesk.com'),
                limits: $limits,
                timeout: (int) ($config['timeout'] ?? 30),
                initialLookbackDays: (int) ($config['initial_lookback_days'] ?? 30),
                startTimeLagSeconds: (int) ($config['start_time_lag_seconds'] ?? 300),
            ),
            GooglePlayConnector::class => new GooglePlayConnector(
                packageName: (string) $settings['package_name'],
                // The private key never reaches the connector: it is held by
                // the token minter, which hands out bearer tokens and nothing
                // else. Constructed here rather than resolved from the
                // container because it is per-integration state, and the
                // integration id is what keeps one tenant's cached access token
                // out of another tenant's requests.
                token: new GooglePlayAccessToken(
                    clientEmail: (string) $credentials['client_email'],
                    privateKey: (string) $credentials['private_key'],
                    integrationId: (int) $integration->getKey(),
                    tokenUrl: (string) ($config['token_url'] ?? 'https://oauth2.googleapis.com/token'),
                    timeout: (int) ($config['timeout'] ?? 30),
                ),
                baseUrl: (string) ($config['base_url'] ?? 'https://androidpublisher.googleapis.com'),
                limits: $limits,
                timeout: (int) ($config['timeout'] ?? 30),
                maxResults: (int) ($config['max_results'] ?? 100),
            ),
            TrustpilotConnector::class => new TrustpilotConnector(
                businessUnitId: (string) $settings['business_unit_id'],
                apiKey: (string) $credentials['api_key'],
                baseUrl: (string) ($config['base_url'] ?? 'https://api.trustpilot.com'),
                limits: $limits,
                timeout: (int) ($config['timeout'] ?? 30),
                perPage: (int) ($config['per_page'] ?? 100),
            ),
            EmailConnector::class => new EmailConnector(
                sessionUrl: (string) $credentials['session_url'],
                apiToken: (string) $credentials['api_token'],
                mailbox: (string) $credentials['mailbox'],
                limits: $limits,
                timeout: (int) ($config['timeout'] ?? 30),
                pageSize: (int) ($config['page_size'] ?? 50),
                maxBodyBytes: (int) ($config['max_body_bytes'] ?? 20000),
                initialLookbackDays: (int) ($config['initial_lookback_days'] ?? 30),
            ),
            MastodonConnector::class => new MastodonConnector(
                instanceUrl: (string) $settings['instance_url'],
                hashtag: (string) $settings['hashtag'],
                limits: $limits,
                timeout: (int) ($config['timeout'] ?? 30),
                limit: (int) ($config['limit'] ?? 40),
            ),
            AppStoreConnector::class => new AppStoreConnector(
                appId: (string) $settings['app_id'],
                country: (string) $settings['country'],
                baseUrl: (string) ($config['base_url'] ?? 'https://itunes.apple.com'),
                limits: $limits,
                timeout: (int) ($config['timeout'] ?? 15),
            ),
            default => throw ConnectorException::of(ConnectorFailure::Misconfigured),
        };
    }

    public function supports(string $platform): bool
    {
        return $this->config($platform) !== null;
    }

    /**
     * @return list<string>
     */
    public function platforms(): array
    {
        /** @var array<string, mixed> $platforms */
        $platforms = config('connectors.platforms', []);

        return array_values(array_keys($platforms));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function config(string $platform): ?array
    {
        $config = config('connectors.platforms.'.$platform);

        return is_array($config) ? $config : null;
    }

    public function retryAfter(string $platform): int
    {
        return (int) ($this->config($platform)['retry_after'] ?? 60);
    }

    /**
     * `tenant_max_attempts` defaults to half the platform budget, rounded up,
     * and can never exceed it.
     *
     * @return array{max_attempts: int, tenant_max_attempts: int, decay_seconds: int}
     */
    public function rateLimit(string $platform): array
    {
        $limit = $this->config($platform)['rate_limit'] ?? [];

        $maxAttempts = (int) ($limit['max_attempts'] ?? 60);
        $tenantMaxAttempts = (int) ($limit['tenant_max_attempts'] ?? ceil($maxAttempts / 2));

        return [
            'max_attempts' => $maxAttempts,
            'tenant_max_attempts' => max(1, min($tenantMaxAttempts, $maxAttempts)),
            'decay_seconds' => (int) ($limit['decay_seconds'] ?? 60),
        ];
    }

    /**
     * The subdomain is substituted into the base URL, so it is whitelisted
     * rather than escaped — the same reasoning as the fixture set below. A
     * value carrying `/`, `@`, `:` or a dot could redirect every request, and
     * the Authorization header with it, at a host of the caller's choosing.
     *
     * @param  array<string, mixed>  $settings
     */
    private function subdomain(array $settings): string
    {
        $subdomain = $settings['subdomain'] ?? null;

        if (! is_string($subdomain) || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $subdomain) !== 1) {
            throw ConnectorException::of(ConnectorFailure::Misconfigured);
        }

        return $subdomain;
    }

    /**
     * The fixture set is a directory name, so it is whitelisted rather than
     * sanitised: anything outside [A-Za-z0-9_-] is refused instead of being
     * escaped, which closes path traversal without having to reason about it.
     *
     * @param  array<string, mixed>  $settings
     */
    private function fixtureDirectory(array $settings): string
    {
        $set = $settings['fixture_set'] ?? 'default';

        if (! is_string($set) || preg_match('/^[A-Za-z0-9_-]+$/', $set) !== 1) {
            throw ConnectorException::of(ConnectorFailure::Misconfigured);
        }

        return rtrim((string) config('connectors.fixtures_path'), '/\\')
            .DIRECTORY_SEPARATOR.'fixture'
            .DIRECTORY_SEPARATOR.$set;
    }
}
