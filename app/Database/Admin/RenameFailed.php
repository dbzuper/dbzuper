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
        public readonly ?int $undoFailedStep = null,
        public readonly ?string $undoFailure = null,
    ) {
        parent::__construct("Step {$step} ({$label}): {$failure}");
    }
}
