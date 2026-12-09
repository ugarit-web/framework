<?php

declare(strict_types=1);

namespace Heritage\Responses;

use Heritage\Outcomes\Outcome as CanonicalOutcome;

/**
 * Backward-compatibility shim for the legacy `Heritage\Responses\Outcome` namespace.
 *
 * The canonical implementation now lives in `Heritage\Outcomes\Outcome`.
 * All framework responders and domain code should import `Heritage\Outcomes\Outcome` directly.
 *
 * @deprecated Use {@see \Heritage\Outcomes\Outcome} instead; scheduled for removal in v2.00.00.
 */
readonly class Outcome extends CanonicalOutcome
{
}
