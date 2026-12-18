<?php

namespace Yajra\DataTables\Tests\Models;

use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    protected $guarded = [];

    protected $hidden = ['secret'];

    public function users()
    {
        return $this->belongsToMany(User::class);
    }
}
