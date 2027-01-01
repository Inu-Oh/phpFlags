<?php
// Quiz lists
define("FLAG_COUNTRY", 1);
define("FLAG_CAPITAL", 2);
define("COUNTRY_CAPITAL", 3);
define("CAPITAL_COUNTRY", 4);

// Grading
define("PERFECT_SCORE", 100);
define("PASS_THRESHOLD", 85);
define("PENALTY_BY_LENGTH", [2 => 0.3, 3 => 0.20, 4 => 0.10, 5 => 0.05]);


// Adds the user's average performance strength and grade to each country in glossary list
function addGradesToGlossary( PDO $pdo, array $countries, int $userId ): array {

    $sql = 'SELECT country_id,
                   AVG(strength) AS strength
                FROM progress
                WHERE user_id=:user_id
                    AND jsonb_array_length(scores) > 0
                GROUP BY country_id';

    $stmt = $pdo->prepare( $sql );
    $stmt->execute( [':user_id' => $userId] );

    $strengths = [];
    foreach ( $stmt->fetchAll(PDO::FETCH_ASSOC) AS $row ) {
        $strengths[$row['country_id']] = (float) $row['strength'];
    }


    foreach ( $countries as $pk => $country ) {
        if ( isset( $strengths[$pk] ) ) {
            $countries[$pk]['strength'] = $strengths[$pk];
            $countries[$pk]['grade'] = (int) round( $strengths[$pk] );
        } else {
            $countries[$pk]['grade'] = 'TBD';
        }
    }

    return $countries;
}


function appendProgressScore( array $scores, int|float|string $score ): array {
    if ( ! is_numeric( $score ) ) {
        throw new InvalidArgumentException( 'Progress scores must be numeric.' );
    }

    $value = (float) $score;

    if ( ! is_finite( $value ) || $value < 0 || $value > 100 ) {
        throw new InvalidArgumentException( 'Progress scores must be between 0 and 100.' );
    }

    $scores[] = $value;
    $scores = array_slice( $scores, -7 );

    return array(
        'scores' => $scores,
        'strength' => (int) round(
            array_sum( $scores ) / count( $scores ),
            0,
            PHP_ROUND_HALF_EVEN
        )
    );
}

// Check answer accuracy
function checkAnswerAccuracy( float $percentAccuracy ): bool {

    if ( ! is_finite( $percentAccuracy ) ||
        $percentAccuracy < 0 || $percentAccuracy > 100 ) {
        throw new InvalidArgumentException ( 'Accuracy must be between 0 and 100.' );
    }

    if ( $percentAccuracy >= PASS_THRESHOLD ) {

        return TRUE;
    }
    return FALSE;
}

// Normalize a name into comparable word tokens.
function normalizeAnswerTokens( $text ): array {
    $text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $text = function_exists( 'mb_strtolower' ) ?
        mb_strtolower( trim( $text ), 'UTF-8' ) :
        strtolower( trim( $text ) );

    $ascii = iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $text );
    if ( $ascii !== FALSE ) $text = $ascii;

    $text = preg_replace( '/[^a-z0-9]+/', ' ', strtolower( $text ) );

    return $text === '' ? [] : explode( ' ', trim( (string) $text ) );
}

// Compare individual words and return a similarity ratio from 0 to 1.
function answerWordSimilarity( string $answerWord, string $referenceWord ): float {
    if ( $answerWord === $referenceWord ) return 1.0;

    similar_text( $answerWord, $referenceWord, $percentage );

    return (float) $percentage / 100.0;
}

// Reduce typo credit more for short reference words.
function answerWordCredit( string $answerWord, string $referenceWord ): float {
    if ( $answerWord === $referenceWord ) return 1.0;

    $penalty = PENALTY_BY_LENGTH[strlen( $referenceWord )] ?? 0.0;

    return answerWordSimilarity( $answerWord, $referenceWord ) * ( 1 - $penalty );
}

// Score in-order word matches using a weighted longest-common-subsequence table.
function scoreAnswerTokens( array $answerWords, array $referenceWords, float $threshold ): float {
    if ( ! $answerWords && ! $referenceWords ) return 100.0;
    if ( ! $answerWords || ! $referenceWords ) return 0.0;

    $previousRow = array_fill( 0, count( $referenceWords ) + 1, 0.0 );

    foreach ( $answerWords as $answerWord ) {
        $currentRow = [0.0];

        foreach ( $referenceWords as $index => $referenceWord ) {
            $column = $index + 1;
            $rawSimilarity = answerWordSimilarity( $answerWord, $referenceWord );
            $matchedCredit = $rawSimilarity >= $threshold
                ? $previousRow[$column - 1] +
                    answerWordCredit( $answerWord, $referenceWord )
                : 0.0;

            $currentRow[] = max(
                $previousRow[$column],
                $currentRow[$column - 1],
                $matchedCredit
            );
        }

        $previousRow = $currentRow;
    }

    $matchedCredit = $previousRow[count( $referenceWords )];
    if ( $matchedCredit === 0.0 ) return 0.0;

    $precision = $matchedCredit / count( $answerWords );
    $recall = $matchedCredit / count( $referenceWords );

    // Return combine scores using harmonic mean (F1 score)
    return 2 * $precision * $recall / ( $precision + $recall ) * 100;
}

// Check the user answer for a match and return accuracy.
function checkUserAnswer( float $threshold = 0.8 ): ?float {
    if ( $threshold < 0.0 || $threshold > 1.0 ) {
        throw new InvalidArgumentException( 'Answer threshold must be between 0 and 1.' );
    }

    $rawAnswer = isset( $_POST['answer'] ) ? (string) $_POST['answer'] : '';
    $_SESSION['userInput'] = htmlspecialchars(
        trim( $rawAnswer ),
        ENT_QUOTES,
        'UTF-8'
    );

    $answer = isset( $_SESSION['answer'] ) ? (string) $_SESSION['answer'] : '';
    $answerWords = normalizeAnswerTokens( $rawAnswer );
    $referenceWords = normalizeAnswerTokens( $answer );
    $percentAccuracy = scoreAnswerTokens( $answerWords, $referenceWords, $threshold );

    // Redirect with feedback if the user entered the distractor.
    $distractor = $_SESSION['distractor'] ?? null;
    if ( is_array( $distractor ) &&
        isset( $distractor[0], $distractor[1], $distractor[2] ) ) {

        $distractorWords = normalizeAnswerTokens( $distractor[0] );
        $distractorAccuracy = scoreAnswerTokens(
            $answerWords,
            $distractorWords,
            $threshold
        );
        $distractorThreshold = $threshold * 100.0;

        if ( $percentAccuracy <= $distractorThreshold &&
            $distractorAccuracy > $distractorThreshold ) {
            $_SESSION['message'] = 'Enter the ' .
                htmlspecialchars( $distractor[2], ENT_QUOTES, 'UTF-8' ) .
                ' not the ' .
                htmlspecialchars( $distractor[1], ENT_QUOTES, 'UTF-8' );

            header( 'Location: index.php' );
            exit();
        }
    }

    return $percentAccuracy;
}

// Prevent showing HTML code for select few special chars in user feedback
function cleanUpUserInputForOutput(): void {
        
    if ( str_contains( $_SESSION['userInput'], '&#039;' ) ) {
        $_SESSION['userInput'] = str_replace( '&#039;', "'", $_SESSION['userInput'] );
    }
    if ( str_contains( $_SESSION['userInput'], '&#045;' ) ) {
        $_SESSION['userInput'] = str_replace( '&#045;', "-", $_SESSION['userInput'] );
    }
}


function decayUserProgressStrength( $pdo, $userId ): void {
    $sql = 'UPDATE progress
                SET strength = GREATEST(
                        25,
                        strength - FLOOR(
                            EXTRACT(EPOCH FROM (NOW() - updated_at)) / 432000
                        )::integer
                    ),
                    updated_at = NOW()
                WHERE user_id=:ui
                    AND strength > 25
                    AND updated_at <= NOW() - INTERVAL \'5 days\'';
    $stmt = $pdo->prepare( $sql );
    $stmt->execute( array( ':ui' => $userId ) );
}


function decodeProgressScores( $encodedScores ): array {
    $scores = is_array( $encodedScores ) ?
        $encodedScores :
        json_decode( (string) $encodedScores, true, 512, JSON_THROW_ON_ERROR );

    if ( ! is_array( $scores ) || count( $scores ) > 7 ) {
        throw new UnexpectedValueException( 'Progress scores must be an array of at most seven values.' );
    }

    $scores = array_values( $scores );
    foreach ( $scores as $score ) {
        if ( ! is_numeric( $score ) || ! is_finite( (float) $score ) ||
            $score < 0 || $score > 100 ) {
            throw new UnexpectedValueException( 'Stored progress scores must be between 0 and 100.' );
        }
    }

    return $scores;
}

// Get country data for Glossary table
function getGlossaryData( $pdo ): array {

    $countries = array();

    $stmt = $pdo->query( 'SELECT * FROM countries' );
    $rows = $stmt->fetchAll();

    foreach ( $rows as $row ) {

        $countries[$row['pk']] = array( 
            'country' => $row['country'],
            'capital' => $row['capital'],
            'src' => 'static/images/' . $row['code'] . '.png'
        );
        $countries[$row['pk']]['hint'] = 
            isset( $row['hint'] ) ? substr( $row['hint'], 2 ) : '';
    }

    return $countries;
}

// Return a random selection of up to 30 questions from the user's lowest 150 strengths
function getChallengeList(): void {

    // Create an array of tested questions with their strength and accuracy
    $candidates = [];

    foreach ( $_SESSION['userProgress'] ?? [] as $key => $questionProgress ) {

        [$strength, $scores] = $questionProgress;

        if ( count( $scores ) ) {
            $key = (int) $key;
            $candidates[$key] = [
                'strength' => $strength,
                'quizId' => intdiv( $key, 10_000 ),
                'questionId' => $key % 10_000,
                'accuracy' => $strength / 100,
            ];
        }
    }

    // Sort by strength, keeping each candidate's original key.
    uasort( $candidates, fn( $a, $b ) => $a['strength'] <=> $b['strength'] );

    // Keep the 150 lowest strengths, then choose 30 randomly.
    $candidates = array_slice( $candidates, 0, 150, true );
    shuffle( $candidates );
    $candidates = array_slice( $candidates, 0, 30 );

    // Remove the internal strength field.
    $challengeList = array_map(
        fn( $item ) => [
            'quizId' => $item['quizId'],
            'questionId' => $item['questionId'],
            'accuracy' => $item['accuracy'],
        ],
        $candidates
    );

    $_SESSION['challengeList'] = $challengeList;
}

// Get question for learn quiz mode
function getLearnQuestion(): void {

    if ( $_SESSION['questionCount'] <= 0 ) {

        header( 'Location: switchMode.php?mode=review' );
        exit();
    }

    // Make an array of all quizzes to choose from
    $quizzes = array();
    if ( count( $_SESSION['flagCountry'] ) > 0 ) $quizzes[] = 'flagCountry';
    if ( count( $_SESSION['flagCapital'] ) > 0 ) $quizzes[] = 'flagCapital';
    if ( count( $_SESSION['countryCapital'] ) > 0 ) $quizzes[] = 'countryCapital';
    if ( count( $_SESSION['capitalCountry'] ) > 0 ) $quizzes[] = 'capitalCountry';
    
    // Choose a random question from a rendomly selected quiz list
    $randomQuiz = $quizzes[ array_rand( $quizzes ) ];
    if ( isset( $_SESSION['nextQuestion'] ) ) unset( $_SESSION['nextQuestion'] );
    $_SESSION['currentQuiz'] = $randomQuiz;
    switch ( $randomQuiz ) {
        case 'flagCountry':
            $_SESSION['nextQuestion'] = array_pop( $_SESSION['flagCountry'] );
            break;
        case 'flagCapital':
            $_SESSION['nextQuestion'] = array_pop( $_SESSION['flagCapital'] );
            break;
        case 'countryCapital':
            $_SESSION['nextQuestion'] = array_pop( $_SESSION['countryCapital'] );
            break;
        case 'capitalCountry':
            $_SESSION['nextQuestion'] = array_pop( $_SESSION['capitalCountry'] );
            break;
    }

    if ( ! isset( $_SESSION['nextQuestion'] ) ) getLearnQuestion();  
}


function getProgressAccuracy( array $userProgress ): float {
    $totalScore = 0;
    $scoreCount = 0;
    foreach ( $userProgress as $questionProgress ) {
        foreach ( $questionProgress[1] as $score ) {
            $totalScore += $score;
            $scoreCount++;
        }
    }

    return $scoreCount > 0 ? $totalScore / $scoreCount : 0;
}

// Get the next quiz question and save it to session
function getQuestion( $pdo ): void {

    if ( ! isset( $_SESSION['username'] ) ) {

        getLearnQuestion();

    } elseif ( ! isset( $_SESSION['quizMode'] )) {

        getUserLearnQuestion( $pdo );

    } elseif ( $_SESSION['quizMode'] == 'practice' ) {
    
        getQuizQuestion('practiceList');
    
    } elseif ( $_SESSION['quizMode'] == 'review' ) {

        getQuizQuestion('reviewList');

    } elseif ( $_SESSION['quizMode'] == 'challenge' )  {

        getQuizQuestion('challengeList');
    }

    // This setting prevents loading feedback page if user click back arrow
    $_SESSION['loaded'] = TRUE;
    $_SESSION['feedback'] = FALSE;
}

// Get next question from the requested quiz list in parameter
function getQuizQuestion(string $quizList): void {

    $allowedQuizLists = array( 'practiceList', 'reviewList', 'challengeList' );
    if ( ! in_array( $quizList, $allowedQuizLists, TRUE ) ) {
        throw new InvalidArgumentException( 'Invalid quiz list.' );
    }

    $quizListItems = isset( $_SESSION[$quizList] ) && is_array( $_SESSION[$quizList] )
        ? $_SESSION[$quizList]
        : array();

    if ( count( $quizListItems ) > 0 ) {

        $nextQuestion = array_shift( $quizListItems );
        $_SESSION[$quizList] = $quizListItems;
        $quizId = $nextQuestion['quizId'];
        $questionId = $nextQuestion['questionId'];
        setQuizAndQuestion( $quizId, $questionId );

    } else {
        // Switch to learn mode if quiz list is empty
        $_SESSION['modeQuizSummary'] = TRUE;

        // ... or to review mode if there are no more cards to learn
        if ( $_SESSION['questionCount'] <= 0 ) {
            header( 'Location: switchMode.php?mode=review' );
            exit();
        }
        $_SESSION['mode'] = $_SESSION['quizMode'];
        unset( $_SESSION['quizMode'] );
    }
}

// Return list of questions from user's learned questions ordered from low to high grade
function getPracticeList(): void {

    // Create an array of practice questions with value grading each question
    $practiceList = array();

    foreach ( $_SESSION['userProgress'] as $key => $questionProgress ) {

        list( $strength, $scores ) = $questionProgress;

        if ( count( $scores ) > 0 ) {
            
            $questionAccuracy = $strength / 100;
            $quizId = intval( round( $key / 10_000 ) );
            $questionId = $key % 10_000;
            $practiceList[] = array(
                'quizId' => $quizId,
                'questionId' => $questionId,
                'accuracy' => $questionAccuracy
            );
        }
    }
    
    # Order the array from lowest to highest accuracy score per question
    usort( $practiceList, function( $a, $b ) {
        return $a['accuracy'] <=> $b['accuracy'];
    });

    # Truncate if too long and save to session
    if ( count( $practiceList ) > 30 ) {
        $_SESSION['practiceList'] = array_slice( $practiceList, 0, 30 );
    } else {
        $_SESSION['practiceList'] = $practiceList;
    }
}

// Return random list of questions from user's learned question set
function getReviewList(): void {

    // Make a list of random 30 previously tested questions from user progress
    $reviewList = array();
    
    foreach ( ( $_SESSION['userProgress'] ) as $key => $questionProgress ) {

        list( $_, $scores ) = $questionProgress;

        if ( count( $scores ) > 0 ) {

            $quizId = intval( round( $key / 10_000 ) );
            $questionId = $key % 10_000;
            $reviewList[] = array( 
                'quizId' => $quizId,
                'questionId' => $questionId
            );
        }
    }

    # Truncate if too long and save to session
    shuffle( $reviewList );
    if ( count( $reviewList ) > 30 ) {
        $_SESSION['reviewList'] = array_slice( $reviewList, 0, 30 );
    } else {
        $_SESSION['reviewList'] = $reviewList;
    }
}

// Return list of user's unlearned questions shuffeled randomly
function getUserLearnList(): void {
    $_SESSION['userLearnList'] = array();

    foreach ( $_SESSION['userProgress'] as $key => $questionProgress ) {

        list( $_, $scores ) = $questionProgress;

        if ( count( $scores ) === 0 ) {

            $quizId = intval( round( $key / 10_000 ) );
            $questionId = $key % 10_000;
            $_SESSION['userLearnList'][] = array( $quizId, $questionId );
        }
    }

    shuffle( $_SESSION['userLearnList'] );
}

// Get logged in user's next learn question
function getUserLearnQuestion( $pdo ): void {
    
    // Create a user learn quiz list if it's not in session
    if ( ! isset( $_SESSION['userLearnList'] ) ) {
        unset( $_SESSION['userProgress'] );
        updateUserProgressInSession( $pdo, NULL ); // The second param is not needed
        getUserLearnList();
    }

    // Get next question data from queue
    if ( count( $_SESSION['userLearnList'] ) > 0 ) {

        $nextQuestion = array_shift( $_SESSION['userLearnList'] );
        list( $quizId, $questionId ) = $nextQuestion;
        setQuizAndQuestion( $quizId, $questionId );

    // Switch to review mode if user has learned all questions
    } else {
        unset( $_SESSION['userLearnList'] );
        header( 'Location: switchMode.php?mode=review' );
        exit();
    }
}

// Retreives all user stats from database for use in scorebard and info pane
function getUserStats( $pdo, $quizId ): void {

    if ( ! isset($_SESSION['userProgress']) ) updateUserProgressInSession( $pdo, $quizId );

    if ( ! isset( $_SESSION['questionCount'] ) ) 
        $_SESSION['questionCount'] = count( $_SESSION['userProgress'] );

    $sql = 'WITH user_progress AS (
                SELECT strength, scores FROM progress WHERE user_id=:pui
            )
            SELECT COUNT(*) FILTER (WHERE jsonb_array_length(scores) > 0)
                    AS total_questions_learned,
                COALESCE((
                    SELECT correct_count FROM users WHERE user_id=:uui
                ), 0) AS correct_count,
                COALESCE((
                    SELECT AVG(score.value::numeric)
                    FROM user_progress AS score_progress
                    CROSS JOIN LATERAL
                        jsonb_array_elements_text(score_progress.scores) AS score(value)
                ), 0) AS accuracy
            FROM user_progress';
    $stmt = $pdo->prepare( $sql );
    $stmt->execute( array(
        ':pui' => $_SESSION['userId'],
        ':uui' => $_SESSION['userId']
    ) );
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ( $row === FALSE ) {
        $_SESSION['message'] = 'Bad value for user_id';
        header( 'Location: index.php' );
        exit;
    } else {
        $_SESSION['testedCards'] = (int) $row['total_questions_learned'];
        $_SESSION['correctCount'] = (int) $row['correct_count'];
        $_SESSION['accuracy'] = (float) $row['accuracy'];
    }
}

// Return grade emoji based on percentage score
function grade(): string {
    if ( ( isset( $_SESSION['testedCards'] ) && $_SESSION['testedCards'] > 0 ) ||
        isset( $_SESSION['accuracy'] ) || isset( $_SESSION['modeQuizAccuracy'] ) ) {
            
        if ( isset( $_SESSION['modeQuizAccuracy'] ) ) {
            if ( $_SESSION['modeQuizTested'] > 0 ) {
                $perc = ( $_SESSION['modeQuizCorrect'] / $_SESSION['modeQuizTested'] ) * 100;
            } else {
                $perc = 100;
            }
        } elseif ( isset( $_SESSION['accuracy'] ) ) {
            $perc = $_SESSION['accuracy'] ;
        } else {
            $perc = ( $_SESSION['score'] / $_SESSION['testedCards'] ) * 100;
        }
        
        if ( $perc >= PASS_THRESHOLD ) {
            $grade = '<i class="fa-regular fa-face-grin-stars"></i>';
        } elseif ( $perc > 70 ) {
            $grade = '<i class="fa-regular fa-face-grin-squint-tears"></i>';
        } elseif ( $perc > 55 ) {
            $grade = '<i class="fa-regular fa-face-grin-tears"></i>';
        } elseif ( $perc > 35 ) {
            $grade = '<i class="fa-regular fa-face-grin"></i>';
        } elseif ( $perc > 20 ) {
            $grade = '<i class="fa-regular fa-face-frown-open"></i>';
        } else {
            $grade = '<i class="fa-regular fa-face-sad-cry"></i>';
        }
    } else {
        $grade = "";
    }
    return $grade;
}


function isGetRequest(): bool {
    return strtoupper( $_SERVER['REQUEST_METHOD'] ) === 'GET';
}


function isPostRequest(): bool {
    return strtoupper( $_SERVER['REQUEST_METHOD'] ) === 'POST';
}


function makeGlossaryTable( $countries, $search ): string {
    $countryList = '<table id="glossary"
        class="table table-light table-striped table-hover float-end">
    <thead class="sticky-top">
        <tr>
            <th scope="col" class="th-sm">Flag</th>
            <th scope="col">
                Country
                <form class="sort-form float-end pe-4 my-1" method="get" action="glossary.php">
                    <input type="hidden" name="search" value="' . $search . '">
                    <button class="sort-btn-top mb-2" type="submit" name="sort" value="asc_country">
                        <i class="fa-solid fa-chevron-up"></i>
                    </button>
                    <button class="sort-btn-bottom" type="submit" name="sort" value="desc_country">
                        <i class="fa-solid fa-chevron-down"></i>
                    </button>
                </form>
            </th>
            <th scope="col">
                Capital
                <form class="sort-form float-end pe-4 my-1" method="get" action="glossary.php">
                    <input type="hidden" name="search" value="' . $search . '">
                    <button class="sort-btn-top mb-2" type="submit" name="sort" value="asc_capital">
                        <i class="fa-solid fa-chevron-up"></i>
                    </button>
                    <button class="sort-btn-bottom" type="submit" name="sort" value="desc_capital">
                        <i class="fa-solid fa-chevron-down"></i>
                    </button>
                </form>
            </th>
            <th scope="col">
                Hint
                <form class="sort-form float-end pe-4 my-1" method="get" action="glossary.php">
                    <input type="hidden" name="search" value="' . $search . '">
                    <button class="sort-btn-top mb-2" type="submit" name="sort" value="asc_hint">
                        <i class="fa-solid fa-chevron-up"></i>
                    </button>
                    <button class="sort-btn-bottom" type="submit" name="sort" value="desc_hint">
                        <i class="fa-solid fa-chevron-down"></i>
                    </button>
                </form>
            </th>
        </tr>
    </thead>
    <tbody>';
    foreach ($countries as $pk => $country) {
        $countryList .= '
            <tr>
                <td class="flag-cell text-center align-middle">
                    <img src="' . $country['src'] . '" class="flag-cell">
                </td>
                <td>' . $country['country'] . '</td>
                <td>' . $country['capital'] . '</td>
                <td class="text-secondary">' . $country['hint'] . '</td>
            </tr>';
    }
    $countryList .= '</tbody>
        </table>';

    return $countryList;
}


function makeUserGlossaryTable( $countries, $search ): string {
    $countryList = '<table id="glossary"
        class="table table-light table-striped table-hover float-end">
    <thead class="sticky-top">
        <tr>
            <th scope="col" class="th-sm">Flag</th>
            <th scope="col">
                Country
                <form class="sort-form float-end pe-4 my-1" method="get" action="glossary.php">
                    <input type="hidden" name="search" value="' . $search . '">
                    <button class="sort-btn-top mb-2" type="submit" name="sort" value="asc_country">
                        <i class="fa-solid fa-chevron-up"></i>
                    </button>
                    <button class="sort-btn-bottom" type="submit" name="sort" value="desc_country">
                        <i class="fa-solid fa-chevron-down"></i>
                    </button>
                </form>
            </th>
            <th scope="col">
                Capital
                <form class="sort-form float-end pe-4 my-1" method="get" action="glossary.php">
                    <input type="hidden" name="search" value="' . $search . '">
                    <button class="sort-btn-top mb-2" type="submit" name="sort" value="asc_capital">
                        <i class="fa-solid fa-chevron-up"></i>
                    </button>
                    <button class="sort-btn-bottom" type="submit" name="sort" value="desc_capital">
                        <i class="fa-solid fa-chevron-down"></i>
                    </button>
                </form>
            </th>
            <th scope="col">
                Hint
                <form class="sort-form float-end pe-4 my-1" method="get" action="glossary.php">
                    <input type="hidden" name="search" value="' . $search . '">
                    <button class="sort-btn-top mb-2" type="submit" name="sort" value="asc_hint">
                        <i class="fa-solid fa-chevron-up"></i>
                    </button>
                    <button class="sort-btn-bottom" type="submit" name="sort" value="desc_hint">
                        <i class="fa-solid fa-chevron-down"></i>
                    </button>
                </form>
            </th>
            <th scope="col"">
                Grade
                <form class="sort-form float-end pe-4 my-1" method="get" action="glossary.php">
                    <input type="hidden" name="search" value="' . $search . '">
                    <button class="sort-btn-top mb-2" type="submit" name="sort" value="asc_grade">
                        <i class="fa-solid fa-chevron-up"></i>
                    </button>
                    <button class="sort-btn-bottom" type="submit" name="sort" value="desc_grade">
                        <i class="fa-solid fa-chevron-down"></i>
                    </button>
                </form>
            </th>
        </tr>
    </thead>
    <tbody>';
    foreach ($countries as $pk => $country) {
        $countryList .= '
            <tr>
                <td class="flag-cell text-center align-middle">
                    <img src="' . $country['src'] . '" class="flag-cell">
                </td>
                <td>' . $country['country'] . '</td>
                <td>' . $country['capital'] . '</td>
                <td class="text-secondary">' . $country['hint'] . '</td>
                <td class="pe-5">'
                    . $country['grade'];
        if ( is_numeric( $country['grade'] ) ) $countryList .= '%';
        $countryList .= '</td>
            </tr>';
    }
    $countryList .= '</tbody>
        </table>';

    return $countryList;
}


function progressCreditForCorrectAnswer( float $score ): int {
    return checkAnswerAccuracy( $score ) ? 1 : 0;
}


function recordProgressScore( $pdo, $userId, $countryId, $quizId, $score ): array {
    $ownsTransaction = ! $pdo->inTransaction();
    if ( $ownsTransaction ) $pdo->beginTransaction();

    try {
        $sql = 'SELECT scores FROM progress
                    WHERE user_id=:ui AND country_id=:ci AND quiz_id=:qi
                    FOR UPDATE';
        $stmt = $pdo->prepare( $sql );
        $stmt->execute( array(
            ':ui' => $userId,
            ':ci' => $countryId,
            ':qi' => $quizId
        ) );
        $row = $stmt->fetch( PDO::FETCH_ASSOC );
        if ( $row === FALSE ) {
            $sql = 'INSERT INTO progress (user_id, country_id, quiz_id, strength, scores)
                        VALUES (:ui, :ci, :qi, 0, \'[]\'::jsonb)
                        ON CONFLICT (user_id, country_id, quiz_id) DO NOTHING';
            $stmt = $pdo->prepare( $sql );
            $stmt->execute( array(
                ':ui' => $userId,
                ':ci' => $countryId,
                ':qi' => $quizId
            ) );

            $stmt = $pdo->prepare( 'SELECT scores FROM progress
                        WHERE user_id=:ui AND country_id=:ci AND quiz_id=:qi
                        FOR UPDATE' );
            $stmt->execute( array(
                ':ui' => $userId,
                ':ci' => $countryId,
                ':qi' => $quizId
            ) );
            $row = $stmt->fetch( PDO::FETCH_ASSOC );
            if ( $row === FALSE ) {
                throw new RuntimeException( 'Unable to load progress for score update.' );
            }
        }

        $progress = appendProgressScore(
            decodeProgressScores( $row['scores'] ),
            $score
        );
        $credit = progressCreditForCorrectAnswer( (float) $score );
        $sql = 'UPDATE progress
                    SET strength = :strength,
                        scores = CAST(:scores AS jsonb),
                        updated_at = NOW()
                    WHERE user_id=:ui AND country_id=:ci AND quiz_id=:qi';
        $stmt = $pdo->prepare( $sql );
        $stmt->execute( array(
            ':strength' => $progress['strength'],
            ':scores' => json_encode( $progress['scores'], JSON_THROW_ON_ERROR ),
            ':ui' => $userId,
            ':ci' => $countryId,
            ':qi' => $quizId
        ) );

        if ( $credit > 0 ) {
            $sql = 'UPDATE users
                        SET correct_count = correct_count + CAST(:credit AS integer)
                        WHERE user_id=:ui';
            $stmt = $pdo->prepare( $sql );
            $stmt->execute( array(
                ':credit' => $credit,
                ':ui' => $userId
            ) );
        }

        if ( $ownsTransaction ) $pdo->commit();
        return array(
            'strength' => $progress['strength'],
            'credit' => $credit
        );
    } catch ( Throwable $exception ) {
        if ( $ownsTransaction && $pdo->inTransaction() ) $pdo->rollBack();
        throw $exception;
    }
}

// Creates HTML for scoreboard
function scoreBoard( $pdo, $quizId=FALSE ): string {

    // Set up data to use in scoreboard depending on user or anonymous data
    if ( isset( $_SESSION['username'] ) ) {
        if ( ! isset( $_SESSION['accuracy'] ) ) {
            getUserStats( $pdo, $quizId );
        }

        $score = round( $_SESSION['accuracy'] ) . '%';
        $conjunction = ' on ';
    } else {
        $score = $_SESSION['score'] ?? 0;
        $conjunction = ' out of ';
    }
    $seen = $_SESSION['testedCards'] ?? 0;
    $card_s = ( $seen != 1 ) ? ' cards ' : ' card ';

    $scoreBoard = '<div class="text-center p-3">
        <h3 id="score" class="bg-secondary text-light rounded py-1">';

    // Text output for review and practice quiz modes
    if ( isset( $_SESSION['quizMode'] ) ) {
        $scoreBoard .=  '<span class="text-warning fw-bold">' . 
                            htmlspecialchars( ucwords( $_SESSION['quizMode'] ) ) . 
                        '</span>';
        
        switch ($_SESSION['quizMode']) {
            case 'practice':
                $cards_left = count( $_SESSION['practiceList'] );
                break;
            case 'review':
                $cards_left = count( $_SESSION['reviewList'] );
                break;
            case 'challenge':
                $cards_left = count( $_SESSION['challengeList'] );
                break;
            default:
                $cards_left = 0;
                print('error'); // TODO - imporve this error
                break;
        }
        
        if ( $cards_left == 0 ) {
            $scoreBoard .= ' last card &nbsp; ';
        } else {
            $scoreBoard .= ' card ' . ( $_SESSION['modeQuizLength'] - $cards_left ) .
                            ' of ' . $_SESSION['modeQuizLength'] . ' &nbsp; ';
        }

        $scoreBoard .= '<span class="text-warning">' .
                            $_SESSION['modeQuizAccuracy'] .
                        '</span>';

    // Text output for learning quiz mode
    } else {
        if ( $seen > 0 ) {
            if ( $score == $seen || $score == '100%' ) {
                $scoreBoard .= 'Perfect score - ' .
                    htmlspecialchars( $_SESSION['testedCards'], ENT_QUOTES, 'UTF-8' ) . 
                    $card_s;

            } else {
                $scoreBoard .= 'You got '
                    . htmlspecialchars( $score, ENT_QUOTES, 'UTF-8' ) . $conjunction
                    . htmlspecialchars( $_SESSION['testedCards'], ENT_QUOTES, 'UTF-8' ) . 
                    $card_s;
            }
        } else {
            $scoreBoard .= 'Starting new quiz';
        }
    }
    
    // Add emoji to emphasize score level
    if ( grade() ) $scoreBoard .= ' &nbsp; ' . grade();
    $scoreBoard .= '</h3></div>';

    return $scoreBoard;
}

// Set up all quiz questions to session at start or restart
function setQuestions( $pdo ): void {
    list( $countryIntList, $capitalIntList ) = quizLists( $pdo );

    shuffle( $countryIntList );
    $_SESSION['flagCountry'] = $countryIntList;
    shuffle( $capitalIntList );
    $_SESSION['flagCapital'] = $capitalIntList;
    shuffle( $capitalIntList );
    $_SESSION['countryCapital'] = $capitalIntList;
    shuffle( $capitalIntList );
    $_SESSION['capitalCountry'] = $capitalIntList;
    $_SESSION['quizIsSet'] = TRUE;

    $_SESSION['questionCount'] = count( $_SESSION['flagCountry'] ) + 
                                count( $_SESSION['flagCapital'] ) +
                                count( $_SESSION['countryCapital'] ) +
                                count( $_SESSION['capitalCountry'] );
}

// Helper function for getting review and practice questions
function setQuizAndQuestion( $quizId, $questionId ) {

    switch ( intval( $quizId ) ) {
        case 1 :
            $_SESSION['currentQuiz'] = 'flagCountry';
            break;
        case 2:
            $_SESSION['currentQuiz'] = 'flagCapital';
            break;
        case 3:
            $_SESSION['currentQuiz'] = 'countryCapital';
            break;
        case 4:
            $_SESSION['currentQuiz'] = 'capitalCountry';
            break;
    }

    $_SESSION['nextQuestion'] = intval( $questionId );
}

# Set up stats for practice and review quiz modes
function setModeQuizStats(): void {
    if ( $_SESSION['quizMode'] == 'practice' ) {
        $_SESSION['modeQuizLength'] = count( $_SESSION['practiceList'] );
    } elseif ( $_SESSION['quizMode'] == 'review' ) {
        $_SESSION['modeQuizLength'] = count( $_SESSION['reviewList'] );
    } else {
        $_SESSION['modeQuizLength'] = count( $_SESSION['challengeList'] );
    }
    $_SESSION['modeQuizAccuracy'] = '';
    $_SESSION['modeQuizTested'] = 0;
    $_SESSION['modeQuizCorrect'] = 0;
}

# TODO - figure out a way to refactor the duplication from this function
# and fix grade sort for values that don't translate to integers
function sortGlossary( $direction, $col, $countries ): array {
    if ( $col == 'country' ) {
        if ( $direction == 'asc' ) {
            usort( $countries, function( $a, $b) {
                return strcmp( strtolower( $a['country'] ), strtolower( $b['country'] ) );
            } );
        } else {
            usort( $countries, function( $a, $b ) {
                return strcmp( strtolower( $b['country'] ), strtolower( $a['country'] ) );
            } );
        }
    } elseif ( $col == 'capital' ) {
        if ( $direction == 'asc' ) {
            usort( $countries, function( $a, $b) {
                return strcmp( strtolower( $a['capital'] ), strtolower( $b['capital'] ) );
            } );
        } else {
            usort( $countries, function( $a, $b ) {
                return strcmp( strtolower( $b['capital'] ), strtolower( $a['capital'] ) );
            } );
        }
    } elseif ( $col == 'hint' ) {
        if ( $direction == 'asc' ) {
            usort( $countries, function( $a, $b) {
                return strcmp( strtolower( $a['hint'] ), strtolower( $b['hint'] ) );
            } );
        } else {
            usort( $countries, function( $a, $b ) {
                return strcmp( strtolower( $b['hint'] ), strtolower( $a['hint'] ) );
            } );
        }
    } elseif ( $col == 'grade' ) {
        if ( $direction == 'asc' ) {
            usort( $countries, function( $a, $b ) {
                $aGrade = $a['grade'];
                $bGrade = $b['grade'];

                $aNumeric = is_numeric( $aGrade );
                $bNumeric = is_numeric( $bGrade );

                if ( $aNumeric && $bNumeric ) return (float) $aGrade <=> (float) $bGrade;
                if ( $aNumeric && ! $bNumeric ) return -1;
                if ( ! $aNumeric && $bNumeric ) return 1;
                return strcmp( (string) $aGrade, (string) $bGrade );
            } );
        } else {
            usort( $countries, function( $a, $b ) {
                $aGrade = $a['grade'];
                $bGrade = $b['grade'];

                $aNumeric = is_numeric( $aGrade );
                $bNumeric = is_numeric( $bGrade );

                if ( $aNumeric && $bNumeric ) return (float) $bGrade <=> (float) $aGrade;
                if ( $aNumeric && ! $bNumeric ) return -1;
                if ( ! $aNumeric && $bNumeric ) return 1;
                return strcmp( (string) $bGrade, (string) $aGrade );
            } );
        }
    }

    return $countries;
}

// Update anonymous progress after each test in case user creates an account or logs in
function updateAnonProgress( $quizId, $score ): void {
    if ( ! isset( $_SESSION['anonProgress'] ) ) {
        $_SESSION['anonProgress'] = [];
    }
    $questionProgress = [
        $quizId,
        $_SESSION['nextQuestion'],
        $score
    ];
    $_SESSION['anonProgress'][] = $questionProgress;
}


function updateInfoPane(): void {
    
    $_SESSION['cardsRemaining'] = $_SESSION['questionCount'] - $_SESSION['testedCards'];

    $progressCount = isset( $_SESSION['username'] ) ?
        ( $_SESSION['correctCount'] ?? 0 ) :
        ( $_SESSION['testedCards'] ?? 0 );

    switch ( TRUE ) {
        case $progressCount < 100 :
            $_SESSION['level'] = 'Noob';
            break;
        case $progressCount < 1_000 :
            $_SESSION['level'] = 'Rookie';
            break;
        case $progressCount < 10_000 :
            $_SESSION['level'] = 'Pro';
            break;
        case $progressCount < 100_000 :
            $_SESSION['level'] = 'Master';
            break;        
        default:
            $_SESSION['level'] = 'Legend';
            break;
    }
}


function updateScore( $pdo, $quizId, $percentAccuracy ): void {

    if ( isset($_SESSION['username'])) {

        if ( ! isset( $_SESSION['correctCount'] ) ||
            ! isset( $_SESSION['accuracy'] ) ||
            ! isset( $_SESSION['questionCount'] ) ) {

            getUserStats($pdo, $quizId);
        }

        if ( isset( $_SESSION['quizMode'] ) ) {
            $_SESSION['modeQuizTested']++;
            if ( checkAnswerAccuracy( (float) $percentAccuracy ) )
                $_SESSION['modeQuizCorrect']++;
            $_SESSION['modeQuizAccuracy'] = 
                strval( 
                    round( ( $_SESSION['modeQuizCorrect'] / $_SESSION['modeQuizTested'] ) * 100)
                ) . "%";
        }
    }
}

// Update the logged in user's progress in the PostgreSQL database
function updateUserProgressInDB( $pdo, $quizId, $score ): void {
    $progress = recordProgressScore(
        $pdo,
        $_SESSION['userId'],
        $_SESSION['nextQuestion'],
        $quizId,
        $score
    );
    if ( isset( $_SESSION['correctCount'] ) ) {
        $_SESSION['correctCount'] += $progress['credit'];
    }
}

// TODO - Check Where is this still used? Does it need revision?
// Make a session copy of logged in user progress from database to track in session
function updateUserProgressInSession( $pdo, $quizId, $score = NULL ): void {
    $reloadProgress = ! isset( $_SESSION['userProgress'] ) ||
        ! is_array( $_SESSION['userProgress'] ) ||
        count( $_SESSION['userProgress'] ) === 0;
    if ( ! $reloadProgress ) {
        foreach ( $_SESSION['userProgress'] as $questionProgress ) {
            if ( ! is_array( $questionProgress ) ||
                count( $questionProgress ) !== 2 ||
                ! is_array( $questionProgress[1] ) ) {
                $reloadProgress = TRUE;
                break;
            }
        }
    }

    if ( $reloadProgress ) {

        $_SESSION['userProgress'] = [];
        $sql = 'SELECT quiz_id, country_id, strength, scores
                    FROM progress WHERE user_id=:ui';
        $stmt = $pdo->prepare( $sql );
        $stmt->execute( array( ':ui' => $_SESSION['userId'] ) );
        $rows = $stmt->fetchAll( PDO::FETCH_ASSOC );
        $totalTested = 0;
        foreach ( $rows as $row ) {
            $scores = decodeProgressScores( $row['scores'] );
            if ( count( $scores ) > 0 ) {
                $totalTested++;
            }
            $key = $row['quiz_id'] * 10000 + $row['country_id'];
            $val = array(
                (int) $row['strength'],
                $scores
            );
            $_SESSION['userProgress'][$key] = $val;
        }
        $_SESSION['testedCards'] = $totalTested;

    } elseif ( $quizId ) {

        $key = $quizId * 10000 + $_SESSION['nextQuestion'];
        list( $_, $scores ) =
            $_SESSION['userProgress'][$key] ?? array( 0, [] );
        $progress = appendProgressScore( $scores, $score );
        $val = array( $progress['strength'], $progress['scores'] );
        $_SESSION['userProgress'][$key] = $val;
    }

    $_SESSION['accuracy'] = getProgressAccuracy( $_SESSION['userProgress'] );
}

// At login / signup update user progress in Postress DB from anonymous session data
function updateUserProgressFromSessionToDB( $pdo ): void {
    if ( isset( $_SESSION['anonProgress'] ) ) {
        $ownsTransaction = ! $pdo->inTransaction();
        if ( $ownsTransaction ) $pdo->beginTransaction();

        try {
            foreach ( $_SESSION['anonProgress'] as $questionProgress )  {
                list( $quizId, $countryId, $score ) = $questionProgress;
                recordProgressScore(
                    $pdo,
                    $_SESSION['userId'],
                    $countryId,
                    $quizId,
                    $score
                );
            }

            if ( $ownsTransaction ) $pdo->commit();
        } catch ( Throwable $exception ) {
            if ( $ownsTransaction && $pdo->inTransaction() ) $pdo->rollBack();
            throw $exception;
        }

        unset( $_SESSION['anonProgress'] );
    }
}

// Provide array of quiz types with a constant id used in DB for each
function quizArray(): array {
    return array(
        'flagCountry' => FLAG_COUNTRY,
        'flagCapital' => FLAG_CAPITAL,
        'countryCapital' => COUNTRY_CAPITAL,
        'capitalCountry' => CAPITAL_COUNTRY
    );
}

// Create lists of integers for use as quiz lists
function quizLists( $pdo ): array {
    $stmt = $pdo->prepare( 'SELECT pk, capital FROM Countries' );
    $stmt->execute( array() );
    $rows = $stmt->fetchAll( PDO::FETCH_ASSOC );
    $count = 0;
    $countries = array();
    if ( ! empty($rows) ) {
        foreach ( $rows as $row ) {
            $count++;
            $countries[] = $row;
        }
    }

    $countryIntList = range( 0, $count - 1 );
    $capitalIntList = array();
    foreach ( $countries as $country ) {
        if ( $country['capital'] == 0 ) continue;
        $capitalIntList[] = $country['pk'];
    }
    $questionLists = array(
        'countryIntList' => $countryIntList,
        'capitalIntList' => $capitalIntList
    );
    return array( $countryIntList, $capitalIntList );
}

// Adds form button to switch quiz mode, sending POST to swtichMode.php
function switchModeButton( string $mode, string $icon, string $label, string $hint ): string {
    $csrf = htmlspecialchars( $_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8' );
    return <<<HTML
    <form method="post" action="switchMode.php" class="d-inline">
        <input type="hidden" name="mode" value="{$mode}">
        <input type="hidden" name="csrf_token" value="{$csrf}">
        <button type="submit" class="nav-submit-link">
            <i class="fa-solid {$icon}"></i>&nbsp; {$label}
        </button>
    </form>
    <label class="text-secondary info-text mt-0 me-1 mb-3 ms-2">{$hint}</label>
    HTML;
}

// Verifies CSRF tokenw when a POST request is made.
function verifyCsrfOrDie() {
    if ( empty( $_SESSION['csrf_token'] ) ) {
        // Session has expired. Send back to index.
        header( 'Location: index.php?expired=1' );
        exit;
    }

    if ( empty( $_POST['csrf_token'] ) || ! hash_equals( $_SESSION['csrf_token'], $_POST['csrf_token'] ) ) {
        die( 'CSRF token validation failed' );
    }
}

// Loads code from PHP file and passes data to it
function view( string $filename, array $data = [] ): void {
    // Create variables from the associative array $data
    foreach ( $data as $key => $value ) $$key = $value;

    require_once __DIR__ . '/../inc/' . $filename . '.php';
}