<?php

/**
 * BicBucStriim settings
 *
 * Copyright 2012-2023 Rainer Volz
 * Copyright 2023-     mikespub
 * Licensed under MIT License, see LICENSE
 *
 */

use BicBucStriim\AppData\Settings;

# Initial Application Name - display name can be changed in configuration
$appname = getenv('BBS_APP_NAME') ?: Settings::APP_NAME;
# App version
$appversion = Settings::APP_VERSION;
# Base path - null means undefined, empty '' or '/bbs' etc. mean predefined
$basepath = getenv('BBS_BASE_PATH') ?: null;
# SQLite database file path
$dataDbPath = getenv('BBS_DATA_DB') ?: 'data/data.db';
# Run mode
$mode = !empty(getenv('BBS_DEBUG_MODE')) ? 'debug' : 'production';
#$mode = 'debug';
#$mode = 'development';
# Optional Twig cache dir for compiled templates, e.g. 'data/cache' for dir path, true for temp dir, false for no cache
$twigCache = getenv('BBS_TWIG_CACHE') ?: false;

# Init app globals
$settings = new Settings();
$settings['appname'] = $appname;
$settings['version'] = $appversion;
$settings['basepath'] = $basepath;
$settings['sep'] = ' :: ';
# Provide basic json api interface - configurable via environment variable
$settings['hasapi'] = getenv('BBS_HAS_API') ?: false;
# Allowed CORS origin - string or array of allowed origins
$settings['cors_origin'] = '*';

$knownConfigs = Settings::getKnownConfigs();
$settings->display_app_name = $appname;

return [
    'appname' => $appname,
    'appversion' => $appversion,
    'basepath' => $basepath,
    'dataDbPath' => $dataDbPath,
    'twigCache' => $twigCache,
    'globalSettings' => $settings,
    'knownConfigs' => $knownConfigs,
    'mode' => $mode,
];
