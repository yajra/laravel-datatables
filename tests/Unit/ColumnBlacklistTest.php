<?php

namespace Yajra\DataTables\Tests\Unit;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\QueryDataTable;
use Yajra\DataTables\Tests\Models\Post;
use Yajra\DataTables\Tests\Models\User;
use Yajra\DataTables\Tests\TestCase;

class ColumnBlacklistTest extends TestCase
{
    private const USER_NAME_AS_LABEL = 'users.name AS label';

    private const USER_PASSWORD_AS_CREDENTIAL = 'users.password AS credential';

    private const USER_PASSWORD = 'users.password';

    private const CREDENTIAL_ALIAS = 'credential';

    private const POSTS_WILDCARD = 'posts.*';

    private const SELECT_USERS_SQL = 'select "users".* from "users"';

    private function usersTable(string ...$columns): QueryDataTable
    {
        return app('datatables')->of(DB::table('users')->select($columns ?: ['users.*']));
    }

    private function assertOrdering(QueryDataTable $table, string $column, bool $allowed, ?string $name = null): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => $column, 'name' => $name]],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $expected = clone $table->getQuery();
        if ($allowed) {
            $expected->orderBy($column, 'desc');
        }

        $table->ordering();

        $this->assertSame($expected->toSql(), $table->getQuery()->toSql());
    }

    private function assertSearchAndOrderingBlocked(QueryDataTable $table, string $column): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => $column, 'search' => ['value' => 'test']]],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $query = $table->getQuery();
        $before = $query->toSql();
        $table->columnSearch();
        $table->ordering();

        $this->assertSame($before, $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    #[Test]
    public function it_blocks_an_aliased_request_even_with_a_wildcard_select(): void
    {
        $this->assertOrdering($this->usersTable(), self::CREDENTIAL_ALIAS, false, self::USER_PASSWORD_AS_CREDENTIAL);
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
        $table = $this->usersTable($select, 'users.id')->blacklist($blacklist)->whitelist($whitelist);

        $this->assertOrdering($table, 'label', $ordered, $input);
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
        $this->assertSearchAndOrderingBlocked($this->usersTable("$source AS $alias"), $input ?? $alias);
    }

    #[Test]
    public function it_orders_by_the_actual_quoted_alias_of_an_allowed_string_selector(): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => 'label']],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $table = $this->usersTable('users.id AS "label"');
        $table->ordering();

        $this->assertSame(20, $table->getQuery()->first()->{'"label"'});
    }

    #[Test]
    #[DataProvider('duplicateAliasPolicies')]
    public function it_checks_every_source_of_a_duplicate_alias(string $first, string $second, bool $ordered): void
    {
        $this->assertOrdering($this->usersTable($first, $second), self::CREDENTIAL_ALIAS, $ordered);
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
    public function it_prefers_the_literal_alias_over_normalized_notation(): void
    {
        $table = $this->usersTable(self::USER_PASSWORD_AS_CREDENTIAL, 'users.name AS credential[0]');
        $this->assertOrdering($table, 'credential[0]', true);
    }

    #[Test]
    #[DataProvider('rawAliasPolicies')]
    public function it_only_matches_simple_sources_in_raw_selects(string $select, string $blocked, bool $ordered): void
    {
        $table = app('datatables')->of(DB::table('users')->selectRaw($select));
        $this->assertOrdering($table->blacklist([$blocked]), 'label', $ordered);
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
        $connection = new PostgresConnection($this->createStub(PDO::class), '', '', ['driver' => 'pgsql']);
        $query = $connection->table('users')->selectRaw($select);
        $this->assertOrdering(app('datatables')->of($query), self::CREDENTIAL_ALIAS, false);
    }

    #[Test]
    #[DataProvider('mysqlAliasPolicies')]
    public function it_resolves_mysql_aliases_after_modifiers_and_quoted_strings(
        string $select,
        bool $backslashEscapes,
        bool $ordered,
        ?string $sqlMode = null,
    ): void {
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
        $this->assertOrdering(app('datatables')->of($query), self::CREDENTIAL_ALIAS, $ordered);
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
        $table = app('datatables')->of(DB::table('posts')->select(self::POSTS_WILDCARD));
        $table->blacklist([self::USER_PASSWORD])->pushToBlacklist('password');

        $this->assertSearchAndOrderingBlocked($table, 'posts.password');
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

        $table = $this->usersTable()->pushToBlacklist('email');
        $table->columnSearch();

        $this->assertSame(self::SELECT_USERS_SQL, $table->getQuery()->toSql());
        $this->assertSame([], $table->getQuery()->getBindings());
    }

    #[Test]
    public function it_preserves_custom_ordering_for_a_blocked_alias(): void
    {
        app('datatables.request')->merge([
            'columns' => [['name' => self::USER_NAME_AS_LABEL, 'data' => 'label']],
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);

        $table = $this->usersTable(self::USER_NAME_AS_LABEL, 'users.id')
            ->blacklist(['name', 'label'])
            ->orderColumn('label', fn ($query, $direction) => $query->orderBy('users.id', $direction));

        $table->ordering();

        $this->assertStringEndsWith('order by "users"."id" desc', $table->getQuery()->toSql());
    }

    #[Test]
    public function it_validates_all_sort_keys_before_running_custom_ordering(): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => 'label'], ['data' => 'invalid%column']],
            'order' => [['column' => 0, 'dir' => 'asc'], ['column' => 1, 'dir' => 'desc']],
        ]);

        $table = $this->usersTable()->orderColumn('label', fn () => $this->fail('Ordering ran before validation'));

        $this->expectException(InvalidArgumentException::class);
        $table->ordering();
    }

    #[Test]
    #[TestWith([[self::POSTS_WILDCARD], true])]
    #[TestWith([['u.*', self::POSTS_WILDCARD], false])]
    #[TestWith(['"posts" . *', true])]
    #[TestWith(['u.*, posts.*', false])]
    #[TestWith([['*'], false])]
    #[TestWith([['u.*', 'posts.title'], true])]
    #[TestWith(['u.*, "posts" . "title"', true])]
    public function it_uses_the_joined_select_list_for_search_and_ordering(array|string $select, bool $qualified): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => 'title', 'search' => ['value' => 'Post-1']]],
            'search' => ['value' => 'User-'],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        // The joined table also names an eager load. Both searches must filter the joined rows.
        $query = User::with('posts')->from('users AS u')->join('posts', 'u.id', '=', 'posts.user_id');
        $query->select(is_array($select) ? $select : DB::raw($select));
        $result = app('datatables')->of($query)->toArray();

        $this->assertSame(60, $result['recordsTotal']);
        $this->assertSame(20, $result['recordsFiltered']);

        $column = $qualified ? '"posts"."title"' : '"title"';
        $this->assertSame(2, substr_count($query->toSql(), "LOWER($column) LIKE ?"));
        $this->assertStringContainsString("order by $column asc", $query->toSql());
    }

    #[Test]
    #[TestWith([['*']])]
    #[TestWith([['u.*', 'posts.*']])]
    public function it_qualifies_shared_columns_on_joined_wildcards(array $columns): void
    {
        app('datatables.request')->merge([
            'columns' => [
                ['data' => 'id', 'search' => ['value' => '19']],
                ['data' => 'created_at', 'searchable' => false],
            ],
            'search' => ['value' => '19'],
            'order' => [['column' => 1, 'dir' => 'asc']],
        ]);

        $query = DB::table('users as u')->join('posts', 'u.id', '=', 'posts.user_id')->select($columns);
        $result = app('datatables')->of($query)->toArray();

        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame(3, $result['recordsFiltered']);
        $this->assertSame(2, substr_count($query->toSql(), 'LOWER("u"."id") LIKE ?'));
        $this->assertStringContainsString('order by "u"."created_at" asc', $query->toSql());
    }

    #[Test]
    public function it_qualifies_the_related_id_inside_a_joined_relationship_search(): void
    {
        app('datatables.request')->merge([
            'columns' => [['data' => 'heart.id']],
            'search' => ['value' => '19'],
        ]);

        $query = Post::with('heart')->select(self::POSTS_WILDCARD);
        app('datatables')->of($query)->filtering();

        $this->assertStringContainsString('LOWER("hearts"."id") LIKE ?', $query->toSql());
        $this->assertCount(3, $query->get());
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

        $table = $this->usersTable()
            ->addColumn('profiles.name', 'display')
            ->addColumn('label', 'label');

        $table->columnSearch();

        $this->assertSame(self::SELECT_USERS_SQL.' where LOWER("users"."name") LIKE ?', $table->getQuery()->toSql());
        $this->assertSame(['%record%'], $table->getQuery()->getBindings());
    }

    #[Test]
    #[DataProvider('columnControlCases')]
    public function it_checks_column_control_search(string $column, bool $allowed = false, string $select = 'users.*'): void
    {
        app('datatables.request')->merge([
            'columns' => [[
                'data' => $column,
                'columnControl' => ['search' => ['value' => 'Record', 'logic' => 'starts', 'type' => 'text']],
            ]],
        ]);

        $table = $this->usersTable($select);
        $before = $table->getQuery()->toSql();
        $table->columnControlSearch();

        $this->assertSame($before.($allowed ? ' where "users"."name" LIKE ?' : ''), $table->getQuery()->toSql());
        $this->assertSame($allowed ? ['Record%'] : [], $table->getQuery()->getBindings());
    }

    public static function columnControlCases(): array
    {
        return [
            'public column' => ['users.name', true],
            'alias of a blocked source' => [self::CREDENTIAL_ALIAS, false, self::USER_PASSWORD_AS_CREDENTIAL],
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
}
