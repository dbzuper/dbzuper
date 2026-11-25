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
        $out = '';
        $pos = 0;
        $changed = false;
        $ambiguous = [];

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (! self::isOld($t, $old)) {
                continue;
            }
            $dot = $tokens[$i + 1] ?? null;
            $next = $tokens[$i + 2] ?? null;
            if ($dot === null || $dot->type !== 'punct' || $dot->value !== '.' || $next === null) {
                continue;
            }
            $snippet = $t->value.'.'.$next->value;
            $precededByDot = $i > 0 && $tokens[$i - 1]->type === 'punct' && $tokens[$i - 1]->value === '.';
            $isName = in_array($next->type, ['word', 'quoted'], true) && isset($names[$next->identifier()]);

            if ($precededByDot || ! $isName) {
                if (! in_array($snippet, $ambiguous, true)) {
                    $ambiguous[] = $snippet;
                }

                continue;
            }

            $out .= substr($sql, $pos, $t->start - $pos).$replacement;
            $pos = $t->end;
            $changed = true;
        }

        return new RewriteResult($out.substr($sql, $pos), $changed, $ambiguous);
    }

    private static function isOld(Token $t, string $old): bool
    {
        return ($t->type === 'word' || $t->type === 'quoted') && $t->identifier() === $old;
    }
}
