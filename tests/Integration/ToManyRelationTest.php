<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Tests\Models\Post;
use Yajra\DataTables\Tests\Models\Role;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class ToManyRelationTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    #[TestWith(['posts.title', 'Post-1', 20])]
    #[TestWith(['posts.title', 'User-19 Post', 1])]
    #[TestWith(['posts[, ].title', 'User-19 Post', 1])]
    #[TestWith(['roles.role', 'User', 20])]
    #[TestWith(['roles.role', 'Administrator', 10])]
    public function it_returns_a_record_once_when_searching_a_column(string $column, string $keyword, int $expected): void
    {
        $response = $this->getUsers([$this->column($column, $keyword)]);

        $this->assertRecords($expected, $response);
    }

    #[Test]
    public function it_keeps_the_columns_of_the_record_when_the_relation_has_the_same_ones(): void
    {
        $this->app['router']->get('/relations/roles', fn (DataTables $datatables) => $datatables
            ->eloquent(Role::with('users')->select('roles.*'))
            ->toJson());

        $response = $this->call('GET', '/relations/roles', ['columns' => [$this->column('users.id', '1')]]);

        $this->assertRecords(2, $response);
        $this->assertEqualsCanonicalizing([1, 2], $response->json('data.*.id'));
    }

    #[Test]
    public function it_searches_a_column_with_a_regex_on_the_relation(): void
    {
        $column = $this->column('posts.title', '^User-19');
        $column['search']['regex'] = 'true';
        request()->merge(['columns' => [$column]]);

        $dataTable = new EloquentDataTable(User::with('posts')->select('users.*'));
        $dataTable->columnSearch();

        $this->assertSame(
            'select "users".* from "users" where exists (select * from "posts" where "users"."id" = "posts"."user_id"'
            .' and LOWER("posts"."title") REGEXP ? and "posts"."deleted_at" is null)',
            $dataTable->getQuery()->toSql()
        );
    }

    #[Test]
    #[TestWith([['value' => 'Post-1', 'logic' => 'contains', 'type' => 'text'], 19])]
    #[TestWith([['value' => 'Post-1', 'logic' => 'notContains', 'type' => 'text'], 19])]
    #[TestWith([['value' => '', 'logic' => 'notEmpty', 'type' => 'text'], 19])]
    #[TestWith([['value' => '', 'logic' => 'empty', 'type' => 'text'], 1])]
    #[TestWith([['value' => '2000-01-01', 'logic' => 'greater', 'type' => 'date'], 19, 'posts.created_at'])]
    #[TestWith([['value' => '2000-01-01', 'logic' => 'notEqual', 'type' => 'date'], 20, 'posts.created_at'])]
    #[TestWith([['value' => 'invalid', 'logic' => 'equal', 'type' => 'date'], 20, 'posts.created_at'])]
    public function it_returns_a_record_once_when_using_column_control(array $search, int $expected, string $column = 'posts.title'): void
    {
        Post::query()->where('user_id', 20)->forceDelete();

        $response = $this->getUsers([['columnControl' => ['search' => $search]] + $this->column($column)]);

        $this->assertRecords($expected, $response);
    }

    #[Test]
    public function it_returns_a_record_once_when_using_a_column_control_list(): void
    {
        $list = ['User-1 Post-1', 'User-1 Post-2', 'User-2 Post-1'];

        $response = $this->getUsers([['columnControl' => ['list' => $list]] + $this->column('posts.title')]);

        $this->assertRecords(2, $response);
    }

    #[Test]
    public function it_only_returns_the_matching_rows_when_the_query_joins_the_relation(): void
    {
        $this->app['router']->get('/relations/joined', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with('posts')
                ->join('posts', 'posts.user_id', '=', 'users.id')
                ->select('users.*', 'posts.title as post_title'))
            ->toJson());

        $search = ['value' => 'User-1 Post-2', 'logic' => 'equal', 'type' => 'text'];
        $response = $this->call('GET', '/relations/joined', [
            'columns' => [['columnControl' => ['search' => $search]] + $this->column('posts.title')],
        ]);

        $response->assertJson(['recordsTotal' => 60, 'recordsFiltered' => 1]);
        $this->assertSame(['User-1 Post-2'], $response->json('data.*.post_title'));
    }

    #[Test]
    public function it_only_returns_the_matching_rows_when_the_query_joins_the_pivot_table(): void
    {
        $this->app['router']->get('/relations/joined-pivot', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with('roles')
                ->join('role_user', 'role_user.user_id', '=', 'users.id')
                ->select('users.*', 'role_user.role_id'))
            ->toJson());

        $search = ['value' => 'Administrator', 'logic' => 'equal', 'type' => 'text'];
        $response = $this->call('GET', '/relations/joined-pivot', [
            'columns' => [['columnControl' => ['search' => $search]] + $this->column('roles.role')],
        ]);

        $response->assertJson(['recordsTotal' => 30, 'recordsFiltered' => 10]);
        $this->assertSame([1], array_values(array_unique($response->json('data.*.role_id'))));
    }

    protected function assertRecords(int $expected, $response): void
    {
        $response->assertJsonMissingPath('error');
        $response->assertJson(['recordsFiltered' => $expected]);

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertCount($expected, $ids);
        $this->assertCount($expected, $ids->unique());
    }

    protected function column(string $name, string $keyword = ''): array
    {
        return [
            'data' => $name,
            'name' => $name,
            'searchable' => 'true',
            'orderable' => 'true',
            'search' => ['value' => $keyword, 'regex' => 'false'],
        ];
    }

    protected function getUsers(array $columns, array $params = [])
    {
        return $this->call('GET', '/relations/toMany', ['columns' => $columns] + $params);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['router']->get('/relations/toMany', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['posts', 'roles'])->select('users.*'))
            ->toJson());
    }
}
