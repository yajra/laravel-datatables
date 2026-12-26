<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\ApiResourceDataTable;
use Yajra\DataTables\CollectionDataTable;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\Facades\DataTables as DatatablesFacade;
use Yajra\DataTables\Tests\Http\Resources\UserResource;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class CollectionDataTableTest extends TestCase
{
    use DatabaseTransactions;

    private const LITERAL_PATTERN = 'Record-[12]';

    #[Test]
    public function it_returns_all_records_when_no_parameters_is_passed()
    {
        $crawler = $this->call('GET', '/collection/users');
        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);
    }

    #[Test]
    public function it_returns_zero_filtered_records_on_empty_collection()
    {
        $crawler = $this->call('GET', '/collection/empty');
        $crawler->assertExactJson([
            'data' => [],
            'draw' => 0,
            'input' => [],
            'recordsTotal' => 0,
            'recordsFiltered' => 0,
        ]);
    }

    #[Test]
    public function it_can_skip_total_records_count_with_filter_and_pagination_applied()
    {
        $crawler = $this->call('GET', '/collection/skip-total-records', [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record 1'],
            'start' => 0,
            'length' => 3,
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 11,
            'recordsFiltered' => 11,
        ]);
        $crawler->assertJsonCount(3, 'data');
    }

    #[Test]
    #[TestWith([true, 'R&D'])]
    #[TestWith([true, "O'Neil"])]
    #[TestWith([true, '<West>'])]
    #[TestWith([false, 'R&D'])]
    #[TestWith([false, "O'Neil"])]
    #[TestWith([false, '<West>'])]
    public function it_matches_unescaped_text_and_keeps_the_escaped_response(bool $global, string $keyword): void
    {
        request()->merge([
            'columns' => [['data' => 'name', 'search' => ['value' => $global ? '' : $keyword]]],
            'search' => ['value' => $global ? $keyword : ''],
        ]);

        $rows = collect([['name' => $keyword], ['name' => e($keyword)]]);
        $result = app('datatables')->collection($rows)->toArray();

        $this->assertSame(1, $result['recordsFiltered']);
        $this->assertSame([['name' => e($keyword)]], $result['data']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function it_keeps_literal_entities_in_unescaped_columns(bool $raw): void
    {
        request()->merge(['columns' => [['data' => 'name']], 'search' => ['value' => 'R&D']]);
        $table = app('datatables')->collection(collect([['name' => 'R&D'], ['name' => 'R&amp;D']]));
        $raw ? $table->rawColumns(['name']) : $table->escapeColumns([]);

        $this->assertSame([['name' => 'R&D']], $table->toArray()['data']);
    }

    #[Test]
    public function it_can_perform_global_search()
    {
        $crawler = $this->call('GET', '/collection/users', [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record 19'],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);
    }

    #[Test]
    public function it_can_perform_global_search_on_non_string_values()
    {
        config()->set('app.debug', false);
        request()->merge([
            'columns' => [
                ['data' => 'id', 'name' => 'id', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => '19'],
            'start' => 0,
            'length' => 10,
            'draw' => 1,
        ]);

        $collection = collect([
            ['id' => 1],
            ['id' => 19],
            ['id' => 200],
        ]);

        $dataTable = app('datatables')->collection($collection);
        /** @var JsonResponse $response */
        $response = $dataTable->toJson();

        $this->assertEquals([
            'draw' => 1,
            'recordsTotal' => 3,
            'recordsFiltered' => 1,
            'data' => [
                ['id' => 19],
            ],
        ], $response->getData(true));
    }

    #[Test]
    public function it_treats_client_regex_as_literal_without_server_opt_in()
    {
        config()->set('app.debug', false);
        request()->merge([
            'columns' => [[
                'data' => 'name',
                'name' => 'name',
                'searchable' => 'true',
                'search' => ['value' => self::LITERAL_PATTERN, 'regex' => 'true'],
            ]],
            'start' => 0,
            'length' => 10,
            'draw' => 1,
        ]);

        $collection = collect([
            ['name' => 'Record-1'],
            ['name' => 'Record-2'],
            ['name' => self::LITERAL_PATTERN],
        ]);

        $response = app('datatables')->collection($collection)->toJson();

        $this->assertSame([
            'draw' => 1,
            'recordsTotal' => 3,
            'recordsFiltered' => 1,
            'data' => [
                ['name' => self::LITERAL_PATTERN],
            ],
        ], $response->getData(true));
    }

    #[Test]
    public function it_allows_bounded_regex_for_server_approved_columns()
    {
        config()->set('app.debug', false);
        config()->set('datatables.search.case_insensitive', true);
        request()->merge([
            'columns' => [[
                'data' => 'name',
                'name' => 'name',
                'searchable' => 'true',
                'search' => ['value' => '^record-[12]$', 'regex' => 'true'],
            ]],
            'start' => 0,
            'length' => 10,
            'draw' => 1,
        ]);

        $collection = collect([
            ['name' => 'Record-1'],
            ['name' => 'Record-2'],
            ['name' => 'Record-12'],
        ]);

        $response = app('datatables')->collection($collection)->allowRegex('name')->toJson();

        $this->assertSame([
            'draw' => 1,
            'recordsTotal' => 3,
            'recordsFiltered' => 2,
            'data' => [
                ['name' => 'Record-1'],
                ['name' => 'Record-2'],
            ],
        ], $response->getData(true));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function it_skips_null_and_missing_values_in_approved_regex_searches(bool $caseInsensitive): void
    {
        config()->set('datatables.search.case_insensitive', $caseInsensitive);
        request()->merge([
            'columns' => [[
                'data' => 'name',
                'search' => ['value' => '^Ada$|^$', 'regex' => 'true'],
            ]],
        ]);

        $rows = collect([['name' => null], ['other' => 'Ada'], ['name' => 'Ada'], ['name' => '']]);
        $result = app('datatables')->collection($rows)->allowRegex('name')->toArray();

        $this->assertSame(2, $result['recordsFiltered']);
        $this->assertSame(['Ada', ''], array_column($result['data'], 'name'));
    }

    #[Test]
    public function it_stops_regex_search_when_pcre_reaches_a_resource_limit()
    {
        request()->merge([
            'columns' => [[
                'data' => 'name',
                'name' => 'name',
                'searchable' => 'true',
                'search' => ['value' => '^(a+)+$', 'regex' => 'true'],
            ]],
        ]);

        $collection = collect([
            ['name' => str_repeat('a', 4000).'!'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Regular expression matching failed.');

        app('datatables')->collection($collection)->allowRegex('name')->columnSearch();
    }

    #[Test]
    public function it_disables_client_regex_for_api_resources_by_default()
    {
        config()->set('app.debug', false);
        request()->merge([
            'columns' => [[
                'data' => 'name',
                'name' => 'name',
                'searchable' => 'true',
                'search' => ['value' => '^Record-[12]$', 'regex' => 'true'],
            ]],
            'start' => 0,
            'length' => 10,
            'draw' => 1,
        ]);

        $resourceCollection = UserResource::collection(User::query()->orderBy('id')->limit(2)->get());
        $response = app('datatables')->resource($resourceCollection)->toJson();

        $this->assertSame(2, $response->getData(true)['recordsTotal']);
        $this->assertSame(0, $response->getData(true)['recordsFiltered']);
        $this->assertSame([], $response->getData(true)['data']);
    }

    #[Test]
    public function it_resolves_api_resources_before_processing_rows()
    {
        config()->set('app.debug', false);
        request()->merge([
            'columns' => [
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'start' => 0,
            'length' => 1,
            'draw' => 1,
        ]);

        $resourceCollection = UserResource::collection(User::query()->orderBy('id')->limit(1)->get());

        $dataTable = app('datatables')->resource($resourceCollection);
        /** @var JsonResponse $response */
        $response = $dataTable->toJson();
        $json = $response->getData(true);

        $this->assertInstanceOf(ApiResourceDataTable::class, $dataTable);
        $this->assertSame([
            'email' => 'Email-1@example.com',
            'name' => 'Record-1',
        ], $json['data'][0]);
        $this->assertArrayNotHasKey('id', $json['data'][0]);
    }

    #[Test]
    public function it_accepts_a_model_collection_using_of_factory()
    {
        $dataTable = DataTables::of(User::all());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(CollectionDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_collection_using_of_factory()
    {
        $dataTable = DataTables::of(collect());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(CollectionDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_model_collection_using_facade()
    {
        $dataTable = DatatablesFacade::of(User::all());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(CollectionDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_collection_using_facade()
    {
        $dataTable = DatatablesFacade::of(collect());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(CollectionDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_model_using_ioc_container()
    {
        $dataTable = app('datatables')->collection(User::all());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(CollectionDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_can_sort_case_insensitive_strings()
    {
        config()->set('app.debug', false);
        request()->merge([
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'order' => [['column' => 0, 'dir' => 'asc']],
            'start' => 0,
            'length' => 10,
            'draw' => 1,
        ]);

        $collection = collect([
            ['name' => 'ABC'],
            ['name' => 'BCD'],
            ['name' => 'ZXY'],
            ['name' => 'aaa'],
            ['name' => 'bbb'],
            ['name' => 'zzz'],
        ]);

        $dataTable = app('datatables')->collection($collection);
        /** @var JsonResponse $response */
        $response = $dataTable->toJson();

        $this->assertEquals([
            'draw' => 1,
            'recordsTotal' => 6,
            'recordsFiltered' => 6,
            'data' => [
                ['name' => 'aaa'],
                ['name' => 'ABC'],
                ['name' => 'bbb'],
                ['name' => 'BCD'],
                ['name' => 'ZXY'],
                ['name' => 'zzz'],
            ],
        ], $response->getData(true));
    }

    #[Test]
    public function it_can_sort_numeric_strings()
    {
        config()->set('app.debug', false);
        request()->merge([
            'columns' => [
                ['data' => 'amount', 'name' => 'amount', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'order' => [['column' => 0, 'dir' => 'asc']],
            'start' => 0,
            'length' => 10,
            'draw' => 1,
        ]);

        $collection = collect([
            ['amount' => '12'],
            ['amount' => '7'],
            ['amount' => '-8'],
            ['amount' => '0'],
            ['amount' => '-3'],
            ['amount' => '8'],
        ]);

        $dataTable = app('datatables')->collection($collection);
        /** @var JsonResponse $response */
        $response = $dataTable->toJson();

        $this->assertEquals([
            'draw' => 1,
            'recordsTotal' => 6,
            'recordsFiltered' => 6,
            'data' => [
                ['amount' => '-8'],
                ['amount' => '-3'],
                ['amount' => '0'],
                ['amount' => '7'],
                ['amount' => '8'],
                ['amount' => '12'],
            ],
        ], $response->getData(true));
    }

    #[Test]
    public function it_accepts_a_model_using_ioc_container_factory()
    {
        $dataTable = app('datatables')->of(User::all());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(CollectionDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_can_search_on_added_columns()
    {
        config()->set('app.debug', false);
        request()->merge([
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'foo',  'name' => 'foo', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'order' => [['column' => 0, 'dir' => 'asc']],
            'start' => 0,
            'search' => [
                'value' => 'bar aaa',
            ],
            'length' => 10,
            'draw' => 1,
        ]);

        $collection = collect([
            ['name' => 'ABC'],
            ['name' => 'BCD'],
            ['name' => 'ZXY'],
            ['name' => 'aaa'],
            ['name' => 'bbb'],
            ['name' => 'zzz'],
        ]);

        $dataTable = app('datatables')->collection($collection);
        /** @var JsonResponse $response */
        $response = $dataTable->addColumn('foo', 'bar {{$name}}')->toJson();

        $this->assertEquals([
            'draw' => 1,
            'recordsTotal' => 6,
            'recordsFiltered' => 1,
            'data' => [
                ['name' => 'aaa', 'foo' => 'bar aaa'],
            ],
        ], $response->getData(true));
    }

    #[Test]
    public function it_can_edit_auto_index_column()
    {
        config()->set('app.debug', false);
        request()->merge([
            'columns' => [
                ['data' => 'DT_RowIndex', 'name' => 'index', 'searchable' => 'false', 'orderable' => 'false'],
                ['data' => 'id', 'name' => 'id', 'searchable' => 'false', 'orderable' => 'false'],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'order' => [['column' => 2, 'dir' => 'desc']],
            'start' => 0,
            'length' => 10,
            'draw' => 1,
        ]);

        $collection = collect([
            ['id' => 1, 'name' => 'Alpha'],
            ['id' => 2, 'name' => 'Beta'],
        ]);

        $dataTable = app('datatables')->collection($collection);
        /** @var JsonResponse $response */
        $response = $dataTable
            ->addIndexColumn()
            ->editColumn('DT_RowIndex', 'Row {{$DT_RowIndex}}')
            ->toJson();

        $json = $response->getData(true);

        $this->assertSame('Beta', $json['data'][0]['name']);
        $this->assertSame('Row 1', $json['data'][0]['DT_RowIndex']);
        $this->assertSame('Row 2', $json['data'][1]['DT_RowIndex']);
    }

    #[Test]
    public function it_accepts_array_data_source()
    {
        $source = [
            ['id' => 1, 'name' => 'foo'],
            ['id' => 2, 'name' => 'bar'],
        ];
        $dataTable = app('datatables')->of($source);
        $response = $dataTable->toJson();
        $this->assertInstanceOf(CollectionDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['router']->get('/collection/users', fn (DataTables $datatables) => $datatables->collection(User::all())->toJson());

        $this->app['router']->get('/collection/empty', fn (DataTables $datatables) => $datatables->collection([])->toJson());

        $this->app['router']->get('/collection/skip-total-records', fn (DataTables $datatables) => $datatables->collection(User::all())->skipTotalRecords()->toJson());
    }
}
