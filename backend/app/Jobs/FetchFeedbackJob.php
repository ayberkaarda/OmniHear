<?php

namespace App\Jobs;

use App\Models\Integration;
use App\Support\Connectors\ConnectorException;
use App\Support\Connectors\ConnectorFactory;
use App\Support\Connectors\ConnectorFailure;
use App\Support\Connectors\IngestionRunner;
use App\Support\Connectors\IntegrationSyncLock;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Pull whatever is new for one integration (spec 6.1).
 *
 * Dispatched every five minutes by the scheduler for active integrations, and
 * on demand from POST /api/v1/integrations/{id}/sync.
 *
 * The lock protocol is deliberately asymmetric: **every dispatch site acquires,
 * the job releases.** Acquiring at dispatch is what makes 409 SYNC_IN_PROGRESS
 * honest — the alternative, acquiring when the worker picks the job up, leaves a
 * window in which a queued job is invisible and the endpoint happily queues a
 * second one.
 *
 * The lock is *not* released on the paths where this job is coming back:
 * throttled, or a transient failure being retried. Releasing there would let the
 * scheduler queue a second run for an integration that already has one pending,
 * which is precisely the pile-up a rate-limited platform must not see. The
 * cache TTL and failed() are the safety nets against a wedged lock.
 */
class FetchFeedbackJob extends TenantAwareJob
{
    /**
     * The failure budget counts thrown exceptions, not attempts. A job released
     * because a rate limit is exhausted has not failed, but every release is an
     * attempt: with `$tries` as the ceiling, five throttled pickups ended in
     * failed() and marked a healthy integration broken.
     */
    public int $maxExceptions = 5;

    /** How long a run may keep waiting for a rate-limit slot before giving up. */
    private const RETRY_WINDOW_HOURS = 2;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 300, 900];

    public function __construct(int $companyId, public readonly int $integrationId)
    {
        parent::__construct($companyId);
    }

    /** Replaces `$tries`; see $maxExceptions. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(self::RETRY_WINDOW_HOURS);
    }

    protected function handleForTenant(): void
    {
        $lock = app(IntegrationSyncLock::class);
        $integration = Integration::query()->find($this->integrationId);

        if ($integration === null) {
            // Deleted between dispatch and execution. Nothing to sync, and the
            // lock would otherwise sit until its TTL.
            $lock->release($this->integrationId);

            return;
        }

        $platform = (string) $integration->platform;
        $connectors = app(ConnectorFactory::class);

        if ($this->throttled($connectors, $platform, $lock)) {
            return;
        }

        try {
            app(IngestionRunner::class)->run($integration);
        } catch (ConnectorException $e) {
            if ($e->failure() === ConnectorFailure::RateLimited) {
                // The platform, not us. Back off without marking the
                // integration broken: nothing is wrong with its configuration.
                $this->postpone($lock, $connectors->retryAfter($platform));

                return;
            }

            $this->recordFailure($integration, $e);

            if ($e->isTransient()) {
                throw $e;
            }

            $lock->release($this->integrationId);

            return;
        }

        $lock->release($this->integrationId);
    }

    /**
     * Two-tier throttle (spec 6.1).
     *
     * The platform tier is keyed by platform alone because that limit belongs to
     * the third party: every tenant draws from the same budget. The tenant tier
     * caps how much of it one company may take, so a company with many
     * integrations cannot starve the others.
     *
     * Both tiers are checked before either is charged: a run refused by one must
     * not consume budget from the other.
     */
    private function throttled(ConnectorFactory $connectors, string $platform, IntegrationSyncLock $lock): bool
    {
        $limit = $connectors->rateLimit($platform);
        $platformKey = 'connector:'.$platform;

        $tiers = [
            $platformKey.':company:'.$this->companyId => $limit['tenant_max_attempts'],
            $platformKey => $limit['max_attempts'],
        ];

        foreach ($tiers as $key => $maxAttempts) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                $this->postpone($lock, max(1, RateLimiter::availableIn($key)));

                return true;
            }
        }

        foreach (array_keys($tiers) as $key) {
            RateLimiter::hit($key, $limit['decay_seconds']);
        }

        return false;
    }

    /**
     * Put the run back on the queue. The lock is refreshed because a run that
     * waits through several windows would otherwise outlive its TTL and let the
     * scheduler queue a second one.
     */
    private function postpone(IntegrationSyncLock $lock, int $delaySeconds): void
    {
        $lock->refresh($this->integrationId);
        $this->release($delaySeconds);
    }

    private function recordFailure(Integration $integration, ConnectorException $e): void
    {
        // getSafeMessage() is one of a closed set of fixed sentences — there is
        // no path by which an upstream body, header or credential reaches this
        // column or the log line below (invariant I5).
        $integration->forceFill([
            'status' => 'error',
            'sync_error' => $e->getSafeMessage(),
        ])->save();

        $integrationId = (int) $integration->id;
        $platform = (string) $integration->platform;

        Log::warning('Integration sync failed.', [
            'integration_id' => $integrationId,
            'platform' => $platform,
            'reason' => $e->failure()->value,
        ]);
    }

    /**
     * Terminal state after the failure budget or the retry window is exhausted: the DLQ entry is Horizon's
     * business, the user-visible state is ours.
     */
    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->runFor($this->companyId, function (): void {
            app(IntegrationSyncLock::class)->release($this->integrationId);

            Integration::query()->find($this->integrationId)?->forceFill([
                'status' => 'error',
                'sync_error' => 'Sync failed after repeated attempts.',
            ])->save();
        });
    }
}
