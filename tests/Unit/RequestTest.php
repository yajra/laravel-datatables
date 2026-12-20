<?php

namespace Yajra\DataTables\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Yajra\DataTables\Tests\TestCase;
use Yajra\DataTables\Utilities\Request;

class RequestTest extends TestCase
{
    #[Test]
    public function it_can_get_the_base_request()
    {
        $request = $this->getRequest();

        $this->assertInstanceOf(\Illuminate\Http\Request::class, $request->getBaseRequest());
    }

    /**
     * @return Request
     */
    protected function getRequest()
    {
        return new Request;
    }

    #[Test]
    public function it_is_searchable()
    {
        $_GET['search']['value'] = '';
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertFalse($request->isSearchable());

        $_GET['search']['value'] = 'foo';
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertTrue($request->isSearchable());

        $_GET['search']['value'] = '0';
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertTrue($request->isSearchable());
    }

    #[Test]
    public function it_can_get_column_keyword()
    {
        $_GET['columns'] = [];
        $_GET['columns'][] = [
            'search' => [
                'value' => 'foo',
            ],
        ];
        $_GET['columns'][] = [
            'search' => [
                'value' => 'bar',
            ],
        ];

        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertEquals('foo', $request->columnKeyword(0));
        $this->assertEquals('bar', $request->columnKeyword(1));
    }

    #[Test]
    public function it_prepares_column_control_search_value_arrays()
    {
        $_GET['columns'] = [];
        $_GET['columns'][] = [
            'columnControl' => [
                'list' => ['baz'],
                'search' => [
                    'value' => ['foo', 'bar'],
                    'logic' => 'equal',
                    'type' => 'text',
                ],
            ],
        ];

        request()->merge($_GET);
        $request = $this->getRequest();

        $this->assertSame('foo bar', $request->columnControl(0)['search']['value']);
        $this->assertSame(['baz'], $request->columnControl(0)['list']);
        $this->assertSame('foo bar', $request->columnControlSearch(0)['value']);
    }

    #[Test]
    public function it_has_orderable_columns()
    {
        $_GET['columns'] = [];
        $_GET['columns'][] = [
            'orderable' => 'true',
            'search' => [
                'value' => 'foo',
            ],
        ];
        $_GET['order'] = [];
        $_GET['order'][] = [
            'column' => 0,
            'dir' => 'asc',
        ];
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertEquals([
            ['column' => 0, 'direction' => 'asc'],
        ], $request->orderableColumns());

        $this->assertTrue($request->isOrderable());
        $this->assertTrue($request->isColumnOrderable(0));
    }

    #[Test]
    public function it_has_will_set_descending_on_other_values_on_orderable_columns()
    {
        $_GET['columns'] = [];
        $_GET['columns'][] = [
            'orderable' => 'true',
            'search' => [
                'value' => 'foo',
            ],
        ];
        $_GET['order'] = [];
        $_GET['order'][] = [
            'column' => 0,
            'dir' => 'bar',
        ];
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertEquals([
            ['column' => 0, 'direction' => 'desc'],
        ], $request->orderableColumns());

        $this->assertTrue($request->isOrderable());
        $this->assertTrue($request->isColumnOrderable(0));
    }

    #[Test]
    public function it_has_searchable_column_index()
    {
        $_GET['columns'] = [];
        $_GET['columns'][] = ['name' => 'foo', 'searchable' => 'true', 'search' => ['value' => 'foo']];
        $_GET['columns'][] = ['name' => 'bar', 'searchable' => 'false', 'search' => ['value' => 'foo']];
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertEquals([0], $request->searchableColumnIndex());

        $this->assertTrue($request->isColumnSearchable(0, false));
        $this->assertFalse($request->isColumnSearchable(1, false));

        $this->assertTrue($request->isColumnSearchable(0, true));
        $this->assertFalse($request->isColumnSearchable(1, false));

        $this->assertEquals('foo', $request->columnName(0));
        $this->assertEquals('bar', $request->columnName(1));
    }

    #[Test]
    public function it_has_keyword()
    {
        $_GET['search'] = [];
        $_GET['search'] = ['value' => 'foo'];
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertEquals('foo', $request->keyword());
    }

    #[Test]
    public function it_is_paginationable_without_a_maximum()
    {
        config(['datatables.max_length' => null]);

        $_GET['start'] = 1;
        $_GET['length'] = 10;
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertTrue($request->isPaginationable());

        $_GET['start'] = 1;
        $_GET['length'] = -1;
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertFalse($request->isPaginationable());

        $_GET['start'] = null;
        $_GET['length'] = 1;
        request()->merge($_GET);
        $request = $this->getRequest();
        $this->assertFalse($request->isPaginationable());
    }
}
