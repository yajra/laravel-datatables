<?php

namespace Yajra\DataTables\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\Facades\DataTables as DatatablesFacade;
use Yajra\DataTables\QueryDataTable;
use Yajra\DataTables\Tests\Formatters\DateFormatter;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class QueryDataTableTest extends TestCase
{
    use DatabaseTransactions;

    private const FILTER_COLUMN_ROUTE = '/query/filterColumn';

    private const FILTER_COLUMN_QUERY_CONSTRAINT = '"1" = ?';

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function it_passes_literal_search_terms_to_filter_column(bool $global): void
    {
        $keyword = "O'Neil&R";
        User::query()->whereKey(1)->update(['name' => $keyword]);
        request()->merge([
            'columns' => [['data' => 'name', 'search' => ['value' => $global ? '' : $keyword]]],
            'search' => ['value' => $global ? $keyword : ''],
        ]);

        $table = app('datatables')->query(DB::table('users'))
            ->filterColumn('name', fn (Builder $query, string $term) => $query->where('name', '=', $term));

        $result = $table->toArray();

        $this->assertSame([$keyword], $table->getQuery()->getBindings());
        $this->assertSame(1, $result['recordsFiltered']);
        $this->assertSame(e($keyword), $result['data'][0]['name']);
    }

    #[Test]
    public function it_can_set_total_records()
    {
        $crawler = $this->call('GET', '/set-total-records');
        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 10,
            'recordsFiltered' => 10,
        ]);
    }

    #[Test]
    public function it_can_set_zero_total_records()
    {
        $crawler = $this->call('GET', '/zero-total-records');
        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 0,
            'recordsFiltered' => 0,
        ]);
    }

    #[Test]
    public function it_can_set_total_filtered_records()
    {
        $crawler = $this->call('GET', '/set-filtered-records');
        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 10,
        ]);
    }

    #[Test]
    public function it_returns_all_records_when_no_parameters_is_passed()
    {
        DB::enableQueryLog();

        $crawler = $this->call('GET', '/query/users');
        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        DB::disableQueryLog();
        $queryLog = DB::getQueryLog();

        $this->assertCount(2, $queryLog);
    }

    #[Test]
    public function it_can_perform_global_search()
    {
        $crawler = $this->call('GET', '/query/users', [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record-19'],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);
    }

    #[Test]
    public function it_can_skip_total_records_count_query()
    {
        DB::enableQueryLog();

        $crawler = $this->call('GET', '/skip-total-records');
        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        DB::disableQueryLog();
        $queryLog = DB::getQueryLog();

        $this->assertCount(2, $queryLog);
    }

    #[Test]
    public function it_can_skip_total_records_count_query_with_filter_applied()
    {
        DB::enableQueryLog();

        $crawler = $this->call('GET', '/skip-total-records', [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record-19'],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 1,
            'recordsFiltered' => 1,
        ]);

        DB::disableQueryLog();
        $queryLog = DB::getQueryLog();

        $this->assertCount(2, $queryLog);
    }

    #[Test]
    public function it_can_perform_multiple_term_global_search()
    {
        $crawler = $this->call('GET', '/query/users', [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record-19 Email-19'],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);
    }

    #[Test]
    public function it_accepts_a_query_using_of_factory()
    {
        $dataTable = DataTables::of(DB::table('users'));
        $response = $dataTable->toJson();
        $this->assertInstanceOf(QueryDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_query_using_facade()
    {
        $dataTable = DatatablesFacade::of(DB::table('users'));
        $response = $dataTable->toJson();
        $this->assertInstanceOf(QueryDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_query_using_facade_query_method()
    {
        $dataTable = DatatablesFacade::query(DB::table('users'));
        $response = $dataTable->toJson();
        $this->assertInstanceOf(QueryDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_query_using_ioc_container()
    {
        $dataTable = app('datatables')->query(DB::table('users'));
        $response = $dataTable->toJson();
        $this->assertInstanceOf(QueryDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_query_using_ioc_container_factory()
    {
        $dataTable = app('datatables')->of(DB::table('users'));
        $response = $dataTable->toJson();
        $this->assertInstanceOf(QueryDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_does_not_allow_search_on_added_columns()
    {
        $crawler = $this->call('GET', '/query/addColumn', [
            'columns' => [
                ['data' => 'foo', 'name' => 'foo', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record-19'],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);
    }

    #[Test]
    public function it_returns_only_the_selected_columns()
    {
        $json = $this->call('GET', '/query/only')->json();
        $this->assertArrayNotHasKey('id', $json['data'][0]);
        $this->assertArrayHasKey('name', $json['data'][0]);
    }

    #[Test]
    public function it_edit_only_the_selected_columns_after_using_edit_only_selected_columns()
    {
        $json = $this->call('GET', '/query/edit-columns', [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ])->json();

        $this->assertEquals('edited', $json['data'][0]['name']);
        $this->assertEquals('edited', $json['data'][0]['id']);
        $this->assertNotEquals('edited', $json['data'][0]['email']);
    }

    #[Test]
    public function it_does_not_allow_raw_html_on_added_columns()
    {
        $json = $this->call('GET', '/query/xss-add')->json();
        $this->assertNotEquals('<a href="#">Allowed</a>', $json['data'][0]['foo']);
        $this->assertNotEquals('<a href="#">Allowed</a>', $json['data'][0]['bar']);
    }

    #[Test]
    public function it_does_not_allow_raw_html_on_edited_columns()
    {
        $json = $this->call('GET', '/query/xss-edit')->json();
        $this->assertNotEquals('<a href="#">Allowed</a>', $json['data'][0]['name']);
        $this->assertNotEquals('<a href="#">Allowed</a>', $json['data'][0]['email']);
    }

    #[Test]
    public function it_allows_raw_html_on_specified_columns()
    {
        $json = $this->call('GET', '/query/xss-raw')->json();
        $this->assertNotEquals('<a href="#">Allowed</a>', $json['data'][0]['foo']);
        $this->assertEquals('<a href="#">Allowed</a>', $json['data'][0]['name']);
        $this->assertEquals('<a href="#">Allowed</a>', $json['data'][0]['email']);
    }

    #[Test]
    public function it_can_return_auto_index_column()
    {
        $crawler = $this->call('GET', '/query/indexColumn', [
            'columns' => [
                ['data' => 'DT_RowIndex', 'name' => 'index', 'searchable' => 'false', 'orderable' => 'false'],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record-19'],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);

        $this->assertArrayHasKey('DT_RowIndex', $crawler->json()['data'][0]);
    }

    #[Test]
    public function it_can_edit_auto_index_column()
    {
        $crawler = $this->call('GET', '/query/indexColumn/edit', [
            'columns' => [
                ['data' => 'DT_RowIndex', 'name' => 'index', 'searchable' => 'false', 'orderable' => 'false'],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record-19'],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);

        $this->assertSame('<a href="/users/19">1</a>', $crawler->json()['data'][0]['DT_RowIndex']);
    }

    #[Test]
    public function it_allows_search_on_added_column_with_custom_filter_handler()
    {
        $crawler = $this->call('GET', self::FILTER_COLUMN_ROUTE, [
            'columns' => [
                ['data' => 'foo', 'name' => 'foo', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => 'Record-19'],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);

        $queries = $crawler->json()['queries'];
        $this->assertStringContainsString(self::FILTER_COLUMN_QUERY_CONSTRAINT, $queries[1]['query']);
    }

    #[Test]
    public function it_prepares_column_control_search_arrays_for_custom_filter_handler()
    {
        $crawler = $this->call('GET', self::FILTER_COLUMN_ROUTE, [
            'columns' => [
                [
                    'data' => 'foo',
                    'name' => 'foo',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'columnControl' => [
                        'search' => [
                            'value' => ['Record-19'],
                            'logic' => 'equal',
                            'type' => 'text',
                        ],
                    ],
                ],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]);

        $crawler->assertOk();
        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 0,
        ]);

        $queries = $crawler->json()['queries'];
        $this->assertStringContainsString(self::FILTER_COLUMN_QUERY_CONSTRAINT, $queries[1]['query']);
        $this->assertSame(['Record-19'], $queries[1]['bindings']);
    }

    #[Test]
    public function it_applies_column_control_list_for_custom_filter_handler()
    {
        $crawler = $this->call('GET', self::FILTER_COLUMN_ROUTE, [
            'columns' => [
                [
                    'data' => 'foo',
                    'name' => 'foo',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'columnControl' => [
                        'list' => ['Record-19'],
                        'search' => [
                            'value' => ['ignored'],
                            'logic' => 'equal',
                            'type' => 'text',
                        ],
                    ],
                ],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]);

        $crawler->assertOk();

        $queries = $crawler->json()['queries'];
        $this->assertStringContainsString(self::FILTER_COLUMN_QUERY_CONSTRAINT, $queries[1]['query']);
        $this->assertSame(['Record-19'], $queries[1]['bindings']);
    }

    #[Test]
    public function it_returns_search_panes_options()
    {
        $crawler = $this->call('GET', '/query/search-panes');

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
            'searchPanes' => [
                'options' => [
                    'id' => [],
                ],
            ],
        ]);

        $options = $crawler->json()['searchPanes']['options'];

        $this->assertEquals(count($options['id']), 20);
    }

    #[Test]
    public function it_performs_search_using_search_panes()
    {
        $crawler = $this->call('GET', '/query/search-panes', [
            'searchPanes' => [
                'id' => [1, 2],
            ],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 2,
        ]);
    }

    #[Test]
    public function it_ignores_search_panes_for_unregistered_columns()
    {
        $crawler = $this->call('GET', '/query/search-panes', [
            'searchPanes' => [
                'email' => ['foo@example.com'],
            ],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);
    }

    #[Test]
    public function it_allows_column_search_added_column_with_custom_filter_handler()
    {
        $crawler = $this->call('GET', '/query/blacklisted-filter', [
            'columns' => [
                [
                    'data' => 'foo',
                    'name' => 'foo',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => 'Record-1'],
                ],
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
            ],
            'search' => ['value' => ''],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);
    }

    #[Test]
    public function it_can_return_formatted_columns()
    {
        $crawler = $this->call('GET', '/query/formatColumn');

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $user = DB::table('users')->find(1);
        $data = $crawler->json('data')[0];

        $this->assertTrue(isset($data['created_at']));
        $this->assertTrue(isset($data['created_at_formatted']));

        $this->assertEquals($user->created_at, $data['created_at']);
        $this->assertEquals(Carbon::parse($user->created_at)->format('Y-m-d'), $data['created_at_formatted']);
    }

    #[Test]
    public function it_can_return_added_column_with_dependency_injection()
    {
        $crawler = $this->call('GET', '/closure-di');

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $user = DB::table('users')->find(1);
        $data = $crawler->json('data')[0];

        $this->assertTrue(isset($data['name']));
        $this->assertTrue(isset($data['name_di']));

        $this->assertEquals($user->name.'_di', $data['name_di']);
    }

    #[Test]
    #[TestWith(['title', '"posts"."title"'])] // column from base table wildcard posts.*
    #[TestWith(['email', '"users"."email"'])] // column from join table added to select without alias
    #[TestWith(['alias_field_with_as', '"alias_field_with_as"'])]
    #[TestWith(['alias_field_without_as', '"alias_field_without_as"'])]
    #[TestWith(['alias_expression_with_as', '"alias_expression_with_as"'])]
    #[TestWith(['alias_expression_without_as', '"alias_expression_without_as"'])]
    #[TestWith(['alias_case_with_as', '"alias_case_with_as"'])]
    #[TestWith(['alias_case_without_as', '"alias_case_without_as"'])]
    #[TestWith(['sub_query', '"sub_query"'])]
    public function it_can_detect_column_alias(string $column, string $expected)
    {
        DB::enableQueryLog();

        $crawler = $this->call('GET', '/query/aliases', [
            'columns' => [
                ['data' => $column, 'name' => $column, 'orderable' => 'true'],
            ],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $crawler->assertJsonStructure([
            'draw',
            'recordsTotal',
            'recordsFiltered',
        ]);

        DB::disableQueryLog();
        $queryLog = DB::getQueryLog();

        $this->assertCount(2, $queryLog);

        $sql = end($queryLog)['query'];
        $this->assertStringContainsString("order by $expected asc", $sql);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $router = $this->app['router'];

        $router->get('/query/users', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))->toJson());

        $router->get('/query/formatColumn', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->formatColumn('created_at', new DateFormatter('Y-m-d'))
            ->toJson());

        $router->get('/query/addColumn', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addColumn('foo', 'bar')
            ->toJson());

        $router->get('/query/indexColumn', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addIndexColumn()
            ->toJson());

        $router->get('/query/indexColumn/edit', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addIndexColumn()
            ->editColumn('DT_RowIndex', '<a href="/users/{{$id}}">{{$DT_RowIndex}}</a>')
            ->rawColumns(['DT_RowIndex'])
            ->toJson());

        $router->get(self::FILTER_COLUMN_ROUTE, fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addColumn('foo', 'bar')
            ->filterColumn('foo', function (Builder $builder, $keyword) {
                $builder->where('1', $keyword);
            })
            ->toJson());

        $router->get('/query/blacklisted-filter', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addColumn('foo', 'bar')
            ->filterColumn('foo', function (Builder $builder, $keyword) {
                $builder->where('name', $keyword);
            })
            ->blacklist(['foo'])
            ->toJson());

        $router->get('/query/only', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addColumn('foo', 'bar')
            ->only(['name'])
            ->toJson());

        $router->get('/query/edit-columns', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->editColumn('id', fn () => 'edited')
            ->editOnlySelectedColumns()
            ->editColumn('name', fn () => 'edited')
            ->editColumn('email', fn () => 'edited')
            ->toJson());

        $router->get('/query/xss-add', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addColumn('foo', '<a href="#">Allowed</a>')
            ->addColumn('bar', fn () => '<a href="#">Allowed</a>')
            ->toJson());

        $router->get('/query/xss-edit', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->editColumn('name', '<a href="#">Allowed</a>')
            ->editColumn('email', fn () => '<a href="#">Allowed</a>')
            ->toJson());

        $router->get('/query/xss-raw', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addColumn('foo', '<a href="#">Allowed</a>')
            ->editColumn('name', '<a href="#">Allowed</a>')
            ->editColumn('email', fn () => '<a href="#">Allowed</a>')
            ->rawColumns(['name', 'email'])
            ->toJson());

        $router->get('/query/search-panes', function (DataTables $dataTable) {
            $options = User::select('id as value', 'name as label')->get();

            return $dataTable->query(DB::table('users'))
                ->searchPane('id', $options)
                ->toJson();
        });

        $router->get('/set-total-records', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->setTotalRecords(10)
            ->toJson());

        $router->get('/zero-total-records', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->setTotalRecords(0)
            ->toJson());

        $router->get('/skip-total-records', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->skipTotalRecords()
            ->toJson());

        $router->get('/set-filtered-records', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->setFilteredRecords(10)
            ->toJson());

        $router->get('/closure-di', fn (DataTables $dataTable) => $dataTable->query(DB::table('users'))
            ->addColumn('name_di', fn ($user, User $u) => $u->newQuery()->find($user->id)->name.'_di')
            ->toJson());

        $router->get('/query/aliases', fn (DataTables $dataTable) => $dataTable->query(
            DB::table('posts')
                ->join('users', 'users.id', '=', 'posts.user_id')
                ->select([
                    'posts.*',
                    'users.email', // From join table, without alias
                    'posts.id as alias_field_with_as',
                    DB::raw('posts.id alias_field_without_as'),
                    DB::raw('(1 + 1) as alias_expression_with_as'),
                    DB::raw('(SELECT 1) alias_expression_without_as'),
                    DB::raw('CASE WHEN 1 THEN 1 ELSE 2 END as alias_case_with_as'),
                    DB::raw('CASE WHEN 0 THEN 1 ELSE 2 END alias_case_without_as'),
                    'sub_query' => DB::table('users')
                        ->whereColumn('posts.user_id', 'users.id')
                        ->select('name'),
                ])
        )->toJson());
    }
}
