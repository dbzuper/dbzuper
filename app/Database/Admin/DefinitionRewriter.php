<?php

namespace App\Database\Admin;

use App\Database\Sql\SqlLexer;
use App\Database\Sql\Token;

/**
 * Rewrites explicit `old_db.object` qualifiers inside view/trigger/routine/event bodies.
 *
 * An identifier (bare or backtick-quoted, exact case) equal to $old is rewritten only when it is
 * immediately followed by a `.` and an identifier naming one of $objects, and is not itself the
 * right-hand part of another qualifier. Whitespace around the dot is allowed (MySQL accepts it);
 * a comment between the parts breaks the match. Every other `old.x` shape (aliases, NEW/OLD,
 * column qualifiers, table-part of a three-part name) is reported as ambiguous and left alone.
 * Strings and comments are separate token types and are never touched. Output is byte-identical
 * to the input except for the replaced qualifier tokens.
 */
final class DefinitionRewriter
{
    /** @param list<string> $objects */
    public static function rewrite(string $sql, string $old, string $new, array $objects, string $dialect): RewriteResult
    {
        $tokens = SqlLexer::tokenize($sql, $dialect);
        $count = count($tokens);
        $replacement = '`'.str_replace('`', '``', $new).'`';
        $names = array_flip($objects);
        $edits = [];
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
                    return [$tokens[$j], $skipped];
                }
                $skipped = true;
            }

            return [null, $skipped];
        };

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (! self::isOld($t, $old)) {
                continue;
            }
            [$dot, $skipA] = $sig($i + 1);
            if ($dot === null || $dot->type !== 'punct' || $dot->value !== '.') {
                $usedAsName = true;

                continue;
            }
            $dotIndex = array_search($dot, $tokens, true);
            [$next, $skipB] = $sig($dotIndex + 1);
            if ($next === null) {
                continue;
            }
            $snippet = $t->value.'.'.$next->value;
            $precededByDot = $i > 0 && $tokens[$i - 1]->type === 'punct' && $tokens[$i - 1]->value === '.';
            $isName = in_array($next->type, ['word', 'quoted'], true) && isset($names[$next->identifier()]);

            if ($precededByDot || ! $isName || $skipA || $skipB) {
                $flag($snippet);

                continue;
            }
            $edits[] = [$t->start, $t->end, $snippet];
        }

        // `old` used as a bare name (alias, table, column) could make any `old.x` an alias reference.
        if ($usedAsName) {
            foreach ($edits as [, , $snippet]) {
                $flag($snippet);
            }
            $flag($old.' (used as a name)');

            return new RewriteResult($sql, false, $ambiguous);
        }

        $out = '';
        $pos = 0;
        foreach ($edits as [$start, $end]) {
            $out .= substr($sql, $pos, $start - $pos).$replacement;
            $pos = $end;
        }

        return new RewriteResult($out.substr($sql, $pos), $edits !== [], $ambiguous);
    }

    private static function isOld(Token $t, string $old): bool
    {
        return ($t->type === 'word' || $t->type === 'quoted') && $t->identifier() === $old;
    }
}
