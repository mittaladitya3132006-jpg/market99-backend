<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiConfig extends Model
{
    protected $table = 'api_configs';

    protected $fillable = [
        'api_code',
        'api_name',
        'description',
        'api_source_type',
        'base_url',
        'endpoint_path',
        'http_method',
        'auth_type',
        'access_key',
        'username',
        'password',
        'bearer_token',
        'api_key_name',
        'api_key_value',
        'timeout_seconds',
        'default_headers',
        'default_query_params',
        'default_body',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'default_headers' => 'array',
        'default_query_params' => 'array',
        'default_body' => 'array',
        'is_active' => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | Hide sensitive fields
    |--------------------------------------------------------------------------
    */
    protected $hidden = [
        'password',
        'bearer_token',
        'access_key',
        'api_key_value',
    ];

    /*
    |--------------------------------------------------------------------------
    | Append computed attributes
    |--------------------------------------------------------------------------
    */
    protected $appends = [
        'full_url',
    ];

    /*
    |--------------------------------------------------------------------------
    | Full API URL accessor
    |--------------------------------------------------------------------------
    */
    public function getFullUrlAttribute(): string
    {
        $base = rtrim((string) $this->base_url, '/');
        $path = ltrim((string) ($this->endpoint_path ?? ''), '/');

        return $path ? "{$base}/{$path}" : $base;
    }
}