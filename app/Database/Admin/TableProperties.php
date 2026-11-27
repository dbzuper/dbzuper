<?php

namespace App\Database\Admin;

/**
 * A table's editable properties as the engine reports them. Null fields don't apply to the engine; `editable` lists
 * the keys of TableAdmin::propertiesSql()'s $changes the engine accepts for this table.
 */
final readonly class TableProperties
{
    /** @param list<string> $editable */
    public function __construct(
        public ?string $engine,
        public ?string $charset,
        public ?string $collation,
        public ?int $autoIncrement,
        public ?string $autoIncrementColumn,
        public ?string $comment,
        public array $editable,
    ) {}

    /** @return array{engine: ?string, charset: ?string, collation: ?string, auto_increment: ?int, auto_increment_column: ?string, comment: ?string, editable: list<string>} */
    public function toArray(): array
    {
        return [
            'engine' => $this->engine,
            'charset' => $this->charset,
            'collation' => $this->collation,
            'auto_increment' => $this->autoIncrement,
            'auto_increment_column' => $this->autoIncrementColumn,
            'comment' => $this->comment,
            'editable' => $this->editable,
        ];
    }
}
