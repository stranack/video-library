<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_DIR', __DIR__);

mb_internal_encoding('UTF-8');

$GLOBALS['CONFIG'] = [
    'site_title'           => 'Video Library',
    'admin_password'       => '',
    'family_password'      => '',
    'remember_days'        => 365,
    'dropbox_app_key'      => '',
    'dropbox_app_secret'   => '',
    'sections'             => [
        'movies'        => ['label' => 'Movies', 'path' => '/Movies'],
        'tv'            => ['label' => 'TV', 'path' => '/TV'],
        'documentaries' => ['label' => 'Documentaries', 'path' => '/Documentaries'],
    ],
    'cron_key'             => '',
    'cron_time_budget'     => 300,
    'allow_search_engines' => false,
    'timezone'             => 'UTC',
    'local_library_path'   => '',
    'data_dir'             => '',
    'tmdb_token'           => '',
    'omdb_key'             => '',
    'cover_art_lookup'     => true,
];

$configFile = APP_DIR . '/config.php';
if (is_file($configFile)) {
    $loaded = require $configFile;
    if (is_array($loaded)) {
        $GLOBALS['CONFIG'] = array_merge($GLOBALS['CONFIG'], $loaded);
    }
    define('CONFIG_LOADED', true);
} else {
    define('CONFIG_LOADED', false);
}

define('DATA_DIR', rtrim($GLOBALS['CONFIG']['data_dir'] ?: APP_ROOT . '/data', '/'));
define('POSTER_DIR', APP_ROOT . '/posters');
define('LIBRARY_FILE', DATA_DIR . '/library.json');
define('STATE_FILE', DATA_DIR . '/state.json');

date_default_timezone_set($GLOBALS['CONFIG']['timezone'] ?: 'UTC');

require APP_DIR . '/helpers.php';
require APP_DIR . '/Sources.php';
require APP_DIR . '/Library.php';
require APP_DIR . '/Sync.php';
require APP_DIR . '/Artwork.php';
require APP_DIR . '/Watched.php';
require APP_DIR . '/Ratings.php';
