<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\Tests\Models\Country;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class HasManyDeepRelationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('countries', function (Blueprint $table) {
            $table->increments('id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('country_id')->nullable();
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('post_id');
            $table->string('content');
        });

        DB::table('countries')->insert([['id' => 101], ['id' => 102]]);
        DB::table('users')->where('id', 11)->update(['country_id' => 101]);
        DB::table('users')->where('id', 19)->update(['country_id' => 102]);

        // Keep post IDs disjoint from user IDs so a skipped join cannot match.
        DB::table('posts')->insert([
            ['id' => 201, 'user_id' => 11, 'title' => 'First'],
            ['id' => 202, 'user_id' => 19, 'title' => 'Second'],
            ['id' => 203, 'user_id' => 11, 'title' => 'Deleted'],
        ]);
        DB::table('posts')->where('id', 203)->update(['deleted_at' => now()]);

        DB::table('comments')->insert([
            ['post_id' => 201, 'content' => 'Middle match'],
            ['post_id' => 201, 'content' => 'Zulu match'],
            ['post_id' => 202, 'content' => 'Alpha'],
            ['post_id' => 203, 'content' => 'Aardvark'],
        ]);

        $this->app['router']->get('/deep/{parent}', function (DataTables $datatables, string $parent) {
            $parents = $parent === 'countries'
                ? Country::query()
                : User::whereIn('id', [11, 19]);

            return $datatables->eloquent($parents->with('comments'))->toJson();
        });
    }

    #[Test]
    #[TestWith(['users', 'match', [11]])]
    #[TestWith(['countries', 'match', [101]])]
    #[TestWith(['countries', 'Alpha', [102]])]
    #[TestWith(['countries', 'Aardvark', []])]
    public function it_filters_the_complete_path_without_duplicating_parents(
        string $parent,
        string $term,
        array $ids
    ): void {
        $response = $this->getJsonResponse($parent, ['search' => ['value' => $term]]);

        $response->assertJson(['recordsFiltered' => count($ids)]);
        $this->assertSame($ids, array_column($response->json('data'), 'id'));
    }

    #[Test]
    public function it_applies_column_search_to_has_many_deep(): void
    {
        $params = [
            'columns' => [
                [
                    'data' => 'comments.content',
                    'searchable' => true,
                    'orderable' => true,
                    'search' => ['value' => 'Alpha', 'regex' => false],
                ],
            ],
        ];

        $response = $this->call('GET', '/deep/countries', $params);
        $this->assertNull($response->json('error'), $response->json('error') ?? '');

        $response->assertJson(['recordsFiltered' => 1]);
        $this->assertSame([102], array_column($response->json('data'), 'id'));
    }

    #[Test]
    #[TestWith(['users', 'asc', [19, 11]])]
    #[TestWith(['countries', 'asc', [102, 101]])]
    #[TestWith(['countries', 'desc', [101, 102]])]
    public function it_orders_each_parent_once_by_its_related_comments(
        string $parent,
        string $direction,
        array $ids
    ): void {
        $response = $this->getJsonResponse($parent, [], [
            'order' => [['column' => 0, 'dir' => $direction]],
        ]);

        $response->assertJson(['recordsFiltered' => 2]);
        $this->assertSame($ids, array_column($response->json('data'), 'id'));

        if ($parent === 'countries') {
            foreach ($response->json('data') as $row) {
                $this->assertEqualsCanonicalizing(['id', 'comments'], array_keys($row));
                $this->assertCount($row['id'] === 101 ? 2 : 1, $row['comments']);
            }
        }
    }

    #[Test]
    public function it_handles_parent_with_no_comments_in_ordering(): void
    {
        DB::table('countries')->insert(['id' => 103]);

        $response = $this->call('GET', '/deep/countries', [
            'columns' => [['data' => 'comments.content', 'searchable' => true, 'orderable' => true]],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $this->assertNull($response->json('error'), $response->json('error') ?? '');
        $ids = array_column($response->json('data'), 'id');
        $this->assertCount(3, $ids);
        // Country 103 has no comments, so its aggregate is NULL.
        // SQLite sorts NULL before other values in ascending order.
        $this->assertSame(103, $ids[0]);
    }

    #[Test]
    public function it_excludes_comments_on_soft_deleted_posts(): void
    {
        $response = $this->getJsonResponse('countries', ['search' => ['value' => 'Aardvark']]);

        $response->assertJson(['recordsFiltered' => 0]);
    }

    #[Test]
    public function it_respects_eager_load_constraints_in_ordering(): void
    {
        // Eager-load only comments containing "Alpha". Country 101 has no matching
        // comments, so its aggregate should be NULL; country 102 has "Alpha".
        $this->app['router']->get('/deep-constrained', function (DataTables $datatables) {
            return $datatables->eloquent(
                Country::query()->with(['comments' => fn ($q) => $q->where('content', 'Alpha')])
            )->toJson();
        });

        $response = $this->call('GET', '/deep-constrained', [
            'columns' => [['data' => 'comments.content', 'searchable' => true, 'orderable' => true]],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $this->assertNull($response->json('error'), $response->json('error') ?? '');
        $ids = array_column($response->json('data'), 'id');
        // desc: "Alpha" first (102), then NULL (101)
        $this->assertSame([102, 101], $ids);
    }

    #[Test]
    public function it_applies_column_search_predicates_to_the_ordering_aggregate(): void
    {
        // Column-search "Alpha" and order asc on the same column.
        // Only "Alpha" rows should determine the sort value.
        $response = $this->call('GET', '/deep/countries', [
            'columns' => [
                [
                    'data' => 'comments.content',
                    'searchable' => true,
                    'orderable' => true,
                    'search' => ['value' => 'match', 'regex' => false],
                ],
            ],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $this->assertNull($response->json('error'), $response->json('error') ?? '');
        // Only country 101 has "match" comments; country 102 is filtered out.
        $this->assertSame([101], array_column($response->json('data'), 'id'));
    }

    #[Test]
    public function it_uses_a_stable_parent_key_tie_breaker(): void
    {
        // Replace country 102's "Alpha" with "Middle match" so both countries
        // have the same min aggregate and the tie-breaker determines the order.
        DB::table('comments')->where('content', 'Alpha')->update(['content' => 'Middle match']);

        $response = $this->getJsonResponse('countries', [], [
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $this->assertNull($response->json('error'), $response->json('error') ?? '');
        // Both have min="Middle match"; the parent key (101 < 102) breaks the tie.
        $this->assertSame([101, 102], array_column($response->json('data'), 'id'));
    }

    #[Test]
    public function it_throws_when_eager_load_closure_uses_relation_only_methods(): void
    {
        // withTrashedParents() exists on HasManyThrough but not on EloquentBuilder.
        // The aggregate must not silently drop this — it should propagate the error.
        $this->app['router']->get('/deep-bad-closure', function (DataTables $datatables) {
            return $datatables->eloquent(
                Country::query()->with(['comments' => fn ($q) => $q->withTrashedParents()])
            )->toJson();
        });

        $response = $this->call('GET', '/deep-bad-closure', [
            'columns' => [['data' => 'comments.content', 'searchable' => true, 'orderable' => true]],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $this->assertNotNull($response->json('error'));
    }

    #[Test]
    public function it_resolves_has_many_deep_in_custom_order_callbacks(): void
    {
        $this->app['router']->get('/deep-custom-order', function (DataTables $datatables) {
            return $datatables->eloquent(Country::query()->with('comments'))
                ->orderColumn('comments.content', function ($query, $direction, $resolve) {
                    $query->orderBy($resolve('comments.content'), $direction);
                })
                ->toJson();
        });

        $response = $this->call('GET', '/deep-custom-order', [
            'columns' => [['data' => 'comments.content', 'searchable' => true, 'orderable' => true]],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $this->assertNull($response->json('error'), $response->json('error') ?? '');
        $ids = array_column($response->json('data'), 'id');
        $this->assertCount(2, $ids);
        // asc: "Alpha" (102) before "Middle match" (101)
        $this->assertSame([102, 101], $ids);

        // The aggregate subquery should appear only once in the SELECT — no duplicate from the dual call-site.
        $mainQuery = $response->json('queries.1.query');
        $this->assertSame(1, substr_count($mainQuery, 'as "__dt_order_'));
    }

    private function getJsonResponse(string $parent, array $column = [], array $params = []): TestResponse
    {
        $params['columns'] ??= [
            ($column ?: []) + ['data' => 'comments.content', 'searchable' => true, 'orderable' => true],
        ];

        $response = $this->call('GET', '/deep/'.$parent, $params);
        $this->assertNull($response->json('error'), $response->json('error') ?? '');

        return $response;
    }
}
