<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\Tests\Models\AnimalUser;
use Yajra\DataTables\Tests\Models\HumanUser;
use Yajra\DataTables\Tests\Models\Post;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class DeepRelationTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_returns_all_records_with_the_relation_when_called_without_parameters()
    {
        $response = $this->getJsonResponse();
        $response->assertJson([
            'draw' => 0,
            'recordsTotal' => 60,
            'recordsFiltered' => 60,
        ]);

        $this->assertCount(60, $response->json()['data']);
    }

    #[Test]
    public function it_can_perform_global_search_on_the_relation()
    {
        $response = $this->getJsonResponse([
            'search' => ['value' => 'email-19@example.com'],
        ]);

        $response->assertJson([
            'draw' => 0,
            'recordsTotal' => 60,
            'recordsFiltered' => 3,
        ]);

        $this->assertCount(3, $response->json()['data']);
    }

    #[Test]
    #[TestWith(['user.roles.role', 'User', []])]
    #[TestWith(['user.roles.role', 'Administrator', [7, 8, 9]])]
    #[TestWith(['user.email', 'example.com', [4, 5, 6, 7, 8, 9]])]
    public function it_applies_eager_load_constraints_at_each_level_of_global_search(string $column, string $keyword, array $expected): void
    {
        // Users 1 and 3 are administrators. All three users also have the User role.
        $this->app['router']->get('/relations/constrained-roles', fn (DataTables $datatables) => $datatables
            ->eloquent(Post::with([
                'user' => fn ($user) => $user->where('users.id', '>', 1),
                'user.roles' => fn ($roles) => $roles->where('role', 'Administrator'),
            ])->where('posts.user_id', '<=', 3)->orderBy('posts.id'))
            ->toJson());

        $response = $this->call('GET', '/relations/constrained-roles', [
            'columns' => [['data' => $column, 'searchable' => 'true']],
            'search' => ['value' => $keyword],
        ]);

        $response->assertOk()->assertJsonMissingPath('error');
        $this->assertSame($expected, $response->json('data.*.id'));
        $this->assertSame(count($expected), $response->json('recordsFiltered'));
    }

    #[Test]
    #[TestWith(['group'])]
    #[TestWith(['exists'])]
    #[TestWith(['join'])]
    public function it_applies_self_relation_constraints_to_the_manager_instead_of_the_employee(string $scope): void
    {
        User::resolveRelationUsing('manager', static fn (User $user) => $user->belongsTo(User::class, 'user_id'));

        // Employees 2 and 3 share manager 1 (an administrator). Employee 5 reports to manager 2.
        User::whereKey([2, 3])->update(['user_id' => 1]);
        User::whereKey(5)->update(['user_id' => 2]);
        $constraint = match ($scope) {
            'group' => fn ($manager) => $manager->where(fn ($query) => $query->where('users.id', 1)),
            'exists' => fn ($manager) => $manager->whereHas('roles', fn ($roles) => $roles->where('role', 'Administrator')),
            'join' => fn ($manager) => $manager->join('role_user', fn ($join) => $join
                ->on('role_user.user_id', '=', 'users.id')->where('role_user.role_id', 1))->select('users.*'),
        };

        $this->app['router']->get('/relations/manager', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['manager' => $constraint])->whereKey([2, 3, 5])->orderBy('id'))
            ->toJson());

        $response = $this->call('GET', '/relations/manager', [
            'columns' => [['data' => 'manager.email', 'searchable' => 'true']],
            'search' => ['value' => 'example.com'],
        ]);

        $response->assertJson(['recordsTotal' => 3, 'recordsFiltered' => 2]);
        $this->assertSame([2, 3], $response->json('data.*.id'));
        $this->assertSame([1, 1], $response->json('data.*.manager.id'));
    }

    #[Test]
    #[TestWith(['User-19', [55, 56, 57]])]
    #[TestWith(['User-11', []])]
    public function it_keeps_the_parent_key_when_an_eager_load_joins_the_parent_table(string $keyword, array $expected): void
    {
        $this->app['router']->get('/relations/author-posts', fn (DataTables $datatables) => $datatables
            ->eloquent(Post::with(['user.posts' => fn ($posts) => $posts->select('posts.*')
                ->join('users', 'users.id', '=', 'posts.user_id')
                ->where('users.id', '!=', 11)])->orderBy('posts.id'))
            ->toJson());

        $response = $this->call('GET', '/relations/author-posts', [
            'columns' => [['data' => 'user.posts.title', 'searchable' => 'true']],
            'search' => ['value' => $keyword],
        ]);

        $response->assertJsonMissingPath('error');
        $this->assertSame($expected, $response->json('data.*.id'));
        $this->assertSame(count($expected), $response->json('recordsFiltered'));
    }

    #[Test]
    public function it_searches_joined_role_assignments_without_a_primary_key(): void
    {
        $assignment = new class extends Pivot
        {
            protected $table = 'role_user';
        };
        User::resolveRelationUsing('assignments', static fn (User $user) => $user->hasMany($assignment::class, 'user_id'));

        $this->app['router']->get('/relations/assignments', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['assignments' => fn ($rows) => $rows->select('role_user.*')
                ->join('users', 'users.id', '=', 'role_user.user_id')
                ->where('users.id', '<', 5)])->orderBy('users.id'))
            ->toJson());

        $response = $this->call('GET', '/relations/assignments', [
            'columns' => [['data' => 'assignments.role_id', 'searchable' => 'true']],
            'search' => ['value' => '1'],
        ]);

        $response->assertJson(['recordsFiltered' => 2]);
        $this->assertSame([1, 3], $response->json('data.*.id'));
    }

    #[Test]
    public function it_applies_a_through_constraint_to_the_employee_when_searching_team_posts(): void
    {
        User::whereKey([17, 18])->update(['user_id' => 4]);
        User::resolveRelationUsing('teamPosts', static fn (User $user) => $user->hasManyThrough(
            Post::class, User::class, 'user_id', 'user_id', 'id', 'id'
        ));
        $this->app['router']->get('/relations/team-posts', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with(['teamPosts' => fn ($posts) => $posts->where('users.id', 17)]))
            ->toJson());

        $response = $this->call('GET', '/relations/team-posts', [
            'columns' => [['data' => 'teamPosts.title', 'searchable' => 'true']],
            'search' => ['value' => 'User-17'],
        ]);

        $response->assertJson(['recordsFiltered' => 1]);
        $this->assertSame([4], $response->json('data.*.id'));
    }

    #[Test]
    public function it_preserves_constraints_when_a_relation_loads_another_models_roles(): void
    {
        User::resolveRelationUsing('sharedRoles', static fn (User $user) => $user->roles()
            ->whereIn('roles.id', User::findOrFail(2)->roles->modelKeys()));

        $users = User::with('sharedRoles')->whereKey([1, 2, 3])->orderBy('id');
        $expected = (clone $users)->get()
            ->filter(fn (User $user) => $user->sharedRoles->contains('role', 'Administrator'))
            ->values()
            ->modelKeys();

        $this->app['router']->get('/relations/shared-roles', fn (DataTables $datatables) => $datatables
            ->eloquent($users)->toJson());

        $response = $this->call('GET', '/relations/shared-roles', [
            'columns' => [['data' => 'sharedRoles.role', 'searchable' => 'true']],
            'search' => ['value' => 'Administrator'],
        ]);

        $response->assertJsonMissingPath('error');
        $this->assertSame($expected, $response->json('data.*.id'));
        $this->assertSame(count($expected), $response->json('recordsFiltered'));
    }

    #[Test]
    #[TestWith([Post::class, 'unlistedRelation.user.id', true])]
    #[TestWith([Post::class, 'unlistedRelation.user.id', false])]
    #[TestWith([User::class, 'user.unlistedRelation.size', true])]
    #[TestWith([User::class, 'user.unlistedRelation.size', false])]
    public function it_only_resolves_configured_relations(string $modelClass, string $column, bool $global): void
    {
        $calls = 0;
        $modelClass::resolveRelationUsing('unlistedRelation', static function (Post|User $model) use (&$calls) {
            $calls++;

            return $model->heart();
        });

        $this->getJsonResponse([
            'columns' => [[
                'data' => $column,
                'searchable' => 'true',
                'search' => ['value' => $global ? '' : 'heart-20'],
            ]],
            'search' => ['value' => $global ? 'heart-20' : ''],
        ]);

        $this->assertSame(0, $calls);
    }

    #[Test]
    public function it_resolves_an_allowed_nested_relation_on_its_own_model(): void
    {
        $this->app['router']->get('/relations/nested-heart', function (DataTables $datatables) {
            $post = new class extends Post
            {
                protected $table = 'posts';

                public function heart(): never
                {
                    throw new LogicException('Only the related user should resolve heart.');
                }
            };

            return $datatables->eloquent($post->newQuery()->with('user.heart'))->toJson();
        });

        $this->call('GET', '/relations/nested-heart', [
            'columns' => [['data' => 'user.heart.size', 'searchable' => 'true']],
            'search' => ['value' => 'heart-20'],
        ])->assertJson(['recordsTotal' => 60, 'recordsFiltered' => 3]);
    }

    #[Test]
    #[TestWith([HumanUser::class, 'email-19@example.com'])]
    #[TestWith([AnimalUser::class, 'email-20@example.com'])]
    public function it_searches_nested_relations_for_each_polymorphic_type(string $type, string $email): void
    {
        $this->app['router']->get('/relations/nested-morph', fn (DataTables $datatables) => $datatables
            ->eloquent(Post::with('user.user.users'))
            ->toJson());

        $response = $this->call('GET', '/relations/nested-morph', [
            'columns' => [['data' => 'user.user.users.email', 'searchable' => 'true']],
            'search' => ['value' => $email],
        ]);

        $response->assertJson(['recordsTotal' => 60, 'recordsFiltered' => 30]);
        $types = collect($response->json('data'))->pluck('user.user_type')->unique()->values()->all();
        $this->assertSame([$type], $types);
    }

    #[Test]
    public function it_searches_a_callback_loaded_relation_with_a_custom_filter(): void
    {
        $this->app['router']->get('/relations/custom-role-filter', function (DataTables $datatables) {
            $query = Post::with(['user' => fn ($user) => $user->with('roles')]);

            return $datatables->eloquent($query)
                ->filterColumn('user.roles.role', function ($posts, string $keyword) {
                    $posts->whereHas('user.roles', fn ($roles) => $roles->where('role', 'like', "%{$keyword}%"));
                })
                ->toJson();
        });

        $response = $this->call('GET', '/relations/custom-role-filter', [
            'columns' => [['data' => 'user.roles.role', 'searchable' => 'true']],
            'search' => ['value' => 'Administrator'],
        ]);
        $response->assertJson(['recordsTotal' => 60, 'recordsFiltered' => 30]);
    }

    #[Test]
    #[TestWith(['user.human_users.id'])]
    #[TestWith(['user.HUMAN_USERS.id'])]
    public function it_searches_only_the_related_type_matching_the_table_qualifier(string $column): void
    {
        $this->app['router']->get('/relations/qualified', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with('user'))
            ->toJson());

        $response = $this->call('GET', '/relations/qualified', [
            'columns' => [['data' => $column, 'searchable' => 'true']],
            'search' => ['value' => '1'],
        ]);

        $response->assertJsonMissingPath('error');
        $response->assertJson(['recordsTotal' => 20, 'recordsFiltered' => 10]);
        $this->assertSame([HumanUser::class], collect($response->json('data'))->pluck('user_type')->unique()->values()->all());
    }

    #[Test]
    public function it_rejects_a_qualifier_that_does_not_match_the_related_table(): void
    {
        $this->app['router']->get('/relations/qualified', fn (DataTables $datatables) => $datatables
            ->eloquent(User::with('user'))
            ->toJson());

        $response = $this->call('GET', '/relations/qualified', [
            'columns' => [['data' => 'user.users.id', 'searchable' => 'true']],
            'search' => ['value' => '1'],
        ]);

        $response->assertJsonMissingPath('error');
        $response->assertJson(['recordsTotal' => 20, 'recordsFiltered' => 0]);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function it_preserves_post_ids_when_filtering_a_nested_column(bool $global): void
    {
        $response = $this->getJsonResponse([
            'columns' => [[
                'data' => 'user.roles.role',
                'searchable' => 'true',
                'search' => ['value' => $global ? '' : 'Administrator'],
            ]],
            'search' => ['value' => $global ? 'Administrator' : ''],
        ]);

        $response->assertJson(['recordsTotal' => 60, 'recordsFiltered' => 30]);
        $expected = Post::whereHas('user.roles', fn ($roles) => $roles->where('role', 'Administrator'))->pluck('id');
        $this->assertEqualsCanonicalizing($expected->all(), collect($response->json('data'))->pluck('id')->all());
    }

    #[Test]
    public function it_searches_a_schema_qualified_root_table_before_a_relation_with_the_schema_name(): void
    {
        Post::resolveRelationUsing('main', static fn (Post $post) => $post->user());

        $this->app['router']->get('/relations/root-qualified', fn (DataTables $datatables) => $datatables
            ->eloquent(Post::with('main')->withTrashed()->from('main.posts AS p'))
            ->toJson());

        $response = $this->call('GET', '/relations/root-qualified', [
            'columns' => [['data' => 'main.posts.title', 'searchable' => 'true']],
            'search' => ['value' => 'User-19 Post-1'],
        ]);

        $response->assertJsonMissingPath('error');
        $response->assertJson(['recordsTotal' => 60, 'recordsFiltered' => 1]);
    }

    #[Test]
    public function it_accepts_a_short_table_qualifier_for_a_schema_qualified_related_model(): void
    {
        $user = new class extends User
        {
            protected $table = 'main.users';
        };
        Post::resolveRelationUsing('schemaUser', static fn (Post $post) => $post->belongsTo($user::class, 'user_id'));

        $this->app['router']->get('/relations/schema-user', fn (DataTables $datatables) => $datatables
            ->eloquent(Post::with('schemaUser'))
            ->toJson());

        $response = $this->call('GET', '/relations/schema-user', [
            'columns' => [['data' => 'schemaUser.users.email', 'searchable' => 'true']],
            'search' => ['value' => 'email-19@example.com'],
        ]);

        $response->assertJsonMissingPath('error');
        $response->assertJson(['recordsTotal' => 60, 'recordsFiltered' => 3]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['router']->get('/relations/deep', function (DataTables $datatables) {
            $query = Post::with('user.roles')->select('posts.*');

            return $datatables
                ->eloquent($query)
                ->toJson();
        });
    }

    protected function getJsonResponse(array $params = [])
    {
        $data = [
            'columns' => [
                ['data' => 'user.roles.role', 'name' => 'user.roles.role', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'user.name', 'name' => 'user.name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'user.email', 'name' => 'user.email', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'title', 'name' => 'title', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ];

        return $this->call('GET', '/relations/deep', array_merge($data, $params));
    }
}
