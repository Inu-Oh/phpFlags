<?php
require_once __DIR__ . '/src/config/config.php';
require_once __DIR__ . '/src/pdo.php';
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

    // Get data for next quiz question when user clicks 'Next'
    if ( isset($_POST['next']) || ! isset($_SESSION['nextQuestion']) ) {
        
        getQuestion( $pdo );
        header( 'Location: index.php' );
        return;
    }
}

if ( isGetRequest() ) {

    // Prevent opening feedback page when user clicks browser back arrow
    if ( ! isset($_SESSION['feedback']) || ! $_SESSION['feedback'] ) {
        
        header( 'Location: index.php' );
        return;
    }

    // Clear unneeded data from session
    if ( isset($_SESSION['username']) ) {

        if ( isset($_SESSION['score']) ) unset($_SESSION['score']);
    }
}

view('head'); ?>

<body class="p-5 feedback-page">

<?php require_once __DIR__ . '/src/inc/falseNav.php'; ?>
<?php require_once __DIR__ . '/src/inc/infoPane.php'; ?>

<main>
    <div id="q-card"
        class="container pt-3 bg-light border border-5 border-white rounded-4">

        <?= scoreBoard($pdo, $_SESSION['currentQuiz']); ?>

        <div id="quiz-area"></div>

    </div>
</main>

<script id="quiz-feedback" type="text/x-handlebars-template">
<div class="feedback-layout px-3">

    <div id="feedback" 
        class="text-center <?= !empty($_SESSION['correct']) ? 'feedback-success' : 'feedback-failure' ?>">
        <h2 class="pb-2">
            {{#if feedback.correct }}
                You got it right
            {{else}}
                Better luck next time
            {{/if}}
        </h2>
        
        {{#if feedback.misspelled }}
            <p class="text-small">...but check your spelling</p>
        {{/if}}

        {{#if feedback.src}}
            <img id="f-img" src="{{ feedback.src }}" alt="" class="rounded-1">
        {{/if}}

        <h3 class="pt-3">{{ feedback.text }}</h3></span>
    </div>

    <div id="form-div">

    <form method="post" action="" class="form-group">
        <div id="q-form" class="row">
            <input type="hidden" name="csrf_token"
                value="<?= $_SESSION['csrf_token'] ?>">
            <div class="col-9 text-center">
                <input id="answer" type="text" name="answer" class="form-control"
                    value="{{ feedback.user_input }}" disabled>
            </div>
            <div class="col-3">
                <input id="check-button" type="submit" 
                    class="btn btn-outline-success form-control" 
                    name="next" value="Next" autofocus>
            </div>
        </div>
    </form>

    </div>
</div>
</script>

<script>
$(document).ready(function() {
    $.getJSON('answer.php', function(feedback) {
        window.console && console.log(feedback);
        var source = $('#quiz-feedback').html();
        var template = Handlebars.compile(source);
        var context = {};
        context.feedback = feedback;
        $('#quiz-area').replaceWith(template(context));
    }).fail( function() { alert('getJSON feedback fail'); } );

    function adjustPanes() {
        const $falseNav = $('#falseNavbar');
        const $infoPane = $('#infoPane');
        if ( $(window).width() < 890 ) {
            $falseNav.width(0);
            $infoPane.width(0);
        } else {
            $falseNav.width("21%");
            $infoPane.width("21%");
        }
    }

    $(window).on('resize', adjustPanes);

    adjustPanes();

    $(document).on('keydown', function(e) {
        if (e.key === 'Enter') {
            $('#check-button').click();
        }
    });
});
</script>

</body>
</html>