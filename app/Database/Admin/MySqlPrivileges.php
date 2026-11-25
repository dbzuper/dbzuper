<?php

namespace App\Database\Admin;

use Illuminate\Database\Connection;
use Throwable;

/**
 * Which privileges the connected MySQL/MariaDB login lacks for moving a database's objects to another name.
 *
 * Read from SHOW GRANTS (with the active roles), so global, database-level (including wildcard patterns) and
 * dynamic privileges count, as do MySQL partial revokes. Table- and routine-level grants are ignored: the move
 * needs database-level rights. When the grants can't be read the rename is blocked: a privilege found missing
 * halfway through would leave objects that can't be recreated.
 */
final class MySqlPrivileges
{
    /** What each object kind needs on both databases (the move creates in the new one, its undo in the old). */
    private const FOR_KIND = [
        'tables' => ['ALTER', 'INSERT'],
        'views' => ['CREATE VIEW', 'SHOW VIEW'],
        'triggers' => ['TRIGGER'],
        'procedures' => ['CREATE ROUTINE', 'ALTER ROUTINE'],
        'functions' => ['CREATE ROUTINE', 'ALTER ROUTINE'],
        'events' => ['EVENT'],
    ];

    public const UNREADABLE = "Couldn't read this login's privileges, so the rename can't check it's safe.";

    private const KIND_LABEL = [
        'tables' => 'table', 'views' => 'view', 'triggers' => 'trigger',
        'procedures' => 'procedure', 'functions' => 'function', 'events' => 'event',
    ];

    /**
     * @param  array<string, list<string>>  $inventory  object names in $old by kind (tables, views, triggers, …)
     * @param  list<array{object: string, definer: string}>  $definers  objects whose DEFINER is not the login, e.g.
     *                                                                  ['object' => 'trigger t', 'definer' => 'u@%']
     * @return list<string> one message per missing privilege, naming what needs it
     */
    public static function missing(Connection $db, string $old, string $new, array $inventory, array $definers): array
    {
        try {
            $grants = self::grants($db);
        } catch (Throwable) {
            return [self::UNREADABLE];
        }
        $mariadb = str_contains((string) $db->selectOne('SELECT VERSION() AS v')->v, 'MariaDB');
        $folds = (int) $db->selectOne('SELECT @@lower_case_table_names AS l')->l !== 0;

        // privilege => [databases it is missing on, objects that need it]
        $needs = [];
        foreach (['CREATE', 'DROP'] as $privilege) {
            $needs[$privilege] = [];
        }
        foreach (self::FOR_KIND as $kind => $privileges) {
            foreach ($privileges as $privilege) {
                foreach ($inventory[$kind] ?? [] as $name) {
                    $needs[$privilege][] = self::KIND_LABEL[$kind].' '.$name;
                }
            }
        }

        $messages = [];
        foreach ($needs as $privilege => $objects) {
            if ($objects === [] && ! in_array($privilege, ['CREATE', 'DROP'], true)) {
                continue;
            }
            $lacking = array_values(array_filter([$old, $new], fn (string $database) => ! self::has($grants, $privilege, $database, $folds)));
            if ($lacking === []) {
                continue;
            }
            $message = "The connected user lacks the {$privilege} privilege on ".implode(' and ', $lacking);
            $messages[] = $objects === [] ? $message : $message.', needed for '.implode(', ', $objects);
        }

        $messages = array_merge($messages, self::visibility($grants, $old, $folds, $mariadb));
        $messages = array_merge($messages, self::binaryLog($db, $grants, $inventory));

        if ($definers !== []) {
            $messages = array_merge($messages, self::definers($db, $grants, $definers, $mariadb));
        }

        return $messages;
    }

    /**
     * information_schema hides routines and events the login has no rights on, and the final DROP DATABASE would
     * delete them unseen. So the login must be able to see all of them, whatever the inventory shows.
     *
     * @param  array{global: array<string, true>, schemas: list<array{pattern: string, privileges: array<string, true>}>, revoked: list<array{schema: string, privileges: array<string, true>}>}  $grants
     * @return list<string>
     */
    private static function visibility(array $grants, string $old, bool $folds, bool $mariadb): array
    {
        $needed = [];
        if (! self::has($grants, 'EVENT', $old, $folds)) {
            $needed[] = 'EVENT';
        }
        $routineReaders = $mariadb
            ? ['CREATE ROUTINE', 'ALTER ROUTINE', 'SHOW CREATE ROUTINE']
            : ['CREATE ROUTINE', 'ALTER ROUTINE'];
        $seesRoutines = array_any($routineReaders, fn (string $privilege) => self::has($grants, $privilege, $old, $folds))
            || self::hasGlobal($grants, 'SELECT')
            || (! $mariadb && self::hasGlobal($grants, 'SHOW_ROUTINE'));
        if (! $seesRoutines) {
            $needed[] = $mariadb ? 'CREATE ROUTINE or ALTER ROUTINE (or SHOW CREATE ROUTINE)' : 'CREATE ROUTINE or ALTER ROUTINE (or SHOW_ROUTINE)';
        }

        return $needed === [] ? [] : ["Can't check that `{$old}` has no hidden procedures or events: this login needs ".implode(' and ', $needed).' on it.'];
    }

    /**
     * With binary logging on, creating a trigger or function needs SUPER unless log_bin_trust_function_creators is
     * set. Without it the move would drop them from the old database and fail to create them anywhere.
     *
     * @param  array{global: array<string, true>, schemas: list<array{pattern: string, privileges: array<string, true>}>, revoked: list<array{schema: string, privileges: array<string, true>}>}  $grants
     * @param  array<string, list<string>>  $inventory
     * @return list<string>
     */
    private static function binaryLog(Connection $db, array $grants, array $inventory): array
    {
        $objects = [
            ...array_map(fn (string $name) => "trigger {$name}", $inventory['triggers'] ?? []),
            ...array_map(fn (string $name) => "function {$name}", $inventory['functions'] ?? []),
        ];
        if ($objects === [] || self::hasGlobal($grants, 'SUPER')) {
            return [];
        }
        $row = $db->selectOne('SELECT @@log_bin AS b, @@log_bin_trust_function_creators AS t');
        if ((int) $row->b === 0 || (int) $row->t !== 0) {
            return [];
        }

        return ['Binary logging is on, so triggers and functions can only be recreated with the SUPER privilege (or with log_bin_trust_function_creators set), which the connected user lacks: '
            .implode(', ', $objects)];
    }

    /**
     * Setting another account as DEFINER needs SET_ANY_DEFINER/SET_USER_ID/SUPER (MySQL) or SET USER (MariaDB;
     * SUPER doesn't cover it there). On MySQL a definer that holds SYSTEM_USER also needs SYSTEM_USER, and one
     * that no longer exists needs ALLOW_NONEXISTENT_DEFINER (or SUPER); those two are checked only when the
     * grant tables are readable. MariaDB accepts a missing definer with a note.
     *
     * @param  array{global: array<string, true>, schemas: list<array{pattern: string, privileges: array<string, true>}>, revoked: list<array{schema: string, privileges: array<string, true>}>}  $grants
     * @param  list<array{object: string, definer: string}>  $definers
     * @return list<string>
     */
    private static function definers(Connection $db, array $grants, array $definers, bool $mariadb): array
    {
        $label = fn (array $d) => "{$d['object']} (definer {$d['definer']})";
        $accepted = $mariadb ? ['SET USER'] : ['SET_ANY_DEFINER', 'SET_USER_ID', 'SUPER'];
        if (! array_any($accepted, fn (string $privilege) => self::hasGlobal($grants, $privilege))) {
            $privilege = $mariadb ? 'SET USER' : 'SET_ANY_DEFINER (or SET_USER_ID)';

            return ["Objects defined by other users can only be recreated with the {$privilege} privilege, which the connected user lacks: "
                .implode(', ', array_map($label, $definers))];
        }
        if ($mariadb) {
            return [];
        }

        $missingDefiner = [];
        $systemUser = [];
        try {
            foreach ($definers as $d) {
                $at = strrpos($d['definer'], '@');
                if ($at === false) {
                    continue;
                }
                $account = [substr($d['definer'], 0, $at), substr($d['definer'], $at + 1)];
                if ($db->selectOne('SELECT 1 AS x FROM mysql.user WHERE User = ? AND Host = ?', $account) === null) {
                    $missingDefiner[] = $label($d);
                } elseif ($db->selectOne("SELECT 1 AS x FROM mysql.global_grants WHERE USER = ? AND HOST = ? AND PRIV = 'SYSTEM_USER'", $account) !== null) {
                    $systemUser[] = $label($d);
                }
            }
        } catch (Throwable) {
            return [];
        }

        $messages = [];
        if ($missingDefiner !== [] && ! self::hasGlobal($grants, 'ALLOW_NONEXISTENT_DEFINER') && ! self::hasGlobal($grants, 'SUPER')) {
            $messages[] = 'Objects whose definer account no longer exists can only be recreated with the ALLOW_NONEXISTENT_DEFINER privilege, which the connected user lacks: '
                .implode(', ', $missingDefiner);
        }
        if ($systemUser !== [] && ! self::hasGlobal($grants, 'SYSTEM_USER')) {
            $messages[] = 'Objects defined by accounts with SYSTEM_USER can only be recreated with the SYSTEM_USER privilege, which the connected user lacks: '
                .implode(', ', $systemUser);
        }

        return $messages;
    }

    /**
     * @return array{global: array<string, true>, schemas: list<array{pattern: string, privileges: array<string, true>}>, revoked: list<array{schema: string, privileges: array<string, true>}>}
     */
    private static function grants(Connection $db): array
    {
        $lines = [];
        $mariadb = str_contains((string) $db->selectOne('SELECT VERSION() AS v')->v, 'MariaDB');
        $role = (string) ($db->selectOne('SELECT CURRENT_ROLE() AS r')->r ?? '');

        if ($mariadb) {
            $lines = self::lines($db, 'SHOW GRANTS');
            if ($role !== '' && $role !== 'NONE') {
                $lines = array_merge($lines, self::lines($db, 'SHOW GRANTS FOR '.self::quote($role)));
            }
        } else {
            $lines = self::lines($db, $role !== '' && $role !== 'NONE'
                ? 'SHOW GRANTS FOR CURRENT_USER() USING '.$role
                : 'SHOW GRANTS');
        }

        $grants = ['global' => [], 'schemas' => [], 'revoked' => []];
        foreach ($lines as $line) {
            if (! preg_match('/^(GRANT|REVOKE)\s+(.+?)\s+ON\s+(\*|`(?:[^`]|``)*`)\.\*\s+(?:TO|FROM)\s/s', $line, $m)) {
                continue;
            }
            $privileges = [];
            foreach (explode(',', $m[2]) as $privilege) {
                $privilege = strtoupper(trim($privilege));
                $privileges[$privilege === 'ALL' ? 'ALL PRIVILEGES' : $privilege] = true;
            }
            if ($m[3] === '*') {
                if ($m[1] === 'GRANT') {
                    $grants['global'] += $privileges;
                }

                continue;
            }
            $schema = str_replace('``', '`', substr($m[3], 1, -1));
            if ($m[1] === 'GRANT') {
                $grants['schemas'][] = ['pattern' => $schema, 'privileges' => $privileges];
            } else {
                $grants['revoked'][] = ['schema' => $schema, 'privileges' => $privileges];
            }
        }

        return $grants;
    }

    /** @return list<string> */
    private static function lines(Connection $db, string $sql): array
    {
        return array_values(array_map(fn ($row) => (string) array_values((array) $row)[0], $db->select($sql)));
    }

    /** @param array{global: array<string, true>, schemas: list<array{pattern: string, privileges: array<string, true>}>, revoked: list<array{schema: string, privileges: array<string, true>}>} $grants */
    private static function has(array $grants, string $privilege, string $database, bool $folds): bool
    {
        if (self::grantsPrivilege($grants['global'], $privilege)) {
            foreach ($grants['revoked'] as $revoke) {
                if (self::sameName($revoke['schema'], $database, $folds) && self::grantsPrivilege($revoke['privileges'], $privilege)) {
                    return false;
                }
            }

            return true;
        }
        foreach ($grants['schemas'] as $grant) {
            if (self::grantsPrivilege($grant['privileges'], $privilege) && self::matches($grant['pattern'], $database, $folds)) {
                return true;
            }
        }

        return false;
    }

    /** @param array{global: array<string, true>, schemas: list<array{pattern: string, privileges: array<string, true>}>, revoked: list<array{schema: string, privileges: array<string, true>}>} $grants */
    private static function hasGlobal(array $grants, string $privilege): bool
    {
        // ALL PRIVILEGES covers static privileges (SUPER, MariaDB's SET USER), not MySQL's dynamic ones.
        return isset($grants['global'][$privilege])
            || (isset($grants['global']['ALL PRIVILEGES']) && in_array($privilege, ['SUPER', 'SET USER', 'SELECT'], true));
    }

    /** @param array<string, true> $privileges */
    private static function grantsPrivilege(array $privileges, string $privilege): bool
    {
        return isset($privileges[$privilege]) || isset($privileges['ALL PRIVILEGES']);
    }

    /** A database-level grant's name pattern: `%` and `_` are wildcards unless escaped with a backslash. */
    private static function matches(string $pattern, string $database, bool $folds): bool
    {
        $regex = '';
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $c = $pattern[$i];
            if ($c === '\\' && $i + 1 < $length) {
                $regex .= preg_quote($pattern[++$i], '/');
            } elseif ($c === '%') {
                $regex .= '.*';
            } elseif ($c === '_') {
                $regex .= '.';
            } else {
                $regex .= preg_quote($c, '/');
            }
        }

        return preg_match('/^'.$regex.'$/s'.($folds ? 'i' : ''), $database) === 1;
    }

    private static function sameName(string $a, string $b, bool $folds): bool
    {
        return $folds ? mb_strtolower($a) === mb_strtolower($b) : $a === $b;
    }

    private static function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
