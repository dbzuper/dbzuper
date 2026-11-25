<?php

namespace App\Database\Admin;

/** What a rename would do, and what stands in its way. */
final readonly class RenamePlan
{
    /**
     * @param  array<string, int>  $inventory
     * @param  list<string>  $blockers
     * @param  list<string>  $warnings
     * @param  list<RenameStep>  $steps
     * @param  list<array{kind: string, name: string, sql: string}>  $definitions
     */
    public function __construct(
        public array $inventory = [],
        public array $blockers = [],
        public array $warnings = [],
        public array $steps = [],
        public array $definitions = [],
    ) {}

    /** @return list<string> every statement of every step, in order */
    public function sql(): array
    {
        return array_merge([], ...array_map(fn (RenameStep $step) => $step->sql, $this->steps));
    }
}
