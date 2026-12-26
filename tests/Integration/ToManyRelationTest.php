<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Tests\Models\AnimalUser;
use Yajra\DataTables\Tests\Models\Post;
use Yajra\DataTables\Tests\Models\Role;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class ToManyRelationTest extends TestCase
{
    use DatabaseTransactions;

    private const ROLE_COLUMNS = 'roles.*';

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
    #[TestWith(['1', []])]
    #[TestWith(['', [['column' => 0, 'dir' => 'desc']]])]
    public function it_keeps_the_columns_of_the_record_when_the_relation_has_the_same_ones(string $keyword, array $order): void
    {
        $this->app['router']->get('/relations/roles', fn (DataTables $datatables) => $datatables
            ->eloquent(Role::with('users')->select(self::ROLE_COLUMNS))
            ->toJson());

        $response = $this->call('GET', '/relations/roles', [
            'columns' => [$this->column('users.id', $keyword)],
            'order' => $order,
        ]);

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

    #[Test]
    #[TestWith(['asc', ['Record-20', 'Record-1', 'Record-10', 'Record-11']])]
    #[TestWith(['desc', ['Record-9', 'Record-8', 'Record-7', 'Record-6']])]
    public function it_returns_a_record_once_when_ordering_by_a_column(string $direction, array $expected): void
    {
        Post::query()->where('user_id', 20)->forceDelete();

        $records = $this->getAllPages([$this->column('posts.title')], $direction);

        $this->assertCount(20, $records);
        $this->assertCount(20, $records->unique('id'));
        $this->assertSame($expected, $records->take(4)->pluck('name')->all());
    }

    #[Test]
    public function it_returns_every_matching_record_once_when_searching_and_ordering_by_the_same_column(): void
    {
        $records = $this->getAllPages([$this->column('posts.title', 'User-1')], 'asc');

        $this->assertSame(
            ['Record-1', ...array_map(fn ($id) => 'Record-'.$id, range(10, 19))],
            $records->pluck('name')->all()
        );
    }

    #[Test]
    public function it_returns_a_record_once_when_ordering_by_a_nested_relation(): void
    {
        $this->app['router']->get('/relations/nested-to-many', fn (DataTables $datatables) => $datatables
            ->eloquent(Post::with('user.roles')->select('posts.*'))
            ->toJson());

        $response = $this->call('GET', '/relations/nested-to-many', [
            'columns' => [$this->column('user.roles.role'), $this->column('title')],
            'order' => [['column' => 0, 'dir' => 'asc'], ['column' => 1, 'dir' => 'asc']],
        ]);

        $this->assertRecords(60, $response);
        $this->assertSame(
            ['Administrator', 'User'],
            collect($response->json('data'))->pluck('user.roles.0.role')->unique()->values()->all()
        );
        $this->assertSame('User-10 Post-1', $response->json('data.30.title'));
    }

    #[Test]
    public function it_only_orders_by_the_related_rows_of_the_type_of_a_polymorphic_relation(): void
    {
        // The users of the human have the same user_id as the ones of the first animal.
        AnimalUser::create(['name' => 'Second'])->users()->create(['name' => 'Record-1-b', 'email' => 'second@example.com']);

        $this->app['router']->get('/relations/morph-many', fn (DataTables $datatables) => $datatables
            ->eloquent(AnimalUser::with('users')->select('animal_users.*'))
            ->toJson());

        $response = $this->call('GET', '/relations/morph-many', [
            'columns' => [$this->column('users.name')],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $this->assertSame(['Second', 'Animal'], $response->json('data.*.name'));
    }

    #[Test]
    public function it_only_orders_by_the_pivot_rows_of_the_type_of_a_polymorphic_relation(): void
    {
        User::resolveRelationUsing('tags', fn (User $user) => $user->morphToMany(Role::class, 'taggable'));

        $query = $this->getOrderedQuery(User::with('tags')->select('users.*'), ['tags.role']);

        $this->assertStringContainsString(
            'left join "taggables" on "taggables"."taggable_id" = "users"."id" and "taggables"."taggable_type" = ?',
            $query->toSql()
        );
        $this->assertSame([User::class, 1], $query->getBindings());
    }

    #[Test]
    public function it_does_not_return_the_columns_of_the_order_query(): void
    {
        $records = $this->getOrderedQuery(User::with('posts'), ['posts.title'])->get();

        $this->assertCount(20, $records->unique('id'));
        $this->assertSame(array_keys(User::first()->getAttributes()), array_keys($records[0]->getAttributes()));
    }

    #[Test]
    public function it_orders_a_query_with_a_global_scope_that_selects_columns(): void
    {
        $query = User::with('posts')->withGlobalScope('columns', fn (Builder $query) => $query->select(['users.id', 'users.name']));

        $records = $this->getOrderedQuery($query, ['posts.title'])->get();

        $this->assertCount(20, $records);
        $this->assertSame(['id', 'name'], array_keys($records->first()->getAttributes()));
    }

    #[Test]
    #[TestWith(['users.*', false])]
    #[TestWith(['*', false])]
    #[TestWith(['*', true])]
    public function it_orders_by_several_relations_independently(string $select, bool $distinct): void
    {
        $users = User::with(['posts', 'roles'])->select($select);
        if ($distinct) {
            $users->distinct();
        }

        $query = $this->getOrderedQuery($users, ['roles.role', 'posts.title']);

        $this->assertSame(2, substr_count($query->toSql(), 'row_number()'));
        $this->assertCount(20, $records = $query->get());
        $this->assertSame(array_keys(User::first()->getAttributes()), array_keys($records->first()->getRawOriginal()));
        $this->assertSame(
            ['Record-1', 'Record-11', 'Record-13', 'Record-15', 'Record-17', 'Record-19', 'Record-3', 'Record-5', 'Record-7', 'Record-9', 'Record-10'],
            $records->take(11)->pluck('name')->all()
        );
    }

    #[Test]
    public function it_ignores_the_related_rows_without_a_value_when_the_query_has_an_or_condition(): void
    {
        // Record-1 has both roles and Record-2 only the second one, the other users have no color.
        User::query()->whereKey(1)->update(['color' => 'blue']);
        User::query()->whereKey(2)->update(['color' => 'black']);

        $query = Role::with('users')->where('roles.id', '>', 0)->orWhere('roles.id', 0)->select(self::ROLE_COLUMNS);

        $this->assertSame([2, 1], $this->getOrderedQuery($query, ['users.color'])->pluck('id')->all());
    }

    #[Test]
    public function it_orders_by_the_key_of_the_relation_when_it_is_not_the_primary_key(): void
    {
        $model = new class extends User
        {
            protected $table = 'users';

            protected $primaryKey = 'email';

            protected $keyType = 'string';

            public $incrementing = false;

            public function posts()
            {
                return $this->hasMany(Post::class, 'user_id', 'id');
            }
        };

        $query = $this->getOrderedQuery($model->newQuery()->with('posts')->select('users.*'), ['posts.title']);

        $this->assertStringContainsString('partition by "users"."id"', $query->toSql());
        $this->assertStringEndsWith('"users"."email" asc', $query->toSql());
        $this->assertCount(20, $records = $query->get());
        $this->assertSame('Record-1', $records[0]->name);
    }

    #[Test]
    public function it_orders_by_the_rows_that_the_query_joins_itself(): void
    {
        $query = User::with('posts')
            ->join('posts', 'posts.user_id', '=', 'users.id')
            ->select('users.*', 'posts.title as post_title');

        $records = $this->getOrderedQuery($query, ['posts.title'])->get();

        $this->assertCount(60, $records);
        $this->assertSame(
            ['User-1 Post-1', 'User-1 Post-2', 'User-1 Post-3', 'User-10 Post-1'],
            $records->take(4)->pluck('post_title')->all()
        );
    }

    #[Test]
    public function it_does_not_order_a_distinct_query_by_a_column_that_it_does_not_select(): void
    {
        $query = $this->getOrderedQuery(User::with('roles')->select('users.*')->distinct(), ['roles.role']);
        $this->assertMatchesRegularExpression(
            '/^select distinct users\.\*, datatables_order_0\.datatables_value as (\w+) from .* order by \1 asc, users\.id asc$/',
            str_replace(['"', '`'], '', $query->toSql())
        );

        // Two users with different roles share the same projected value.
        User::whereKey(2)->update(['name' => 'Record-1']);
        $raw = User::with('roles')->selectRaw('/* names */ distinct users.name');
        $query = $this->getOrderedQuery($raw, ['roles.role']);
        $this->assertMatchesRegularExpression(
            '/distinct users\.name, first_value\(roles\.role\) over \(partition by users\.name order by roles\.role asc\) as (\w+) from .* order by \1 asc$/',
            str_replace(['"', '`'], '', $query->toSql())
        );

        $records = $query->get();
        $this->assertCount(19, $records);
        $this->assertCount(19, $records->unique('name'));
        $this->assertSame(['name'], array_keys($records->first()->getAttributes()));
    }

    #[Test]
    public function it_orders_a_raw_distinct_parent_selection_once_per_user(): void
    {
        $query = User::with('roles')->selectRaw('distinct users.*');
        $records = $this->getOrderedQuery($query, ['roles.role'])->get();

        $this->assertSame([...range(1, 19, 2), ...range(2, 20, 2)], $records->pluck('id')->all());
    }

    #[Test]
    public function it_returns_each_distinct_role_once_when_only_joined_role_columns_are_selected(): void
    {
        $users = $this->joinedRoles()->select(self::ROLE_COLUMNS)->distinct();
        $this->assertSame(2, (new EloquentDataTable(clone $users))->count());

        $query = $this->getOrderedQuery($users, ['roles.role']);
        $this->assertStringNotContainsString('first_value', $query->toSql());
        $records = $query->get();

        $this->assertSame(['Administrator', 'User'], $records->pluck('role')->all());
        $this->assertSame(array_keys(Role::first()->getAttributes()), array_keys($records->first()->getRawOriginal()));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function it_partitions_by_the_joined_wildcard_when_ordering_by_another_relation(bool $subquery): void
    {
        // The first post belongs to a user without the Administrator role.
        Post::where('user_id', 2)->update(['title' => 'A']);
        $users = User::with('posts')
            ->join('role_user', 'role_user.user_id', '=', 'users.id')
            ->select('r.*')->distinct();
        if ($subquery) {
            $roles = Role::select('id', 'role')->where('id', '>', 0);
            $users->joinSub($roles, 'r', 'r.id', '=', 'role_user.role_id');
        } else {
            $users->join('roles as r', 'r.id', '=', 'role_user.role_id');
        }

        $records = $this->getOrderedQuery($users, ['posts.title'])->get();

        $this->assertSame(['User', 'Administrator'], $records->pluck('role')->all());
    }

    #[Test]
    #[TestWith(['DISTINCT CASE WHEN users.id = 1 THEN 1 ELSE 0 END'])]
    #[TestWith(['DISTINCT users.id % 2'])]
    public function it_orders_distinct_expressions_without_aliases(string $select): void
    {
        $users = User::with('roles')->whereIn('users.id', [1, 2, 4])->selectRaw($select);
        $records = $this->getOrderedQuery($users, ['roles.role'])->get();

        // The database determines the column name for an unaliased expression.
        $this->assertSame([[1], [0]], $records->map(fn (User $user) => array_values($user->getRawOriginal()))->all());
    }

    #[Test]
    #[TestWith(['DISTINCT LOWER(users.name) AS display_name', [['display_name' => 'sam'], ['display_name' => 'record-1']]])]
    #[TestWith([null, [['name' => 'Sam'], ['name' => 'Record-1']]])]
    #[TestWith(['DISTINCT users.name, NULL AS marker', [['name' => 'Sam', 'marker' => null], ['name' => 'Record-1', 'marker' => null]]])]
    public function it_paginates_distinct_values_once_when_ordering_by_a_relation(?string $select, array $expected): void
    {
        User::whereKey([2, 3])->update(['name' => 'Sam']);
        Post::where('user_id', 2)->update(['title' => 'A']);
        Post::where('user_id', 3)->update(['title' => 'Z']);

        $this->app['router']->get('/relations/distinct-values', function (DataTables $datatables) use ($select) {
            $query = User::with('posts')->whereIn('users.id', [1, 2, 3]);

            return $datatables->eloquent($select === null
                ? $query->select('users.name')->groupBy('users.id')->distinct()
                : $query->selectRaw($select))->toJson();
        });

        foreach ([0, 1, 2] as $start) {
            $response = $this->call('GET', '/relations/distinct-values', [
                'columns' => [$this->column('posts.title')],
                'order' => [['column' => 0, 'dir' => 'asc']],
                'start' => $start,
                'length' => 1,
            ]);

            $response->assertJsonMissingPath('error')
                ->assertJson(['recordsTotal' => 2, 'recordsFiltered' => 2]);
            $this->assertSame(isset($expected[$start]) ? [$expected[$start] + ['posts' => []]] : [], $response->json('data'));
        }
    }

    #[Test]
    public function it_preserves_bound_expressions_across_distinct_relation_sorts(): void
    {
        User::whereKey([1, 3])->update(['name' => 'Sam']);
        $users = User::with(['posts', 'roles'])->whereIn('users.id', [1, 2, 3])
            ->select('users.name')
            ->selectRaw('case when users.id = ? then 1 else 0 end as marker', [3])
            ->distinct();

        $rows = $this->getOrderedQuery($users, ['posts.title', 'roles.role'])->get();
        $this->assertSame([
            ['name' => 'Sam', 'marker' => 0],
            ['name' => 'Record-2', 'marker' => 0],
            ['name' => 'Sam', 'marker' => 1],
        ], $rows->map->getRawOriginal()->all());
    }

    #[Test]
    #[TestWith(['plain'])]
    #[TestWith(['raw'])]
    #[TestWith(['primary-key'])]
    public function it_orders_directly_by_a_grouped_boolean_on_a_joined_relation(string $grouping): void
    {
        Role::whereKey(1)->update(['is_active' => false]);
        $users = $this->joinedRoles()->select('users.*');
        match ($grouping) {
            'plain' => $users->groupBy('users.id', 'roles.is_active'),
            'raw' => $users->groupByRaw('users.id, roles.is_active'),
            'primary-key' => $users->groupBy('users.id', 'roles.id'),
        };

        $query = $this->getOrderedQuery($users, ['roles.is_active', 'users.id']);
        $this->assertSame([...range(1, 19, 2), ...range(1, 20)], $query->get()->pluck('id')->all());
        $this->assertStringNotContainsString('min(', $query->toSql());
    }

    private function joinedRoles(): Builder
    {
        return User::with('roles')
            ->join('role_user', 'role_user.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'role_user.role_id');
    }

    #[Test]
    public function it_resolves_the_joined_column_for_a_filter_callback_on_a_distinct_query(): void
    {
        $table = new EloquentDataTable(User::with('roles')->select('users.*')->distinct());
        $table->filter(function ($query, $scoutSearched, $resolve) {
            $column = $resolve('roles.role');
            $this->assertSame('roles.role', $column);
            $query->where($column, 'Administrator');
        });

        $this->assertEqualsCanonicalizing(range(1, 19, 2), $table->prepareQuery()->results()->pluck('id')->all());
    }

    #[Test]
    public function it_keeps_unqualified_parent_conditions_when_ordering_by_related_rows(): void
    {
        $query = User::with('posts')->where('id', 1);
        $records = $this->getOrderedQuery($query, ['posts.title'])->get();

        $this->assertSame([1], $records->pluck('id')->all());
    }

    #[Test]
    #[TestWith(['asc'])]
    #[TestWith(['desc'])]
    public function it_returns_a_record_once_across_the_pages_when_records_have_the_same_value(string $direction): void
    {
        $roles = Role::all();

        foreach (range(21, 60) as $i) {
            $user = User::query()->create(['name' => 'Record-'.$i, 'email' => 'Email-'.$i.'@example.com']);
            $user->roles()->attach($i % 2 ? $roles : $roles->last());
        }

        $records = $this->getAllPages([$this->column('roles.role')], $direction, 10);

        // The odd users are administrators, every user has the role "User".
        $this->assertSame(
            $direction === 'asc' ? [...range(1, 59, 2), ...range(2, 60, 2)] : range(1, 60),
            $records->pluck('id')->all()
        );
    }

    #[Test]
    public function it_orders_by_the_key_of_the_record_after_the_requested_columns(): void
    {
        $query = $this->getOrderedQuery(User::with(['posts', 'roles'])->select('users.*'), ['roles.role', 'posts.title']);

        $this->assertStringEndsWith(
            'order by "datatables_order_0"."datatables_value" asc, "datatables_order_1"."datatables_value" asc, "users"."id" asc',
            $query->toSql()
        );
    }

    #[Test]
    #[TestWith([['search' => ['value' => 'Match', 'regex' => 'false']]])]
    #[TestWith([['columnControl' => ['search' => ['value' => 'Match', 'logic' => 'contains', 'type' => 'text']]]])]
    public function it_orders_by_the_related_rows_that_match_the_search_of_the_relation(array $search): void
    {
        User::query()->create(['name' => 'First', 'email' => 'first@example.com'])
            ->posts()->createMany([['title' => 'Apple'], ['title' => 'Match Z']]);
        User::query()->create(['name' => 'Second', 'email' => 'second@example.com'])
            ->posts()->create(['title' => 'Match B']);

        $response = $this->getUsers([$search + $this->column('posts.title')], [
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $this->assertSame(['Second', 'First'], $response->json('data.*.name'));
    }

    #[Test]
    #[TestWith([['search' => ['value' => 'Administrator', 'regex' => 'false']]])]
    #[TestWith([['columnControl' => ['search' => ['value' => 'Administrator', 'logic' => 'equal', 'type' => 'text']]]])]
    #[TestWith([['search' => ['value' => 'User', 'regex' => 'false']], true])]
    public function it_only_joins_the_related_rows_that_match_the_search_when_ordering_a_distinct_query(array $search, bool $all = false): void
    {
        $this->app['router']->get('/relations/distinct', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with('roles')->select('users.*')->distinct())
            ->toJson());

        $response = $this->call('GET', '/relations/distinct', [
            'columns' => [$search + $this->column('roles.role')],
            'order' => [['column' => 0, 'dir' => 'asc']],
            'length' => 50,
        ]);

        // Every user has the User role, so filtering on it leaves only the parent key to break ties.
        $expected = $all ? range(1, 20) : range(1, 19, 2);
        $this->assertRecords(count($expected), $response);
        $this->assertSame($expected, $response->json('data.*.id'));
        $response->assertJsonMissingPath('data.0.role')->assertJsonMissingPath('data.0.datatables_order_0_value');
    }

    #[Test]
    #[TestWith([['search' => ['value' => 'User-1', 'regex' => 'false']]])]
    #[TestWith([['columnControl' => ['search' => ['value' => 'User-1', 'logic' => 'starts', 'type' => 'text']]]])]
    public function it_searches_and_orders_a_relation_of_an_aliased_table(array $search): void
    {
        $this->app['router']->get('/relations/aliased', fn (DataTables $datatables) => $datatables
            ->eloquent(User::from('users as u')->with('posts')->select('u.*'))
            ->enableEagerJoinAliases()
            ->toJson());

        $response = $this->call('GET', '/relations/aliased', [
            'columns' => [$search + $this->column('posts.title')],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $this->assertRecords(11, $response);
        $this->assertSame(
            ['Record-1', ...array_map(fn ($id) => 'Record-'.$id, range(10, 19))],
            $response->json('data.*.name')
        );
    }

    #[Test]
    #[TestWith(['withTrashed', 'User-1 Post-2', 1])]
    #[TestWith(['onlyTrashed', 'User-1 Post-2', 1])]
    #[TestWith(['onlyTrashed', 'User-1 Post-1', 0])]
    #[TestWith(['withoutTrashed', 'User-1 Post-2', 0])]
    public function it_searches_the_related_rows_that_the_relation_is_eager_loaded_with(string $scope, string $title, int $expected): void
    {
        Post::query()->where('title', 'User-1 Post-2')->delete();

        $this->app['router']->get('/relations/trashed', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['posts' => fn ($query) => $query->{$scope}()])->select('users.*'))
            ->toJson());

        $search = ['value' => $title, 'logic' => 'equal', 'type' => 'text'];
        $response = $this->call('GET', '/relations/trashed', [
            'columns' => [['columnControl' => ['search' => $search]] + $this->column('posts.title')],
        ]);

        $this->assertRecords($expected, $response);
    }

    #[Test]
    public function it_orders_by_the_related_rows_that_the_relation_is_eager_loaded_with(): void
    {
        User::query()->create(['name' => 'First', 'email' => 'first@example.com'])
            ->posts()->createMany([['title' => 'Match A'], ['title' => 'Match Z']]);
        User::query()->create(['name' => 'Second', 'email' => 'second@example.com'])
            ->posts()->create(['title' => 'Match B']);

        $this->app['router']->get('/relations/constrained', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['posts' => fn ($query) => $query->where('title', '!=', 'Match A')])->select('users.*'))
            ->toJson());

        $response = $this->call('GET', '/relations/constrained', [
            'columns' => [$this->column('posts.title', 'Match')],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $response->assertJsonMissingPath('error');
        $this->assertSame(['Second', 'First'], $response->json('data.*.name'));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function it_does_not_order_by_the_trashed_related_rows(bool $aliases): void
    {
        User::query()->create(['name' => 'First', 'email' => 'first@example.com'])
            ->posts()->createMany([['title' => 'Match A'], ['title' => 'Match Z']]);
        User::query()->create(['name' => 'Second', 'email' => 'second@example.com'])
            ->posts()->create(['title' => 'Match B']);

        Post::query()->where('title', 'Match A')->delete();

        $this->app['router']->get('/relations/trashed-order', function (DataTables $datatables) use ($aliases) {
            $dataTable = $datatables->eloquent(User::with('posts')->select('users.*'));

            return ($aliases ? $dataTable->enableEagerJoinAliases() : $dataTable)->toJson();
        });

        $response = $this->call('GET', '/relations/trashed-order', [
            'columns' => [$this->column('posts.title', 'Match')],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $response->assertJsonMissingPath('error');
        $this->assertSame(['Second', 'First'], $response->json('data.*.name'));
    }

    #[Test]
    public function it_orders_by_the_trashed_related_rows_when_the_relation_is_eager_loaded_with_them(): void
    {
        User::query()->create(['name' => 'First', 'email' => 'first@example.com'])
            ->posts()->createMany([['title' => 'Match A'], ['title' => 'Match Z']]);
        User::query()->create(['name' => 'Second', 'email' => 'second@example.com'])
            ->posts()->create(['title' => 'Match B']);

        Post::query()->where('title', 'Match A')->delete();

        $this->app['router']->get('/relations/trashed-order', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['posts' => fn ($query) => $query->withTrashed()])->select('users.*'))
            ->toJson());

        $response = $this->call('GET', '/relations/trashed-order', [
            'columns' => [$this->column('posts.title', 'Match')],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $response->assertJsonMissingPath('error');
        $this->assertSame(['First', 'Second'], $response->json('data.*.name'));
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([['*']])]
    #[TestWith([['users.*']])]
    #[TestWith([['users.id', 'users.name']])]
    public function it_paginates_distinct_parents_when_several_roles_match_the_list(?array $columns): void
    {
        $this->app['router']->get('/relations/distinct-list', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with('roles')->when($columns, fn ($query) => $query->select($columns))->distinct())
            ->toJson());

        $ids = [];
        foreach ([0, 10] as $start) {
            $response = $this->call('GET', '/relations/distinct-list', [
                'columns' => [
                    ['columnControl' => ['list' => ['Administrator', 'User']]] + $this->column('roles.role'),
                    $this->column('users.id'),
                ],
                'order' => [['column' => 0, 'dir' => 'asc'], ['column' => 1, 'dir' => 'asc']],
                'start' => $start,
                'length' => 10,
            ]);

            $response->assertJsonMissingPath('error')
                ->assertJson(['recordsTotal' => 20, 'recordsFiltered' => 20])
                ->assertJsonCount(10, 'data')
                ->assertJsonMissingPath('data.0.datatables_order_0_value');
            array_push($ids, ...$response->json('data.*.id'));
        }

        $this->assertSame([...range(1, 19, 2), ...range(2, 20, 2)], $ids);
    }

    #[Test]
    #[TestWith([[]])]
    #[TestWith([[['column' => 0, 'dir' => 'asc']]])]
    public function it_keeps_joins_and_bindings_from_the_eager_load_when_filtering(array $order): void
    {
        $this->app['router']->get('/relations/joined-scope', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['posts' => fn ($posts) => $posts
                ->join('users as authors', fn ($join) => $join
                    ->on('authors.id', '=', 'posts.user_id')->where('authors.id', '>', 0))
                ->where('authors.name', 'Record-1')->select('posts.*')])->select('users.*'))
            ->toJson());

        $search = ['value' => 'User-1 Post-1', 'logic' => 'equal', 'type' => 'text'];
        $response = $this->call('GET', '/relations/joined-scope', [
            'order' => $order,
            'columns' => [['columnControl' => ['search' => $search]] + $this->column('posts.title')],
        ]);

        $this->assertRecords(1, $response);
        $this->assertSame([1], $response->json('data.*.id'));
    }

    #[Test]
    public function it_keeps_the_parent_when_eager_load_conditions_include_an_or(): void
    {
        $this->app['router']->get('/relations/or', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['posts' => fn ($posts) => $posts
                ->where('title', 'User-1 Post-1')->orWhere('title', 'User-2 Post-1')])->select('users.*'))
            ->toJson());

        $response = $this->call('GET', '/relations/or', [
            'order' => [['column' => 0, 'dir' => 'asc']],
            'columns' => [$this->column('posts.title', 'User-1 Post-1')],
        ]);

        $this->assertRecords(1, $response);
        $this->assertSame([1], $response->json('data.*.id'));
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

    protected function getAllPages(array $columns, string $direction, int $length = 4): Collection
    {
        $records = collect();

        do {
            $response = $this->getUsers($columns, [
                'order' => [['column' => 0, 'dir' => $direction]],
                'start' => $records->count(),
                'length' => $length,
            ]);
            $response->assertJsonMissingPath('error');
            $records->push(...$response->json('data'));
        } while ($records->count() < $response->json('recordsFiltered') && $response->json('data'));

        return $records;
    }

    protected function getOrderedQuery(Builder $query, array $columns): Builder
    {
        request()->merge([
            'columns' => array_map(fn (string $column) => $this->column($column), $columns),
            'order' => array_map(fn (int $index) => ['column' => $index, 'dir' => 'asc'], array_keys($columns)),
        ]);

        $dataTable = new EloquentDataTable($query);
        $dataTable->ordering();

        return $dataTable->getQuery();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['router']->get('/relations/toMany', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['posts', 'roles'])->select('users.*'))
            ->toJson());
    }
}
