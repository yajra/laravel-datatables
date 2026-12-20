<?php

namespace Yajra\DataTables\Concerns;

use Illuminate\Database\Query\Builder as BaseQueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

trait OrdersBelongsToMany
{
    /** @var array<string, true> */
    private array $manyToManyColumns = [];

    protected function resolveOrderColumn(array $orderable): string
    {
        $resolved = parent::resolveOrderColumn($orderable);
        $query = $this->query->getQuery();
        if ($query->distinct !== true || ! isset($this->manyToManyColumns[$resolved])) {
            return $resolved;
        }

        // DISTINCT requires the sort key in the select list. Give every joined
        // row of a parent the same key so multiple roles still yield one row.
        $direction = $orderable['direction'];
        $key = $this->wrap($this->rootTableName($query).'.'.$this->getPrimaryKeyName());
        $value = $this->wrap($resolved);
        $order = $this->nullsLast ? $this->getNullsLastSql($resolved, $direction) : $value.' '.$direction;
        $alias = '__dt_order_'.Str::random(12);
        $query->selectRaw("first_value($value) over (partition by $key order by $order) as ".$this->wrap($alias));

        // Remove the temporary value before Eloquent hydrates the parent.
        $query->afterQuery(static function (Collection $rows) use ($alias): void {
            foreach ($rows as $row) {
                unset($row->{$alias});
            }
        });

        return $alias;
    }

    /**
     * Only replace standalone wildcards. Keep expressions and their select bindings intact.
     */
    private function qualifyRootSelectColumns(BaseQueryBuilder $query, string $table): void
    {
        $query->columns ??= ['*'];
        foreach ($query->getColumns() as $index => $column) {
            if (trim($column) === '*') {
                $query->columns[$index] = $table.'.*';
            }
        }
    }

    /**
     * Use the same parent qualifier for the projection and the pivot join.
     */
    private function rootTableName(BaseQueryBuilder $query): string
    {
        $from = $query->from;
        if (is_string($from)) {
            return preg_split('/\s+as\s+/i', $from, 2)[1] ?? $from;
        }

        // Laravel wraps and prefixes the alias when compiling a fromSub() expression.
        $sql = (string) $query->getGrammar()->getValue($from);
        if (preg_match('/\)\s+as\s+(\S+)$/i', trim($sql), $matches)) {
            $alias = trim($matches[1], '"`[]');

            return Str::chopStart($alias, $this->getConnection()->getTablePrefix());
        }

        return $this->query->getModel()->getTable();
    }
}
