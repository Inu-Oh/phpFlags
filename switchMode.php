<?php
require_once __DIR__ . '/src/config/config.php';
require_once __DIR__ . '/src/libs/utils.php';

if ( empty( $_SESSION['csrf_token'] ) )
    $_SESSION['csrf_token'] = bin2hex( random_bytes( 32 ) );

if ( isPostRequest() ) {
    verifyCsrfOrDie();
    header( 'Location: index.php' );
    return;
}

// TODO - Since this is changing session state, convert this page to use POST
if ( isGetRequest() && isset( $_GET['mode'] ) ) {

    // TODO - verifyCsrfOrDie(); // Check before any state changes
    // Currently geting an error for above function because this is a post request

    if ( !isset( $_SESSION['username'] ) ) {
        header( 'Location: index.php' );
        return;
    }

    $mode = $_GET['mode'];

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