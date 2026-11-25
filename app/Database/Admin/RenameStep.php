<?php

namespace App\Database\Admin;

/** One unit of a rename: statements to run and the statements that reverse them. */
final readonly class RenameStep
{
    /**
     * @param  list<string>  $sql
     * @param  list<string>  $undo
     */
    public function __construct(
        public string $label,
        public array $sql,
        public array $undo = [],
    ) {}
}
