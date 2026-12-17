<?php
/*
 * Video Library: settings
 *
 * Copy this file to config.php (in the same app/ folder) and fill in the values.
 * config.php is never served to visitors: the app/ folder is blocked by .htaccess.
 */
return [

    // Shown in the header and the browser tab.
    'site_title' => 'Video Library',

    // Password for admin.php (connecting Dropbox, running a sync by hand).
    // Use something long. It also works on the family sign-in page.
    'admin_password' => 'change-me-to-something-long',

    // The password the family types to watch. At least 4 characters.
    // Changing it signs out every browser and the Roku channel.
    'family_password' => 'change-me',

    // How many days a browser stays signed in with the family password.
    'remember_days' => 365,

    // Dropbox app credentials, from https://www.dropbox.com/developers/apps
    // (the "App key" and "App secret" on your app's Settings tab).
    'dropbox_app_key'    => '',
    'dropbox_app_secret' => '',

    // The Dropbox folders the library reads, in the order they appear in the
    // menu. Paths start with a slash and leave out your computer's own
    // folders: ~/Dropbox/TV on your computer is '/TV'. A folder that doesn't
    // exist yet just shows as empty.
    'sections' => [
        'movies'        => ['label' => 'Movies',        'path' => '/Movies'],
        'tv'            => ['label' => 'TV',            'path' => '/TV'],
        'documentaries' => ['label' => 'Documentaries', 'path' => '/Documentaries'],
    ],

    // Secret used by cron.php?key=... if you trigger syncs from a web cron
    // service instead of a cPanel cron job. Leave empty to switch cron.php off.
    'cron_key' => '',

    // How many seconds one cron-job sync may spend fetching posters.
    'cron_time_budget' => 300,

    // false adds a "noindex" tag so search engines leave the site alone.
    'allow_search_engines' => false,

    // Time zone for dates on the admin page and in the sync log,
    // for example 'America/Toronto'.
    'timezone' => 'UTC',

    // Cover art for titles whose Dropbox folder has no picture of its own
    // (a poster.jpg, folder.jpg or cover.jpg there always wins). TV shows are
    // looked up on TVmaze, which needs no key. Films and documentaries need a
    // free TMDB account: at themoviedb.org, open Settings, then API, and paste
    // the "API Read Access Token" (or the shorter "API key") here.
    // TMDB is free for non-commercial use with a credit, which the site's
    // footer shows. Set cover_art_lookup to false to switch all of this off.
    'tmdb_token'       => '',
    'cover_art_lookup' => true,

    // Rotten Tomatoes scores, from OMDb. Get a free key at
    // https://www.omdbapi.com/apikey.aspx (click the activation link in the
    // email they send), then paste the key here. Free keys allow 1,000
    // requests a day; the hourly sync uses at most 40 an hour and stops at
    // 900 a day. OMDb's content is CC BY-NC 4.0, credited in the footer.
    'omdb_key'         => '',

    // Advanced: read the videos from a folder on this server instead of
    // Dropbox (each section's path is then a folder inside this one).
    // Leave empty to use Dropbox.
    'local_library_path' => '',

    // Advanced: keep data (the catalogue, sync state and Dropbox token)
    // outside the website folder. Leave empty to use videos/data/.
    'data_dir' => '',
];
