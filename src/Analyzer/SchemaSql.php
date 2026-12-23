<?php

namespace Laravel\Surveyor\Analyzer;

/**
 * Reads just enough SQL to know what it does to a table's columns. A question
 * mark outside of quotes stands for a part that only running the code would fill in.
 *
 * @phpstan-import-type Column from MigrationSchema
 */
class SchemaSql
{
    protected const NAME = '(?:[`"\[]?\w+[`"\]]?\.)*[`"\[]?\w+[`"\]]?';

    /**
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        return static::split($sql, ';');
    }

    /**
     * What an ALTER TABLE asks for, one change at a time.
     *
     * @return array{table: string, clauses: list<string>}|null
     */
    public static function alter(string $statement): ?array
    {
        if (! preg_match('/^alter\s+table\s+(?:if\s+exists\s+)?(?:only\s+)?('.self::NAME.')\s+(.+)$/is', $statement, $parts)) {
            return null;
        }

        return ['table' => static::name($parts[1]), 'clauses' => static::split($parts[2], ',')];
    }

    /**
     * @return array{name: string, columns: array<string, Column>, complete: bool}|null
     */
    public static function create(string $statement): ?array
    {
        if (! preg_match('/^create\s+(?:unlogged\s+)?table\s+(?:if\s+not\s+exists\s+)?('.self::NAME.')\s*\((.*)\)([^()]*(?:\([^()]*\)[^()]*)*)$/is', $statement, $parts)) {
            return null;
        }

        $columns = [];
        $complete = ! preg_match('/\b(inherits|as|like)\b/i', $parts[3]);

        foreach (static::split($parts[2], ',') as $definition) {
            if (preg_match('/^(primary\s+key|unique|key|index|constraint|fulltext|spatial|foreign\s+key|check|exclude|period)\b/i', $definition)) {
                continue;
            }

            if ($column = static::column($definition)) {
                $columns[$column['name']] = $column;
            } else {
                $complete = false;
            }
        }

        return ['name' => static::name($parts[1]), 'columns' => $columns, 'complete' => $complete];
    }

    /**
     * @return Column|null
     */
    public static function column(string $definition): ?array
    {
        $pattern = '/^([`"\[]?)(\w+)[`"\]]?\s+((?:"?\w+"?\.)?"?[a-z]\w*"?(?:\s+(?:varying|precision))?(?:\s*\([^()]*\))?(?:\s+with(?:out)?\s+time\s+zone)?(?:\s+unsigned)?(?:\[\])*)(?=\s|$)(.*)$/is';

        if (str_contains(static::withoutQuoted($definition), '?') || ! preg_match($pattern, $definition, $parts)) {
            return null;
        }

        $rest = static::withoutQuoted($parts[4]);

        return [
            'name' => $parts[2],
            'type' => static::type($parts[3]),
            'nullable' => ! preg_match('/\bnot\s+null\b|\bprimary\s+key\b/i', $rest),
        ];
    }

    public static function type(string $type): string
    {
        $type = strtolower(trim(str_replace('"', '', $type)));

        // An enum's values say nothing more, and a schema's name is not part of the type.
        return (string) preg_replace(['/^(enum|set)\s*\(.*$/s', '/^\w+\.(?=[a-z])/', '/\s+\(/'], ['$1', '', '('], $type);
    }

    public static function name(string $name): string
    {
        return trim((string) preg_replace('/^.*\./', '', $name), '`"[]');
    }

    /**
     * The SQL without what is in quotes or parentheses, neither of which says what a statement does.
     */
    public static function withoutQuoted(string $sql): string
    {
        $sql = (string) preg_replace(['/\'(?:[^\'\\\\]|\\\\.|\'\')*\'/s', '/"[^"]*"/s'], ["''", '""'], $sql);

        do {
            $sql = (string) preg_replace('/\([^()]*\)/s', ' ', $sql, -1, $replaced);
        } while ($replaced > 0);

        return $sql;
    }

    /**
     * Splits on a character that is not in quotes, in parentheses or in a function's body, and drops the comments.
     *
     * @return list<string>
     */
    protected static function split(string $sql, string $on): array
    {
        // MySQL runs what is in a versioned comment.
        $sql = (string) preg_replace('~/\*!\d*(.*?)\*/~s', '$1', $sql);

        preg_match_all('~
            \'(?:[^\'\\\\]|\\\\.|\'\')*\' | "[^"]*" | `[^`]*`
            | (?<body>\$\w*\$).*?\k<body>
            | (?<comment>--[^\n]*|/\*.*?\*/)
            | .
        ~sx', $sql, $tokens);

        $parts = [''];
        $depth = 0;

        foreach ($tokens[0] as $index => $token) {
            if ($tokens['comment'][$index] !== '') {
                $token = ' ';
            }

            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if ($token === $on && $depth <= 0) {
                $parts[] = '';
            } else {
                $parts[count($parts) - 1] .= $token;
            }
        }

        return array_values(array_filter(array_map(trim(...), $parts), fn (string $part) => $part !== ''));
    }
}
