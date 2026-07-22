<?php

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
secureSessionStart();

header('Content-Type: application/json; charset=utf-8');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['error' => 'Niet ingelogd']);
    exit;
}

$pdo = getDb();

$q = trim((string) ($_GET['q'] ?? ''));
$response = ['kb' => [], 'suggestion' => null];

if (mb_strlen($q) >= 3) {
    // Formulier-deflectie: simpele LIKE-query tegen keywords/titel. Geen externe AI-API.
    $words = array_filter(array_map('trim', explode(' ', mb_strtolower($q))), fn ($w) => mb_strlen($w) >= 3);
    $words = array_slice(array_values($words), 0, 5);

    if (count($words) > 0) {
        $conditions = [];
        $params = [];
        foreach ($words as $w) {
            $conditions[] = '(keywords LIKE ? OR title LIKE ?)';
            $params[] = "%{$w}%";
            $params[] = "%{$w}%";
        }
        $sql = 'SELECT title, body, category FROM inc_kb_articles WHERE ' . implode(' OR ', $conditions) . ' LIMIT 3';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $response['kb'] = $stmt->fetchAll();
    }

    $response['suggestion'] = ruleBasedTriage($q, '');
}

echo json_encode($response);
