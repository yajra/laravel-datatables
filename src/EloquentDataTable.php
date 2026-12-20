<?php

namespace Yajra\DataTables;

use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as BaseQueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Yajra\DataTables\Exceptions\Exception;

/**
 * @property EloquentBuilder $query
 */
class EloquentDataTable extends QueryDataTable
{
    /**
     * Flag to enable the generation of unique table aliases on eagerly loaded join columns.
     * You may want to enable it if you encounter a "Not unique table/alias" error when performing a search or applying ordering.
     */
    protected bool $enableEagerJoinAliases = false;

    /** @var array<string, true> */
    private array $manyToManyColumns = [];

    /**
     * EloquentEngine constructor.
     */
    public function __construct(Model|EloquentBuilder $model)
    {
        $builder = match (true) {
            $model instanceof Model => $model->newQuery(),
            $model instanceof Relation => $model->getQuery(),
            $model instanceof EloquentBuilder => $model,
        };

        parent::__construct($builder->getQuery());

        $this->query = $builder;
    }

    /**
     * Can the DataTable engine be created with these parameters.
     *
     * @param  mixed  $source
     */
    public static function canCreate($source): bool
    {
        return $source instanceof EloquentBuilder;
    }

    /**
     * Add columns in collection.
     *
     * @param  bool|int  $order
     * @return $this
     */
    public function addColumns(array $names, $order = false)
    {
        foreach ($names as $name => $attribute) {
            if (is_int($name)) {
                $name = $attribute;
            }

            $this->addColumn($name, fn ($model) => $model->getAttribute($attribute), is_int($order) ? $order++ : $order);
        }

        return $this;
    }

    /**
     * If column name could not be resolved then use primary key.
     */
    protected function getPrimaryKeyName(): string
    {
        return $this->query->getModel()->getKeyName();
    }

    /**
     * {@inheritDoc}
     */
    protected function compileQuerySearch($query, string $column, string $keyword, string $boolean = 'or'): void
    {
        $parts = explode('.', $column);
        $attribute = array_pop($parts);
        if (count($parts) > 1) {
            $rootTable = $this->matchingTableName($this->query->getQuery(), implode('.', $parts));
            if ($rootTable !== null) {
                parent::compileQuerySearch($query, $rootTable.'.'.$attribute, $keyword, $boolean);

                return;
            }
        }

        [$relation, $qualifier] = $this->splitSearchRelation($parts);

        if ($relation === null || $this->isTableQualifiedColumn($query, $column)) {
            parent::compileQuerySearch($query, $column, $keyword, $boolean);

            return;
        }

        $parts = explode('.', $relation);
        $filter = function (EloquentBuilder $query) use ($qualifier, $attribute, $keyword) {
            if ($qualifier !== null) {
                $table = $this->matchingTableName($query->getQuery(), $qualifier);
                if ($table === null) {
                    // A different polymorphic type cannot match this table's column.
                    $query->whereRaw('1 = 0');

                    return;
                }

                $attribute = $table.'.'.$attribute;
            }

            parent::compileQuerySearch($query, $attribute, $keyword, '');
        };

        // Each morph type must traverse the same remaining relations independently.
        while (count($parts) > 1) {
            $nestedRelation = array_pop($parts);
            $filter = static fn (EloquentBuilder $query) => $query->whereHas($nestedRelation, $filter);
        }

        $query->{$boolean.'WhereHas'}($parts[0], $filter);
    }

    /**
     * Match the qualifier to the FROM table and return the name used in SQL.
     */
    private function matchingTableName(BaseQueryBuilder $query, string $qualifier): ?string
    {
        $from = $query->from;
        if (! is_string($from) || $qualifier === '') {
            return null;
        }

        $names = preg_split('/\s+as\s+/i', $from, 2) ?: [$from];
        $table = $names[0];
        $alias = $names[1] ?? $table;
        $sqlName = $alias;

        $connection = $query->getConnection();
        if ($connection instanceof Connection && $connection->getDriverName() === 'sqlite') {
            $qualifier = strtolower($qualifier);
            $table = strtolower($table);
            $alias = strtolower($alias);
        }

        return $qualifier === $alias || $qualifier === $table || str_ends_with($table, '.'.$qualifier) ? $sqlName : null;
    }

    /**
     * Prefer the longest configured relationship. Any remaining segments are a SQL table qualifier.
     *
     * @param  list<string>  $parts
     * @return array{?string, ?string}
     */
    private function splitSearchRelation(array $parts): array
    {
        if ($parts === []) {
            return [null, null];
        }

        $length = count($parts);
        $depths = [$length => true];
        foreach (array_keys($this->query->getEagerLoads()) as $path) {
            $depth = substr_count((string) $path, '.') + 1;
            if ($depth < $length) {
                $depths[$depth] = true;
            }
        }

        krsort($depths);
        foreach (array_keys($depths) as $depth) {
            $relation = $this->resolveRelationName(implode('.', array_slice($parts, 0, $depth)));
            if (! $this->isNotEagerLoaded($relation)) {
                return [$relation, $depth === $length ? null : implode('.', array_slice($parts, $depth))];
            }
        }

        return [null, null];
    }

    /**
     * Resolve a dotted relation path against the query's eager loads, allowing
     * snake case column names to match camel case relation methods.
     */
    protected function resolveRelationName(string $relation): string
    {
        if (! $relation) {
            return $relation;
        }

        if (array_key_exists($relation, $this->query->getEagerLoads())) {
            return $relation;
        }

        $resolved = null;
        $resolvedScore = -1;

        foreach (array_keys($this->query->getEagerLoads()) as $eagerRelation) {
            $score = $this->relationNameMatchScore($relation, (string) $eagerRelation);

            if ($score !== null && $score > $resolvedScore) {
                $resolved = (string) $eagerRelation;
                $resolvedScore = $score;
            }
        }

        return $resolved ?? $relation;
    }

    /**
     * Score how well a relation matches an eager loaded one, segment by segment.
     *
     * Null means the two cannot be the same relation, otherwise the score is the
     * number of segments that matched literally, so that an eager load spelled
     * exactly like the column wins over one that only matches in camel case.
     */
    protected function relationNameMatchScore(string $relation, string $eagerRelation): ?int
    {
        $parts = explode('.', $relation);
        $eagerParts = explode('.', $eagerRelation);

        if (count($parts) !== count($eagerParts)) {
            return null;
        }

        $score = 0;

        foreach ($parts as $index => $part) {
            if ($part === $eagerParts[$index]) {
                $score++;

                continue;
            }

            if (Str::camel($part) !== $eagerParts[$index]) {
                return null;
            }
        }

        return $score;
    }

    /**
     * Check if a relation was not used on eager loading.
     *
     * @param  string  $relation
     * @return bool
     */
    protected function isNotEagerLoaded($relation)
    {
        return ! $relation
            || ! array_key_exists($relation, $this->query->getEagerLoads())
            || $relation === $this->query->getModel()->getTable();
    }

    /**
     * Check if a column is already prefixed by the current schema-qualified table.
     */
    protected function isTableQualifiedColumn(QueryBuilder|EloquentBuilder $query, string $column): bool
    {
        $table = $this->getTablePrefix($query);

        return is_string($table)
            && str_contains($table, '.')
            && str_starts_with($column, $table.'.');
    }

    /**
     * {@inheritDoc}
     *
     * @throws Exception
     */
    protected function resolveRelationColumn(string $column): string
    {
        $parts = explode('.', $column);
        $columnName = array_pop($parts);
        $relation = $this->resolveRelationName(
            (string) preg_replace('/\[.*?\]/', '', implode('.', $parts))
        );

        if ($this->isNotEagerLoaded($relation)) {
            return parent::resolveRelationColumn($column);
        }

        return $this->joinEagerLoadedColumn($relation, $columnName);
    }

    /**
     * Join eager loaded relation and get the related column name.
     *
     * @param  string  $relation
     * @param  string  $relationColumn
     * @return string
     *
     * @throws Exception
     */
    protected function joinEagerLoadedColumn($relation, $relationColumn)
    {
        $tableAlias = $pivotAlias = '';
        $lastQuery = $this->query;
        foreach (explode('.', $relation) as $eachRelation) {
            $model = $lastQuery->getRelation($eachRelation);
            if ($this->enableEagerJoinAliases) {
                $lastAlias = $tableAlias ?: $this->getTablePrefix($lastQuery);
                $tableAlias = $tableAlias.'_'.$eachRelation;
                $pivotAlias = $tableAlias.'_pivot';
            } else {
                $lastAlias = $tableAlias ?: $lastQuery->getModel()->getTable();
            }
            switch (true) {
                case $model instanceof BelongsToMany:
                    $query = $this->query->getQuery();
                    $rootTable = $this->rootTableName($query);
                    $this->qualifyRootSelectColumns($query, $rootTable);

                    if ($lastQuery === $this->query) {
                        $lastAlias = $rootTable;
                    }

                    if ($this->enableEagerJoinAliases) {
                        $pivot = $model->getTable().' as '.$pivotAlias;
                    } else {
                        $pivot = $pivotAlias = $model->getTable();
                    }
                    $pivotPK = $pivotAlias.'.'.$model->getForeignPivotKeyName();
                    $pivotFK = ltrim($lastAlias.'.'.$model->getParentKeyName(), '.');
                    $this->performJoin($pivot, $pivotPK, $pivotFK);

                    $related = $model->getRelated();
                    if ($this->enableEagerJoinAliases) {
                        $table = $related->getTable().' as '.$tableAlias;
                    } else {
                        $table = $tableAlias = $related->getTable();
                    }
                    $tablePK = $model->getRelatedPivotKeyName();
                    $foreign = $pivotAlias.'.'.$tablePK;
                    $other = $tableAlias.'.'.$related->getKeyName();
                    $this->manyToManyColumns[$tableAlias.'.'.$relationColumn] = true;

                    break;

                case $model instanceof HasOneThrough:
                    if ($this->enableEagerJoinAliases) {
                        $pivot = explode('.', $model->getQualifiedParentKeyName())[0].' as '.$pivotAlias;
                    } else {
                        $pivot = $pivotAlias = explode('.', $model->getQualifiedParentKeyName())[0];
                    }
                    $pivotPK = $pivotAlias.'.'.$model->getFirstKeyName();
                    $pivotFK = ltrim($lastAlias.'.'.$model->getLocalKeyName(), '.');
                    $this->performJoin($pivot, $pivotPK, $pivotFK);

                    $related = $model->getRelated();
                    if ($this->enableEagerJoinAliases) {
                        $table = $related->getTable().' as '.$tableAlias;
                    } else {
                        $table = $tableAlias = $related->getTable();
                    }
                    $tablePK = $model->getSecondLocalKeyName();
                    $foreign = $pivotAlias.'.'.$tablePK;
                    $other = $tableAlias.'.'.$related->getKeyName();

                    $lastQuery->addSelect($lastQuery->getModel()->getTable().'.*');

                    break;

                case $model instanceof HasOneOrMany:
                    if ($this->enableEagerJoinAliases) {
                        $table = $model->getRelated()->getTable().' as '.$tableAlias;
                    } else {
                        $table = $tableAlias = $model->getRelated()->getTable();
                    }
                    $foreign = $tableAlias.'.'.$model->getForeignKeyName();
                    $other = ltrim($lastAlias.'.'.$model->getLocalKeyName(), '.');
                    break;

                case $model instanceof BelongsTo:
                    if ($this->enableEagerJoinAliases) {
                        $table = $model->getRelated()->getTable().' as '.$tableAlias;
                    } else {
                        $table = $tableAlias = $model->getRelated()->getTable();
                    }
                    $foreign = ltrim($lastAlias.'.'.$model->getForeignKeyName(), '.');
                    $other = $tableAlias.'.'.$model->getOwnerKeyName();
                    break;

                default:
                    throw new Exception('Relation '.$model::class.' is not yet supported.');
            }
            $this->performRelationJoin($model, $table, $tableAlias, $foreign, $other);
            $lastQuery = $model->getQuery();
        }

        return $tableAlias.'.'.$relationColumn;
    }

    protected function resolveOrderColumn(string $column, string $direction): string
    {
        $resolved = parent::resolveOrderColumn($column, $direction);
        $query = $this->query->getQuery();
        if ($query->distinct !== true || ! isset($this->manyToManyColumns[$resolved])) {
            return $resolved;
        }

        // DISTINCT requires the sort key in the select list. Give every joined
        // row of a parent the same key so multiple roles still yield one row.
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

    /**
     * Enable the generation of unique table aliases on eagerly loaded join columns.
     * You may want to enable it if you encounter a "Not unique table/alias" error when performing a search or applying ordering.
     *
     * @return $this
     */
    public function enableEagerJoinAliases(): static
    {
        $this->enableEagerJoinAliases = true;

        return $this;
    }

    /**
     * Perform join query.
     *
     * @param  string  $table
     * @param  string  $foreign
     * @param  string  $other
     * @param  string  $type
     */
    protected function performJoin($table, $foreign, $other, $type = 'left'): void
    {
        if ($this->isJoined($table)) {
            return;
        }

        $this->getBaseQueryBuilder()->join($table, $foreign, '=', $other, $type);
    }

    /**
     * Perform the join of a relation, keeping the constraints it was declared with.
     *
     * A relation like hasOne(Translation::class)->where('lang', 'en') would
     * otherwise be joined on its keys only, returning the rows of every language.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     */
    protected function performRelationJoin(
        Relation $relation,
        string $table,
        string $alias,
        string $foreign,
        string $other,
        string $type = 'left'
    ): void {
        $constraints = $this->getRelationConstraints($relation, $alias);

        if (! $constraints) {
            $this->performJoin($table, $foreign, $other, $type);

            return;
        }

        if ($this->isJoined($table)) {
            return;
        }

        $this->getBaseQueryBuilder()->join(
            $table,
            function (JoinClause $join) use ($foreign, $other, $constraints) {
                $join->on($foreign, '=', $other)
                    ->mergeWheres($constraints['wheres'], $constraints['bindings']);
            },
            null,
            null,
            $type
        );
    }

    /**
     * Get the constraints a relation was declared with, if any.
     *
     * The relation is resolved without constraints, so its query only holds the
     * conditions of the relation itself and not the ones on the related keys.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     * @return array{wheres: array, bindings: array}|null
     */
    protected function getRelationConstraints(Relation $relation, string $alias): ?array
    {
        $query = $relation->getQuery()->getQuery();

        if (empty($query->wheres)) {
            return null;
        }

        return [
            'wheres' => $this->qualifyRelationWheres($query->wheres, $alias),
            'bindings' => $query->getRawBindings()['where'] ?? [],
        ];
    }

    /**
     * Qualify the columns of the given wheres with the table of the joined relation.
     */
    protected function qualifyRelationWheres(array $wheres, string $alias): array
    {
        foreach ($wheres as $index => $where) {
            $nested = $where['query'] ?? null;

            if (($where['type'] ?? null) === 'Nested' && $nested instanceof BaseQueryBuilder) {
                $nested = clone $nested;
                $nested->wheres = $this->qualifyRelationWheres($nested->wheres, $alias);
                $wheres[$index]['query'] = $nested;

                continue;
            }

            $column = $where['column'] ?? null;

            if (is_string($column) && ! str_contains($column, '.')) {
                $wheres[$index]['column'] = $alias.'.'.$column;
            }
        }

        return $wheres;
    }

    /**
     * Check if the given table is already joined.
     */
    protected function isJoined(string $table): bool
    {
        $joins = [];
        foreach ($this->getBaseQueryBuilder()->joins ?? [] as $join) {
            $joins[] = $join->table;
        }

        return in_array($table, $joins);
    }
}
