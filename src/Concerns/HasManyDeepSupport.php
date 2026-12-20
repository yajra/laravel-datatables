<?php

namespace Yajra\DataTables\Concerns;

use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;

trait HasManyDeepSupport
{
    /**
     * Use the relation's existence query so every intermediate key, constraint
     * and soft-delete scope is applied without multiplying parent rows.
     */
    protected function filterRelationColumn(string $column, callable $filter): void
    {
        $deep = $this->deepRelationColumn($column);
        if ($deep === null) {
            parent::filterRelationColumn($column, $filter);

            return;
        }

        [$relation, $attribute] = $deep;
        $this->query->whereHas($relation, function (EloquentBuilder $query) use ($filter, $attribute) {
            $table = clone $this;
            $table->query = $query;
            $filter($table, $query->getModel()->qualifyColumn($attribute));
        });
    }

    protected function applyCustomOrdering(array $orderable): bool
    {
        if (parent::applyCustomOrdering($orderable)) {
            return true;
        }

        $deep = $this->deepRelationColumn($orderable['name']);
        if ($deep === null) {
            return false;
        }

        [$relation, $attribute] = $deep;
        $direction = $orderable['direction'];
        $alias = '__dt_order_'.Str::random(12);
        $this->query->withAggregate($relation.' as '.$alias, $attribute, $direction === 'asc' ? 'min' : 'max');
        $this->query->getQuery()->afterQuery(static function (Collection $rows) use ($alias): void {
            foreach ($rows as $row) {
                unset($row->{$alias});
            }
        });

        if ($this->nullsLast) {
            $this->query->orderByRaw($this->getNullsLastSql($alias, $direction));
        } else {
            $this->query->orderBy($alias, $direction);
        }

        return true;
    }

    /**
     * @return array{string, string}|null
     */
    private function deepRelationColumn(string $column): ?array
    {
        if (substr_count($column, '.') !== 1 || ! class_exists(HasManyDeep::class)) {
            return null;
        }

        [$name, $attribute] = explode('.', $column);
        $relation = $this->resolveRelationName((string) preg_replace('/\[[^\]]*+\]/', '', $name));
        if ($this->isNotEagerLoaded($relation) || ! $this->query->getRelation($relation) instanceof HasManyDeep) {
            return null;
        }

        return [$relation, $attribute];
    }
}
