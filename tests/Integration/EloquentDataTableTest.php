<?php

namespace Yajra\DataTables\Tests\Integration;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\JsonResponse;
use PHPUnit\Framework\Attributes\Test;
use Yajra\DataTables\Contracts\Formatter;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Facades\DataTables as DatatablesFacade;
use Yajra\DataTables\Tests\Formatters\DateFormatter;
use Yajra\DataTables\Tests\Models\Post;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class EloquentDataTableTest extends TestCase
{
    use DatabaseTransactions;

    private const OBJECT_CAST_ROUTE = '/eloquent/object-cast';

    #[Test]
    public function it_returns_all_records_when_no_parameters_is_passed()
    {
        $crawler = $this->call('GET', '/eloquent/users');
        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);
    }

    #[Test]
    public function it_can_perform_global_search()
    {
        $crawler = $this->call('GET', '/eloquent/users', [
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
    public function it_escapes_object_cast_model_attributes()
    {
        User::find(1)->update([
            'user_type' => json_encode([
                'label' => '<a href="#">Allowed</a>',
                'nested' => [
                    'value' => '<script>alert("x")</script>',
                ],
            ]),
        ]);

        $response = $this->call('GET', self::OBJECT_CAST_ROUTE);

        $this->assertSame(e('<a href="#">Allowed</a>'), $response->json('data.0.user_type.label'));
        $this->assertSame(e('<script>alert("x")</script>'), $response->json('data.0.user_type.nested.value'));
    }

    #[Test]
    public function it_projects_nested_attributes_of_an_object_cast_before_escaping(): void
    {
        User::find(1)->update([
            'user_type' => json_encode(['label' => 'A & B', 'other' => 'excluded']),
        ]);

        $response = $this->call('GET', self::OBJECT_CAST_ROUTE, ['project' => true]);

        $this->assertSame(['user_type' => ['label' => 'A &amp; B']], $response->json('data.0'));
    }

    #[Test]
    public function it_can_perform_column_search_on_model_with_schema_qualified_table()
    {
        $crawler = $this->call('GET', '/eloquent/schema-users', [
            'columns' => [
                [
                    'data' => 'name',
                    'name' => 'name',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => 'Record-19'],
                ],
            ],
        ]);

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 1,
        ]);
    }

    #[Test]
    public function it_accepts_a_model_using_of_factory()
    {
        $dataTable = DataTables::of(User::query());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(EloquentDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_model_using_facade()
    {
        $dataTable = DatatablesFacade::of(User::query());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(EloquentDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_model_using_facade_eloquent_method()
    {
        $dataTable = DatatablesFacade::eloquent(User::query());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(EloquentDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_model_using_ioc_container()
    {
        $dataTable = app('datatables')->eloquent(User::query());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(EloquentDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_accepts_a_model_using_ioc_container_factory()
    {
        $dataTable = app('datatables')->of(User::query());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(EloquentDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    #[Test]
    public function it_returns_only_the_selected_columns_with_dotted_notation()
    {
        $json = $this->call('GET', '/eloquent/only')->json();
        $this->assertArrayNotHasKey('id', $json['data'][0]);
        $this->assertArrayHasKey('title', $json['data'][0]);
        $this->assertArrayNotHasKey('id', $json['data'][0]['user']);
        $this->assertArrayHasKey('name', $json['data'][0]['user']);
    }

    #[Test]
    public function it_can_return_formatted_columns()
    {
        $crawler = $this->call('GET', '/eloquent/formatColumn');

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $user = User::find(1);
        $data = $crawler->json('data')[0];

        $this->assertTrue(isset($data['created_at']));
        $this->assertTrue(isset($data['created_at_formatted']));

        $this->assertEquals(Carbon::parse($user->created_at)->format('Y-m-d'), $data['created_at_formatted']);
    }

    #[Test]
    public function it_formats_formatter_columns_once_and_passes_null_for_missing_source_columns()
    {
        $formatter = new class implements Formatter
        {
            public array $values = [];

            public function format(mixed $value, $row): string
            {
                $this->values[] = $value;

                return $value === null ? 'missing-source' : 'formatted-'.$value;
            }
        };
        $warnings = [];

        set_error_handler(function (int $severity, string $message) use (&$warnings): bool {
            if ($severity === E_WARNING) {
                $warnings[] = $message;

                return true;
            }

            return false;
        });

        try {
            $response = app('datatables')->eloquent(User::query()->whereKey(1))
                ->formatColumn(['name', 'missing_source'], $formatter)
                ->toJson();
        } finally {
            restore_error_handler();
        }

        $data = $response->getData(true)['data'][0];

        $this->assertSame([
            'values' => ['Record-1', null],
            'warnings' => [],
            'formatted' => [
                'name' => 'formatted-Record-1',
                'missing_source' => 'missing-source',
            ],
        ], [
            'values' => $formatter->values,
            'warnings' => $warnings,
            'formatted' => [
                'name' => $data['name_formatted'],
                'missing_source' => $data['missing_source_formatted'],
            ],
        ]);
    }

    #[Test]
    public function it_can_return_formatted_column_using_closure()
    {
        $crawler = $this->call('GET', '/eloquent/formatColumn-closure');

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $user = User::find(1);
        $data = $crawler->json('data')[0];

        $this->assertTrue(isset($data['created_at']));
        $this->assertTrue(isset($data['created_at_formatted']));

        $this->assertEquals(Carbon::parse($user->created_at)->format('Y-m-d'), $data['created_at_formatted']);
    }

    #[Test]
    public function it_can_return_formatted_column_on_invalid_formatter()
    {
        $crawler = $this->call('GET', '/eloquent/formatColumn-fallback');

        $crawler->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $user = User::find(1);
        $data = $crawler->json('data')[0];

        $this->assertTrue(isset($data['created_at']));
        $this->assertTrue(isset($data['created_at_formatted']));

        $this->assertEquals($user->created_at, $data['created_at_formatted']);
    }

    #[Test]
    public function it_accepts_a_relation()
    {
        $user = User::first();

        $dataTable = app('datatables')->eloquent($user->posts());
        $response = $dataTable->toJson();
        $this->assertInstanceOf(EloquentDataTable::class, $dataTable);
        $this->assertInstanceOf(JsonResponse::class, $response);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $router = $this->app['router'];
        $router->get('/eloquent/users', fn (DataTables $datatables) => $datatables->eloquent(User::query())->toJson());

        $router->get('/eloquent/schema-users', function (DataTables $datatables) {
            $model = new class extends User
            {
                protected $table = 'main.users';
            };

            return $datatables->eloquent($model->newQuery())->toJson();
        });

        $router->get(self::OBJECT_CAST_ROUTE, function (DataTables $datatables) {
            $model = new class extends User
            {
                protected $table = 'users';

                protected $casts = [
                    'user_type' => 'object',
                ];
            };

            $table = $datatables->eloquent($model->newQuery()->where('id', 1));
            if (request()->boolean('project')) {
                $table->only(['user_type.label']);
            }

            return $table->toJson();
        });

        $router->get('/eloquent/only', fn (DataTables $datatables) => $datatables->eloquent(Post::with('user'))
            ->only(['title', 'user.name'])
            ->toJson());

        $router->get('/eloquent/formatColumn', fn (DataTables $dataTable) => $dataTable->eloquent(User::query())
            ->formatColumn('created_at', new DateFormatter('Y-m-d'))
            ->toJson());

        $router->get('/eloquent/formatColumn-closure', fn (DataTables $dataTable) => $dataTable->eloquent(User::query())
            ->formatColumn('created_at', fn ($value, $row) => Carbon::parse($value)->format('Y-m-d'))
            ->toJson());

        $router->get('/eloquent/formatColumn-fallback', fn (DataTables $dataTable) => $dataTable->eloquent(User::query())
            ->formatColumn('created_at', 'InvalidFormatter::class')
            ->toJson());
    }
}
