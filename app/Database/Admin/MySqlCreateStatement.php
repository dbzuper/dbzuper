<?php

namespace App\Database\Admin;

use App\Database\Sql\SqlLexer;
use App\Database\Sql\Token;
use RuntimeException;

/**
 * A SHOW CREATE VIEW/TRIGGER/PROCEDURE/FUNCTION/EVENT statement split around its object name (and, for a trigger,
 * its table), so it can be recreated in any database by qualifying those names. Everything else — DEFINER,
 * SQL SECURITY, ALGORITHM, status, schedule — is kept byte for byte.
 */
final readonly class MySqlCreateStatement
{
    private function __construct(
        public string $head,
        public string $name,
        public string $middle,
        public ?string $table,
        public string $body,
    ) {}

    /** @param 'VIEW'|'TRIGGER'|'PROCEDURE'|'FUNCTION'|'EVENT' $keyword */
    public static function parse(string $create, string $keyword): self
    {
        $tokens = array_values(array_filter(
            SqlLexer::tokenize($create, 'mysql'),
            fn (Token $t) => $t->type !== 'comment',
        ));
        $count = count($tokens);

        $at = null;
        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]->type === 'word' && $tokens[$i]->upper() === $keyword) {
                $at = $i + 1;
                break;
            }
        }
        if ($at === null) {
            throw new RuntimeException("Unrecognised CREATE {$keyword} statement");
        }
        // MariaDB keeps a trigger's statement as written, which may say IF NOT EXISTS.
        if (array_map(fn (Token $t) => $t->upper(), array_slice($tokens, $at, 3)) === ['IF', 'NOT', 'EXISTS']) {
            $at += 3;
        }

        [$name, $nameStart, $nameEnd, $after] = self::name($tokens, $at, $keyword);
        if ($keyword !== 'TRIGGER') {
            return new self(substr($create, 0, $nameStart), $name, '', null, substr($create, $nameEnd));
        }

        for ($i = $after; $i < $count; $i++) {
            if ($tokens[$i]->type === 'word' && $tokens[$i]->upper() === 'ON') {
                [$table, $tableStart, $tableEnd] = self::name($tokens, $i + 1, $keyword);

                return new self(
                    substr($create, 0, $nameStart), $name, substr($create, $nameEnd, $tableStart - $nameEnd),
                    $table, substr($create, $tableEnd),
                );
            }
        }

        throw new RuntimeException('Unrecognised CREATE TRIGGER statement: no ON clause');
    }

    /** The statement with its name (and trigger table) in $database and $body in place of the original body. */
    public function in(string $database, ?string $body = null): string
    {
        $sql = $this->head.self::qualified($database, $this->name).$this->middle;
        if ($this->table !== null) {
            $sql .= self::qualified($database, $this->table);
        }

        return $sql.($body ?? $this->body);
    }

    private static function qualified(string $database, string $name): string
    {
        return self::quote($database).'.'.self::quote($name);
    }

    private static function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /**
     * An identifier, optionally schema-qualified, starting at token $at.
     *
     * @param  list<Token>  $tokens
     * @return array{string, int, int, int} name, start offset, end offset, next token index
     */
    private static function name(array $tokens, int $at, string $keyword): array
    {
        $isName = fn (?Token $t) => $t !== null && in_array($t->type, ['word', 'quoted'], true);
        $first = $tokens[$at] ?? null;
        if (! $isName($first)) {
            throw new RuntimeException("Unrecognised CREATE {$keyword} statement: no name");
        }
        $dot = $tokens[$at + 1] ?? null;
        $second = $tokens[$at + 2] ?? null;
        if ($dot !== null && $dot->type === 'punct' && $dot->value === '.' && $isName($second)) {
            return [$second->identifier(), $first->start, $second->end, $at + 3];
        }

        return [$first->identifier(), $first->start, $first->end, $at + 1];
    }
}
