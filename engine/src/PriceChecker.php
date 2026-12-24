<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use GameOffers\Engine\Store\Store;

final class PriceChecker
{
    private const RETRY_AFTER = 1800;

    /** @param array<string, Store> $stores by key */
    public function __construct(
        private readonly GameRepository $games,
        private readonly Settings $settings,
        private readonly array $stores,
        private readonly EmailAlerts $alerts,
        private readonly int $pauseMs = 1000,
    ) {
    }

    /** Check every price that is due, stopping once $budget seconds have passed. */
    public function checkDue(int $budget): CheckResult
    {
        // The minute of slack keeps a 6 hour interval from slipping to the cron run after.
        $before = time() - $this->settings->intervalHours() * 3600 + 60;

        return $this->locked($budget, function () use ($before): array {
            $this->settings->set('last_run', (string) time());

            return $this->games->due($before, time() - self::RETRY_AFTER);
        });
    }

    /** Check every active game now. Any left over are picked up by the next automatic check. */
    public function checkAll(int $budget): CheckResult
    {
        return $this->locked($budget, function (): array {
            $this->games->expireAll();

            return $this->games->due(0, 0);
        });
    }

    public function checkGame(int $id): CheckResult
    {
        return $this->locked(30, fn (): array => array_values($this->games->find($id)['listings'] ?? []));
    }

    /** @param callable(): list<array<string, mixed>> $select */
    private function locked(int $budget, callable $select): CheckResult
    {
        $token = $this->settings->lock($budget + 120);
        if ($token === null) {
            $result = new CheckResult();
            $result->busy = true;

            return $result;
        }
        try {
            $result = $this->check($select(), time() + $budget);
        } finally {
            $this->settings->unlock($token);
        }
        $this->alerts->prices($result->changes);

        return $result;
    }

    /** @param list<array<string, mixed>> $listings */
    private function check(array $listings, int $deadline): CheckResult
    {
        $result = new CheckResult();
        $country = $this->settings->country();
        $byStore = [];
        foreach ($listings as $listing) {
            $byStore[$listing['store']][] = $listing;
        }
        $first = true;
        foreach ($byStore as $key => $storeListings) {
            $store = $this->stores[$key] ?? null;
            if ($store === null) {
                continue;
            }
            foreach (array_chunk($storeListings, $store->batchSize()) as $batch) {
                // After one failure, leave this store alone until the next run.
                if (isset($result->errors[$store->label()]) || time() >= $deadline) {
                    $result->remaining += count($batch);
                    continue;
                }
                if (!$first) {
                    usleep($this->pauseMs * 1000);
                }
                $first = false;
                $this->checkBatch($store, $batch, $country, $result);
            }
        }

        return $result;
    }

    /** @param list<array<string, mixed>> $batch */
    private function checkBatch(Store $store, array $batch, string $country, CheckResult $result): void
    {
        try {
            $quotes = $store->prices(array_column($batch, 'store_id'), $country);
        } catch (StoreException $e) {
            $result->errors[$store->label()] = $e->getMessage();
            $result->failed += count($batch);
            foreach ($batch as $listing) {
                $this->games->saveError($listing['id'], $e->getMessage(), time());
            }

            return;
        }
        foreach ($batch as $listing) {
            $quote = $quotes[$listing['store_id']] ?? null;
            $before = $this->games->savePrice($listing, $quote, $country, time());
            if ($before !== null && $before !== $quote->sale) {
                $result->changes[] = new PriceChange($listing['game_id'], $listing['store'], $listing['url'], $before, $quote);
            }
            $result->checked++;
        }
    }
}
