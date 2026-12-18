<?php

namespace Yajra\DataTables\Tests\Unit;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\QueryDataTable;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class QueryDataTableTest extends TestCase
{
    private const SELECT_USERS_SQL = 'select "users".* from "users"';

    private const USER_NAME_AS_LABEL = 'users.name AS label';

    private const USER_PASSWORD = 'users.password';

    private const CREDENTIAL_ALIAS = 'credential';

    private const USER_PASSWORD_AS_CREDENTIAL = self::USER_PASSWORD.' AS '.self::CREDENTIAL_ALIAS;

    #[Test]
    public function it_rejects_column_data_with_invalid_characters_when_ordering()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => "id%P'",
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'desc'],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->ordering();
    }

    #[Test]
    public function it_rejects_column_name_with_invalid_characters_when_ordering()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => "id'; DROP TABLE users; --",
                    'data' => 'id',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'asc'],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->ordering();
    }

    #[Test]
    public function it_rejects_column_data_with_invalid_characters_when_searching()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => "id'",
                    'searchable' => 'true',
                    'orderable' => 'false',
                    'search' => ['value' => 'foo', 'regex' => 'false'],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->columnSearch();
    }

    #[Test]
    public function it_handles_normal_column_name_ordering()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => 'id',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'desc'],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->ordering();

        $sql = $dataTable->getQuery()->toSql();
        $this->assertStringContainsString('desc', strtolower($sql));
    }

    #[Test]
    public function it_blocks_ordering_by_an_aliased_blacklisted_column()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => self::USER_PASSWORD_AS_CREDENTIAL,
                    'data' => self::CREDENTIAL_ALIAS,
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'asc'],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->ordering();

        $this->assertSame(self::SELECT_USERS_SQL, $dataTable->getQuery()->toSql());
    }

    #[Test]
    #[DataProvider('aliasPolicies')]
    public function it_checks_the_sort_alias_and_the_selected_column(
        string $input,
        array $blacklist,
        array|string $whitelist,
        bool $ordered,
        string $select = self::USER_NAME_AS_LABEL,
    ): void {
        app('datatables.request')->merge([
            'columns' => [['name' => $input, 'data' => 'label', 'orderable' => true]],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $query = DB::table('users')->select($select, 'users.id');
        $before = $query->toSql();
        $table = app('datatables')->of($query)->blacklist($blacklist)->whitelist($whitelist);
        $table->ordering();

        $this->assertSame($before.($ordered ? ' order by "label" desc' : ''), $query->toSql());
    }

    public static function aliasPolicies(): array
    {
        return [
            'denied alias' => [self::USER_NAME_AS_LABEL, ['label'], '*', false],
            'allowed alias' => [self::USER_NAME_AS_LABEL, [], ['label'], true],
            'only source allowed' => [self::USER_NAME_AS_LABEL, [], ['users.name'], false],
            'denied source' => [self::USER_NAME_AS_LABEL, ['name'], ['label'], false],
            'only alias in request' => ['label', ['name'], '*', false],
            'quoted qualified source' => ['label', ['users.name'], '*', false, '"users".`name` AS label'],
            'quoted unrelated source' => ['label', ['posts.name'], '*', true, '"users".`name` AS label'],
            'literal quoted name' => ['label', ['"name"'], '*', false, 'users."name" AS label'],
            'escaped source delimiter' => ['label', ['secret"key'], '*', false, 'users."secret""key" AS label'],
            'quoted JSON root' => ['label', ['secrets'], '*', false, 'users.[secrets] ->recovery code AS label'],
            'arrow in quoted qualifier' => ['label', ['u->v.name'], '*', false, '"u->v"."name" AS label'],
            'dot in quoted qualifier' => ['label', ['u.v.name'], '*', false, '"u.v"."name" AS label'],
            'hyphenated source' => ['label', ['secret-key'], '*', false, 'users.secret-key AS label'],
            'column with comma' => ['label', ['last,first'], '*', false, 'users.last,first AS label'],
            'JSON member with spaces' => ['label', ['secrets'], '*', false, 'users.secrets->recovery code AS label'],
            'JSON member with comma' => ['label', ['secrets'], '*', false, 'users.secrets->recovery,code AS label'],
            'JSON path on alias' => ['label->city', ['name'], '*', false],
            'aliased JSON path' => ['label', ['name'], '*', false, 'users.name->city AS label'],
            'numeric column' => ['0', ['label'], '*', false],
        ];
    }

    #[Test]
    #[TestWith(['credential-hash'])]
    #[TestWith(['credential hash'])]
    #[TestWith(['credential[0]'])]
    #[TestWith(['"credential"', self::CREDENTIAL_ALIAS])]
    #[TestWith(['`credential`', self::CREDENTIAL_ALIAS])]
    #[TestWith(['[credential]', self::CREDENTIAL_ALIAS])]
    #[TestWith(["'credential'", self::CREDENTIAL_ALIAS])]
    #[TestWith(['credentials[1]', 'credentials[1]->token'])]
    #[TestWith([self::CREDENTIAL_ALIAS, 'credential[, ]'])]
    #[TestWith(['label', null, 'users."password"'])]
    #[TestWith(['label', null, '`users` . `password`'])]
    #[TestWith(['"label"', 'label', '[users].[password]'])]
    #[TestWith(['label', null, 'users.password ->token'])]
    public function it_checks_the_default_blacklist_for_alias_only_requests(
        string $alias,
        ?string $input = null,
        string $source = self::USER_PASSWORD,
    ): void {
        app('datatables.request')->merge([
            'columns' => [['data' => $input ?? $alias, 'search' => ['value' => 'test']]],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $query = DB::table('users')->select("$source AS $alias");
        $before = $query->toSql();
        $table = app('datatables')->of($query);
        $table->columnSearch();
        $table->ordering();

        $this->assertSame($before, $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function it_orders_by_the_actual_quoted_alias_of_an_allowed_string_selector(): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => 'label']],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $query = DB::table('users')->select('users.id AS "label"');
        app('datatables')->of($query)->ordering();

        $this->assertSame(20, $query->first()->{'"label"'});
    }

    #[Test]
    #[DataProvider('duplicateAliasPolicies')]
    public function it_checks_every_source_of_a_duplicate_alias(string $first, string $second, bool $ordered): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => self::CREDENTIAL_ALIAS]],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $query = DB::table('users')->select($first, $second);
        $before = $query->toSql();
        app('datatables')->of($query)->ordering();

        $this->assertSame($before.($ordered ? ' order by "credential" desc' : ''), $query->toSql());
    }

    public static function duplicateAliasPolicies(): array
    {
        $name = 'users.name AS credential';
        $mixedCase = 'users.name AS Credential';

        return [
            'blocked first' => [self::USER_PASSWORD_AS_CREDENTIAL, $name, false],
            'blocked last' => [$name, self::USER_PASSWORD_AS_CREDENTIAL, false],
            'mixed case blocked first' => [self::USER_PASSWORD_AS_CREDENTIAL, $mixedCase, false],
            'mixed case blocked last' => [$mixedCase, self::USER_PASSWORD_AS_CREDENTIAL, false],
            'both public' => [$name, 'users.email AS credential', true],
        ];
    }

    #[Test]
    public function it_prefers_the_literal_alias_when_two_aliases_normalize_to_the_same_name(): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => 'credential[0]']],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $query = DB::table('users')->select(self::USER_PASSWORD_AS_CREDENTIAL, 'users.name AS credential[0]');
        $before = $query->toSql();
        app('datatables')->of($query)->ordering();

        $this->assertSame($before.' order by "credential[0]" desc', $query->toSql());
    }

    #[Test]
    #[DataProvider('rawAliasPolicies')]
    public function it_only_matches_simple_sources_in_aliased_raw_selects(string $select, string $blocked, bool $ordered): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => 'label']],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $query = DB::table('users')->selectRaw($select);
        $before = $query->toSql();
        app('datatables')->of($query)->blacklist([$blocked])->ordering();

        $this->assertSame($before.($ordered ? ' order by "label" desc' : ''), $query->toSql());
    }

    public static function rawAliasPolicies(): array
    {
        $escapedQuote = 'users."secret""key" AS label';

        return [
            'distinct modifier' => ['DISTINCT users.password AS label', 'password', false],
            'distinct grouped column' => ['DISTINCT(users.password) AS label', 'password', false],
            'grouped column' => ['((users.password)) AS label', 'password', false],
            'mixed case all modifier' => ['aLl users.password AS label', 'password', false],
            'distinct on modifier' => ['DISTINCT ON (users.id) users.password AS label', 'password', false],
            'distinct on nested expression' => ["DISTINCT ON (COALESCE(users.name, 'a,b'), users.id) users.password AS label, users.name", 'password', false],
            'distinct calculation' => ['DISTINCT users.id + 1 AS label', 'id', true],
            'MySQL modifier as SQLite column' => ['sql_buffer_result AS label', 'sql_buffer_result', false],
            'grouped calculation' => ['(users.id) + (1) AS label', 'id', true],
            'block comment before alias' => ['users.password /* source */ AS label', 'password', false],
            'comments as token separators' => ['users.password/**/AS/**/label', 'password', false],
            'parenthesis inside a block comment' => ['users.name /* ( */ AS display, users.password AS label', 'password', false],
            'line comment before alias' => ["users.password -- source\n AS label", 'password', false],
            'comment markers inside a string' => ["'-- /* (' AS display, users.password AS label", 'password', false],
            'comment inside a quoted identifier' => ['users."secret/*key*/" AS label', 'secret/*key*/', false],
            'quoted identifier' => ['users."secret-key" AS label', 'secret-key', false],
            'comma inside a quoted identifier' => ['users."last,first" AS label', 'last,first', false],
            'dot inside a quoted qualifier' => ['"u.v"."password" AS label', 'password', false],
            'arrow inside a quoted qualifier' => ['"u->v"."password" AS label', 'password', false],
            'quoted qualifier is not a JSON root' => ['"u->v"."password" AS label', 'u', true],
            'arrow inside a quoted column' => ['users."secret->key" AS label', 'secret->key', false],
            'JSON path after a quoted qualifier' => ['"u.v"."secrets" ->> \'token\' AS label', 'secrets', false],
            'escaped double quote' => [$escapedQuote, 'secret"key', false],
            'distinct column without the quote' => [$escapedQuote, 'secretkey', true],
            'escaped backtick' => ['users.`secret``key` AS label', 'secret`key', false],
            'escaped closing bracket' => ['users.[secret]]key] AS label', 'secret]key', false],
            'quoted JSON member' => ["users.secrets->'recovery code' AS label", 'secrets', false],
            'comma inside a quoted member' => ["users.id, users.secrets->'recovery,code' AS label, users.name", 'secrets', false],
            'escaped quote inside a JSON member' => ["users.secrets ->> 'recovery''s,code' AS label", 'secrets', false],
            'function before a blocked alias' => ["COALESCE(TRIM(users.name), '(x,y)') AS display, users.email AS label", 'email', false],
            'spaced JSON operator' => ["users.secrets ->> 'token' AS label", 'secrets', false],
            'spaced nested JSON operators' => ["users.secrets -> 'recovery' ->> 'code' AS label", 'secrets', false],
            'subtraction' => ['users.id-1 AS label', 'id-1', true],
            'JSON calculation' => ["users.secrets->'score'+1 AS label", 'secrets', true],
            'spaced JSON calculation' => ["users.secrets ->> 'score' + 1 AS label", 'secrets', true],
        ];
    }

    #[Test]
    #[TestWith(['users.password /* outer /* nested */ ( */ AS credential'])]
    #[TestWith(['$tag$ -- ( /* $tag$ AS display, '.self::USER_PASSWORD_AS_CREDENTIAL])]
    #[TestWith(["E'it\\'s -- (' AS display, ".self::USER_PASSWORD_AS_CREDENTIAL])]
    #[TestWith(['users.id # 1 AS display, '.self::USER_PASSWORD_AS_CREDENTIAL])]
    public function it_distinguishes_postgres_comments_from_quoted_text_and_operators(string $select): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => self::CREDENTIAL_ALIAS]],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $connection = new PostgresConnection($this->createStub(PDO::class), '', '', ['driver' => 'pgsql']);
        $query = $connection->table('users')->selectRaw($select);
        $before = $query->toSql();
        app('datatables')->of($query)->ordering();

        $this->assertSame($before, $query->toSql());
    }

    #[Test]
    #[DataProvider('mysqlAliasPolicies')]
    public function it_resolves_mysql_aliases_after_modifiers_and_quoted_strings(
        string $select,
        bool $backslashEscapes,
        bool $ordered,
        ?string $sqlMode = null,
    ): void {
        app('datatables.request')->merge([
            'columns' => [['data' => self::CREDENTIAL_ALIAS]],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $pdo = $this->createStub(PDO::class);
        $pdo->method('quote')->willReturn($backslashEscapes ? "'\\''" : "''''");
        $connection = $this->getMockBuilder(MySqlConnection::class)
            ->setConstructorArgs([$pdo, '', '', ['driver' => 'mysql']])
            ->onlyMethods(['scalar'])
            ->getMock();
        $connection->expects($sqlMode === null ? $this->never() : $this->once())
            ->method('scalar')
            ->willReturn($sqlMode);

        $query = $connection->table('users')->selectRaw($select);
        $before = $query->toSql();
        app('datatables')->of($query)->ordering();

        $this->assertSame($before.($ordered ? ' order by `credential` desc' : ''), $query->toSql());
    }

    public static function mysqlAliasPolicies(): array
    {
        $escapedQuote = "CONCAT('it\\'s (private', users.name) AS display, ";
        $escapedDoubleQuote = 'CONCAT("it\\"s (private", users.name) AS display, ';
        $name = 'users.name AS credential';

        return [
            'found rows' => ['SQL_CALC_FOUND_ROWS '.self::USER_PASSWORD_AS_CREDENTIAL, true, false],
            'combined modifiers' => ['DISTINCTROW HIGH_PRIORITY STRAIGHT_JOIN SQL_SMALL_RESULT SQL_BUFFER_RESULT SQL_NO_CACHE SQL_CALC_FOUND_ROWS '.self::USER_PASSWORD_AS_CREDENTIAL, true, false],
            'mixed case with comments' => ["aLl/**/sQl_bIg_rEsUlT\nSQL_CACHE ".self::USER_PASSWORD_AS_CREDENTIAL, true, false],
            'modifier before public alias' => ['SQL_CALC_FOUND_ROWS '.$name, true, true],
            'modifier before calculation' => ['SQL_BUFFER_RESULT LENGTH(users.password) AS credential', true, true],
            'escaped quote' => [$escapedQuote.self::USER_PASSWORD_AS_CREDENTIAL, true, false],
            'escaped double quote' => [$escapedDoubleQuote.self::USER_PASSWORD_AS_CREDENTIAL, true, false, ''],
            'public alias with escaped double quote' => [$escapedDoubleQuote.$name, true, true, ''],
            'quoted identifier in ANSI mode' => ['CONCAT(users."slash(\\", users.name) AS display, '.self::USER_PASSWORD_AS_CREDENTIAL, true, false, 'ANSI_QUOTES'],
            'escaped backslash' => ["CONCAT('(private\\\\', users.name) AS display, ".self::USER_PASSWORD_AS_CREDENTIAL, true, false],
            'literal backslash' => ["CONCAT('(private\\', users.name) AS display, ".self::USER_PASSWORD_AS_CREDENTIAL, false, false],
            'public alias' => [$escapedQuote.$name, true, true],
            'hash comment before a blocked alias' => ["users.name AS display, # (source\n".self::USER_PASSWORD_AS_CREDENTIAL, true, false],
            'subtraction of a negative number' => ['users.id--1 AS credential, users.password AS other', true, true],
            'subtraction before a blocked alias' => ['users.id--1 AS display, '.self::USER_PASSWORD_AS_CREDENTIAL, true, false],
        ];
    }

    #[Test]
    public function it_can_push_a_bare_blacklist_entry_after_a_qualified_entry(): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => 'posts.password', 'search' => ['value' => 'test']]],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        $query = DB::table('posts')->select('posts.*');
        $before = $query->toSql();
        $table = app('datatables')->of($query)->blacklist([self::USER_PASSWORD])->pushToBlacklist('password');
        $table->columnSearch();
        $table->ordering();

        $this->assertSame($before, $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function it_preserves_the_default_blacklist_when_pushing_a_new_column(): void
    {
        app('datatables.request')->merge([
            'columns' => [
                ['data' => 'password', 'search' => ['value' => 'one']],
                ['data' => 'remember_token', 'search' => ['value' => 'two']],
                ['data' => 'email', 'search' => ['value' => 'three']],
            ],
        ]);

        $query = DB::table('users')->select('users.*');
        app('datatables')->of($query)->pushToBlacklist('email')->columnSearch();

        $this->assertSame(self::SELECT_USERS_SQL, $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function it_preserves_custom_ordering_for_a_blocked_alias(): void
    {
        app('datatables.request')->merge([
            'columns' => [['name' => self::USER_NAME_AS_LABEL, 'data' => 'label']],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $query = DB::table('users')->select(self::USER_NAME_AS_LABEL, 'users.id');
        $table = app('datatables')->of($query)
            ->blacklist(['name', 'label'])
            ->orderColumn('label', fn ($query, $direction) => $query->orderBy('users.id', $direction));

        $table->ordering();

        $this->assertStringEndsWith('order by "users"."id" desc', $query->toSql());
    }

    #[Test]
    public function it_skips_column_control_for_a_denied_source_requested_by_alias(): void
    {
        app('datatables.request')->merge([
            'columns' => [[
                'data' => 'label',
                'columnControl' => ['search' => ['value' => 'Record', 'logic' => 'starts']],
            ]],
        ]);

        $query = DB::table('users')->select('users.name as label');
        $before = $query->toSql();
        app('datatables')->of($query)->blacklist(['name'])->columnControlSearch();

        $this->assertSame($before, $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function it_keeps_distinct_qualified_ids_searchable(): void
    {
        app('datatables.request')->merge([
            'columns' => [[
                'name' => 'users.id',
                'data' => 'id',
                'columnControl' => ['search' => ['value' => '2', 'logic' => 'equal', 'type' => 'num']],
            ]],
        ]);

        $query = User::query()->join('posts', 'users.id', '=', 'posts.user_id')->select('users.id', 'posts.title');
        $result = app('datatables')->of($query)->blacklist(['posts.id'])->whitelist(['users.id'])->toArray();

        $this->assertSame(60, $result['recordsTotal']);
        $this->assertSame(3, $result['recordsFiltered']);
    }

    #[Test]
    public function it_rejects_column_data_with_percent_character()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => 'connections.id%P',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'asc'],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid column name: "connections.id%P".');

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->ordering();
    }

    #[Test]
    public function it_accepts_json_column_path_with_arrow_operator()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => 'address->city',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'asc'],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->ordering();

        $this->assertTrue(true);
    }

    #[Test]
    public function it_accepts_array_notation_column_name_with_brackets()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => 'categories[, ].name',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'asc'],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->ordering();

        $this->assertTrue(true);
    }

    #[Test]
    public function it_accepts_column_name_with_non_latin_characters()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => 'Βάρος',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'asc'],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->ordering();

        $this->assertTrue(true);
    }

    #[Test]
    public function it_handles_normal_column_name_search()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => 'name',
                    'searchable' => 'true',
                    'orderable' => 'false',
                    'search' => ['value' => 'john', 'regex' => 'false'],
                ],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->columnSearch();

        $sql = $dataTable->getQuery()->toSql();
        $this->assertStringContainsString('name', strtolower($sql));
        $this->assertSame(['%john%'], $dataTable->getQuery()->getBindings());
    }

    #[Test]
    public function it_handles_starts_with_column_name_search()
    {
        config(['datatables.search.starts_with' => true]);

        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => 'name',
                    'searchable' => 'true',
                    'orderable' => 'false',
                    'search' => ['value' => 'john', 'regex' => 'false'],
                ],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->columnSearch();

        $this->assertSame(['john%'], $dataTable->getQuery()->getBindings());
    }

    #[Test]
    public function it_rejects_column_data_with_invalid_characters_when_null_last_ordering()
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => '',
                    'data' => "id'",
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                ],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'desc'],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );
        $dataTable->orderByNullsLast();
        $dataTable->ordering();
    }

    public function test_complex_query_are_wrapped_and_countable()
    {
        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('module_telers')
                ->selectRaw('module_telers.id, module_telers.publiceren, module_telers.archief, module_telers.uitgelicht, module_telers.image_header, module_telers.bedrijfsnaam, module_telers.titel, module_telers.plaats, group_concat(DISTINCT productenAlias.titel SEPARATOR \', \') as producten')
                ->leftJoin('relation_producten_telers', 'module_telers.id', '=', 'relation_producten_telers.telers_id')
                ->leftJoin('module_producten as productenAlias', 'productenAlias.id', '=', 'relation_producten_telers.producten_id')
                ->groupBy('module_telers.id')
        );

        $this->assertQueryWrapped(true, $dataTable->prepareCountQuery());

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('posts')->selectRaw('title AS state')->groupBy('state')->having('state', '!=', 'deleted')
        );

        $this->assertQueryWrapped(true, $dataTable->prepareCountQuery());
        $this->assertQueryHasNoSelect(false, $dataTable->prepareCountQuery());
        $this->assertEquals(60, $dataTable->count());
    }

    public function test_complex_query_use_select_in_count()
    {
        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')
                ->select('users.*')
                ->addSelect([
                    'last_post_id' => DB::table('posts')
                        ->whereColumn('posts.user_id', 'users.id')
                        ->orderBy('created_at')
                        ->select('id'),
                ])
                ->orderBy(
                    DB::table('posts')->whereColumn('posts.user_id', 'users.id')->orderBy('created_at')->select('created_at')
                )
        );

        $this->assertQueryHasNoSelect(false, $dataTable->prepareCountQuery());
        $this->assertEquals(20, $dataTable->count());
    }

    public function test_complex_query_can_ignore_select_in_count()
    {
        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')
                ->select('users.*')
                ->addSelect([
                    'last_post_id' => DB::table('posts')
                        ->whereColumn('posts.user_id', 'users.id')
                        ->orderBy('created_at')
                        ->select('id'),
                ])
                ->orderBy(
                    DB::table('posts')->whereColumn('posts.user_id', 'users.id')->orderBy('created_at')->select('created_at')
                )
        )->ignoreSelectsInCountQuery();

        $this->assertQueryHasNoSelect(true, $dataTable->prepareCountQuery());
        $this->assertEquals(20, $dataTable->count());
    }

    public function test_simple_queries_with_complexe_select_are_not_wrapped()
    {
        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')
                ->select('users.*')
                ->addSelect([
                    'last_post_id' => DB::table('posts')
                        ->whereColumn('posts.user_id', 'users.id')
                        ->orderBy('created_at')
                        ->select('id'),
                ])
        );

        $this->assertQueryWrapped(false, $dataTable->prepareCountQuery());
        $this->assertEquals(20, $dataTable->count());
    }

    public function test_simple_queries_with_complexe_where_are_not_wrapped()
    {
        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')
                ->select('users.*')
                ->where(
                    DB::table('posts')
                        ->whereColumn('posts.user_id', 'users.id')
                        ->orderBy('created_at')
                        ->select('title'), 'User-1 Post-1'
                )
        );

        $this->assertQueryWrapped(false, $dataTable->prepareCountQuery());
        $this->assertEquals(1, $dataTable->prepareCountQuery()->count());
    }

    public function test_simple_eloquent_queries_with_complexe_where_are_not_wrapped()
    {
        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            User::query()
                ->select('users.*')
                ->where(
                    DB::table('posts')
                        ->whereColumn('posts.user_id', 'users.id')
                        ->orderBy('created_at')
                        ->select('title'), 'User-1 Post-1'
                )
        );

        $this->assertQueryWrapped(false, $dataTable->prepareCountQuery());
        $this->assertEquals(1, $dataTable->prepareCountQuery()->count());
    }

    public function test_simple_queries_are_not_wrapped_and_countable()
    {
        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            User::with('posts')->select('users.*')
        );

        $this->assertQueryWrapped(false, $dataTable->prepareCountQuery());
        $this->assertEquals(20, $dataTable->count());
    }

    public function test_complexe_queries_can_be_wrapped_and_countable()
    {
        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            User::with('posts')->select('users.*')
        );

        $this->assertQueryWrapped(false, $dataTable->prepareCountQuery());
        $this->assertEquals(20, $dataTable->count());
    }

    /**
     * @param  $expected  bool
     * @param  $query  \Illuminate\Contracts\Database\Query\Builder
     */
    protected function assertQueryWrapped($expected, $query): void
    {
        $sql = $query->toSql();

        $this->assertSame($expected, Str::endsWith($sql, 'count_row_table'), "'{$sql}' is not wrapped");
    }

    /**
     * @param  $expected  bool
     * @param  $query  \Illuminate\Contracts\Database\Query\Builder
     */
    public function assertQueryHasNoSelect($expected, $query): void
    {
        $sql = $query->select(DB::raw('count(*)'))->toSql();

        $this->assertSame($expected, Str::startsWith($sql, 'select count(*) from (select 1 as dt_row_count from'), "'{$sql}' has select");
    }

    #[Test]
    public function test_column_name_is_resolved_in_column_control(): void
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => 'id',
                    'data' => 'id',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                    'columnControl' => [
                        'search' => [
                            'value' => '123',
                            'logic' => 'equal',
                            'type' => 'num',
                        ],
                    ],
                ],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            User::query()
                ->select('users.*')
                ->join('role_user', 'users.id', '=', 'role_user.user_id')
                ->join('roles', 'role_user.role_id', '=', 'roles.id')
        );

        $dataTable->columnControlSearch();

        $this->assertStringContainsString(
            '"users"."id" = \'123\'',
            $dataTable->getQuery()->toRawSql()
        );
    }

    #[Test]
    #[DataProvider('blacklistedColumnNames')]
    public function it_blocks_blacklisted_column_variants_in_column_control(string $column): void
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => $column,
                    'data' => $column,
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                    'columnControl' => [
                        'search' => [
                            'value' => 'secret-prefix',
                            'logic' => 'starts',
                            'type' => 'text',
                        ],
                    ],
                ],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->columnControlSearch();

        $this->assertSame(self::SELECT_USERS_SQL, $dataTable->getQuery()->toSql());
    }

    public static function blacklistedColumnNames(): array
    {
        return [
            'unqualified' => ['password'],
            'table qualified' => [self::USER_PASSWORD],
            'schema qualified' => ['main.users.password'],
            'relation qualified' => ['user.password'],
            'array notation' => ['users[, ].password'],
            'JSON path' => ['users.password->hash'],
            'aliased' => [self::USER_PASSWORD_AS_CREDENTIAL],
            'mixed case' => ['users.PASSWORD'],
            'remember token' => ['users.remember_token'],
        ];
    }

    #[Test]
    public function it_excludes_added_columns_without_replacing_the_default_blacklist(): void
    {
        app('datatables.request')->merge([
            'columns' => [
                ['data' => 'profiles.name', 'searchable' => true, 'search' => ['value' => 'display']],
                ['data' => 'label', 'searchable' => true, 'search' => ['value' => 'label']],
                ['data' => self::USER_PASSWORD, 'searchable' => true, 'search' => ['value' => 'password']],
                ['data' => 'users.remember_token', 'searchable' => true, 'search' => ['value' => 'token']],
                ['data' => 'users.name', 'searchable' => true, 'search' => ['value' => 'record']],
            ],
        ]);

        $query = DB::table('users')->select('users.*');
        $dataTable = app('datatables')->of($query)
            ->addColumn('profiles.name', 'display')
            ->addColumn('label', 'label');

        $dataTable->columnSearch();

        $this->assertSame(self::SELECT_USERS_SQL.' where LOWER("users"."name") LIKE ?', $query->toSql());
        $this->assertSame(['%record%'], $query->getBindings());
    }

    #[Test]
    public function it_allows_qualified_public_columns_in_column_control(): void
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => 'users.name',
                    'data' => 'name',
                    'searchable' => 'true',
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                    'columnControl' => [
                        'search' => [
                            'value' => 'Record',
                            'logic' => 'starts',
                            'type' => 'text',
                        ],
                    ],
                ],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            DB::table('users')->select('users.*')
        );

        $dataTable->columnControlSearch();

        $this->assertStringContainsString(
            'where "users"."name" LIKE ?',
            $dataTable->getQuery()->toSql()
        );
    }

    #[Test]
    #[DataProvider('unsearchableColumnValues')]
    public function it_skips_column_control_search_for_unsearchable_columns(bool|string $searchable): void
    {
        app('datatables.request')->merge([
            'columns' => [
                [
                    'name' => 'id',
                    'data' => 'id',
                    'searchable' => $searchable,
                    'orderable' => 'true',
                    'search' => ['value' => null, 'regex' => 'false'],
                    'columnControl' => [
                        'search' => [
                            'value' => '123',
                            'logic' => 'equal',
                            'type' => 'num',
                        ],
                    ],
                ],
            ],
        ]);

        /** @var QueryDataTable $dataTable */
        $dataTable = app('datatables')->of(
            User::query()->select('users.*')
        );

        $dataTable->columnControlSearch();

        $this->assertSame(self::SELECT_USERS_SQL, $dataTable->getQuery()->toSql());
    }

    public static function unsearchableColumnValues(): array
    {
        return [
            'string false' => ['false'],
            'boolean false' => [false],
        ];
    }
}
