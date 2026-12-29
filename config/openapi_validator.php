<?php

/*
 * Laravel OpenAPI Validator Config
 */
return [
    /*
    |--------------------------------------------------------------------------
    | OpenAPI path
    |--------------------------------------------------------------------------
    |
    | This is the path to the OpenAPI spec (likely openapi.yaml, openapi.yml, or
    | openapi.json). It can also be an http(s) URL that ends in one of those
    | extensions.
    |
    */
    'spec_path' => env('OPENAPI_PATH', base_path('openapi.yaml')),

    // Extra Laravel route prefix not present in the OpenAPI server URL or path.
    'api_prefix' => env('OPENAPI_API_PREFIX', ''),
];
