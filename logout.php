<?php
require_once __DIR__ . '/src/config/config.php';

if ( isPostRequest() ) {

    verifyCsrfOrDie();

    // Delete the session array and browser cookie
    $_SESSION = array();
    
    $params = session_get_cookie_params();
    setcookie(
        session_name(), '', time() - 42_000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );

    // Destroy the session and redirect to home page
    session_destroy();

}

header( 'Location: index.php' );
exit;