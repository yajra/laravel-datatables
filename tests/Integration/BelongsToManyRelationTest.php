<?php

namespace Yajra\DataTables\Tests\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\DataTables;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class BelongsToManyRelationTest extends TestCase
{
    use DatabaseTransactions;

    private const USER_COLUMNS = 'users.*';

    private const ROLE_COLUMN = 'roles.role';

    private const DISTINCT_CUSTOM_ORDER = 'distinct-custom-order';

    private const DISTINCT_TABLE_ORDER = 'distinct-table-order';

    private const RAW_JOIN = 'raw-join';

    private const USER_IDS_PATH = 'data.*.id';

    private array $processedColumns = [];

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
        string $selection = 'qualified',
        string $relationColumn = self::ROLE_COLUMN
    ) {
        $data = [
            'columns' => [
                ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'email', 'name' => 'email', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'roles', 'name' => $relationColumn, 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ];

        return $this->call('GET', '/relations/belongsToMany/'.$selection, array_merge($data, $params));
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
            'order' => [['column' => 2, 'dir' => 'desc']],
            'length' => 10,
            'start' => 0,
            'draw' => 1,
        ], $selection);

        $response->assertJsonMissingPath('error');
        $response->assertJson([
            'draw' => 1,
            'recordsTotal' => 20,
            'recordsFiltered' => 20,
        ]);

        $this->assertSame(range(1, 10), $response->json(self::USER_IDS_PATH));
        $this->assertParentRows($response->json('data'), $selection);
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
        $this->assertEqualsCanonicalizing(range(1, 19, 2), $response->json(self::USER_IDS_PATH));
    }

    #[Test]
    #[TestWith(['implicit'])]
    #[TestWith(['distinct'])]
    #[TestWith(['grouped'])]
    #[TestWith(['joined'])]
    #[TestWith(['distinct', self::ROLE_COLUMN])]
    #[TestWith(['distinct-limited', self::ROLE_COLUMN, 'desc'])]
    #[TestWith([self::DISTINCT_CUSTOM_ORDER, self::ROLE_COLUMN], self::DISTINCT_CUSTOM_ORDER)]
    #[TestWith([self::DISTINCT_TABLE_ORDER, self::ROLE_COLUMN], self::DISTINCT_TABLE_ORDER)]
    #[TestWith([self::DISTINCT_TABLE_ORDER, self::ROLE_COLUMN, 'desc'], 'descending-table-order')]
    #[TestWith([self::RAW_JOIN, self::ROLE_COLUMN], self::RAW_JOIN)]
    public function it_orders_parents_without_exposing_the_related_sort_key(
        string $selection,
        string $column = 'roles.secret',
        string $direction = 'asc'
    ): void {
        $response = $this->getJsonResponse([
            'order' => [
                ['column' => 2, 'dir' => $direction],
                ['column' => 0, 'dir' => 'asc'],
            ],
        ], $selection, $column);

        $response->assertJsonMissingPath('error');
        $response->assertJson(['recordsTotal' => 20, 'recordsFiltered' => 20]);

        // Every user has the User role. Only odd IDs also have Administrator.
        $ids = User::orderBy('name')->pluck('id');
        if ($direction === 'asc') {
            $ids = $ids->sortByDesc(fn (int $id) => $id % 2);
        }

        $this->assertSame($ids->values()->all(), $response->json(self::USER_IDS_PATH));
        $this->assertParentRows($response->json('data'), $selection);
    }

    private function assertParentRows(array $rows, string $selection): void
    {
        $attributes = array_keys(User::first()->getAttributes());
        $columns = match ($selection) {
            'limited', 'distinct-limited' => ['id', 'name'],
            'mixed', 'raw-mixed' => [...$attributes, 'display_name', 'marker'],
            self::RAW_JOIN => [...$attributes, 'size', 'deleted_at'],
            default => $attributes,
        };

        $this->assertCount(count($rows), $this->processedColumns);
        foreach ($rows as $index => $row) {
            $this->assertSame($columns, $this->processedColumns[$index]);
            $this->assertEqualsCanonicalizing([...$columns, 'roles'], array_keys($row));
            $this->assertSame('Record-'.$row['id'], $row['name']);
            if (in_array('email', $columns, true)) {
                $this->assertSame('Email-'.$row['id'].'@example.com', $row['email']);
            }
            if (in_array('marker', $columns, true)) {
                $this->assertSame($row['name'], $row['display_name']);
                $this->assertSame('kept', $row['marker']);
            }
            if ($selection === self::RAW_JOIN) {
                $this->assertSame('heart-'.$row['id'], $row['size']);
            }

            $roles = $row['id'] % 2 === 0 ? ['User'] : ['Administrator', 'User'];
            $this->assertEqualsCanonicalizing($roles, array_column($row['roles'], 'role'));
            foreach ($row['roles'] as $role) {
                $this->assertArrayNotHasKey('secret', $role);
            }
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
                'distinct', self::DISTINCT_CUSTOM_ORDER, self::DISTINCT_TABLE_ORDER => $users->select(self::USER_COLUMNS)->distinct(),
                'distinct-limited' => $users->select('users.id', 'users.name')->distinct(),
                'grouped' => $users->select(self::USER_COLUMNS)->groupBy('users.id')->distinct(),
                'joined' => $users->join('role_user', 'role_user.user_id', '=', 'users.id')->select(self::USER_COLUMNS)->distinct(),
                self::RAW_JOIN => $users->join(DB::raw('hearts as h'), 'h.user_id', '=', 'users.id')->select('*'),
                'qualified' => $users->select(self::USER_COLUMNS),
                'limited' => $users->select('users.id', 'users.name'),
            };

            $table = $datatables->eloquent($query);
            if ($selection === 'aliased') {
                $table->enableEagerJoinAliases();
            }
            if ($selection === self::DISTINCT_CUSTOM_ORDER) {
                $table->orderColumn(
                    self::ROLE_COLUMN,
                    fn ($query, $direction, $resolve) => $query->orderBy($resolve(self::ROLE_COLUMN), $direction)
                );
            }
            if ($selection === self::DISTINCT_TABLE_ORDER) {
                $table->order(function ($query, $scoutSearched, $resolve) {
                    if (request('order.0.dir') === 'desc') {
                        $query->orderByDesc($resolve(self::ROLE_COLUMN, 'desc'));
                    } else {
                        $query->orderBy($resolve(self::ROLE_COLUMN));
                    }
                    $query->orderBy('users.name');
                });
            }

            return $table->processWith(function (User $user) {
                $this->assertSame($user->getRawOriginal(), $user->getAttributes());
                $this->processedColumns[] = array_keys($user->getAttributes());
            })->toJson();
        });
    }
}
