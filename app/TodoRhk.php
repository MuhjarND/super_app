<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class TodoRhk extends Model
{
    protected $fillable = ['user_id', 'year', 'name', 'drive_folder_url'];
}
