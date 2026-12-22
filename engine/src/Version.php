<?php

declare(strict_types=1);

namespace GameOffers\Engine;

final class Version
{
    /** Filled in when a zip is built. A copy run straight from the repository has no version. */
    public const NUMBER = '@VERSION@';
}
