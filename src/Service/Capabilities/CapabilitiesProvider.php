<?php

declare(strict_types=1);

namespace MyParcelNL\Magento\Service\Capabilities;

use Magento\Framework\Lock\LockManagerInterface;
use MyParcelNL\Magento\Facade\Logger;
use MyParcelNL\Magento\Model\Cache\Type\Capabilities as CapabilitiesCache;
use MyParcelNL\Magento\Model\Shipment\Capabilities\CapabilitySet;
use MyParcelNL\Magento\Service\Hash\Fingerprint;
use MyParcelNL\Sdk\Model\Capabilities\CapabilitiesRequest;
use Throwable;

/**
 * Gets capabilities through the cache, per API key and request.
 *
 * - Fail open: a failure serves the last stored answer, else CapabilitySet::permissive(), so a
 *   lookup never stops a label.
 * - Refresh every three hours: success entries expire after SUCCESS_LIFETIME_SECONDS. StoredAnswers
 *   keeps a copy outside the cache, so a failed refresh still gets the last answer.
 * - A failure is remembered for FAILURE_LIFETIME_SECONDS, and is read after the success entry.
 */
class CapabilitiesProvider
{
    private const CACHE_ID_PREFIX   = 'myparcel_capabilities_';
    private const FAILURE_ID_PREFIX = 'myparcel_capabilities_failed_';

    /** How long a good answer is cached: the longest a capabilities change takes to reach the shop. */
    private const SUCCESS_LIFETIME_SECONDS = 10800;

    /**
     * How long a failed request is remembered as failed.
     *
     * Without it, an admin form that fans out over several package types repeats the whole burst on
     * every reload, which is exactly the load a 429 asks us to stop applying.
     */
    private const FAILURE_LIFETIME_SECONDS = 60;

    private Client              $client;
    private CapabilitiesCache   $cache;
    private Fingerprint         $fingerprint;
    private LockManagerInterface $lockManager;
    private StoredAnswers        $storedAnswers;

    /** @var array<string,CapabilitySet> per-request memo, so one page render decodes once */
    private array $memo = [];

    public function __construct(
        Client               $client,
        CapabilitiesCache    $cache,
        Fingerprint          $fingerprint,
        LockManagerInterface $lockManager,
        StoredAnswers        $storedAnswers
    )
    {
        $this->client        = $client;
        $this->cache         = $cache;
        $this->fingerprint   = $fingerprint;
        $this->lockManager   = $lockManager;
        $this->storedAnswers = $storedAnswers;
    }

    /**
     * Get the capabilities for this API key and request. When the lookup throws, serves the last stored
     * answer. Answers permissive when the request cannot be built or was never answered.
     */
    public function forApiKey(string $apiKey, CapabilitiesRequest $request): CapabilitySet
    {
        try {
            $body = $this->client->serialize($request);
        } catch (Throwable $exception) {
            return $this->failed(
                $apiKey,
                'could not build the request: ' . $exception->getMessage(),
                CapabilitySet::permissive()
            );
        }

        $requestKey = $this->fingerprint->of($apiKey . '|' . $body);

        // The cache and the lock can throw too, and the first rule above covers them as well.
        try {
            return $this->lookup($apiKey, $body, $requestKey);
        } catch (Throwable $exception) {
            return $this->failed($apiKey, $exception->getMessage(), $this->stored($apiKey, $requestKey));
        }
    }

    private function lookup(string $apiKey, string $body, string $requestKey): CapabilitySet
    {
        $cacheId   = self::CACHE_ID_PREFIX . $requestKey;
        $failureId = self::FAILURE_ID_PREFIX . $requestKey;

        if (isset($this->memo[$cacheId])) {
            return $this->memo[$cacheId];
        }

        $cached = $this->cache->load($cacheId);

        if (is_string($cached) && '' !== $cached) {
            $results = json_decode($cached, true);

            if (is_array($results)) {
                return $this->memo[$cacheId] = CapabilitySet::fromApiResults($results);
            }
        }

        if (false !== $this->cache->load($failureId)) {
            // Asked recently and it failed. Do not ask again yet.
            return $this->memo[$cacheId] = $this->stored($apiKey, $requestKey);
        }

        // One fetch per request at a time: after a cache:clean, every checkout misses at once. The
        // others use the stored answer and do not wait.
        $lockName = self::CACHE_ID_PREFIX . 'fetch_' . $requestKey;

        // 0: try once and move on. Waiting is the thing being avoided.
        if (! $this->lockManager->lock($lockName, 0)) {
            return $this->memo[$cacheId] = $this->stored($apiKey, $requestKey);
        }

        try {
            $results = $this->client->send($apiKey, $body);
        } catch (Throwable $exception) {
            $this->cache->save('1', $failureId, [], self::FAILURE_LIFETIME_SECONDS);

            return $this->memo[$cacheId] = $this->failed($apiKey, $exception->getMessage(), $this->stored($apiKey, $requestKey));
        } finally {
            $this->lockManager->unlock($lockName);
        }

        $this->store($apiKey, $requestKey, $results);
        $this->cache->save((string) json_encode($results), $cacheId, [], self::SUCCESS_LIFETIME_SECONDS);

        $set = CapabilitySet::fromApiResults($results);
        $this->logUnknownValues($set);

        return $this->memo[$cacheId] = $set;
    }

    /** Log the values the SDK does not know, once per fetch, as a sign that it needs an update. */
    private function logUnknownValues(CapabilitySet $set): void
    {
        foreach ($set->unknownValues() as $kind => $values) {
            if ($values) {
                Logger::notice(sprintf(
                    'Capabilities reported %s value(s) the SDK does not know: %s',
                    $kind,
                    implode(', ', $values)
                ));
            }
        }
    }

    /** Get the last stored answer for this request, or permissive when it was never answered. */
    private function stored(string $apiKey, string $requestKey): CapabilitySet
    {
        try {
            $results = $this->storedAnswers->load($apiKey, $requestKey);
        } catch (Throwable $exception) {
            $results = null;
        }

        return null === $results ? CapabilitySet::permissive() : CapabilitySet::fromApiResults($results);
    }

    /** Store the answer before the cache entry, so a cache that refuses the save keeps the copy. */
    private function store(string $apiKey, string $requestKey, array $results): void
    {
        try {
            $this->storedAnswers->save($apiKey, $requestKey, $results);
        } catch (Throwable $exception) {
            Logger::warning(sprintf(
                'Could not store the capabilities answer for account %s: %s',
                $this->accountLabel($apiKey),
                $exception->getMessage()
            ));
        }
    }

    /** Logged once per failure: the stored-answer reads on the other paths stay silent. */
    private function failed(string $apiKey, string $reason, CapabilitySet $served): CapabilitySet
    {
        Logger::warning(sprintf(
            'Capabilities lookup failed for account %s: %s. %s',
            $this->accountLabel($apiKey),
            $reason,
            $served->isPermissive() ? 'Offering everything instead.' : 'Serving the last stored answer.'
        ));

        return $served;
    }

    /** The key is fingerprinted and truncated: enough to correlate lines, never the key itself. */
    private function accountLabel(string $apiKey): string
    {
        return substr($this->fingerprint->of($apiKey), 0, Fingerprint::LABEL_LENGTH);
    }
}
