<?php
header('Content-Type: application/json; charset=utf-8');

$uri = "mongodb://localhost:27017";
$dbName = "MohammedIlias";
$collectionName = "movies";
$namespace = "$dbName.$collectionName";

// Mot de passe / PIN Admin (à adapter selon ton besoin)
define('ADMIN_PIN', '1234');

function isAdminAuthorized(array $input): bool {
    $pin = $input['admin_pin'] ?? ($_SERVER['HTTP_X_ADMIN_PIN'] ?? '');
    return hash_equals(ADMIN_PIN, (string)$pin);
}

try {
    $manager = new MongoDB\Driver\Manager($uri);
    $method = $_SERVER['REQUEST_METHOD'];

    // --- GET : Récupérer, filtrer et classer les films via le pipeline d'agrégation ---
    if ($method === 'GET') {
        if (isset($_GET['check_admin']) && $_GET['check_admin'] === '1') {
            $pin = $_GET['pin'] ?? '';
            echo json_encode([
                'status' => 'success',
                'is_admin' => hash_equals(ADMIN_PIN, (string)$pin)
            ]);
            exit;
        }

        $genre = isset($_GET['genre']) ? trim($_GET['genre']) : '';
        $minYear = isset($_GET['min_year']) && $_GET['min_year'] !== '' ? (int)$_GET['min_year'] : 0;
        $search = isset($_GET['search']) ? trim($_GET['search']) : '';
        $sortOrder = (isset($_GET['sort']) && $_GET['sort'] === 'asc') ? 1 : -1;

        $pipeline = [];
        $matchStage = [];

        if ($genre !== '') {
            $matchStage['genres'] = $genre;
        }
        if ($minYear > 0) {
            $matchStage['release_year'] = ['$gte' => $minYear];
        }
        if ($search !== '') {
            $matchStage['title'] = new MongoDB\BSON\Regex($search, 'i');
        }

        if (!empty($matchStage)) {
            $pipeline[] = ['$match' => (object)$matchStage];
        }

        // Gestion des films n'ayant pas encore de notes
        $pipeline[] = [
            '$addFields' => [
                'ratings_safe' => [
                    '$cond' => [
                        'if' => [
                            '$and' => [
                                ['$isArray' => '$ratings'],
                                ['$gt' => [['$size' => '$ratings'], 0]]
                            ]
                        ],
                        'then' => '$ratings',
                        'else' => [['user' => 'Système', 'score' => 0]]
                    ]
                ]
            ]
        ];

        $pipeline[] = ['$unwind' => '$ratings_safe'];

        $pipeline[] = [
            '$group' => [
                '_id' => '$_id',
                'title' => ['$first' => '$title'],
                'release_year' => ['$first' => '$release_year'],
                'genres' => ['$first' => '$genres'],
                'director' => ['$first' => '$director'],
                'actors' => ['$first' => '$actors'],
                'poster' => ['$first' => '$poster'],
                'raw_ratings' => ['$first' => '$ratings'],
                'raw_avg' => ['$avg' => '$ratings_safe.score'],
                'rating_count' => ['$sum' => 1]
            ]
        ];

        $pipeline[] = [
            '$addFields' => [
                'effective_count' => [
                    '$cond' => [
                        'if' => ['$isArray' => '$raw_ratings'],
                        'then' => ['$size' => '$raw_ratings'],
                        'else' => 0
                    ]
                ],
                'ratings_list' => [
                    '$cond' => [
                        'if' => ['$isArray' => '$raw_ratings'],
                        'then' => '$raw_ratings',
                        'else' => []
                    ]
                ],
                'average_rating' => [
                    '$round' => ['$raw_avg', 2]
                ]
            ]
        ];

        $pipeline[] = [
            '$sort' => ['average_rating' => $sortOrder, 'title' => 1]
        ];

        $command = new MongoDB\Driver\Command([
            'aggregate' => $collectionName,
            'pipeline' => $pipeline,
            'cursor' => new stdClass,
        ]);

        $cursor = $manager->executeCommand($dbName, $command);
        $movies = [];

        foreach ($cursor as $doc) {
            $doc->_id = (string)$doc->_id;
            $doc->rating_count = (int)$doc->effective_count;
            unset($doc->effective_count, $doc->raw_ratings);
            $movies[] = $doc;
        }

        echo json_encode(['status' => 'success', 'data' => $movies]);
        exit;
    }

    // --- POST : Noter (mettre à jour si user existe, sinon $push) OU (Admin) Ajouter / Modifier un film ---
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $action = $input['action'] ?? 'rate';

        // 1) Action User & Admin : Enregistrer ou mettre à jour la note d'un utilisateur
        if ($action === 'rate') {
            $movieId = $input['movie_id'] ?? '';
            $user = trim($input['user'] ?? '');
            $score = (int)($input['score'] ?? 0);

            if ($movieId === '' || $user === '' || $score < 1 || $score > 5) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Veuillez saisir un nom d’utilisateur et une note entre 1 et 5.']);
                exit;
            }

            $objectId = new MongoDB\BSON\ObjectId($movieId);

            // Vérifier si cet utilisateur a déjà noté ce film (insensible à la casse)
            $query = new MongoDB\Driver\Query(
                [
                    '_id' => $objectId,
                    'ratings.user' => new MongoDB\BSON\Regex('^' . preg_quote($user, '/') . '$', 'i')
                ],
                ['projection' => ['_id' => 1]]
            );
            $existing = $manager->executeQuery($namespace, $query)->toArray();

            $bulk = new MongoDB\Driver\BulkWrite;

            if (!empty($existing)) {
                // Mettre à jour la note existante de cet utilisateur
                $bulk->update(
                    ['_id' => $objectId],
                    [
                        '$set' => [
                            'ratings.$[elem].user' => $user,
                            'ratings.$[elem].score' => $score
                        ]
                    ],
                    [
                        'arrayFilters' => [
                            ['elem.user' => new MongoDB\BSON\Regex('^' . preg_quote($user, '/') . '$', 'i')]
                        ]
                    ]
                );
                $manager->executeBulkWrite($namespace, $bulk);
                echo json_encode(['status' => 'success', 'message' => "Note de $user mise à jour ($score/5)."]);
            } else {
                // Ajouter le nouvel utilisateur + sa note dans le tableau ratings
                $bulk->update(
                    ['_id' => $objectId],
                    ['$push' => ['ratings' => ['user' => $user, 'score' => $score]]]
                );
                $manager->executeBulkWrite($namespace, $bulk);
                echo json_encode(['status' => 'success', 'message' => "Note de $user enregistrée ($score/5)."]);
            }
            exit;
        }

        // 2) Actions Admin : Créer ou Modifier un film
        if (!isAdminAuthorized($input)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Accès Admin refusé.']);
            exit;
        }

        $title = trim($input['title'] ?? '');
        $releaseYear = (int)($input['release_year'] ?? 0);
        $director = trim($input['director'] ?? '');
        $poster = trim($input['poster'] ?? '');

        $genres = $input['genres'] ?? [];
        if (is_string($genres)) {
            $genres = array_values(array_filter(array_map('trim', explode(',', $genres))));
        }

        $actors = $input['actors'] ?? [];
        if (is_string($actors)) {
            $actors = array_values(array_filter(array_map('trim', explode(',', $actors))));
        }

        if ($title === '' || $releaseYear < 1880 || $releaseYear > 2100 || $director === '' || empty($genres)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Veuillez renseigner le titre, l’année, le réalisateur et au moins un genre.']);
            exit;
        }

        if ($poster === '') {
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $title));
            $poster = "images/" . trim($slug, '_') . ".jpg";
        }

        $bulk = new MongoDB\Driver\BulkWrite;

        if ($action === 'create_movie') {
            $initialScore = isset($input['initial_score']) && $input['initial_score'] !== '' ? (int)$input['initial_score'] : 4;
            $initialScore = max(1, min(5, $initialScore));

            $doc = [
                'title' => $title,
                'release_year' => $releaseYear,
                'genres' => $genres,
                'director' => $director,
                'actors' => $actors,
                'poster' => $poster,
                'ratings' => [
                    ['user' => 'Admin', 'score' => $initialScore]
                ]
            ];

            $bulk->insert($doc);
            $manager->executeBulkWrite($namespace, $bulk);
            echo json_encode(['status' => 'success', 'message' => 'Film ajouté avec succès.']);
            exit;
        }

        if ($action === 'update_movie') {
            $movieId = $input['movie_id'] ?? '';
            if ($movieId === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'ID du film manquant.']);
                exit;
            }

            $bulk->update(
                ['_id' => new MongoDB\BSON\ObjectId($movieId)],
                ['$set' => [
                    'title' => $title,
                    'release_year' => $releaseYear,
                    'genres' => $genres,
                    'director' => $director,
                    'actors' => $actors,
                    'poster' => $poster
                ]]
            );

            $manager->executeBulkWrite($namespace, $bulk);
            echo json_encode(['status' => 'success', 'message' => 'Film modifié avec succès.']);
            exit;
        }

        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Action non reconnue.']);
        exit;
    }

    // --- DELETE : (Admin) Supprimer un film ---
    if ($method === 'DELETE') {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        if (!isAdminAuthorized($input)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Accès Admin refusé.']);
            exit;
        }

        $movieId = $input['movie_id'] ?? ($_GET['id'] ?? '');
        if ($movieId === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'ID du film requis pour la suppression.']);
            exit;
        }

        $bulk = new MongoDB\Driver\BulkWrite;
        $bulk->delete(['_id' => new MongoDB\BSON\ObjectId($movieId)], ['limit' => 1]);
        $manager->executeBulkWrite($namespace, $bulk);

        echo json_encode(['status' => 'success', 'message' => 'Film supprimé avec succès.']);
        exit;
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}