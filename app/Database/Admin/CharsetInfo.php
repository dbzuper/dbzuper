<?php

namespace App\Database\Admin;

/** A character set a MySQL-family server offers, with its default collation and every collation it supports. */
final readonly class CharsetInfo
{
    /** @param  list<string>  $collations */
    public function __construct(
        public string $name,
        public string $defaultCollation,
        public array $collations,
    ) {}
}
