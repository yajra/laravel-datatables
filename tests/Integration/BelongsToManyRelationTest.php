<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\DataTables;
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

    protected function getJsonResponse(
        array $params = [],
        string $path = '/relations/belongsToMany',
        string $relationColumn = 'roles.role'
    ) {
        $data = [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'roles', 'name' => $relationColumn, 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ];

        return $this->call('GET', $path, array_merge($data, $params));
    }

    #[Test]
    #[TestWith(['implicit'])]
    #[TestWith(['wildcard'])]
    #[TestWith(['raw'])]
    #[TestWith(['subquery'])]
    #[TestWith(['parent-alias'])]
    #[TestWith(['mixed'])]
    #[TestWith(['aliased'])]
    #[TestWith(['qualified'])]
    #[TestWith(['limited'])]
    public function it_can_sort_using_the_relation_with_pagination(string $selection): void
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
        ], '/relations/belongsToMany/'.$selection);

        $response->assertJsonMissingPath('error');
        $response->assertJson([
            'draw' => 1,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $this->assertCount(10, $response->json()['data']);

        foreach ($response->json()['data'] as $row) {
            $this->assertParentRowAndRoles($row, $selection === 'limited');

            if ($selection === 'mixed') {
                $this->assertSame($row['name'], $row['display_name']);
                $this->assertSame('kept', $row['marker']);
            }
        }
    }

    #[Test]
    public function it_orders_users_by_the_related_role(): void
    {
        $response = $this->getJsonResponse([
            'order' => [['column' => 2, 'dir' => 'asc']],
            'length' => 10,
            'start' => 0,
        ]);

        // Only odd-numbered users have the alphabetically first role.
        $this->assertEqualsCanonicalizing(range(1, 19, 2), array_column($response->json('data'), 'id'));
    }

    #[Test]
    public function it_does_not_project_a_hidden_relation_field_used_for_ordering(): void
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
        ], '/relations/belongsToMany/implicit', 'roles.secret');

        $response->assertJsonMissingPath('error');
        $this->assertCount(10, $response->json()['data']);

        foreach ($response->json()['data'] as $row) {
            $this->assertParentRowAndRoles($row, false);
        }
    }

    private function assertParentRowAndRoles(array $row, bool $limited): void
    {
        $this->assertSame('Record-'.$row['id'], $row['name']);
        $this->assertArrayNotHasKey('role', $row);
        $this->assertArrayNotHasKey('role_id', $row);
        $this->assertArrayNotHasKey('secret', $row);
        $this->assertArrayNotHasKey('pivot', $row);

        $expectedRoles = $row['id'] % 2 === 0 ? ['User'] : ['Administrator', 'User'];
        $this->assertEqualsCanonicalizing($expectedRoles, array_column($row['roles'], 'role'));

        foreach ($row['roles'] as $role) {
            $this->assertNotSame($row['id'], $role['id']);
            $this->assertArrayNotHasKey('secret', $role);
        }

        if ($limited) {
            $this->assertEqualsCanonicalizing(['id', 'name', 'roles'], array_keys($row));

            return;
        }

        $this->assertSame('Email-'.$row['id'].'@example.com', $row['email']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['router']->get('/relations/belongsToMany/{selection?}', function (DataTables $datatables, string $selection = 'qualified') {
            $users = User::with('roles');
            $query = match ($selection) {
                'implicit' => $users,
                'wildcard' => $users->select('*'),
                'raw' => $users->selectRaw('*'),
                'subquery' => $users->fromSub(User::query()->where('id', '>', 0), 'parent_users'),
                'parent-alias', 'aliased' => $users->from('users as parent_users'),
                'mixed' => $users->select('*', 'users.name as display_name')->selectRaw('? as marker', ['kept']),
                'qualified' => $users->select('users.*'),
                'limited' => $users->select('users.id', 'users.name'),
            };

            $table = $datatables->eloquent($query);
            if ($selection === 'aliased') {
                $table->enableEagerJoinAliases();
            }

            return $table->toJson();
        });
    }
}
