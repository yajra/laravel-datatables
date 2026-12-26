<?php

namespace Yajra\DataTables\Tests\Unit;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\Tests\TestCase;
use Yajra\DataTables\Utilities\SelectParser;

class SelectParserTest extends TestCase
{
    #[Test]
    #[TestWith(['CASE WHEN users.id = 1 THEN 1 ELSE 0 END'])]
    #[TestWith(['users.id % 2'])]
    #[TestWith(['users.id + user_id'])]
    #[TestWith(["users.name || 'suffix'"])]
    #[TestWith(['users.name IS NOT NULL'])]
    #[TestWith(['users.name COLLATE NOCASE'])]
    public function it_keeps_unaliased_expressions_intact(string $expression): void
    {
        $parser = new SelectParser(DB::connection());
        $select = $parser->parse([DB::raw('DISTINCT '.$expression)], true);

        $this->assertSame([], $select['columns']);
        $this->assertSame($expression, DB::connection()->getQueryGrammar()->columnize($select['expressions']));
    }

    #[Test]
    public function it_strips_only_the_alias_from_a_raw_expression(): void
    {
        $parser = new SelectParser(DB::connection());
        $select = $parser->parse([DB::raw('users.name end, users.id % 2 parity, CASE WHEN users.id = ? THEN 1 END "flag"')], true);

        $this->assertSame(['end', 'parity', 'flag'], array_keys($select['columns']));
        $this->assertSame(['users.name'], $select['sources']['end']);
        $this->assertSame(
            'users.name, users.id % 2, CASE WHEN users.id = ? THEN 1 END',
            DB::connection()->getQueryGrammar()->columnize($select['expressions'])
        );
    }
}
