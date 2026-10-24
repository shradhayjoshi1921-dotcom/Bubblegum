<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Bubblegum Chat — Application Bootstrap
|--------------------------------------------------------------------------
|
| Single entry point included by every web-facing script (pages and JSON
| API endpoints). It defines the canonical filesystem paths and loads the
| configuration together with the shared database connection ($conn).
|
| Sessions are deliberately NOT started here: each entry point keeps full
| control over its own session cookie parameters and lifecycle.
|
*/

if (!defined('BUBBLEGUM_ROOT')) {
    define('BUBBLEGUM_ROOT', dirname(__DIR__));

    define('BUBBLEGUM_APP', __DIR__);

    define(
        'BUBBLEGUM_PUBLIC',
        BUBBLEGUM_ROOT . DIRECTORY_SEPARATOR . 'public'
    );

    define(
        'BUBBLEGUM_UPLOAD_DIR',
        BUBBLEGUM_PUBLIC . DIRECTORY_SEPARATOR . 'uploads'
    );

    define(
        'BUBBLEGUM_ATTACHMENT_DIR',
        BUBBLEGUM_UPLOAD_DIR . DIRECTORY_SEPARATOR . 'chat_attachments'
    );
}

require_once BUBBLEGUM_APP . '/config/config.php';
require_once BUBBLEGUM_APP . '/core/db.php';
