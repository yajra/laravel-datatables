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

    private const USER_COLUMNS = 'users.*';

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
    #[TestWith(['raw-distinct'])]
    #[TestWith(['raw-mixed'])]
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

        $this->assertSame(range(1, 10), $response->json('data.*.id'));

        $columns = $selection === 'limited' ? ['id', 'name'] : array_keys(User::first()->getAttributes());
        $mixed = in_array($selection, ['mixed', 'raw-mixed'], true);
        if ($mixed) {
            array_push($columns, 'display_name', 'marker');
        }

        foreach ($response->json('data') as $row) {
            $this->assertParentRowAndRoles($row, $columns);
            if ($mixed) {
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
    #[TestWith(['distinct', 'asc'])]
    #[TestWith(['distinct-limited', 'desc'])]
    public function it_orders_distinct_parents_without_returning_the_related_sort_key(string $selection, string $direction): void
    {
        $response = $this->getJsonResponse([
            'order' => [
                ['column' => 2, 'dir' => $direction],
                ['column' => 0, 'dir' => 'asc'],
            ],
        ], '/relations/belongsToMany/'.$selection);

        $this->assertNull($response->json('error'));
        $response->assertJson(['recordsTotal' => 20, 'recordsFiltered' => 20]);
        $rows = $response->json('data');
        $ids = range(1, 20);
        // Every user has the User role. Only odd IDs also have Administrator.
        usort($ids, static function (int $a, int $b) use ($direction) {
            if ($direction === 'asc' && $a % 2 !== $b % 2) {
                return $b % 2 <=> $a % 2;
            }

            return strcmp('Record-'.$a, 'Record-'.$b);
        });
        $this->assertSame($ids, array_column($rows, 'id'));
        $columns = $selection === 'distinct-limited' ? ['id', 'name'] : array_keys(User::first()->getAttributes());
        foreach ($rows as $row) {
            $this->assertParentRowAndRoles($row, $columns);
        }
    }

    #[Test]
    #[TestWith(['implicit'])]
    #[TestWith(['distinct'])]
    #[TestWith(['grouped'])]
    #[TestWith(['joined'])]
    public function it_keeps_hidden_sort_values_out_of_parent_models_and_responses(string $selection): void
    {
        $columns = array_keys(User::first()->getAttributes());
        $processed = 0;
        $this->app['router']->get('/relations/hidden', function (DataTables $datatables) use ($selection, $columns, &$processed) {
            $users = User::with('roles');
            $query = match ($selection) {
                'implicit' => $users,
                'distinct' => $users->select(self::USER_COLUMNS)->distinct(),
                'grouped' => $users->select(self::USER_COLUMNS)->groupBy('users.id')->distinct(),
                'joined' => $users->join('role_user', 'role_user.user_id', '=', 'users.id')->select(self::USER_COLUMNS)->distinct(),
            };

            return $datatables->eloquent($query)
                ->processWith(function (User $user) use ($columns, &$processed) {
                    $this->assertSame($columns, array_keys($user->getAttributes()));
                    $this->assertSame($columns, array_keys($user->getRawOriginal()));
                    $processed++;
                })->toJson();
        });

        $response = $this->getJsonResponse([
            'order' => [['column' => 2, 'dir' => 'asc'], ['column' => 0, 'dir' => 'asc']],
        ], '/relations/hidden', 'roles.secret');

        $response->assertJsonMissingPath('error');
        $this->assertEqualsCanonicalizing(range(1, 20), $response->json('data.*.id'));
        $this->assertSame(20, $processed);
        foreach ($response->json('data') as $row) {
            $this->assertParentRowAndRoles($row, $columns);
        }
    }

    private function assertParentRowAndRoles(array $row, array $columns): void
    {
        $this->assertEqualsCanonicalizing([...$columns, 'roles'], array_keys($row));
        $this->assertSame('Record-'.$row['id'], $row['name']);
        if (in_array('email', $columns, true)) {
            $this->assertSame('Email-'.$row['id'].'@example.com', $row['email']);
        }

        $expectedRoles = $row['id'] % 2 === 0 ? ['User'] : ['Administrator', 'User'];
        $this->assertEqualsCanonicalizing($expectedRoles, array_column($row['roles'], 'role'));

        foreach ($row['roles'] as $role) {
            $this->assertArrayNotHasKey('secret', $role);
        }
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
                'raw-distinct' => $users->selectRaw('/* parent rows */ distinct *'),
                'raw-mixed' => $users->selectRaw('/* all fields */ *, users.name as display_name, ? as marker', ['kept']),
                'subquery' => $users->fromSub(User::query()->where('id', '>', 0), 'parent_users'),
                'parent-alias', 'aliased' => $users->from('users as parent_users'),
                'mixed' => $users->select('*', 'users.name as display_name')->selectRaw('? as marker', ['kept']),
                'distinct' => $users->select(self::USER_COLUMNS)->distinct(),
                'distinct-limited' => $users->select('users.id', 'users.name')->distinct(),
                'qualified' => $users->select(self::USER_COLUMNS),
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
