<?php

namespace App\Database\Admin;

use Closure;
use Illuminate\Database\Connection;

/** One unit of a rename: statements to run and the statements that reverse them. */
final readonly class RenameStep
{
    /**
     * @param  list<string>  $sql
     * @param  list<string>  $undo
     * @param  (Closure(Connection): void)|null  $check  runs before $sql; throwing fails the step
     *                                                   before any of its SQL runs
     * @param  (Closure(Connection): void)|null  $undoCheck  runs before $undo; throwing fails the undo
     *                                                       before any of its SQL runs
     */
    public function __construct(
        public string $label,
        public array $sql,
        public array $undo = [],
        public ?Closure $check = null,
        public ?Closure $undoCheck = null,
    ) {}
}
