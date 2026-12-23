<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for all database work. Of course
    | you may use many connections at once using the Database library.
    |
    */

    'default' => env('DB_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Here are each of the database connections setup for your application.
    | Of course, examples of configuring each database platform that is
    | supported by Laravel is shown below to make development simple.
    |
    |
    | All database work in Laravel is done through the PHP PDO facilities
    | so make sure you have the driver for your particular database of
    | choice installed on your machine before you begin development.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DATABASE_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
        ],

        'dashboard' => [
            'driver' => 'mysql',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'biometricos' => [
            'driver' => 'mysql',
            'url' => env('DATABASE_URL'),
            'host' => env('BIOMETRICOS_DB_HOST', '127.0.0.1'),
            'port' => env('BIOMETRICOS_DB_PORT', '3306'),
            'database' => env('BIOMETRICOS_DB_DATABASE', 'forge'),
            'username' => env('BIOMETRICOS_DB_USERNAME', 'forge'),
            'password' => env('BIOMETRICOS_DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'dashboard1' => [
            'driver' => 'mysql',
            'url' => env('DATABASE_URL'),
            'host' => env('DASHBOARD_DB_HOST', '127.0.0.1'),
            'port' => env('DASHBOARD_DB_PORT', '3306'),
            'database' => env('DASHBOARD_DB_DATABASE', 'forge'),
            'username' => env('DASHBOARD_DB_USERNAME', 'forge'),
            'password' => env('DASHBOARD_DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'ubos' => [
            'driver' => 'mysql',
            'url' => env('DATABASE_URL'),
            'host' => env('UBOS_DB_HOST', '127.0.0.1'),
            'port' => env('UBOS_DB_PORT', '3306'),
            'database' => env('UBOS_DB_DATABASE', 'forge'),
            'username' => env('UBOS_DB_USERNAME', 'forge'),
            'password' => env('UBOS_DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'a3' => [
            'driver' => 'pgsql',
            'url' => env('DATABASE_URL'),
            'host' => env('A3_DB_HOST', '127.0.0.1'),
            'port' => env('A3_DB_PORT', '3306'),
            'database' => env('A3_DB_DATABASE', 'forge'),
            'username' => env('A3_DB_USERNAME', 'forge'),
            'password' => env('A3_DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8',
            'collation' => 'utf8_general_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => null,
        ],

        'nissan_universidad' => [
            'driver' => 'sqlsrv',
            'url' => env('DATABASE_URL'),
            'host' => env('UNIVERSIDAD_DB_HOST', 'localhost'),
            'port' => env('UNIVERSIDAD_DB_PORT', '1433'),
            'database' => env('UNIVERSIDAD_DB_DATABASE', 'forge'),
            'username' => env('UNIVERSIDAD_DB_USERNAME', 'forge'),
            'password' => env('UNIVERSIDAD_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            //ENTORNO DE DESARROLLO
            'encrypt' => 'false',  // Desactivar SSL
            'trust_server_certificate' => 'true',  // Confiar en el certificado
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'true'),
        ],

        'nissan_azcapotzalco' => [
            'driver' => 'sqlsrv',
            'url' => env('DATABASE_URL'),
            'host' => env('AZCAPOTZALCO_DB_HOST', 'localhost'),
            'port' => env('AZCAPOTZALCO_DB_PORT', '1433'),
            'database' => env('AZCAPOTZALCO_DB_DATABASE', 'forge'),
            'username' => env('AZCAPOTZALCO_DB_USERNAME', 'forge'),
            'password' => env('AZCAPOTZALCO_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            //ENTORNO DE DESARROLLO
            'encrypt' => 'false',  // Desactivar SSL
            'trust_server_certificate' => 'true',  // Confiar en el certificado
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'true'),
        ],

        'nissan_campestre' => [
            'driver' => 'sqlsrv',
            'url' => env('DATABASE_URL'),
            'host' => env('CAMPESTRE_DB_HOST','localhost'),
            'port' => env('CAMPESTRE_DB_PORT', '1433'),
            'database' => env('CAMPESTRE_DB_DATABASE', 'forge'),
            'username' => env('CAMPESTRE_DB_USERNAME', 'forge'),
            'password' => env('CAMPESTRE_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            //ENTORNO DE DESARROLLO
            'encrypt' => 'false',  // Desactivar SSL
            'trust_server_certificate' => 'true',  // Confiar en el certificado
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'true'),
        ],

        'intranet' => [
            'driver' => 'mysql',
            'url' => env('DATABASE_URL'),
            'host' => env('INTRANET_DB_HOST', '127.0.0.1'),
            'port' => env('INTRANET_DB_PORT', '3306'),
            'database' => env('INTRANET_DB_DATABASE', 'forge'),
            'username' => env('INTRANET_DB_USERNAME', 'forge'),
            'password' => env('INTRANET_DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'autos' => [
            'driver' => 'mysql',
            'url' => env('DATABASE_URL'),
            'host' => env('AUTOS_DB_HOST', '127.0.0.1'),
            'port' => env('AUTOS_DB_PORT', '3306'),
            'database' => env('AUTOS_DB_DATABASE', 'forge'),
            'username' => env('AUTOS_DB_USERNAME', 'forge'),
            'password' => env('AUTOS_DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                // PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],


        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'forge'),
            'username' => env('DB_USERNAME', 'forge'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

        'renault' => [
            'driver' => 'sqlsrv',
            'url' => env('DATABASE_URL'),
            'host' => env('RENAULT_DB_HOST', 'localhost'),
            'port' => env('RENAULT_DB_PORT', '1433'),
            'database' => env('RENAULT_DB_DATABASE','forge'),
            'username' => env('RENAULT_DB_USERNAME', 'forge'),
            'password' => env('RENAULT_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            // 'prefix_indexes' => true,
            // 'options' => [
            //     'Encrypt' => env('RENAULT_DB_ENCRYPT', 'no'),
            //     'TrustServerCertificate' => env('RENAULT_DB_TRUST_SERVER_CERTIFICATE', true),
            // ],




             'encrypt' => env('DB_ENCRYPT', 'yes'),
             'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'true'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run in the database.
    |
    */

    'migrations' => 'migrations',

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as APC or Memcached. Laravel makes it easy to dig right in.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_database_'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],

];
