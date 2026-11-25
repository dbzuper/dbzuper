<?php

namespace App\Database\Admin;

/** Outcome of rewriting database qualifiers in an object definition. */
final readonly class RewriteResult
{
    /** @param list<string> $ambiguous Short snippets of `old.`-shaped text that were left untouched. */
    public function __construct(
        public string $sql,
        public bool $changed,
        public array $ambiguous = [],
    ) {}
}
