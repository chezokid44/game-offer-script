<?php

declare(strict_types=1);

namespace GameOffers\Engine;

final class CheckResult
{
    public int $checked = 0;
    public int $failed = 0;
    /** Prices left for the next run because time ran out or a store had a problem. */
    public int $remaining = 0;
    /** Another check was already running, so this one did nothing. */
    public bool $busy = false;
    /** @var array<string, string> store label => problem */
    public array $errors = [];
    /** @var list<PriceChange> */
    public array $changes = [];

    public function summary(): string
    {
        if ($this->busy) {
            return 'A price check is already running. Try again in a few minutes.';
        }
        $text = $this->checked + $this->failed + $this->remaining === 0
            ? 'No prices were due for a check.'
            : sprintf('%d %s checked.', $this->checked, $this->checked === 1 ? 'price' : 'prices');
        foreach ($this->errors as $store => $error) {
            $text .= " $store: $error";
        }
        if ($this->remaining > 0) {
            $text .= " $this->remaining left for the next automatic check.";
        }

        return $text;
    }
}
