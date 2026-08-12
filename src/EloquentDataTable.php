<?php

namespace Yajra\DataTables;

use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as BaseQueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;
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

    /**
     * Copy of the query made before it is ordered by a relation.
     */
    protected ?EloquentBuilder $unorderedQuery = null;

    /**
     * Visible DISTINCT expressions and bindings, before any sort values are added.
     *
     * @var array{string, array}|null
     */
    private ?array $orderPartition = null;

    /**
     * Counter for deterministic internal order-value aliases.
     */
    private int $orderValueCount = 0;

    /**
     * Searches applied on the columns of to-many relations, by the path of the relation.
     *
     * @var array<string, list<array{string, callable(string): void}>>
     */
    protected array $relationSearches = [];

    /**
     * Paths of the relations whose searches were applied on the joins of the query.
     *
     * @var array<string, true>
     */
    protected array $searchedJoins = [];

    /**
     * Whether the relations are joined with the constraints they are eager loaded with.
     */
    protected bool $joinEagerLoadConstraints = false;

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
        $target = $this->resolveSearchTarget($query, $column);

        if (is_string($target)) {
            parent::compileQuerySearch($query, $target, $keyword, $boolean);

            return;
        }

        $this->compileRelationSearch($query, $target['relation'], [$target], $keyword, $boolean);
    }

    /**
     * Columns of the same relationship are searched in one where has query,
     * so global search uses one sub-query per relationship instead of one per column.
     *
     * {@inheritDoc}
     */
    protected function compileGlobalSearch($query, Collection $columns, string $keyword): void
    {
        // Preserve backward compatibility for custom engines that override compileQuerySearch().
        if (static::class !== self::class
            && (new \ReflectionMethod($this, 'compileQuerySearch'))->class !== self::class) {
            parent::compileGlobalSearch($query, $columns, $keyword);

            return;
        }

        /** @var list<string|array{relation: string}> $order */
        $order = [];
        /** @var array<string, non-empty-list<array{relation: string, qualifier: ?string, attribute: string}>> $targets */
        $targets = [];

        foreach ($columns as $column) {
            $target = $this->hasFilterColumn($column) ? $column : $this->resolveSearchTarget($query, $column);

            if (is_string($target)) {
                $order[] = $column;

                continue;
            }

            if (! isset($targets[$target['relation']])) {
                $order[] = ['relation' => $target['relation']];
            }

            $targets[$target['relation']][] = $target;
        }

        foreach ($order as $item) {
            if (is_string($item)) {
                $this->compileGlobalSearchColumn($query, $item, $keyword);
            } else {
                $this->compileRelationSearch($query, $item['relation'], $targets[$item['relation']], $keyword);
            }
        }
    }

    /**
     * Resolve where a searchable column lives: on the query itself (the column to search
     * is returned) or as an attribute of an eager loaded relationship.
     *
     * @param  QueryBuilder|EloquentBuilder  $query
     * @return string|array{relation: string, qualifier: ?string, attribute: string}
     */
    protected function resolveSearchTarget($query, string $column): string|array
    {
        $parts = explode('.', $column);
        $attribute = array_pop($parts);
        if (count($parts) > 1) {
            $rootTable = $this->matchingTableName($this->query->getQuery(), implode('.', $parts));
            if ($rootTable !== null) {
                return $rootTable.'.'.$attribute;
            }
        }

        [$relation, $qualifier] = $this->splitSearchRelation($parts);

        if ($relation === null || $this->isTableQualifiedColumn($query, $column)) {
            return $column;
        }

        return ['relation' => $relation, 'qualifier' => $qualifier, 'attribute' => $attribute];
    }

    /**
     * Search attributes of one relationship in a single where has query.
     *
     * @param  QueryBuilder|EloquentBuilder  $query
     * @param  non-empty-list<array{relation: string, qualifier: ?string, attribute: string}>  $targets
     */
    protected function compileRelationSearch($query, string $relation, array $targets, string $keyword, string $boolean = 'or'): void
    {
        $filter = function (EloquentBuilder $query) use ($targets, $keyword) {
            $columns = [];
            foreach ($targets as $target) {
                $attribute = $target['attribute'];
                if ($target['qualifier'] !== null) {
                    $table = $this->matchingTableName($query->getQuery(), $target['qualifier']);
                    if ($table === null) {
                        // A different polymorphic type cannot match this table's column.
                        continue;
                    }

                    $attribute = $table.'.'.$attribute;
                }

                $columns[] = $query->qualifyColumn($attribute);
            }

            if ($columns === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            $search = function ($query) use ($columns, $keyword) {
                foreach ($columns as $index => $column) {
                    parent::compileQuerySearch($query, $column, $keyword, $index === 0 ? '' : 'or');
                }
            };

            // Group the columns so their "or" stays inside the relationship constraint.
            if (count($columns) > 1) {
                $query->where($search);
            } else {
                $search($query);
            }
        };

        $this->whereHasRelation($query, $relation, $filter, $boolean ?: 'and');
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
        [$relation, $columnName] = $this->splitRelationColumn($column);

        if ($this->isNotEagerLoaded($relation)) {
            return parent::resolveRelationColumn($column);
        }

        $this->qualifySelectAll();

        return $this->joinEagerLoadedColumn($relation, $columnName);
    }

    /**
     * Split a column into the path of its relation and the name of the related column.
     *
     * @return array{string, string}
     */
    protected function splitRelationColumn(string $column): array
    {
        $parts = explode('.', $column);
        $columnName = array_pop($parts);

        return [
            $this->resolveRelationName((string) preg_replace('/\[.*?\]/', '', implode('.', $parts))),
            $columnName,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * Joining a to-many relation returns a record once per related row, so the search
     * is applied on a sub-query of the relation instead, like the global search does.
     */
    protected function searchColumn(string $column, callable $search, bool $matchesNull = false): void
    {
        [$relation, $columnName] = $this->splitRelationColumn($column);

        if ($this->isNotEagerLoaded($relation) || ! $this->repeatsRecords($relation)) {
            parent::searchColumn($column, $search, $matchesNull);

            return;
        }

        $query = $this->query;

        $searchRelation = function (EloquentBuilder $relationQuery) use ($query, $columnName, $search) {
            $this->query = $relationQuery;

            try {
                $search($relationQuery->qualifyColumn($columnName));
            } finally {
                $this->query = $query;
            }
        };

        // An order by the same relation only uses the related rows that match the search.
        $this->relationSearches[$relation][] = [$columnName, $search];

        if (! $matchesNull) {
            $this->whereHasRelation($query, $relation, $searchRelation);

            return;
        }

        // A record without any related row has no value in the column.
        $query->where(function (EloquentBuilder $nested) use ($relation, $searchRelation) {
            $this->whereHasRelation($nested, $relation, $searchRelation);
            $this->whereHasRelation($nested, $relation, boolean: 'or', not: true);
        });
    }

    /**
     * Add a "where has" condition on a relation of the query.
     *
     * Unlike whereHas(), the relation is resolved on the alias of the table of the query
     * and keeps the constraints that it is eager loaded with, like withTrashed().
     */
    protected function whereHasRelation(
        EloquentBuilder $query,
        string $relation,
        ?Closure $callback = null,
        string $boolean = 'and',
        bool $not = false,
        ?Model $parent = null,
        string $path = ''
    ): void {
        $names = explode('.', $relation, 2);
        $path = ltrim($path.'.'.$names[0], '.');

        if (! $parent) {
            $parent = $this->query->getModel()->newInstance();
            $parent->setTable($this->getParentTable() ?: $parent->getTable());
        }

        $instance = $parent->newModelQuery()->getRelation($names[0]);
        $joinCount = count($instance->getBaseQuery()->joins ?? []);
        $this->applyEagerLoadConstraints($instance, $path);

        if (isset($names[1])) {
            $nested = $names[1];
            // For MorphTo, each existence query has its own concrete parent model.
            $callback = fn (EloquentBuilder $query) => $this->whereHasRelation(
                $query, $nested, $callback, parent: $query->getModel(), path: $path
            );
        }

        $source = $instance->getBaseQuery();
        $parentTable = $query->getQuery()->from;
        $selfRelation = $source->from === $parentTable
            || ($instance instanceof HasOneOrManyThrough && $instance->getParent()->getTable() === $parentTable);

        // has() drops eager-load joins and only requalifies top-level wheres for self relations.
        // Search those rows under their original table names, then correlate only the parent key.
        if (! $instance instanceof MorphTo && (count($source->joins ?? []) > $joinCount || ($selfRelation && $source->wheres))) {
            if ($callback) {
                $callback($instance->getQuery());
            }

            $rows = $instance->toBase();
            $local = $this->selectRelationParentKey($instance, $rows);
            $alias = $instance->getRelationCountHash();
            $matches = $rows->newQuery()->fromSub($rows, $alias)
                ->whereColumn($alias.'.datatables_parent', $parent->qualifyColumn($local));
            $query->whereExists($matches, $boolean, $not);

            return;
        }

        $query->has($instance, $not ? '<' : '>=', 1, $boolean, $callback);
    }

    /**
     * Get the table, or its alias, that the relations of the query are joined on.
     */
    protected function getParentTable(): string
    {
        return $this->getSelectParser()->tableAlias($this->query->getQuery()->from) ?? $this->query->getModel()->getTable();
    }

    /**
     * {@inheritDoc}
     *
     * The records with the same value in a to-many relation are then ordered by their key,
     * so a record is not returned on two pages.
     */
    protected function defaultOrdering(): void
    {
        parent::defaultOrdering();

        $key = $this->query->getModel()->getKeyName();

        // The copy is only made when the query is ordered by a to-many relation.
        if ($this->unorderedQuery !== null && $key) {
            $this->query->orderBy(ltrim($this->getParentTable().'.'.$key, '.'));
        }
    }

    /**
     * Apply the searches of a relation on its joined rows, so only the rows that match them are used.
     *
     * @param  string  $column  The joined column of the relation.
     */
    protected function searchJoinedRelation(EloquentBuilder $query, string $relation, string $column): void
    {
        $table = Str::beforeLast($column, '.');
        $current = $this->query;

        foreach ($this->relationSearches[$relation] ?? [] as [$columnName, $search]) {
            $this->query = $query->getModel()->newModelQuery();

            try {
                $search($table.'.'.$columnName);
                $query->getQuery()->addNestedWhereQuery($this->query->getQuery());
            } finally {
                $this->query = $current;
            }
        }
    }

    protected function orderByColumn(string $column, string $direction): void
    {
        if ($this->orderByHasManyDeep($column, $direction)) {
            return;
        }

        $column = $this->resolveOrderColumn($column, $direction);
        $this->query->orderByRaw($this->getOrderSql($column, $direction));
    }

    protected function orderByCallback(callable $callback, string $direction): void
    {
        $callback($this->query, $direction, fn ($column) => $this->resolveOrderColumn($column, $direction));
    }

    protected function resolveOrderCallbackParameter(): array
    {
        return [$this->query, $this->scoutSearched, $this->resolveOrderColumn(...)];
    }

    /**
     * A to-many relation is joined in a sub-query that numbers the related rows of each
     * record, so the record is only joined to the row that comes first in the given direction.
     */
    private function resolveOrderColumn(string $column, string $direction = 'asc'): string
    {
        [$relation, $columnName] = $this->splitRelationColumn($column);

        if ($this->isNotEagerLoaded($relation)) {
            return parent::resolveRelationColumn($column);
        }

        // HasManyDeep cannot be joined — resolve it as an aggregate sub-query alias.
        if (($alias = $this->resolveHasManyDeepAlias($relation, $columnName, $direction)) !== null) {
            return $alias;
        }

        // A table-level order callback can supply the direction to the resolver.
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $this->qualifySelectAll();

        $repeats = $this->repeatsRecords($relation);
        $ranked = $repeats && $this->canJoinOrderQuery();

        if ($ranked) {
            $value = $this->joinRankedRows($relation, $columnName, $direction);
        } elseif ($repeats) {
            $value = $this->joinEagerLoadedRows($relation, $columnName);

            // The search of the relation was applied with "where has", so the joined rows still have to match it.
            if (! isset($this->searchedJoins[$relation])) {
                $this->searchedJoins[$relation] = true;
                $this->searchJoinedRelation($this->query, $relation, $value);
            }
        } else {
            $value = $this->joinEagerLoadedColumn($relation, $columnName);
        }

        return $this->resolveOrderValue($relation, $value, $direction, $ranked);
    }

    private function joinRankedRows(string $relation, string $columnName, string $direction): string
    {
        $query = $this->query;

        // Start from the query as it was before its ordering, with its conditions.
        $this->unorderedQuery ??= $query->clone();
        $source = $this->unorderedQuery->getQuery();

        // A previously unambiguous parent column can also exist on the joined relation.
        if (! $source->joins && $source->wheres) {
            $source = clone $source;
            $source->wheres = $this->qualifyRelationWheres($source->wheres, $this->getParentTable());
        }

        $rows = $this->unorderedQuery->clone()->setQuery(
            $source->cloneWithout(['columns', 'wheres', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select', 'where', 'order'])
                ->addNestedWhereQuery($source)
        );

        // A global scope can select columns, so it is applied before the columns of the sub-query are set.
        $rows = $rows->applyScopes()->withoutGlobalScopes();

        $this->query = $rows;

        try {
            $value = $this->joinEagerLoadedRows($relation, $columnName);
        } finally {
            $this->query = $query;
        }

        $this->searchJoinedRelation($rows, $relation, $value);

        $key = $this->getRelationParentKey($relation);
        $alias = 'datatables_order_'.count($query->getQuery()->joins ?? []);

        $rows->select([$key.' as datatables_key', $value.' as datatables_value'])
            ->selectRaw(sprintf(
                'row_number() over (partition by %s order by %s %s) as %s',
                $this->wrap($key),
                $this->wrap($value),
                $direction,
                $this->wrap('datatables_row')
            ))
            ->whereNotNull($value);

        $query->leftJoinSub($rows, $alias, fn (JoinClause $join) => $join
            ->on($alias.'.datatables_key', '=', $key)
            ->where($alias.'.datatables_row', '=', 1));

        return $alias.'.datatables_value';
    }

    /**
     * Grouping happens before DISTINCT, so several groups can still produce one visible row.
     */
    private function resolveOrderValue(string $relation, string $column, string $direction, bool $ranked): string
    {
        $query = $this->query->getQuery();
        $distinct = $this->selectsDistinctRows($query);
        $aggregate = $query->groups && ! $this->isGroupedColumn($query, $relation, $column);
        if (! $aggregate && (! $distinct || $this->selectsOrderColumn($query, $column))) {
            return $column;
        }

        $value = $this->wrap($column);
        $function = $direction === 'asc' ? 'min' : 'max';
        if ($aggregate) {
            $value = "$function($value)";
        }

        $bindings = [];
        if ($distinct && ! $ranked && $this->supportsWindowFunctions()) {
            [$partition, $bindings] = $this->orderPartition ??= $this->distinctPartition($query);
            if ($aggregate) {
                $value = "$function($value) over (partition by $partition)";
            } else {
                $order = $this->getOrderSql($column, $direction);
                $value = "first_value($value) over (partition by $partition order by $order)";
            }
        }

        return $this->selectOrderValue($query, $value, $bindings);
    }

    private function selectsOrderColumn(BaseQueryBuilder $query, string $column): bool
    {
        $select = $this->getSelectedColumns($query);

        // A wildcard includes the JSON column, but not an extracted JSON path.
        return in_array($column, $select['expressions'], true)
            || (! str_contains($column, '->') && in_array(Str::beforeLast($column, '.'), $select['wildcards'], true));
    }

    private function isGroupedColumn(BaseQueryBuilder $query, string $relation, string $column): bool
    {
        $groups = $this->getSelectParser()->groupColumns($query->groups, ! $query->useWritePdo);
        if (in_array($column, $groups, true)) {
            return true;
        }

        // Grouping by the related primary key also determines every column of that row.
        $related = $this->query;
        foreach (explode('.', $relation) as $name) {
            $related = $related->getRelation($name)->getQuery();
        }

        $key = $related->getModel()->getKeyName();

        return $key && in_array(Str::beforeLast($column, '.').'.'.$key, $groups, true);
    }

    /** @return array{string, array} */
    private function distinctPartition(BaseQueryBuilder $query): array
    {
        $query = $this->unorderedQuery?->getQuery() ?? $query;
        $select = $this->getSelectedColumns($query);
        $fields = $select['expressions'];
        foreach (array_unique($select['wildcards']) as $table) {
            if ($table === $this->getParentTable()) {
                $fields[] = $table.'.'.$this->getPrimaryKeyName();
            } else {
                // A joined row may be shared by several parents.
                array_push($fields, ...$this->joinedWildcardColumns($query, $table));
            }
        }

        return [$query->getGrammar()->columnize($fields), $query->getRawBindings()['select']];
    }

    /**
     * Read the projected names without fetching data, including for aliased subqueries.
     *
     * Falls back to the table's primary key when the driver does not support column metadata.
     *
     * @return list<string>
     */
    private function joinedWildcardColumns(BaseQueryBuilder $query, string $table): array
    {
        try {
            $source = $query->newQuery()->from($query->from)->select($table.'.*')->whereRaw('1 = 0');
            $source->joins = $query->joins;
            $bindings = $query->getRawBindings();
            $connection = $this->getConnection();
            $pdo = $query->useWritePdo ? $connection->getPdo() : $connection->getReadPdo();
            $statement = $pdo->prepare($source->toSql());
            $connection->bindValues($statement, $connection->prepareBindings([...$bindings['from'], ...$bindings['join']]));
            $statement->execute();

            $columns = [];
            for ($i = 0; $i < $statement->columnCount(); $i++) {
                $meta = $statement->getColumnMeta($i);
                if (! is_array($meta) || ! isset($meta['name'])) {
                    return [$table.'.*'];
                }
                $columns[] = $table.'.'.$meta['name'];
            }

            return $columns ?: [$table.'.*'];
        } catch (\Throwable) {
            return [$table.'.*'];
        }
    }

    /**
     * Strip the internal sort value before Eloquent hydrates the parent model.
     */
    private function selectOrderValue(BaseQueryBuilder $query, string $value, array $bindings): string
    {
        $alias = '__dt_order_'.($this->orderValueCount++);
        $query->selectRaw($value.' as '.$this->wrap($alias), $bindings);
        $query->afterQuery(static function (Collection $rows) use ($alias): void {
            foreach ($rows as $row) {
                unset($row->{$alias});
            }
        });

        return $alias;
    }

    /**
     * Join an eager loaded relation on the rows that it is loaded with, so a record
     * is ordered by a related row that it shows, and get the related column name.
     *
     * @throws Exception
     */
    protected function joinEagerLoadedRows(string $relation, string $relationColumn): string
    {
        $this->joinEagerLoadConstraints = true;

        try {
            return $this->joinEagerLoadedColumn($relation, $relationColumn);
        } finally {
            $this->joinEagerLoadConstraints = false;
        }
    }

    /**
     * @param  Relation<Model, Model, mixed>  $relation
     */
    private function applyEagerLoadConstraints(Relation $relation, string $path): void
    {
        $constraints = $this->query->getEagerLoads()[$path] ?? null;
        if ($constraints instanceof Closure) {
            $constraints($relation);
        }

        // An OR in the eager load must not bypass the parent key or the search predicate.
        $source = $relation->getBaseQuery();
        if (array_intersect(['or', 'or not'], array_column($source->wheres, 'boolean'))) {
            $relation->getQuery()->setQuery($source->cloneWithout(['wheres'])
                ->cloneWithoutBindings(['where'])
                ->addNestedWhereQuery($source));
        }
    }

    /**
     * Keep the eager load's joins, bindings and model scopes together under the relation alias.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     */
    private function joinConstrainedRows(Relation $relation, string $path, string $parent, string $alias): bool
    {
        $this->applyEagerLoadConstraints($relation, $path);
        $source = $relation->toBase();
        $hasPivot = $relation instanceof BelongsToMany || $relation instanceof HasOneThrough;

        if (! $source->wheres && count($source->joins ?? []) <= (int) $hasPivot) {
            return false;
        }

        $local = $this->selectRelationParentKey($relation, $source, $relation->getRelated()->qualifyColumn('*'));
        $this->query->leftJoinSub($source, $alias, $alias.'.datatables_parent', '=', ltrim($parent.'.'.$local, '.'));

        return true;
    }

    /**
     * Select the key linking the related rows to their parent and return the parent column.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     */
    private function selectRelationParentKey(Relation $relation, BaseQueryBuilder $source, string ...$columns): string
    {
        [$foreign, $local] = match (true) {
            $relation instanceof BelongsToMany => [$relation->getQualifiedForeignPivotKeyName(), $relation->getParentKeyName()],
            $relation instanceof HasOneOrMany => [$relation->getQualifiedForeignKeyName(), $relation->getLocalKeyName()],
            $relation instanceof BelongsTo => [$relation->getQualifiedOwnerKeyName(), $relation->getForeignKeyName()],
            $relation instanceof HasOneOrManyThrough => [$relation->getQualifiedFirstKeyName(), $relation->getLocalKeyName()],
            default => throw new Exception('Relation '.$relation::class.' is not yet supported.'),
        };

        if ($relation instanceof MorphToMany) {
            $source->where($relation->getQualifiedMorphTypeName(), $relation->getMorphClass());
        } elseif ($relation instanceof MorphOneOrMany) {
            $source->where($relation->getQualifiedMorphType(), $relation->getMorphClass());
        }

        $source->reorder()->select([...$columns, $foreign.' as datatables_parent']);

        return $local;
    }

    /**
     * Get the column of the query that the first relation of the given path is joined on.
     *
     * @throws Exception
     */
    protected function getRelationParentKey(string $relation): string
    {
        $instance = $this->query->getRelation(explode('.', $relation)[0]);
        $table = $this->getParentTable();

        $key = match (true) {
            $instance instanceof BelongsToMany => $instance->getParentKeyName(),
            $instance instanceof BelongsTo => $instance->getForeignKeyName(),
            $instance instanceof HasOneOrMany, $instance instanceof HasOneThrough => $instance->getLocalKeyName(),
            default => throw new Exception('Relation '.$instance::class.' is not yet supported.'),
        };

        return ltrim($table.'.'.$key, '.');
    }

    private function selectsDistinctRows(BaseQueryBuilder $query): bool
    {
        return $query->distinct || $this->getSelectedColumns($query)['distinct'];
    }

    private function canRankDistinctRows(BaseQueryBuilder $query): bool
    {
        $key = $this->query->getModel()->getKeyName();
        $select = $this->getSelectedColumns($query);
        if (! $key || $select['distinctOn']) {
            return false;
        }

        $table = $this->getParentTable();
        $columns = $query->columns ?? ['*'];

        return in_array($table, $select['wildcards'], true)
            || ($select['columns'][$key] ?? null) === $table.'.'.$key
            || (! $query->joins && (in_array('*', $columns, true) || in_array($key, $columns, true)));
    }

    /**
     * Check if the query can be joined to a sub-query and ordered by it.
     */
    protected function canJoinOrderQuery(): bool
    {
        $query = $this->query->getQuery();

        if ($query->groups || $query->havings || $query->unions || is_array($query->distinct)) {
            return false;
        }

        // One ranked value per parent preserves DISTINCT only if the selection identifies the parent.
        $original = $this->unorderedQuery?->getQuery() ?? $query;
        if ($this->selectsDistinctRows($original) && ! $this->canRankDistinctRows($original)) {
            return false;
        }

        return $this->supportsWindowFunctions();
    }

    private function supportsWindowFunctions(): bool
    {
        // MySQL 5.7 has no window functions.
        return $this->getConnection()->getDriverName() !== 'mysql'
            || version_compare($this->getConnection()->getServerVersion(), '8.0.0', '>=');
    }

    /**
     * Replace "select *" with the tables of the query, so it does not return the columns of a sub-query joined later.
     */
    protected function qualifySelectAll(): void
    {
        $query = $this->query->getQuery();
        $parser = $this->getSelectParser();
        $wildcards = [];
        foreach ($this->getQueryTables() as $table) {
            $alias = $parser->tableAlias($table);
            if ($alias !== null) {
                $wildcards[] = $alias.'.*';
            }
        }

        $wildcards = $wildcards ?: [$this->getParentTable().'.*'];
        $columns = [];

        foreach ($query->columns ?? ['*'] as $column) {
            if ($column === '*') {
                array_push($columns, ...$wildcards);
            } elseif ($column instanceof Expression) {
                $columns[] = $parser->qualifyWildcards($column, $wildcards, ! $query->useWritePdo);
            } else {
                $columns[] = $column;
            }
        }

        $query->columns = $columns;
    }

    /**
     * Get the tables that the query selects from.
     *
     * @return list<string|Expression>
     */
    protected function getQueryTables(): array
    {
        $query = $this->query->getQuery();

        return [$query->from, ...array_column($query->joins ?? [], 'table')];
    }

    /**
     * Check if joining the given relation would repeat the records of the query.
     */
    protected function repeatsRecords(string $relation): bool
    {
        $query = $this->query;

        foreach (explode('.', $relation) as $name) {
            $instance = $query->getRelation($name);

            if ($instance instanceof BelongsToMany
                || $instance instanceof HasMany
                || $instance instanceof HasManyThrough
                || $instance instanceof MorphMany
            ) {
                $tables = [$instance->getRelated()->getTable()];

                if ($instance instanceof BelongsToMany) {
                    $tables[] = $instance->getTable();
                }

                // A query that joins the relation itself already has a row per related row.
                return $this->enableEagerJoinAliases || ! array_filter($tables, $this->isJoined(...));
            }

            $query = $instance->getQuery();
        }

        return false;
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
        $tableAlias = $pivotAlias = $path = '';
        $lastQuery = $this->query;
        foreach (explode('.', $relation) as $eachRelation) {
            $model = $lastQuery->getRelation($eachRelation);
            $path = ltrim($path.'.'.$eachRelation, '.');
            $lastAlias = $tableAlias ?: $this->getParentTable();
            if ($this->enableEagerJoinAliases) {
                $tableAlias = $tableAlias.'_'.$eachRelation;
                $pivotAlias = $tableAlias.'_pivot';
            }

            if ($this->joinEagerLoadConstraints) {
                $alias = $this->enableEagerJoinAliases ? $tableAlias : $model->getRelated()->getTable();
                if ($this->joinConstrainedRows($model, $path, (string) $lastAlias, $alias)) {
                    $tableAlias = $alias;
                    $lastQuery = $model->getQuery();

                    continue;
                }
            }

            switch (true) {
                case $model instanceof BelongsToMany:
                    if ($this->enableEagerJoinAliases) {
                        $pivot = $model->getTable().' as '.$pivotAlias;
                    } else {
                        $pivot = $pivotAlias = $model->getTable();
                    }
                    $pivotPK = $pivotAlias.'.'.$model->getForeignPivotKeyName();
                    $pivotFK = ltrim($lastAlias.'.'.$model->getParentKeyName(), '.');
                    $this->performPivotJoin($model, $pivot, $pivotAlias, $pivotPK, $pivotFK);

                    $related = $model->getRelated();
                    if ($this->enableEagerJoinAliases) {
                        $table = $related->getTable().' as '.$tableAlias;
                    } else {
                        $table = $tableAlias = $related->getTable();
                    }
                    $tablePK = $model->getRelatedPivotKeyName();
                    $foreign = $pivotAlias.'.'.$tablePK;
                    $other = $tableAlias.'.'.$related->getKeyName();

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
     * Perform the join of the pivot table of a relation.
     *
     * @param  BelongsToMany<Model, Model>  $relation
     */
    protected function performPivotJoin(
        BelongsToMany $relation,
        string $table,
        string $alias,
        string $foreign,
        string $other,
        string $type = 'left'
    ): void {
        if (! $relation instanceof MorphToMany) {
            $this->performJoin($table, $foreign, $other, $type);

            return;
        }

        if ($this->isJoined($table)) {
            return;
        }

        // The pivot table of a polymorphic relation also holds the rows of the other types.
        $this->getBaseQueryBuilder()->join(
            $table,
            fn (JoinClause $join) => $join->on($foreign, '=', $other)
                ->where($alias.'.'.$relation->getMorphType(), '=', $relation->getMorphClass()),
            null,
            null,
            $type
        );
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

        if ($relation instanceof MorphMany) {
            // The type is only a condition of the relation when it is resolved for a record.
            $query = $query->newQuery()
                ->where($relation->getMorphType(), '=', $relation->getMorphClass())
                ->mergeWheres($query->wheres, $query->getRawBindings()['where'] ?? []);
        }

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

    /**
     * Order by a HasManyDeep relation column using an aggregate sub-query.
     *
     * Returns false when the column does not belong to a HasManyDeep relation,
     * so the caller can fall through to the standard join-based ordering.
     */
    private function orderByHasManyDeep(string $column, string $direction): bool
    {
        [$relation, $columnName] = $this->splitRelationColumn($column);

        if (($alias = $this->resolveHasManyDeepAlias($relation, $columnName, $direction)) !== null) {
            $this->query->orderByRaw($this->getOrderSql($alias, $direction));

            return true;
        }

        return false;
    }

    /**
     * Build a HasManyDeep aggregate sub-query and return its alias, or null
     * when the column does not belong to a HasManyDeep relation.
     *
     * Shared by orderByColumn (direct) and resolveOrderColumn (callback resolver).
     */
    private function resolveHasManyDeepAlias(string $relation, string $columnName, string $direction): ?string
    {
        if (! class_exists(HasManyDeep::class)) {
            return null;
        }

        // HasManyDeep is always a single method, never a dotted chain.
        // Skip dotted paths to avoid getRelation() throwing on nested paths like "user.comments".
        if (str_contains($relation, '.') || $this->isNotEagerLoaded($relation)) {
            return null;
        }

        if (! $this->query->getRelation($relation) instanceof HasManyDeep) {
            return null;
        }

        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $alias = '__dt_order_'.($this->orderValueCount++);

        // Capture the unordered query for the parent-key tie-breaker in defaultOrdering()
        // and for any later to-many relation ordering that uses joinRankedRows().
        $this->unorderedQuery ??= $this->query->clone();

        $eagerConstraints = $this->query->getEagerLoads()[$relation] ?? null;
        $searches = $this->relationSearches[$relation] ?? [];

        $constraints = function ($aggregateQuery) use ($eagerConstraints, $searches) {
            // Apply eager-load constraints so the aggregate matches the loaded data.
            // The closure originally receives a Relation during eager loading, but
            // withAggregate passes an EloquentBuilder. Standard builder methods and
            // model scopes (where, withTrashed, etc.) work on both. If a closure
            // uses Relation-only methods, it will throw — this is intentional so the
            // aggregate never silently disagrees with the loaded rows.
            if ($eagerConstraints instanceof Closure) {
                $eagerConstraints($aggregateQuery);
            }

            // Apply column-search predicates so only matching rows determine the sort value.
            $current = $this->query;
            foreach ($searches as [$searchCol, $searchFn]) {
                $this->query = $aggregateQuery->getModel()->newModelQuery();
                try {
                    $searchFn($aggregateQuery->qualifyColumn($searchCol));
                    $aggregateQuery->getQuery()->addNestedWhereQuery($this->query->getQuery());
                } finally {
                    $this->query = $current;
                }
            }
        };

        $this->query->withAggregate(
            [$relation.' as '.$alias => $constraints],
            $columnName,
            $direction === 'asc' ? 'min' : 'max'
        );

        $this->query->getQuery()->afterQuery(static function (Collection $rows) use ($alias): void {
            foreach ($rows as $row) {
                unset($row->{$alias});
            }
        });

        return $alias;
    }
}
