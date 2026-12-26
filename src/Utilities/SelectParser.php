<?php

namespace Yajra\DataTables\Utilities;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/** @internal */
final class SelectParser
{
    private const IDENTIFIER = '"(?:""|[^"]++)*+"|`(?:``|[^`]++)*+`|\[(?:\]\]|[^\]]++)*+\]';

    private const QUOTED = "'(?:''|[^']++)*+'|".self::IDENTIFIER;

    private const ESCAPED_STRING = <<<'REGEX'
        '(?:''|\\[\s\S]|[^'\\]++)*+'
        REGEX;

    private array $selection = [];

    private array $parsed;

    private array $ansiQuotes = [];

    public function __construct(private readonly Connection $connection) {}

    public function tableAlias(string|Expression $table): ?string
    {
        if (is_string($table)) {
            return preg_split('/\s+as\s+/i', $table, 2)[1] ?? $table;
        }

        // Raw tables and subqueries already include the prefix and identifier quoting.
        $sql = (string) $table->getValue($this->connection->getQueryGrammar());
        if (! preg_match('/(?:^|[\s.])([\w$]+|'.self::IDENTIFIER.')$/u', trim($sql), $matches)) {
            return null;
        }

        return Str::chopStart($this->unquote($matches[1]), $this->connection->getTablePrefix());
    }

    /**
     * Keep the SQL spelling for qualification and every source behind each alias for filtering.
     *
     * @return array{
     *     wildcards: list<string>, columns: array<string, string>, sources: array<string, list<string>>,
     *     expressions: list<string|Expression>, distinct: bool, distinctOn: bool
     * }
     */
    public function parse(array $selects, bool $read): array
    {
        // Search and ordering consult the same select list for each requested column.
        if ($this->selection === [$selects, $read]) {
            return $this->parsed;
        }

        $wildcards = [];
        $columns = [];
        $sources = [];
        $expressions = [];
        $first = $selects[0] ?? null;
        $distinct = $first instanceof Expression && preg_match(
            '~^(?:\s++|'.$this->comments($this->connection->getDriverName()).')*+distinct\b(\s++on\b)?~i',
            (string) $first->getValue($this->connection->getQueryGrammar()),
            $matches
        );
        $distinctOn = isset($matches[1]);

        foreach ($this->items($selects, $read) as [$column, $quoted]) {
            [$source, $alias, $name] = $this->splitAlias($column, $quoted);
            if ($alias === null) {
                $column = $this->normalizeColumn($column);
                if ($column === '*' || str_ends_with($column, '.*')) {
                    $wildcards[] = Str::beforeLast($column, '.*');

                    continue;
                } elseif (preg_match('/^[\w.]+$/u', $column)) {
                    $columns[Str::afterLast($column, '.')] = $column;
                }
            } else {
                $columns[$alias] = (string) $name;
                $columns[(string) $name] = (string) $name;
                foreach ($this->sources($source, $quoted) as $root) {
                    $sources[Str::lower($alias)][] = Str::lower($root);
                }
            }

            $expressions[] = $this->selectExpression($source, $quoted);
        }

        $this->selection = [$selects, $read];
        $this->parsed = compact('wildcards', 'columns', 'sources', 'expressions', 'distinct', 'distinctOn');

        return $this->parsed;
    }

    /** @return list<string> */
    public function groupColumns(array $groups, bool $read): array
    {
        $columns = [];
        foreach ($this->items($groups, $read) as [$column]) {
            $columns[] = $this->normalizeColumn($column);
        }

        return $columns;
    }

    private function normalizeColumn(string $column): string
    {
        $column = str_replace(['`', '"', '[', ']'], '', $column);

        return implode('.', array_map(trim(...), explode('.', $column)));
    }

    /** Keep raw functions, literals and placeholders intact when the grammar wraps the partition. */
    private function selectExpression(string $source, ?string $quoted): string|Expression
    {
        return $quoted === null ? $source : $this->connection->raw($source);
    }

    /** @return array{string, string, string}|array{string, null, null} */
    private function splitAlias(string $column, ?string $quoted): array
    {
        $pattern = $quoted === null ? '/\s+(as)\s+(.+)$/is' : '/(?<![.\s])\s++(?:(as)\s++)?(\w+|'.$quoted.')$/iu';
        if (! preg_match($pattern, $column, $match)) {
            return [$column, null, null];
        }

        [$suffix, $as, $name] = $match;
        $source = Str::beforeLast($column, $suffix);
        if ($as === '' && ! $this->isImplicitAlias($source, $name)) {
            return [$column, null, null];
        }

        // Laravel wraps string selectors itself, preserving any literal delimiters.
        $alias = $this->unquote($name);

        return [$source, $alias, $quoted === null ? $name : $alias];
    }

    private function isImplicitAlias(string $source, string $name): bool
    {
        // END may itself be an alias unless it closes a CASE expression.
        if (strcasecmp($name, 'end') === 0 && preg_match('/\bcase\b/i', $source)) {
            return false;
        }

        // A trailing operand belongs to the expression.
        return ! is_numeric($name)
            && preg_match('/[\w$)\]\'"?`]$/u', $source)
            && ! preg_match('/(?:^|\s)(?:is|not|and|or|between|i?like|collate|div|mod)$/i', $source);
    }

    /**
     * Each item carries its raw SQL quoting pattern, or null for a builder selector.
     *
     * @return iterable<array{string, ?string}>
     */
    private function items(array $selects, bool $read): iterable
    {
        foreach ($selects as $select) {
            // A builder selector is one column even if its name or JSON key contains commas.
            if (! $select instanceof Expression) {
                yield [trim((string) $select), null];

                continue;
            }

            $sql = (string) $select->getValue($this->connection->getQueryGrammar());
            $quoted = $this->quotedTokens($sql, $read);
            foreach ($this->splitRawColumns($sql, $quoted) as $column) {
                yield [trim((string) $column), $quoted];
            }
        }
    }

    /** @return list<string> */
    private function sources(string $source, ?string $quoted): array
    {
        while ($quoted !== null && str_starts_with($source, '(') && str_ends_with($source, ')')) {
            $source = trim(substr($source, 1, -1));
        }

        // Split qualification dots and JSON arrows only outside quoted identifiers.
        $skip = '(?:'.($quoted ?? self::QUOTED).')(*SKIP)(*F)|';
        $path = preg_split('/'.$skip.'->>?/', $source) ?: [$source];
        $root = array_shift($path);
        $parts = preg_split('/'.$skip.'\./', $root) ?: [$root];
        $normalized = implode('.', array_map(fn ($part) => $this->unquote(trim($part)), $parts));
        if ($quoted === null) {
            return array_values(array_unique([Str::before($source, '->'), $normalized]));
        }

        // Computed SQL expressions do not have a single source column.
        $simple = Arr::every($parts, fn ($part) => preg_match('/^(?:[\pL_][\w$]*+|'.self::IDENTIFIER.')$/u', trim((string) $part)))
            && Arr::every($path, fn ($member) => preg_match('/^(?:\w++|'.$quoted.')$/u', trim((string) $member)));

        return $simple ? [$normalized] : [];
    }

    private function unquote(string $name): string
    {
        $end = substr($name, -1);
        if (strlen($name) < 2 || ! in_array($name[0].$end, ['""', "''", '``', '[]'], true)) {
            return $name;
        }

        return str_replace($end.$end, $end, substr($name, 1, -1));
    }

    /**
     * Qualify only bare wildcard items, preserving bindings, quoted text and expressions.
     *
     * @param  list<string>  $wildcards
     */
    public function qualifyWildcards(Expression $column, array $wildcards, bool $read): Expression
    {
        $grammar = $this->connection->getQueryGrammar();
        $sql = (string) $column->getValue($grammar);
        if (! str_contains($sql, '*')) {
            return $column;
        }

        $replacement = $grammar->columnize($wildcards);
        $offset = 0;
        foreach ($this->splitRawColumns($sql, $this->quotedTokens($sql, $read)) as $start => $item) {
            if (trim((string) $item) === '*') {
                $sql = substr_replace($sql, $replacement, $offset + $start + strpos((string) $item, '*'), 1);
                $offset += strlen($replacement) - 1;
            }
        }

        return $offset ? $this->connection->raw($sql) : $column;
    }

    /** Yield each top-level select item at its original byte offset. */
    private function splitRawColumns(string $sql, string $quoted): iterable
    {
        $driver = $this->connection->getDriverName();
        $modifiers = match ($driver) {
            'mysql', 'mariadb' => 'ALL|DISTINCTROW|DISTINCT|HIGH_PRIORITY|STRAIGHT_JOIN|'
                .'SQL_SMALL_RESULT|SQL_BIG_RESULT|SQL_BUFFER_RESULT|SQL_CACHE|SQL_NO_CACHE|SQL_CALC_FOUND_ROWS',
            'oracle' => 'ALL|DISTINCT|UNIQUE',
            default => 'ALL|DISTINCT',
        };
        $sql = preg_replace_callback(
            '~(?:'.$quoted.')(*SKIP)(*F)|'.$this->comments($driver).'~',
            static fn ($match) => str_repeat(' ', strlen($match[0])),
            $sql
        ) ?? $sql;
        $distinctOn = preg_match('/^\s*+distinct\s++on\s*+\(/i', $sql);
        preg_match('/^\s*+(?:(?:'.$modifiers.')\b\s*+)++/i', $sql, $prefix);

        preg_match_all('/'.$quoted.'|[(),]/', $sql, $tokens, PREG_OFFSET_CAPTURE);
        $depth = 0;
        $start = strlen($prefix[0] ?? '');
        foreach ($tokens[0] as [$token, $offset]) {
            if ($token === '(') {
                $depth++;
            } elseif ($token === ')') {
                $depth--;
                if ($distinctOn && $depth === 0) {
                    $start = $offset + 1;
                    $distinctOn = false;
                }
            } elseif ($token === ',' && $depth === 0) {
                yield $start => substr($sql, $start, $offset - $start);
                $start = $offset + 1;
            }
        }

        yield $start => substr($sql, $start);
    }

    private function comments(string $driver): string
    {
        $line = match ($driver) {
            'mysql', 'mariadb' => '(?:--(?=[\x00-\x20])|#)[^\n]*+',
            'sqlite' => '--[^\n]*+',
            default => '--[^\r\n]*+',
        };
        $block = in_array($driver, ['pgsql', 'sqlsrv'], true)
            ? '(?<block>/\*(?:[^*/]++|/(?!\*)|\*(?!/)|(?&block))*+\*/)'
            : '/\*(?:[^*]++|\*(?!/))*+\*/';

        return $line.'|'.$block;
    }

    private function quotedTokens(string $sql, bool $read): string
    {
        if ($this->connection->getDriverName() === 'pgsql') {
            $dollar = '(?<![\w$])(?<tag>\$(?:[a-zA-Z_]\w*+)?+\$)(?:[^$]++|(?!\k<tag>)\$)*+\k<tag>';

            return $dollar.'|(?<![\w$])[Ee]'.self::ESCAPED_STRING.'|'.self::QUOTED;
        }

        return $this->connection instanceof MySqlConnection && str_contains($sql, '\\')
            ? $this->mysqlQuotedTokens($sql, $read)
            : self::QUOTED;
    }

    private function mysqlQuotedTokens(string $sql, bool $read): string
    {
        // PDO quotes according to the session's NO_BACKSLASH_ESCAPES mode.
        $pdo = $read ? $this->connection->getReadPdo() : $this->connection->getPdo();
        if ($pdo->quote("'") !== "'\\''") {
            return self::QUOTED;
        }

        $quoted = self::ESCAPED_STRING.'|'.self::IDENTIFIER;
        if (! str_contains($sql, '\\"')) {
            return $quoted;
        }

        // ANSI_QUOTES makes double quotes identifier delimiters instead of string delimiters.
        $this->ansiQuotes[$read] ??= str_contains(
            (string) $this->connection->scalar('select @@session.sql_mode', [], $read),
            'ANSI_QUOTES',
        );

        return $this->ansiQuotes[$read] ? $quoted : str_replace("'", '"', self::ESCAPED_STRING).'|'.$quoted;
    }
}
