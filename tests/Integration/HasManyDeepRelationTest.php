<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
            $parents = $parent === 'countries' ? Country::query() : User::whereIn('id', [11, 19]);

            return $datatables->eloquent($parents->with('comments'))->toJson();
        });
    }

    #[Test]
    #[TestWith(['users', 'match', [11]])]
    #[TestWith(['countries', 'match', [101]])]
    #[TestWith(['countries', 'Alpha', [102]])]
    #[TestWith(['countries', 'Aardvark', []])]
    public function it_filters_the_complete_path_without_duplicating_parents(string $parent, string $term, array $ids): void
    {
        $response = $this->getJsonResponse($parent, ['search' => ['value' => $term]]);

        $response->assertJson(['recordsTotal' => 2, 'recordsFiltered' => count($ids)]);
        $this->assertSame($ids, array_column($response->json('data'), 'id'));
    }

    #[Test]
    public function it_applies_column_control_filters_to_the_related_rows(): void
    {
        $response = $this->getJsonResponse('countries', [
            'columnControl' => ['list' => ['Zulu match', 'Middle match']],
        ]);

        $response->assertJson(['recordsTotal' => 2, 'recordsFiltered' => 1]);
        $this->assertSame([101], array_column($response->json('data'), 'id'));
    }

    #[Test]
    public function it_searches_globally_across_both_intermediate_models(): void
    {
        $response = $this->getJsonResponse('countries', [], ['search' => ['value' => 'Alpha']]);

        $response->assertJson(['recordsTotal' => 2, 'recordsFiltered' => 1]);
        $this->assertSame([102], array_column($response->json('data'), 'id'));
    }

    #[Test]
    #[TestWith(['users', 'asc', [19, 11]])]
    #[TestWith(['countries', 'asc', [102, 101]])]
    #[TestWith(['countries', 'desc', [101, 102]])]
    public function it_orders_each_parent_once_by_its_related_comments(string $parent, string $direction, array $ids): void
    {
        $response = $this->getJsonResponse($parent, [], ['order' => [['column' => 0, 'dir' => $direction]]]);

        $response->assertJson(['recordsTotal' => 2, 'recordsFiltered' => 2]);
        $this->assertSame($ids, array_column($response->json('data'), 'id'));
        if ($parent === 'countries') {
            foreach ($response->json('data') as $row) {
                $this->assertEqualsCanonicalizing(['id', 'comments'], array_keys($row));
                $this->assertCount($row['id'] === 101 ? 2 : 1, $row['comments']);
            }
        }
    }

    private function getJsonResponse(string $parent, array $column = [], array $params = [])
    {
        $params['columns'] = [$column + ['data' => 'comments.content', 'searchable' => true, 'orderable' => true]];
        $response = $this->call('GET', '/deep/'.$parent, $params);
        $this->assertNull($response->json('error'));

        return $response;
    }
}
