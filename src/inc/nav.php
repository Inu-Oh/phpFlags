<nav id="sideNavbar" class="sidenav bg-light">
            
<?php 
    if ( isset( $_SESSION['username'] ) ) {
        $userName = htmlspecialchars( $_SESSION['username'], ENT_QUOTES, 'UTF-8' );
        $csrfToken = htmlspecialchars( $_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8' );
        echo '<div class="card card-body m-3 p-4 bg-light border-5 border-white rounded-4">
            <div id="userId" class="card-title fs-3">
                <i class="fa-regular fa-user-circle"></i> &nbsp;' . $userName . 
            '</div>
            <div class="card-text py-2">
                <form method="post" action="logout.php">
                    <input type="hidden" name="csrf_token" value="'. $csrfToken . '">
                    <button type="submit" class="nav-submit-link">
                        <i class="fa-solid fa-right-from-bracket"></i>&nbsp; Logout
                    </button>
                </form>
            </div>
        </div>
        <div class="card card-body m-3 bg-light border-5 border-white rounded-4">';

        echo '<div id="modesTitle" class="card-title fw-bold">Quiz modes</div>
            <div class="card-text">';

        if ( isset( $_SESSION['quizMode'] ) ) {
            if ( $_SESSION['quizMode'] == 'practice' ) {
                if ( $_SESSION['testedCards'] < $_SESSION['questionCount'] ) {
                    echo switchModeButton( 'learn', 'fa-graduation-cap', 'Learn', 'Discover new content' );
                }
                echo switchModeButton( 'challenge', 'fa-ranking-star', 'Gauntlet', 'Top challenge' );
                echo switchModeButton( 'review', 'fa-dumbbell', 'Review', 'Random cards' );

            } elseif ( $_SESSION['quizMode'] == 'review' ) { 
                if ( $_SESSION['testedCards'] < $_SESSION['questionCount'] ) {
                    echo switchModeButton( 'learn', 'fa-graduation-cap', 'Learn', 'Discover new content' );
                }
                echo switchModeButton( 'challenge', 'fa-ranking-star', 'Gauntlet', 'Top challenge' );
                echo switchModeButton( 'practice', 'fa-weight-hanging', 'Cram', 'Practice tough cards' );

            } elseif ( $_SESSION['quizMode'] == 'challenge' ) { 
                if ( $_SESSION['testedCards'] < $_SESSION['questionCount'] ) {
                    echo switchModeButton( 'learn', 'fa-graduation-cap', 'Learn', 'Discover new content' );
                }
                echo switchModeButton( 'review', 'fa-dumbbell', 'Review', 'Random cards' );
                echo switchModeButton( 'practice', 'fa-weight-hanging', 'Cram', 'Practice tough cards' );
            }
        } else {
            echo switchModeButton( 'practice', 'fa-weight-hanging', 'Cram', 'Practice tough cards' );
            echo switchModeButton( 'challenge', 'fa-ranking-star', 'Gauntlet', 'Top challenge' );
            echo switchModeButton( 'review', 'fa-dumbbell', 'Review', 'Random cards' );
        }
    } else {
        echo '<div class="card card-body m-3 bg-light border-5 border-white rounded-4">
            <div class="card-text">
                <a class="py-3" href="login.php">
                    <i class="fa-solid fa-right-to-bracket"></i>&nbsp; Login
                </a>
                <a class="pb-3" href="register.php">
                    <i class="fa-regular fa-id-card"></i>&nbsp; Register
                </a>';
    }
    if ( str_contains( $_SERVER['REQUEST_URI'], 'glossary.php' ) ) {
        echo '<a href="index.php">
                <i class="fa-solid fa-person-walking-arrow-loop-left"></i> Quiz
            </a>
            <label class="text-secondary info-text m-1 pb-2">
                Return to quiz</label>';
    } elseif ( str_ends_with( $_SERVER['REQUEST_URI'], 'index.php' ) ) {
        echo '<a href="glossary.php">
                <i class="fa-solid fa-book-open-reader"></i>&nbsp; Glossary
            </a>
            <label class="text-secondary info-text m-1 pb-2">
                Review, search, learn</label>';
    }
    echo    '</div>
        </div>
    </div>';
?>

</nav>