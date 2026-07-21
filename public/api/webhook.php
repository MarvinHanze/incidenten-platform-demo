<?php

declare(strict_types=1);

/**
 * Inkomend webhook-endpoint (bijv. voor monitoringtools zoals Zabbix/Nagios/Grafana).
 * Geen sessie/CSRF (externe systemen kunnen geen browser-sessie hebben) - beveiliging
 * loopt via een statische demo-API-key + IP-gebaseerde rate limiting.
 * Dit is een demo-implementatie: in productie zou je hier bijv. HMAC-signing,
 * mTLS of een echte API-gateway gebruiken.
 */

require_once __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = getDb();
checkAndResetDemo();

$ip = $_SERVER['REMOTE_ADDR'] ?? 'onbekend';

// Rate limiting: max 10 requests per 60 seconden per IP-adres.
if (!checkRateLimit($pdo, $ip, 10, 60)) {
    http_response_code(429);
    echo json_encode(['error' => 'Rate limit overschreden. Probeer het later opnieuw.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Alleen POST toegestaan.']);
    exit;
}

$providedKey = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['api_key'] ?? '');
if (!hash_equals(WEBHOOK_API_KEY, (string) $providedKey)) {
    http_response_code(401);
    echo json_encode(['error' => 'Ongeldige of ontbrekende API-key.']);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'Ongeldige JSON payload.']);
    exit;
}

$title       = trim((string) ($payload['title'] ?? ''));
$description = trim((string) ($payload['description'] ?? ''));
$location    = trim((string) ($payload['location'] ?? ''));

if ($title === '') {
    http_response_code(422);
    echo json_encode(['error' => 'Veld "title" is verplicht.']);
    exit;
}

$triage = ruleBasedTriage($title, $description);

$locationId = null;
if ($location !== '') {
    $stmt = $pdo->prepare('SELECT id FROM inc_locations WHERE name = ? LIMIT 1');
    $stmt->execute([$location]);
    $found = $stmt->fetchColumn();
    $locationId = $found !== false ? (int) $found : null;
}

$slaPolicy = $pdo->prepare("SELECT * FROM inc_sla_policies WHERE type = 'SLA' AND severity = ? LIMIT 1");
$slaPolicy->execute([$triage['severity']]);
$sla = $slaPolicy->fetch();
$olaPolicy = $pdo->prepare("SELECT * FROM inc_sla_policies WHERE type = 'OLA' AND severity = ? LIMIT 1");
$olaPolicy->execute([$triage['severity']]);
$ola = $olaPolicy->fetch();

$slaTarget = $sla ? date('Y-m-d H:i:s', time() + $sla['target_minutes'] * 60) : null;
$olaTarget = $ola ? date('Y-m-d H:i:s', time() + $ola['target_minutes'] * 60) : null;

$stmt = $pdo->prepare("INSERT INTO inc_incidents
    (title, description, severity, status, assignee, location, location_id, category, priority, resolve_group, channel, sla_policy_id, ola_policy_id, sla_target_at, ola_target_at)
    VALUES (?, ?, ?, 'open', '', ?, ?, ?, ?, ?, 'webhook', ?, ?, ?, ?)");
$stmt->execute([
    $title, $description, $triage['severity'], $location, $locationId,
    $triage['category'], $triage['priority'], $triage['resolve_group'],
    $sla['id'] ?? null, $ola['id'] ?? null, $slaTarget, $olaTarget,
]);

$newId = (int) $pdo->lastInsertId();
logTimeline($pdo, $newId, 'created', 'Incident automatisch aangemaakt via monitoring-webhook (rule-based triage: ' . $triage['priority'] . ', ' . $triage['category'] . ').', 'webhook');

http_response_code(201);
echo json_encode([
    'id' => $newId,
    'priority' => $triage['priority'],
    'category' => $triage['category'],
    'severity' => $triage['severity'],
]);
