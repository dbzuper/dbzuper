<?php

namespace App\Database\Admin;

use RuntimeException;
use Throwable;

class RenameFailed extends RuntimeException
{
    public function __construct(
        public readonly int $step,
        public readonly string $label,
        public readonly string $failure,
        public readonly bool $undone,
        public readonly ?int $undoFailedStep = null,
        public readonly ?string $undoFailure = null,
        /** The database_renames row of the failed rename, once the caller knows it. */
        public readonly ?int $renameId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct("Step {$step} ({$label}): {$failure}", 0, $previous);
    }

    /** The same failure, naming the journal row it was recorded in. */
    public function forRename(int $renameId): self
    {
        return new self($this->step, $this->label, $this->failure, $this->undone, $this->undoFailedStep, $this->undoFailure, $renameId, $this);
    }
}
