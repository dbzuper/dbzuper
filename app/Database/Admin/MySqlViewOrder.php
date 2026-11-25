<?php

namespace App\Database\Admin;

/** Orders MySQL/MariaDB views so each comes after the views it selects from. */
final class MySqlViewOrder
{
    /**
     * SHOW CREATE VIEW names every table and view it reads as `name`, so a view depends on each other view whose
     * quoted name appears in its text. A false match (a column alias spelled like a view) only reorders; a cycle
     * (impossible for real views) falls back to the given order.
     *
     * @param  list<string>  $names  view names
     * @param  list<string>  $creates  each view's SHOW CREATE VIEW text, same index as $names
     * @return list<int> indexes into $names, dependencies first
     */
    public static function order(array $names, array $creates): array
    {
        $ordered = [];
        $state = [];
        $visit = function (int $i) use (&$visit, &$ordered, &$state, $names, $creates): void {
            if (isset($state[$i])) {
                return;
            }
            $state[$i] = true;
            foreach ($names as $j => $other) {
                if ($j !== $i && $other !== $names[$i] && str_contains($creates[$i], self::quote($other))) {
                    $visit($j);
                }
            }
            $ordered[] = $i;
        };
        foreach (array_keys($names) as $i) {
            $visit($i);
        }

        return $ordered;
    }

    private static function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
