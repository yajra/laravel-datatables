<?php

namespace Yajra\DataTables;

use Closure;
use Exception;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Yajra\DataTables\Processors\DataProcessor;
use Yajra\DataTables\Utilities\Helper;

class CollectionDataTable extends DataTableAbstract
{
    private const REGEX_DEPTH_LIMIT = 100;

    private const REGEX_HEAP_LIMIT_KIB = 1024;

    private const REGEX_MATCH_LIMIT = 10000;

    private const REGEX_PATTERN_MAX_BYTES = 256;

    private const REGEX_REQUEST_MATCH_LIMIT = 1000;

    private const REGEX_SUBJECT_MAX_BYTES = 4096;

    /**
     * Collection object.
     *
     * @var Collection<array-key, array>
     */
    public Collection $original;

    /**
     * The offset of the first record in the full dataset.
     */
    private int $offset = 0;

    /**
     * Columns where the server explicitly allows client regex searches.
     *
     * @var list<string>
     */
    private array $regexColumns = [];

    private int $regexMatches = 0;

    /**
     * CollectionEngine constructor.
     *
     * @param  Collection<array-key, array>  $collection
     */
    public function __construct(public Collection $collection)
    {
        $this->request = app('datatables.request');
        $this->config = app('datatables.config');
        $this->original = $this->collection;
        $this->columns = array_keys($this->serialize($this->collection->first()));
    }

    /**
     * Serialize collection.
     */
    protected function serialize(mixed $collection): array
    {
        return $collection instanceof Arrayable ? $collection->toArray() : (array) $collection;
    }

    /**
     * Can the DataTable engine be created with these parameters.
     *
     * @param  mixed  $source
     * @return bool
     */
    public static function canCreate($source)
    {
        return is_array($source) || $source instanceof Collection;
    }

    /**
     * Factory method, create and return an instance for the DataTable engine.
     *
     * @param  AnonymousResourceCollection|array|Collection<array-key, array>  $source
     * @return static
     */
    public static function create($source)
    {
        if (is_array($source)) {
            $source = new Collection($source);
        }

        return parent::create($source);
    }

    /**
     * Count results.
     */
    public function count(): int
    {
        return $this->collection->count();
    }

    /**
     * Perform column search.
     */
    public function columnSearch(): void
    {
        for ($i = 0, $c = count($this->request->columns()); $i < $c; $i++) {
            $column = $this->getColumnName($i);

            if (is_null($column)) {
                continue;
            }

            if (! $this->request->isColumnSearchable($i) || $this->isBlacklisted($column)) {
                continue;
            }

            $regex = $this->request->isRegex($i) && in_array($column, $this->regexColumns, true);
            $keyword = $this->request->columnKeyword($i);
            $decode = $this->isEscapedForDisplay($column);

            $this->collection = $this->collection->filter(
                function ($row) use ($column, $keyword, $regex, $decode) {
                    $data = $this->serialize($row);

                    $value = Arr::get($data, $column);
                    if (! is_scalar($value) && ! $value instanceof \Stringable) {
                        return false;
                    }

                    $value = $this->toSearchableText($value, $decode);
                    $caseInsensitive = $this->config->isCaseInsensitive();
                    if ($regex) {
                        return $this->matchesRegex($keyword, $value, $caseInsensitive);
                    }

                    if ($caseInsensitive) {
                        return str_contains(Str::lower($value), Str::lower($keyword));
                    }

                    return str_contains($value, $keyword);
                }
            );
        }
    }

    /**
     * Allow bounded client regex searches for specific columns.
     *
     * @param  list<string>|string  $columns
     */
    public function allowRegex(array|string $columns): static
    {
        foreach ((array) $columns as $column) {
            if (! is_string($column) || $column === '') {
                throw new InvalidArgumentException('Regex columns must be non-empty strings.');
            }

            $this->regexColumns[] = $column;
        }

        $this->regexColumns = array_values(array_unique($this->regexColumns));

        return $this;
    }

    /**
     * Match a server-approved client regex within fixed resource limits.
     */
    private function matchesRegex(string $pattern, string $subject, bool $caseInsensitive): bool
    {
        if (strlen($pattern) > self::REGEX_PATTERN_MAX_BYTES) {
            throw new InvalidArgumentException('Regular expression exceeds the maximum pattern length.');
        }

        if (strlen($subject) > self::REGEX_SUBJECT_MAX_BYTES) {
            throw new InvalidArgumentException('Regular expression subject exceeds the maximum length.');
        }

        if ($this->regexMatches >= self::REGEX_REQUEST_MATCH_LIMIT) {
            throw new InvalidArgumentException('Regular expression request match limit exceeded.');
        }

        $this->regexMatches++;
        $delimiter = $this->regexDelimiter($pattern);
        $expression = $delimiter
            .'(*LIMIT_MATCH='.self::REGEX_MATCH_LIMIT.')'
            .'(*LIMIT_DEPTH='.self::REGEX_DEPTH_LIMIT.')'
            .'(*LIMIT_HEAP='.self::REGEX_HEAP_LIMIT_KIB.')'
            .$pattern
            .$delimiter
            .($caseInsensitive ? 'i' : '');
        $matches = @preg_match($expression, $subject);

        if ($matches === false) {
            throw new InvalidArgumentException('Regular expression matching failed.');
        }

        return $matches === 1;
    }

    /**
     * Select a delimiter that cannot be controlled by the client pattern.
     */
    private function regexDelimiter(string $pattern): string
    {
        foreach (['~', '#', '%', '!', ';', '@', '`'] as $delimiter) {
            if (! str_contains($pattern, $delimiter)) {
                return $delimiter;
            }
        }

        throw new InvalidArgumentException('Regular expression contains unsupported delimiters.');
    }

    /**
     * Perform pagination.
     */
    public function paging(): void
    {
        $offset = $this->request->start() - $this->offset;
        $length = $this->request->length() > 0 ? $this->request->length() : 10;

        $this->collection = $this->collection->slice($offset, $length);
    }

    /**
     * Organizes works.
     *
     * @throws Exception
     */
    public function make(bool $mDataSupport = true): JsonResponse
    {
        try {
            $this->validateMinLengthSearch();

            $this->totalRecords = $this->totalCount();

            $results = $this->results();
            $processed = $this->processResults($results, $mDataSupport);
            $output = $this->transform($results, $processed);

            $this->collection = collect($output);
            $this->ordering();
            $this->filterRecords();

            if ($this->skipTotalRecords) {
                $this->totalRecords = $this->filteredRecords;
            }

            $this->paginate();

            $this->revertIndexColumn($mDataSupport);

            return $this->render($this->collection->values()->all());
        } catch (Exception $exception) {
            return $this->errorResponse($exception);
        }
    }

    /**
     * Get results.
     *
     * @return Collection<array-key, array>
     */
    public function results(): Collection
    {
        return $this->collection;
    }

    /**
     * Revert transformed DT_RowIndex back to its original values.
     *
     * @param  bool  $mDataSupport
     */
    private function revertIndexColumn($mDataSupport): void
    {
        if ($this->columnDef['index']) {
            $indexColumn = (string) Config::get('datatables.index_column', 'DT_RowIndex');
            /** @var int|string $index */
            $index = $mDataSupport ? $indexColumn : 0;
            $start = $this->request->start();
            $indexEdits = $mDataSupport ? $this->getIndexColumnEdits($indexColumn) : [];

            $this->collection->transform(function ($data) use ($index, &$start, $mDataSupport, $indexColumn, $indexEdits) {
                $data[$index] = ++$start;

                if ($mDataSupport && $indexEdits !== []) {
                    foreach ($indexEdits as $content) {
                        $data[$indexColumn] = Helper::compileContent($content, $data, $data);
                    }
                }

                return $data;
            });
        }
    }

    /**
     * Get edit templates/callbacks registered for the index column.
     */
    private function getIndexColumnEdits(string $indexColumn): array
    {
        $edits = [];
        foreach ($this->columnDef['edit'] ?? [] as $column) {
            if (($column['name'] ?? null) === $indexColumn) {
                $edits[] = $column['content'];
            }
        }

        return $edits;
    }

    /**
     * Define the offset of the first item of the collection with respect to
     * the FULL dataset the collection was sliced from. It effectively allows the
     * collection to be "pre-sliced".
     *
     * @return static
     */
    public function setOffset(int $offset): self
    {
        $this->offset = $offset;

        return $this;
    }

    /**
     * Perform global search for the given keyword.
     */
    protected function globalSearch(string $keyword): void
    {
        $keyword = $this->config->isCaseInsensitive() ? Str::lower($keyword) : $keyword;

        $columns = [];
        foreach ($this->request->searchableColumnIndex() as $index) {
            $column = $this->getColumnName($index);
            if ($column !== null) {
                $columns[$column] = $this->isEscapedForDisplay($column);
            }
        }

        $this->collection = $this->collection->filter(function ($row) use ($keyword, $columns) {
            $data = $this->serialize($row);
            foreach ($columns as $column => $decode) {
                $value = Arr::get($data, $column);
                if (is_bool($value)) {
                    $value = $value ? '1' : '0';
                } elseif (! is_scalar($value) && ! $value instanceof \Stringable) {
                    continue;
                }

                $value = $this->toSearchableText($value, $decode);
                $value = $this->config->isCaseInsensitive() ? Str::lower($value) : $value;

                if (Str::contains($value, $keyword)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Cast a value to string and undo display escaping when applicable,
     * so the user's raw search keyword can match the original text.
     */
    private function toSearchableText(mixed $value, bool $decode): string
    {
        $value = (string) $value;

        return $decode ? htmlspecialchars_decode($value, ENT_QUOTES) : $value;
    }

    /**
     * Determine whether the column's values were HTML-escaped by the processor.
     * When true, the comparison value is decoded so the user's raw keyword matches.
     *
     * Note: this mirrors the escape/raw logic in DataProcessor::escapeColumns().
     * Raw columns are not decoded and are compared literally. So when
     * editColumn or addColumn returns HTML for a raw column with its text
     * already escaped (e.g. R&amp;D inside a link), a search for R&D does
     * not match it. Htmlable values bypass e() in the processor but are
     * still decoded here when the column is marked for escaping; this is
     * intentional since it yields more intuitive search results.
     *
     * @see DataProcessor::escapeColumns()
     */
    private function isEscapedForDisplay(string $column): bool
    {
        if (isset($this->transformer)) {
            return false;
        }

        $definition = $this->getColumnsDefinition();
        $escape = $definition['escape'] ?? [];

        return ($escape === '*' || in_array($column, (array) $escape, true))
            && ! in_array($column, $definition['raw'] ?? [], true);
    }

    /**
     * Perform default query orderBy clause.
     */
    protected function defaultOrdering(): void
    {
        $criteria = $this->request->orderableColumns();
        if (! empty($criteria)) {
            $sorter = $this->getSorter($criteria);

            $this->collection = $this->collection->sort($sorter);
        }
    }

    /**
     * Get array sorter closure.
     */
    protected function getSorter(array $criteria): Closure
    {
        // The column names are resolved once instead of on every comparison,
        // as sorting calls the sorter n log n times.
        $criteria = array_map(fn ($orderable) => [
            'column' => $this->getColumnName($orderable['column']),
            'direction' => $orderable['direction'],
        ], $criteria);

        return function ($a, $b) use ($criteria) {
            foreach ($criteria as $orderable) {
                $column = $orderable['column'];
                $direction = $orderable['direction'];
                if ($direction === 'desc') {
                    $first = $b;
                    $second = $a;
                } else {
                    $first = $a;
                    $second = $b;
                }

                $firstValue = Arr::get($first, $column);
                $secondValue = Arr::get($second, $column);

                if (is_numeric($firstValue) && is_numeric($secondValue)) {
                    $cmp = $firstValue <=> $secondValue;
                } elseif ($this->config->isCaseInsensitive()) {
                    $cmp = strnatcasecmp($firstValue ?? '', $secondValue ?? '');
                } else {
                    $cmp = strnatcmp($firstValue ?? '', $secondValue ?? '');
                }
                if ($cmp != 0) {
                    return $cmp;
                }
            }

            // all elements were equal
            return 0;
        };
    }

    /**
     * Resolve callback parameter instance.
     *
     * @return array<int|string, mixed>
     */
    protected function resolveCallbackParameter(): array
    {
        return [$this, false];
    }
}
