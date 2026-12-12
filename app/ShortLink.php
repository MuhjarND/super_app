<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

class ShortLink extends Model
{
    protected $fillable = ['alias', 'destination_url', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];

    public static function reservedAliases(): array
    {
        $names = array_map('strtolower', scandir(public_path()) ?: []);
        foreach (Route::getRoutes() as $route) {
            $prefix = explode('/', trim($route->uri(), '/'), 2)[0];
            if ($prefix !== '' && strpos($prefix, '{') === false) {
                $names[] = strtolower($prefix);
            }
        }

        return array_fill_keys($names, true);
    }
}
