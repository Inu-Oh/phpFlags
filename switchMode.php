<?php
require_once __DIR__ . '/src/config/config.php';
require_once __DIR__ . '/src/libs/utils.php';

if ( ! isPostRequest() && empty( $_SESSION['csrf_token'] ) )
    $_SESSION['csrf_token'] = bin2hex( random_bytes( 32 ) );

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
    
    if ( !isset( $_SESSION['username'] ) ) {
        header( 'Location: index.php' );
        return;
    }

    $mode = $_POST['mode'];

    if (  !in_array( $mode, ['learn', 'practice', 'review', 'challenge'], TRUE ) ) {
        header( 'Location: index.php' );
        return;
    }

    // Clear prior quiz state, then apply the selected mode.
    unset(
        $_SESSION['currentQuiz'],
        $_SESSION['nextQuestion'],
        $_SESSION['challengeList'],
        $_SESSION['practiceList'],
        $_SESSION['reviewList']
    );

    if ( $mode == 'learn' ) {

        unset( $_SESSION['quizMode'] );

    } else {

        $_SESSION['quizMode'] = $mode;

        switch ( $mode ) {
            case 'practice':
                getPracticeList();
                break;
            case 'review':
                getReviewList();
                break;
            case 'challenge':
                getChallengeList();
                break;
        }

        setModeQuizStats();
    }
    
    header( 'Location: index.php' );
    return;
}

if ( isGetRequest() && isset( $_GET['mode'] ) ) {

    header( 'Location: index.php' );
    return;
}