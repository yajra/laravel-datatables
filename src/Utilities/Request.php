<?php

namespace Yajra\DataTables\Utilities;

use Illuminate\Http\Request as BaseRequest;
use Illuminate\Support\Facades\Config;

/**
 * @mixin BaseRequest
 */
class Request
{
    /**
     * Flag to ignore the configured maximum length.
     */
    protected bool $ignoreMaxLength = false;

    /**
     * Proxy non-existing method calls to base request class.
     *
     * @param  string  $name
     * @param  array  $arguments
     * @return mixed
     */
    public function __call($name, $arguments)
    {
        $callback = [request(), $name];
        if (is_callable($callback)) {
            return call_user_func_array($callback, $arguments);
        }
    }

    /**
     * Determine if an attribute exists on the base request.
     *
     * @param  string  $name
     */
    public function __isset($name): bool
    {
        return isset(request()->$name);
    }

    /**
     * Get attributes from request instance.
     *
     * @param  string  $name
     * @return mixed
     */
    public function __get($name)
    {
        return request()->__get($name);
    }

    /**
     * Get all columns request input.
     */
    public function columns(): array
    {
        return (array) request()->input('columns');
    }

    /**
     * Check if DataTables is searchable.
     */
    public function isSearchable(): bool
    {
        return request()->input('search.value') != '';
    }

    /**
     * Check if DataTables must uses regular expressions.
     */
    public function isRegex(int $index): bool
    {
        return request()->input("columns.$index.search.regex") === 'true';
    }

    /**
     * Get orderable columns.
     */
    public function orderableColumns(): array
    {
        if (! $this->isOrderable()) {
            return [];
        }

        $orderable = [];
        for ($i = 0, $c = count((array) request()->input('order')); $i < $c; $i++) {
            /** @var int $order_col */
            $order_col = request()->input("order.$i.column");

            /** @var string $direction */
            $direction = request()->input("order.$i.dir");

            $order_dir = $direction && strtolower($direction) === 'asc' ? 'asc' : 'desc';
            if ($this->isColumnOrderable($order_col)) {
                $orderable[] = ['column' => $order_col, 'direction' => $order_dir];
            }
        }

        return $orderable;
    }

    /**
     * Check if DataTables ordering is enabled.
     */
    public function isOrderable(): bool
    {
        return request()->input('order') && count((array) request()->input('order')) > 0;
    }

    /**
     * Check if a column is orderable.
     */
    public function isColumnOrderable(int $index): bool
    {
        return request()->input("columns.$index.orderable", 'true') == 'true';
    }

    /**
     * Get searchable column indexes.
     *
     * @return array
     */
    public function searchableColumnIndex()
    {
        $searchable = [];
        $columns = (array) request()->input('columns');
        for ($i = 0, $c = count($columns); $i < $c; $i++) {
            if ($this->isColumnSearchable($i, false)) {
                $searchable[] = $i;
            }
        }

        return $searchable;
    }

    /**
     * Check if a column is searchable.
     */
    public function isColumnSearchable(int $i, bool $column_search = true): bool
    {
        if ($column_search) {
            return
                (
                    request()->input("columns.$i.searchable", 'true') === 'true'
                    ||
                    request()->input("columns.$i.searchable", 'true') === true
                )
                && $this->columnKeyword($i) != '';
        }

        return
            request()->input("columns.$i.searchable", 'true') === 'true'
            ||
            request()->input("columns.$i.searchable", 'true') === true;
    }

    /**
     * Get column's search value.
     */
    public function columnKeyword(int $index): string
    {
        /** @var string $keyword */
        $keyword = request()->input("columns.$index.search.value") ?? '';

        return $this->prepareKeyword($keyword);
    }

    public function columnControl(int $index): array
    {
        $columnControl = request()->array("columns.$index.columnControl");

        if (isset($columnControl['search']) && is_array($columnControl['search'])) {
            $columnControl['search'] = $this->prepareColumnControlSearch($columnControl['search']);
        }

        return $columnControl;
    }

    public function columnControlSearch(int $index): array
    {
        return $this->prepareColumnControlSearch(request()->array("columns.$index.columnControl.search"));
    }

    protected function prepareColumnControlSearch(array $search): array
    {
        if (array_key_exists('value', $search)) {
            $search['value'] = $this->prepareKeyword($search['value'] ?? '');
        }

        return $search;
    }

    /**
     * Prepare keyword string value.
     */
    protected function prepareKeyword(float|array|int|string $keyword): string
    {
        if (is_array($keyword)) {
            return implode(' ', $keyword);
        }

        return (string) $keyword;
    }

    /**
     * Get global search keyword.
     */
    public function keyword(): string
    {
        /** @var string $keyword */
        $keyword = request()->input('search.value') ?? '';

        return $this->prepareKeyword($keyword);
    }

    /**
     * Get column name by index.
     */
    public function columnName(int $i): ?string
    {
        /** @var string[] $column */
        $column = request()->input("columns.$i");

        return (isset($column['name']) && $column['name'] != '') ? $column['name'] : $column['data'];
    }

    /**
     * Check if DataTables allow pagination.
     */
    public function isPaginationable(): bool
    {
        // A maximum length is enforced on every request, including the ones
        // asking for all the records by not sending any length at all.
        if ($this->maxLength() > 0) {
            return true;
        }

        return ! is_null(request()->input('start')) &&
            ! is_null(request()->input('length')) &&
            request()->input('length') != -1;
    }

    public function getBaseRequest(): BaseRequest
    {
        return request();
    }

    /**
     * Get starting record value.
     */
    public function start(): int
    {
        $start = request()->input('start', 0);

        return is_numeric($start) ? intval($start) : 0;
    }

    /**
     * Get per page length.
     */
    public function length(): int
    {
        $maxLength = $this->maxLength();
        $length = request()->input('length');

        if ($maxLength > 0 && is_null($length)) {
            return $maxLength;
        }

        $length = is_numeric($length) ? intval($length) : 10;

        if ($maxLength > 0 && ($length < 1 || $length > $maxLength)) {
            return $maxLength;
        }

        return $length;
    }

    /**
     * Get the maximum number of records that can be requested per page.
     */
    public function maxLength(): int
    {
        if ($this->ignoreMaxLength) {
            return 0;
        }

        $maxLength = Config::get('datatables.max_length');

        return is_numeric($maxLength) ? intval($maxLength) : 0;
    }

    /**
     * Ignore the configured maximum length.
     *
     * Needed when all the records are wanted no matter the configured maximum,
     * e.g. when exporting every filtered record.
     *
     * @return $this
     */
    public function ignoreMaxLength(): static
    {
        $this->ignoreMaxLength = true;

        return $this;
    }

    /**
     * Get draw request.
     */
    public function draw(): int
    {
        $draw = request()->input('draw', 0);

        return is_numeric($draw) ? intval($draw) : 0;
    }
}
