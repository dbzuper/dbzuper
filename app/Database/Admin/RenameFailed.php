<?php

namespace App\Database\Admin;

use RuntimeException;

class RenameFailed extends RuntimeException
{
    public function __construct(
        public readonly int $step,
        public readonly string $label,
        public readonly string $failure,
        public readonly bool $undone,
    ) {
        parent::__construct("Step {$step} ({$label}): {$failure}");
    }
}
