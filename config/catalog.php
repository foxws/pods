<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Application Catalog
|--------------------------------------------------------------------------
|
| The repositories the Install application page offers applications from
| are settings (Foundation\Settings\CatalogSettings), edited under
| Settings, Catalog. Only what's pinned to a release of Pods is kept here.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Pods Proxy
    |--------------------------------------------------------------------------
    |
    | Where the Proxy section of a host's settings installs the Pods proxy
    | from, as the application pods-proxy: Caddy, as plain Quadlet files.
    |
    */

    'proxy' => [
        'repository' => 'https://github.com/foxws/pods',
        'reference' => 'v2.10.0',
        'path' => 'containers/proxy',
    ],

    /*
    |--------------------------------------------------------------------------
    | Pods
    |--------------------------------------------------------------------------
    |
    | Where install.sh installs Pods itself from, as the application pods.
    | pods:source links that application to it, so Pods keeps its source
    | and reads its pods.yml. install.sh passes its own PODS_REF.
    |
    */

    'pods' => [
        'repository' => 'https://github.com/foxws/pods',
        'reference' => 'v2.10.0',
        'path' => 'containers/quadlets/production',
    ],

];
