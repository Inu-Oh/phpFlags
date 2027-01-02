<?php
require_once __DIR__ . '/src/config/config.php';
require_once __DIR__ . '/src/libs/utils.php';

if ( isPostRequest() ) {

    // Verify CSRF token before proceeding.
    $sessionToken = is_string( $_SESSION['csrf_token'] ?? NULL ) ? $_SESSION['csrf_token'] : NULL;
    $postToken = is_string( $_POST['csrf_token'] ?? NULL ) ? $_POST['csrf_token'] : NULL;

    $csrfError = verifyCsrf( $sessionToken, $postToken );
    if ( $csrfError === 'expired' ) {
        $_SESSION['message'] = 'Your session expired. Please try again.';
        header( 'Location: index.php?expired=1' );
        exit;
    }

    if ( $csrfError  === 'invalid' ) {
        http_response_code( 403 );
        exit( 'CSRF token validation failed.' );
    }

    // Delete the session array and browser cookies, then destroy session with params in config.php
    $_SESSION = array();
    
    $params = session_get_cookie_params();
    setcookie( session_name(), '', [
        'expires' => time() - 42_000,
        'path' => $params['path'],
        'domain' => $params['domain'] ?? '',
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => 'Lax'
    ] );

    // Destroy the session and redirect to home page
    session_destroy();

}

header( 'Location: index.php' );
exit;