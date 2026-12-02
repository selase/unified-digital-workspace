<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Support;

/** The result of checking one caregiver against one visit: what stops it, what only deserves a warning, and ranking facts. */
final class Eligibility
{
    /**
     * @param  list<string>  $blocks  Reasons the caregiver cannot be assigned. Nobody can override these.
     * @param  list<string>  $warnings  Reasons a coordinator may knowingly override with a written reason.
     */
    public function __construct(
        public array $blocks = [],
        public array $warnings = [],
        public bool $preferred = false,
        public int $weekMinutes = 0,
        public int $priorVisits = 0,
    ) {}

    public function eligible(): bool
    {
        return $this->blocks === [];
    }
}
