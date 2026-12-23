<?php

namespace Yajra\DataTables\Tests\Models;

class HiddenRole extends Role
{
    protected $table = 'roles';

    protected $hidden = ['role'];
}
