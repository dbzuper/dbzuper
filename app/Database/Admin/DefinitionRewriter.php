<?php

namespace App\Database\Admin;

use App\Database\Sql\SqlLexer;
use App\Database\Sql\Token;

/**
 * Rewrites explicit `old_db.object` qualifiers inside view/trigger/routine/event bodies.
 *
 * An identifier (bare or backtick-quoted, exact case) equal to $old is a candidate only when it is immediately
 * followed by a `.` and an identifier naming one of $objects, and is not itself preceded by a `.` (then it is the
 * table or column part of someone else's qualified name, which is neither rewritten nor ambiguous). Whitespace
 * around the dot is allowed (MySQL accepts it); a comment between the parts breaks the match.
 *
 * A candidate is always a database qualifier when it is the first of three parts (`old.t.col`), is called
 * (`old.f(`), or starts a table reference: after a keyword that takes a table (FROM, JOIN, INTO, ...), or after a
 * comma in a FROM/JOIN/UPDATE/DELETE table list. FROM inside parentheses counts only when that level has its own
 * SELECT or DELETE (a subquery), so `EXTRACT(YEAR FROM x)` and `TRIM(... FROM x)` are not tables. A two-part `old.x` anywhere else is
 * also how a table or alias named `old` is qualified, so it is rewritten only when the definition never declares
 * such a name: a bare `old` (not part of a qualified name), or a table reference ending in `.old`. Otherwise it is
 * left alone and reported. Every other `old.x` shape (NEW/OLD, non-object names, `old.*`) is reported as ambiguous.
 * Strings and comments are separate token types and are never touched. Output is byte-identical to the input
 * except for the replaced qualifier tokens.
 */
final class DefinitionRewriter
{
    /** Keywords after which a name is a table (or routine) reference, never a column. */
    private const TABLE_KEYWORDS = ['FROM', 'JOIN', 'STRAIGHT_JOIN', 'INTO', 'UPDATE', 'TABLE', 'INSERT', 'REPLACE', 'CALL'];

    /** Keywords that start a comma-separated table list. */
    private const LIST_KEYWORDS = ['FROM', 'JOIN', 'STRAIGHT_JOIN', 'UPDATE', 'DELETE'];

    /** Keywords that end a table list (ON and USING don't: `a JOIN b ON ..., c` continues it). */
    private const LIST_ENDERS = ['WHERE', 'SET', 'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'WINDOW', 'UNION', 'EXCEPT', 'INTERSECT',
        'VALUES', 'VALUE', 'FOR', 'LOCK', 'INTO', 'SELECT', 'RETURNING'];

    /** @param list<string> $objects */
    public static function rewrite(string $sql, string $old, string $new, array $objects, string $dialect): RewriteResult
    {
        $tokens = SqlLexer::tokenize($sql, $dialect);
        $count = count($tokens);
        $replacement = '`'.str_replace('`', '``', $new).'`';
        $names = array_flip($objects);
        $edits = [];
        $loose = [];
        $ambiguous = [];
        $usedAsName = false;
        $flag = static function (string $snippet) use (&$ambiguous): void {
            if (! in_array($snippet, $ambiguous, true)) {
                $ambiguous[] = $snippet;
            }
        };
        // Comments are skipped when looking for the dot and the name, but then the match is only reported.
        $sig = static function (int $from) use ($tokens, $count): array {
            $skipped = false;
            for ($j = $from; $j < $count; $j++) {
                if ($tokens[$j]->type !== 'comment') {
                    return [$j, $skipped];
                }
                $skipped = true;
            }

            return [null, $skipped];
        };
        $before = static function (int $from) use ($tokens): ?int {
            for ($j = $from - 1; $j >= 0; $j--) {
                if ($tokens[$j]->type !== 'comment') {
                    return $j;
                }
            }

            return null;
        };
        $isDot = static fn (?int $j) => $j !== null && $tokens[$j]->type === 'punct' && $tokens[$j]->value === '.';
        $startsTable = self::tableStarts($tokens);
        $isTableKeyword = static fn (?int $j) => $j !== null && isset($startsTable[$j]);

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (! self::isOld($t, $old)) {
                continue;
            }
            $prev = $before($i);
            [$dotIndex, $skipA] = $sig($i + 1);

            if ($isDot($prev)) {
                // The table or column part of a qualified name. A table reference `x.old` puts a table named old
                // in scope, which a two-part `old.y` could then mean.
                if (! $isDot($dotIndex) && $isTableKeyword($before($before($prev) ?? 0))) {
                    $usedAsName = true;
                }

                continue;
            }
            if (! $isDot($dotIndex)) {
                $usedAsName = true;

                continue;
            }
            [$nextIndex, $skipB] = $sig($dotIndex + 1);
            if ($nextIndex === null) {
                continue;
            }
            $next = $tokens[$nextIndex];
            $snippet = $t->value.'.'.$next->value;
            $isName = in_array($next->type, ['word', 'quoted'], true) && isset($names[$next->identifier()]);

            if (! $isName || $skipA || $skipB) {
                $flag($snippet);

                continue;
            }

            [$afterIndex] = $sig($nextIndex + 1);
            $after = $afterIndex === null ? null : $tokens[$afterIndex];
            $certain = $isDot($afterIndex)
                || ($after !== null && $after->type === 'punct' && $after->value === '(')
                || $isTableKeyword($prev);
            if ($certain) {
                $edits[] = [$t->start, $t->end];
            } else {
                $loose[] = [$t->start, $t->end, $snippet];
            }
        }

        // `old` declared as a name (alias, table) could make a two-part `old.x` a reference to it.
        if ($usedAsName && ($loose !== [] || $ambiguous !== [])) {
            foreach ($loose as [, , $snippet]) {
                $flag($snippet);
            }
            $flag($old.' (used as a name)');
        } else {
            $edits = [...$edits, ...array_map(fn (array $e) => [$e[0], $e[1]], $loose)];
        }
        usort($edits, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $out = '';
        $pos = 0;
        foreach ($edits as [$start, $end]) {
            $out .= substr($sql, $pos, $start - $pos).$replacement;
            $pos = $end;
        }

        return new RewriteResult($out.substr($sql, $pos), $edits !== [], $ambiguous);
    }

    /**
     * Indexes of the tokens after which a table reference starts: a table keyword in a table context, or a comma
     * inside a table list. Each parenthesis level keeps its own state.
     *
     * @param  list<Token>  $tokens
     * @return array<int, true>
     */
    private static function tableStarts(array $tokens): array
    {
        $starts = [];
        $fresh = ['query' => false, 'list' => false];
        $stack = [$fresh];
        foreach ($tokens as $j => $t) {
            $top = count($stack) - 1;
            if ($t->type === 'punct') {
                match ($t->value) {
                    '(' => $stack[] = $fresh,
                    ')' => $top > 0 ? array_pop($stack) : null,
                    ';' => $stack = [$fresh],
                    ',' => $stack[$top]['list'] ? $starts[$j] = true : null,
                    default => null,
                };

                continue;
            }
            if ($t->type !== 'word') {
                continue;
            }
            $word = $t->upper();
            if (in_array($word, self::LIST_ENDERS, true)) {
                $stack[$top]['list'] = false;
            }
            if ($word === 'SELECT' || $word === 'DELETE') {
                $stack[$top]['query'] = true;
            }
            // Inside parentheses, FROM belongs to a function (EXTRACT, TRIM, SUBSTRING) unless this level is a query.
            if ($word === 'FROM' && $top > 0 && ! $stack[$top]['query']) {
                continue;
            }
            if (in_array($word, self::TABLE_KEYWORDS, true)) {
                $starts[$j] = true;
            }
            if (in_array($word, self::LIST_KEYWORDS, true)) {
                $stack[$top]['list'] = true;
            }
        }

        return $starts;
    }

    private static function isOld(Token $t, string $old): bool
    {
        return ($t->type === 'word' || $t->type === 'quoted') && $t->identifier() === $old;
    }
}
