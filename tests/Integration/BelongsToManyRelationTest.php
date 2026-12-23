<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\Tests\Models\HiddenRole;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class BelongsToManyRelationTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_returns_all_records_with_the_relation_when_called_without_parameters()
    {
        $response = $this->call('GET', '/relations/belongsToMany');
        $response->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $this->assertArrayHasKey('roles', $response->json()['data'][0]);
        $this->assertCount(20, $response->json()['data']);
    }

    #[Test]
    public function it_can_perform_global_search_on_the_relation()
    {
        $response = $this->getJsonResponse([
            'search' => ['value' => 'Administrator'],
        ]);

        $response->assertJson([
            'draw' => 0,
            'recordsTotal' => 20,
            'recordsFiltered' => 10,
        ]);

        $this->assertCount(10, $response->json()['data']);
    }

    protected function getJsonResponse(array $params = [])
    {
        $data = [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'roles', 'name' => 'roles.role', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ];

        return $this->call('GET', '/relations/belongsToMany', array_merge($data, $params));
    }

    #[Test]
    public function it_can_sort_using_the_relation_with_pagination()
    {
        $response = $this->getJsonResponse([
            'order' => [
                [
                    'column' => 2,
                    'dir' => 'desc',
                ],
            ],
            'length' => 10,
            'start' => 0,
            'draw' => 1,
        ]);

        $response->assertJson([
            'draw' => 1,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $this->assertCount(10, $response->json()['data']);

        $this->assertCount(2, $response->json()['data'][0]['roles']);
        $this->assertEquals('Administrator', $response->json()['data'][0]['roles'][0]['role']);
        $this->assertEquals('User', $response->json()['data'][0]['roles'][1]['role']);
        $response->assertJsonMissingPath('data.0.role');
    }

    #[Test]
    public function it_does_not_expose_a_hidden_relation_column_used_for_fallback_ordering(): void
    {
        User::resolveRelationUsing('privateRoles', fn (User $user) => $user
            ->belongsToMany(HiddenRole::class, 'role_user', 'user_id', 'role_id'));

        $processedAttributes = [];
        $this->app['router']->get('/relations/private-roles', function (DataTables $datatables) use (&$processedAttributes) {
            return $datatables->eloquent(User::with('privateRoles')
                ->select('users.*')
                ->distinct()
                ->groupBy('users.id'))
                ->processWith(function (User $user) use (&$processedAttributes) {
                    $processedAttributes = array_keys($user->getAttributes());
                })
                ->toJson();
        });

        $response = $this->call('GET', '/relations/private-roles', [
            'columns' => [
                ['data' => 'private_roles', 'name' => 'privateRoles.role', 'orderable' => 'true'],
            ],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $response->assertJsonMissingPath('error')
            ->assertJsonCount(20, 'data')
            ->assertJsonMissingPath('data.0.role')
            ->assertJsonMissingPath('data.0.private_roles.0.role')
            ->assertJsonMissingPath('data.0.datatables_order_0_value');
        $this->assertNotEmpty($response->json('data.0.private_roles'));
        $this->assertNotContains('role', $processedAttributes);
        $this->assertNotContains('datatables_order_0_value', $processedAttributes);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['router']->get('/relations/belongsToMany', fn (DataTables $datatables) => $datatables->eloquent(User::with('roles')->select('users.*'))->toJson());
    }
}
