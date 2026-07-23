<?php

declare(strict_types=1);

require_once __DIR__ . '/assets/icons.php';

define('BASE', '/incidenten-platform');
define('DEMO_RESET_MINUTES', 30);
define('DEMO_PASSWORD_HASH', '$2y$10$pX1BqY.H3hCtcUiBFHJ1WOv4k6LS/FpD.PlX4Hok4OmnXfAATF7.e');
define('DEMO_ADMIN_EMAIL', 'admin@demo.nl');
// Demo-only "API key" voor het inkomend webhook-endpoint (api/webhook.php).
// Puur ter illustratie van API-security; geen echte geheimen, dit is een demo-app.
define('WEBHOOK_API_KEY', 'demo-webhook-2026-key');

/* ==================== Foutafhandeling ====================
 * Nooit ruwe PHP-fouten, stack traces of SQL-tekst naar de browser lekken.
 * display_errors staat uit; fouten gaan naar de server-log en de gebruiker
 * krijgt een generieke melding (JSON voor /api/-endpoints, HTML voor pagina's).
 */
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

set_exception_handler(function (Throwable $e): void {
    error_log('[Incidenten Platform] Onverwerkte uitzondering: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
    }
    $isApi = str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/');
    if ($isApi) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['error' => 'Er is een interne fout opgetreden.']);
    } else {
        echo '<!DOCTYPE html><html lang="nl"><head><meta charset="UTF-8">'
            . '<title>Fout - Incidenten Platform</title></head>'
            . '<body style="font-family:sans-serif;padding:2rem;color:#111;">'
            . '<h1>Er is een fout opgetreden</h1>'
            . '<p>Probeer het later opnieuw of neem contact op met de beheerder.</p>'
            . '</body></html>';
    }
});

/**
 * Start de sessie met veilige cookie-instellingen (httponly, samesite, secure-indien-https).
 * Vervangt losse session_start()-aanroepen in de pagina's zodat cookie-hardening op één
 * centrale plek staat.
 */
function secureSessionStart(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['SERVER_PORT'] ?? '') === '443'
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function getDb(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=y11ovnrne4yk4p9zbhe39tti;dbname=demos;charset=utf8mb4';
        $pdo = new PDO($dsn, 'mysql', '23ns613Dyo1vgiAOQCt2ABFZzujOsxuyROvqNk4unUoZxWpwN9nIPrMNTt4QFkzG', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    return $pdo;
}

/* ==================== Helpers: output & CSRF ==================== */

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

function generateCSRFToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCSRF(): bool
{
    return isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);
}

/* ==================== Helpers: auth & rollen ====================
 * Deze demo heeft één echt account (admin@demo.nl). "Rol" hieronder is een
 * sessie-gebonden weergave-/rechtenschakelaar waarmee je de Role-Based
 * Dashboards en least-privilege gedrag kunt demonstreren zonder een volledig
 * multi-user account-systeem te bouwen. Dit is een bewuste vereenvoudiging.
 */

function isAuthenticated(): bool
{
    return isset($_SESSION['user']) && $_SESSION['user'] === DEMO_ADMIN_EMAIL;
}

function requireAuth(): void
{
    if (!isAuthenticated()) {
        header('Location: ' . BASE . '/login.php');
        exit;
    }
}

function currentRole(): string
{
    $role = $_SESSION['acting_role'] ?? 'helpdesk';
    return in_array($role, ['helpdesk', 'manager', 'beheerder'], true) ? $role : 'helpdesk';
}

function setActingRole(string $role): void
{
    if (in_array($role, ['helpdesk', 'manager', 'beheerder'], true)) {
        $_SESSION['acting_role'] = $role;
    }
}

/** Least-privilege check: retourneert true als de huidige (sessie-)rol in de toegestane lijst zit. */
function roleAllowed(array $allowedRoles): bool
{
    return in_array(currentRole(), $allowedRoles, true);
}

/* ==================== Helpers: TOTP MFA (RFC 6238 / RFC 4226) ====================
 * Minimale, dependency-vrije implementatie in plain PHP. Geen Composer/vendor
 * nodig. Gebruikt HMAC-SHA1, 30s-stap, 6 cijfers (standaard Google
 * Authenticator-compatibel formaat).
 */

function base32Encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $binaryString = '';
    foreach (str_split($data) as $char) {
        $binaryString .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
    }
    $encoded = '';
    foreach (str_split($binaryString, 5) as $chunk) {
        $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        $encoded .= $alphabet[bindec($chunk)];
    }
    return $encoded;
}

function base32Decode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $data = strtoupper((string) preg_replace('/[^A-Z2-7]/', '', strtoupper($data)));
    $binaryString = '';
    foreach (str_split($data) as $char) {
        $pos = strpos($alphabet, $char);
        if ($pos === false) {
            continue;
        }
        $binaryString .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    foreach (str_split($binaryString, 8) as $byte) {
        if (strlen($byte) < 8) {
            continue;
        }
        $bytes .= chr(bindec($byte));
    }
    return $bytes;
}

function totpGenerateSecret(int $length = 20): string
{
    return base32Encode(random_bytes($length));
}

function totpCode(string $base32Secret, ?int $timestamp = null, int $step = 30, int $digits = 6): string
{
    $timestamp = $timestamp ?? time();
    $counter = intdiv($timestamp, $step);
    $secretKey = base32Decode($base32Secret);
    $binCounter = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $binCounter, $secretKey, true);
    $offset = ord(substr($hash, -1)) & 0x0F;
    $truncated = ((ord($hash[$offset]) & 0x7F) << 24)
        | ((ord($hash[$offset + 1]) & 0xFF) << 16)
        | ((ord($hash[$offset + 2]) & 0xFF) << 8)
        | (ord($hash[$offset + 3]) & 0xFF);
    $code = $truncated % (10 ** $digits);
    return str_pad((string) $code, $digits, '0', STR_PAD_LEFT);
}

function totpVerify(string $base32Secret, string $code, int $window = 1, int $step = 30): bool
{
    $code = trim($code);
    if (!preg_match('/^\d{6}$/', $code)) {
        return false;
    }
    $now = time();
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(totpCode($base32Secret, $now + ($i * $step), $step), $code)) {
            return true;
        }
    }
    return false;
}

function getMfaSecret(PDO $pdo, string $accountEmail): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM inc_mfa_secrets WHERE account_email = ?');
    $stmt->execute([$accountEmail]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/* ==================== Helpers: regel-gebaseerde triage ====================
 * BEWUSTE KEUZE: geen externe AI-API. Voor een demo-omgeving die zonder
 * internet/API-keys moet draaien, is een deterministische keyword-matcher
 * transparanter, gratis, direct uit te leggen aan stakeholders en 100%
 * reproduceerbaar — precies wat je in een demo wilt tonen.
 */
/**
 * Eén centrale bron voor de routeringsregels — gebruikt door zowel ruleBasedTriage() (om
 * automatisch te triageren) als routing.php (om de regels transparant te tonen aan
 * stakeholders). Nooit dupliceren; alleen hier aanpassen.
 */
function triageRules(): array
{
    return [
        ['keywords' => ['brand', 'rook', 'gasgeur', 'ontruim'], 'category' => 'Facilitair - Veiligheid', 'severity' => 'kritiek', 'resolve_group' => 'Facilitair 1e lijn', 'priority' => 'P1'],
        ['keywords' => ['database', 'server', 'cluster', 'datacenter', 'failover'], 'category' => 'ICT - Infrastructuur', 'severity' => 'kritiek', 'resolve_group' => 'Infra 2e lijn', 'priority' => 'P1'],
        ['keywords' => ['lekkage', 'water', 'plafond', 'leiding'], 'category' => 'Facilitair - Gebouw', 'severity' => 'hoog', 'resolve_group' => 'Facilitair 1e lijn', 'priority' => 'P2'],
        ['keywords' => ['netwerk', 'wifi', 'vpn', 'verbinding'], 'category' => 'ICT - Netwerk', 'severity' => 'hoog', 'resolve_group' => 'Infra 2e lijn', 'priority' => 'P2'],
        ['keywords' => ['virus', 'malware', 'phishing', 'antivirus', 'quarantaine'], 'category' => 'Security', 'severity' => 'hoog', 'resolve_group' => 'Security 2e lijn', 'priority' => 'P2'],
        ['keywords' => ['stroom', 'elektricien', 'groep'], 'category' => 'Facilitair - Elektra', 'severity' => 'hoog', 'resolve_group' => 'Facilitair 1e lijn', 'priority' => 'P2'],
        ['keywords' => ['telefoon', 'centrale'], 'category' => 'ICT - Telefonie', 'severity' => 'gemiddeld', 'resolve_group' => 'Infra 2e lijn', 'priority' => 'P3'],
        ['keywords' => ['email', 'mail', 'update', 'software', 'crm'], 'category' => 'ICT - Applicaties', 'severity' => 'gemiddeld', 'resolve_group' => 'Applicatiebeheer', 'priority' => 'P3'],
        ['keywords' => ['printer', 'beamer', 'toegangspas', 'camera'], 'category' => 'Facilitair - Overig', 'severity' => 'laag', 'resolve_group' => 'Servicedesk 1e lijn', 'priority' => 'P4'],
    ];
}

function ruleBasedTriage(string $title, string $description): array
{
    $text = mb_strtolower($title . ' ' . $description);
    $rules = triageRules();

    foreach ($rules as $rule) {
        foreach ($rule['keywords'] as $kw) {
            if (str_contains($text, $kw)) {
                return [
                    'category'        => $rule['category'],
                    'severity'        => $rule['severity'],
                    'resolve_group'   => $rule['resolve_group'],
                    'priority'        => $rule['priority'],
                    'matched_keyword' => $kw,
                ];
            }
        }
    }

    return ['category' => 'Overig', 'severity' => 'gemiddeld', 'resolve_group' => 'Servicedesk 1e lijn', 'priority' => 'P3', 'matched_keyword' => null];
}

/* ==================== Helpers: audit-trail / timeline ==================== */

function logTimeline(PDO $pdo, int $incidentId, string $eventType, string $description, string $actor = 'systeem'): void
{
    $stmt = $pdo->prepare('INSERT INTO inc_timeline (incident_id, event_type, description, actor) VALUES (?, ?, ?, ?)');
    $stmt->execute([$incidentId, $eventType, $description, $actor]);
}

/* ==================== Helpers: rate limiting (webhook/API) ==================== */

function checkRateLimit(PDO $pdo, string $ip, int $maxRequests = 10, int $windowSeconds = 60): bool
{
    // Ruim opschonen zodat de tabel niet ongelimiteerd groeit.
    $pdo->prepare('DELETE FROM inc_webhook_requests WHERE created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)')
        ->execute([$windowSeconds * 10]);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM inc_webhook_requests WHERE ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)');
    $stmt->execute([$ip, $windowSeconds]);
    $count = (int) $stmt->fetchColumn();

    $pdo->prepare('INSERT INTO inc_webhook_requests (ip_address) VALUES (?)')->execute([$ip]);

    return $count < $maxRequests;
}

/* ==================== Helpers: brute-force bescherming (login) ==================== */

/** Retourneert true als het IP-adres nog mag inloggen (niet geblokkeerd door te veel mislukte pogingen). */
function checkLoginLockout(PDO $pdo, string $ip, int $maxAttempts = 5, int $lockoutSeconds = 300): bool
{
    // Ruim opschonen zodat de tabel niet ongelimiteerd groeit.
    $pdo->prepare('DELETE FROM inc_login_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)')
        ->execute([$lockoutSeconds * 10]);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM inc_login_attempts WHERE ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)');
    $stmt->execute([$ip, $lockoutSeconds]);
    $count = (int) $stmt->fetchColumn();

    return $count < $maxAttempts;
}

function recordFailedLogin(PDO $pdo, string $ip): void
{
    $pdo->prepare('INSERT INTO inc_login_attempts (ip_address) VALUES (?)')->execute([$ip]);
}

function clearFailedLogins(PDO $pdo, string $ip): void
{
    $pdo->prepare('DELETE FROM inc_login_attempts WHERE ip_address = ?')->execute([$ip]);
}

/* ==================== Helpers: AVG/GDPR dataretentie ==================== */

function maskPii(string $text): string
{
    $text = (string) preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/', '[GEMASKEERD-EMAIL]', $text);
    $text = (string) preg_replace('/\b(\+?\d[\d\s-]{7,}\d)\b/', '[GEMASKEERD-TELEFOON]', $text);
    return $text;
}

/** Maskeert PII in incidenten ouder dan $olderThanDays. Retourneert aantal gemaskeerde rijen. */
function applyRetentionMasking(PDO $pdo, int $olderThanDays = 30): int
{
    $stmt = $pdo->prepare("SELECT id, title, description FROM inc_incidents WHERE pii_masked = 0 AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
    $stmt->execute([$olderThanDays]);
    $rows = $stmt->fetchAll();

    if (count($rows) === 0) {
        return 0;
    }

    $employeeNames = $pdo->query('SELECT name FROM inc_employees')->fetchAll(PDO::FETCH_COLUMN);
    $update = $pdo->prepare("UPDATE inc_incidents SET title = ?, description = ?, assignee = '[GEMASKEERD]', pii_masked = 1 WHERE id = ?");

    foreach ($rows as $row) {
        $title = maskPii((string) $row['title']);
        $desc  = maskPii((string) $row['description']);
        foreach ($employeeNames as $name) {
            if ($name !== '' && str_contains($title, (string) $name)) {
                $title = str_replace($name, '[GEMASKEERD-NAAM]', $title);
            }
            if ($name !== '' && str_contains($desc, (string) $name)) {
                $desc = str_replace($name, '[GEMASKEERD-NAAM]', $desc);
            }
        }
        $update->execute([$title, $desc, $row['id']]);
    }

    return count($rows);
}

/* ==================== Schema & seed data ==================== */

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function ensureColumn(PDO $pdo, string $table, string $definitionSql, string $columnName): void
{
    if (!columnExists($pdo, $table, $columnName)) {
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$definitionSql}");
    }
}

function createTables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_incidents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        description TEXT,
        severity ENUM('laag','gemiddeld','hoog','kritiek') DEFAULT 'gemiddeld',
        status ENUM('open','bezig','opgelost') DEFAULT 'open',
        assignee VARCHAR(100),
        location VARCHAR(100),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        resolved_at TIMESTAMP NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_settings (
        id INT PRIMARY KEY DEFAULT 1,
        last_reset DATETIME
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_employees (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(150),
        team VARCHAR(50),
        skill VARCHAR(50),
        home_location VARCHAR(100),
        role ENUM('helpdesk','manager','beheerder') DEFAULT 'helpdesk',
        on_call TINYINT(1) NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_locations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL UNIQUE,
        address VARCHAR(150),
        status ENUM('operationeel','verstoord','uitval') NOT NULL DEFAULT 'operationeel'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_kb_articles (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        keywords VARCHAR(255),
        body TEXT,
        category VARCHAR(50),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_problems (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        description TEXT,
        status ENUM('open','onderzoek','opgelost') NOT NULL DEFAULT 'open',
        root_cause TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_problem_incidents (
        problem_id INT NOT NULL,
        incident_id INT NOT NULL,
        PRIMARY KEY (problem_id, incident_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_changes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        description TEXT,
        change_type ENUM('standaard','normaal','noodwijziging') NOT NULL DEFAULT 'normaal',
        status ENUM('gepland','doorgevoerd','mislukt','teruggedraaid') NOT NULL DEFAULT 'gepland',
        risk ENUM('laag','gemiddeld','hoog') NOT NULL DEFAULT 'gemiddeld',
        problem_id INT NULL,
        scheduled_at DATETIME NULL,
        implemented_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_runbooks (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        description TEXT,
        category VARCHAR(50)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_runbook_steps (
        id INT AUTO_INCREMENT PRIMARY KEY,
        runbook_id INT NOT NULL,
        step_order INT NOT NULL DEFAULT 0,
        instruction VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_runbook_runs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        runbook_id INT NOT NULL,
        incident_id INT NOT NULL,
        started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        completed_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_runbook_run_steps (
        id INT AUTO_INCREMENT PRIMARY KEY,
        run_id INT NOT NULL,
        step_id INT NOT NULL,
        done TINYINT(1) NOT NULL DEFAULT 0,
        done_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_sla_policies (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        type ENUM('SLA','OLA') NOT NULL DEFAULT 'SLA',
        severity ENUM('laag','gemiddeld','hoog','kritiek') NOT NULL,
        target_minutes INT NOT NULL,
        description VARCHAR(255)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_timeline (
        id INT AUTO_INCREMENT PRIMARY KEY,
        incident_id INT NOT NULL,
        event_type VARCHAR(50) NOT NULL,
        description VARCHAR(500) NOT NULL,
        actor VARCHAR(100) NOT NULL DEFAULT 'systeem',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_status_updates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        incident_id INT NULL,
        title VARCHAR(200) NOT NULL,
        message TEXT,
        status ENUM('onderzoek','geidentificeerd','oplossing_bezig','opgelost') NOT NULL DEFAULT 'onderzoek',
        audience ENUM('publiek','intern') NOT NULL DEFAULT 'publiek',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_notification_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        channel ENUM('email','teams','slack','sms') NOT NULL,
        recipient VARCHAR(150),
        message VARCHAR(500),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_mfa_secrets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_email VARCHAR(150) NOT NULL UNIQUE,
        secret VARCHAR(64) NOT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_webhook_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ip_address VARCHAR(64) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inc_login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ip_address VARCHAR(64) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ensureIncidentColumns(PDO $pdo): void
{
    ensureColumn($pdo, 'inc_incidents', 'employee_id INT NULL AFTER assignee', 'employee_id');
    ensureColumn($pdo, 'inc_incidents', 'location_id INT NULL AFTER location', 'location_id');
    ensureColumn($pdo, 'inc_incidents', "category VARCHAR(50) NULL", 'category');
    ensureColumn($pdo, 'inc_incidents', "priority VARCHAR(2) NULL", 'priority');
    ensureColumn($pdo, 'inc_incidents', "resolve_group VARCHAR(50) NULL", 'resolve_group');
    ensureColumn($pdo, 'inc_incidents', "is_major TINYINT(1) NOT NULL DEFAULT 0", 'is_major');
    ensureColumn($pdo, 'inc_incidents', "problem_id INT NULL", 'problem_id');
    ensureColumn($pdo, 'inc_incidents', "sla_policy_id INT NULL", 'sla_policy_id');
    ensureColumn($pdo, 'inc_incidents', "ola_policy_id INT NULL", 'ola_policy_id');
    ensureColumn($pdo, 'inc_incidents', "sla_target_at DATETIME NULL", 'sla_target_at');
    ensureColumn($pdo, 'inc_incidents', "ola_target_at DATETIME NULL", 'ola_target_at');
    ensureColumn($pdo, 'inc_incidents', "escalation_level TINYINT NOT NULL DEFAULT 0", 'escalation_level');
    ensureColumn($pdo, 'inc_incidents', "channel VARCHAR(30) NOT NULL DEFAULT 'webform'", 'channel');
    ensureColumn($pdo, 'inc_incidents', "pii_masked TINYINT(1) NOT NULL DEFAULT 0", 'pii_masked');
    ensureColumn($pdo, 'inc_incidents', "postmortem MEDIUMTEXT NULL", 'postmortem');
    ensureColumn($pdo, 'inc_incidents', "video_link VARCHAR(255) NULL", 'video_link');
}

function seedReferenceData(PDO $pdo): void
{
    // Locaties (namen komen 1-op-1 overeen met de locatiestrings uit seedIncidents)
    if ((int) $pdo->query('SELECT COUNT(*) FROM inc_locations')->fetchColumn() === 0) {
        $locations = [
            'Hoofdkantoor - 3e verdieping', 'Datacenter - Rack 12', 'Kantoor 2.12',
            'Begane grond - Noordvleugel', 'Kantine - begane grond', 'Werkplek 4.08',
            'Receptie - begane grond', 'Parkeergarage - ingang', 'Datacenter - Serverruimte A',
            'ICT Afdeling', '2e Verdieping - Oostvleugel', 'Datacenter', 'Vergaderzaal 3.05',
            'Hoofdingang', 'Externe locaties',
        ];
        // INSERT IGNORE: name heeft een UNIQUE-constraint. Als twee requests gelijktijdig
        // seeden (race condition rond de 30-min reset), mag dit nooit een fatale
        // constraint-violation geven die de rest van de seed-loop laat afbreken.
        $stmt = $pdo->prepare('INSERT IGNORE INTO inc_locations (name, address, status) VALUES (?, ?, ?)');
        foreach ($locations as $loc) {
            $status = in_array($loc, ['Datacenter - Rack 12', 'Begane grond - Noordvleugel'], true) ? 'verstoord' : 'operationeel';
            $stmt->execute([$loc, $loc, $status]);
        }
    }

    // Medewerkers (namen komen overeen met assignee-strings uit seedIncidents)
    if ((int) $pdo->query('SELECT COUNT(*) FROM inc_employees')->fetchColumn() === 0) {
        $employees = [
            ['Marco de Vries', 'marco.devries@demo.nl', 'Facilitair', 'Facilitair - Veiligheid', 'Hoofdkantoor - 3e verdieping', 'helpdesk', 1],
            ['Lieke Bakker', 'lieke.bakker@demo.nl', 'Infra', 'ICT - Infrastructuur', 'Datacenter - Rack 12', 'manager', 1],
            ['Jan Willems', 'jan.willems@demo.nl', 'Facilitair', 'Facilitair - Gebouw', 'Kantoor 2.12', 'helpdesk', 1],
            ['David Visser', 'david.visser@demo.nl', 'Infra', 'ICT - Netwerk', 'Begane grond - Noordvleugel', 'helpdesk', 0],
            ['Sanne de Wit', 'sanne.dewit@demo.nl', 'Servicedesk', 'Facilitair - Overig', 'Kantine - begane grond', 'helpdesk', 0],
            ['Emma Jansen', 'emma.jansen@demo.nl', 'Security', 'Security', 'Werkplek 4.08', 'helpdesk', 1],
            ['Tom Hendriks', 'tom.hendriks@demo.nl', 'Infra', 'ICT - Telefonie', 'Receptie - begane grond', 'helpdesk', 0],
            ['Fatima El Amrani', 'fatima.elamrani@demo.nl', 'Facilitair', 'Facilitair - Overig', 'Parkeergarage - ingang', 'helpdesk', 0],
            ['Ruben Smit', 'ruben.smit@demo.nl', 'Applicatiebeheer', 'ICT - Applicaties', 'ICT Afdeling', 'beheerder', 0],
        ];
        $stmt = $pdo->prepare('INSERT INTO inc_employees (name, email, team, skill, home_location, role, on_call) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($employees as $emp) {
            $stmt->execute($emp);
        }
    }

    // SLA (klant) + OLA (intern) beleid per ernstniveau
    if ((int) $pdo->query('SELECT COUNT(*) FROM inc_sla_policies')->fetchColumn() === 0) {
        $policies = [
            ['SLA Kritiek', 'SLA', 'kritiek', 60, 'Kritieke incidenten binnen 1 uur oplossen (klantafspraak)'],
            ['SLA Hoog', 'SLA', 'hoog', 240, 'Hoge prioriteit binnen 4 uur oplossen'],
            ['SLA Gemiddeld', 'SLA', 'gemiddeld', 480, 'Gemiddelde prioriteit binnen 8 uur oplossen'],
            ['SLA Laag', 'SLA', 'laag', 1440, 'Lage prioriteit binnen 24 uur oplossen'],
            ['OLA Kritiek', 'OLA', 'kritiek', 30, 'Interne teams reageren binnen 30 min'],
            ['OLA Hoog', 'OLA', 'hoog', 120, 'Interne teams reageren binnen 2 uur'],
            ['OLA Gemiddeld', 'OLA', 'gemiddeld', 240, 'Interne teams reageren binnen 4 uur'],
            ['OLA Laag', 'OLA', 'laag', 720, 'Interne teams reageren binnen 12 uur'],
        ];
        $stmt = $pdo->prepare('INSERT INTO inc_sla_policies (name, type, severity, target_minutes, description) VALUES (?, ?, ?, ?, ?)');
        foreach ($policies as $p) {
            $stmt->execute($p);
        }
    }

    // Kennisbank-artikelen (voor formulier-deflectie)
    if ((int) $pdo->query('SELECT COUNT(*) FROM inc_kb_articles')->fetchColumn() === 0) {
        $articles = [
            ['WiFi-verbinding herstellen', 'wifi,netwerk,verbinding,router,draadloos', 'Herstart de WiFi access point via het beheerpaneel. Test op meerdere apparaten. Controleer of het probleem zich beperkt tot 1 verdieping.', 'ICT - Netwerk'],
            ['Printer offline oplossen', 'printer,afdrukken,offline,printen', 'Controleer netwerkkabel/WiFi van de printer, herstart de printer en verwijder/voeg de printer opnieuw toe op je werkstation.', 'Facilitair - Overig'],
            ['VPN traag - troubleshooting', 'vpn,traag,extern,thuiswerken', 'Wissel van VPN-server/regio, controleer lokale internetsnelheid en sluit bandbreedte-intensieve applicaties.', 'ICT - Netwerk'],
            ['Wachtwoord zelf resetten', 'wachtwoord,login,inloggen,account', 'Gebruik de "Wachtwoord vergeten"-link op het inlogscherm. Reset-mail kan tot 5 minuten duren.', 'ICT - Applicaties'],
            ['Beamer / scherm probleem', 'beamer,scherm,hdmi,vergaderzaal', 'Controleer de HDMI-kabel, wissel eventueel van poort en herstart de beamer volledig (stroom eraf/aan).', 'Facilitair - Overig'],
            ['Virusmelding zelf afhandelen', 'virus,malware,antivirus,quarantaine', 'Koppel het werkstation los van het netwerk, laat het bestand in quarantaine en meld dit bij Security.', 'Security'],
            ['Toegangspas werkt niet', 'toegangspas,pas,badge,parkeren,toegang', 'Meld je pasnummer bij de receptie voor herprogrammering. Controleer of de pas niet is gedemagnetiseerd.', 'Facilitair - Overig'],
            ['E-mail vertraging oplossen', 'email,mail,outlook,vertraagd,verzenden', 'Controleer de mailqueue-status en spamfilterinstellingen. Grote bijlagen kunnen vertraging veroorzaken.', 'ICT - Applicaties'],
        ];
        $stmt = $pdo->prepare('INSERT INTO inc_kb_articles (title, keywords, body, category) VALUES (?, ?, ?, ?)');
        foreach ($articles as $a) {
            $stmt->execute($a);
        }
    }

    // Runbooks + stappen
    if ((int) $pdo->query('SELECT COUNT(*) FROM inc_runbooks')->fetchColumn() === 0) {
        $runbooks = [
            ['Database failover procedure', 'Stappenplan bij uitval van het primaire database-cluster.', 'ICT - Infrastructuur', [
                'Controleer monitoring en bevestig de storing',
                'Initieer failover naar cluster 2',
                'Valideer connectiviteit vanuit 3 applicaties',
                'Informeer stakeholders via statuspagina',
                'Monitor 30 minuten op stabiliteit',
            ]],
            ['Brandalarm afhandeling', 'Procedure bij afgaan van het brandalarm.', 'Facilitair - Veiligheid', [
                'Ontruim de betrokken verdieping',
                'Waarschuw de BHV-coördinator',
                'Controleer het alarmpaneel op bron',
                'Meld bij de meldkamer indien nodig',
                'Geef de verdieping vrij na inspectie',
            ]],
            ['Stroomstoring escalatie', 'Stappenplan bij lokale stroomuitval.', 'Facilitair - Elektra', [
                'Schakel noodstroom/UPS in waar mogelijk',
                'Waarschuw de elektricien',
                'Isoleer de getroffen groep',
                'Informeer getroffen afdelingen',
                'Herstel de groep en test alle aansluitingen',
            ]],
            ['Netwerk / WiFi storing', 'Stappenplan bij netwerk- of WiFi-uitval.', 'ICT - Netwerk', [
                'Herstart het access point op afstand',
                'Controleer de bijbehorende switch-poort',
                'Test verbinding vanaf meerdere apparaten',
                'Escaleer naar Infra 2e lijn indien > 30 min',
            ]],
        ];
        $rbStmt = $pdo->prepare('INSERT INTO inc_runbooks (title, description, category) VALUES (?, ?, ?)');
        $stepStmt = $pdo->prepare('INSERT INTO inc_runbook_steps (runbook_id, step_order, instruction) VALUES (?, ?, ?)');
        foreach ($runbooks as $rb) {
            $rbStmt->execute([$rb[0], $rb[1], $rb[2]]);
            $runbookId = (int) $pdo->lastInsertId();
            foreach ($rb[3] as $i => $instruction) {
                $stepStmt->execute([$runbookId, $i + 1, $instruction]);
            }
        }
    }

    // Problemen (ITIL) - persistent, niet gekoppeld aan de 30-min reset-cyclus behalve de pivot-tabel
    if ((int) $pdo->query('SELECT COUNT(*) FROM inc_problems')->fetchColumn() === 0) {
        $problems = [
            ['Terugkerende storingen datacenter', 'Meerdere kritieke incidenten in het datacenter binnen korte tijd, mogelijk gerelateerd aan koeling en stroomvoorziening.', 'onderzoek', null],
            ['Structurele WiFi-dekkingsproblemen begane grond', 'Herhaaldelijke WiFi-klachten op de begane grond, vermoedelijk verouderde access points.', 'open', null],
        ];
        $stmt = $pdo->prepare('INSERT INTO inc_problems (title, description, status, root_cause) VALUES (?, ?, ?, ?)');
        foreach ($problems as $p) {
            $stmt->execute($p);
        }
    }

    // Changes (ITIL)
    if ((int) $pdo->query('SELECT COUNT(*) FROM inc_changes')->fetchColumn() === 0) {
        $wifiProblemId = (int) $pdo->query("SELECT id FROM inc_problems WHERE title LIKE 'Structurele WiFi%' LIMIT 1")->fetchColumn();
        $dcProblemId   = (int) $pdo->query("SELECT id FROM inc_problems WHERE title LIKE 'Terugkerende storingen datacenter%' LIMIT 1")->fetchColumn();
        $changes = [
            ['Firmware-update netwerk-switches begane grond', 'Geplande firmware-update om WiFi-stabiliteit te verbeteren.', 'normaal', 'gepland', 'gemiddeld', $wifiProblemId ?: null, date('Y-m-d H:i:s', strtotime('+2 days')), null],
            ['Uitbreiding noodkoeling serverruimte A', 'Extra koelcapaciteit geplaatst na herhaalde temperatuurincidenten.', 'noodwijziging', 'doorgevoerd', 'hoog', $dcProblemId ?: null, date('Y-m-d H:i:s', strtotime('-1 day')), date('Y-m-d H:i:s', strtotime('-20 hours'))],
            ['Software-update CRM-pakket', 'Reguliere kwartaalupdate van het CRM-systeem.', 'standaard', 'mislukt', 'laag', null, date('Y-m-d H:i:s', strtotime('-3 days')), null],
        ];
        $stmt = $pdo->prepare('INSERT INTO inc_changes (title, description, change_type, status, risk, problem_id, scheduled_at, implemented_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($changes as $c) {
            $stmt->execute($c);
        }
    }

    // MFA-record voor het demo-account (standaard uitgeschakeld, in te schakelen via Instellingen)
    // INSERT IGNORE: account_email heeft een UNIQUE-constraint; bij een race condition tussen
    // de existence-check en de insert mag dit nooit een onafgevangen constraint-fout geven.
    if (getMfaSecret($pdo, DEMO_ADMIN_EMAIL) === null) {
        $pdo->prepare('INSERT IGNORE INTO inc_mfa_secrets (account_email, secret, enabled) VALUES (?, ?, 0)')
            ->execute([DEMO_ADMIN_EMAIL, totpGenerateSecret()]);
    }

    // Publieke statuspagina updates
    if ((int) $pdo->query('SELECT COUNT(*) FROM inc_status_updates')->fetchColumn() === 0) {
        $updates = [
            ['Verhoogde belasting datacenter', 'We onderzoeken een verstoring in het primaire datacenter. Impact: interne applicaties kunnen trager reageren.', 'onderzoek', 'publiek'],
            ['WiFi-dekking begane grond', 'Bekend probleem met WiFi-dekking op de begane grond. Een structurele oplossing staat gepland.', 'geidentificeerd', 'publiek'],
        ];
        $stmt = $pdo->prepare('INSERT INTO inc_status_updates (title, message, status, audience) VALUES (?, ?, ?, ?)');
        foreach ($updates as $u) {
            $stmt->execute($u);
        }
    }
}

function checkAndResetDemo(): void
{
    $pdo = getDb();

    createTables($pdo);
    ensureIncidentColumns($pdo);
    seedReferenceData($pdo);

    $pdo->exec('INSERT IGNORE INTO inc_settings (id, last_reset) VALUES (1, NULL)');

    $stmt = $pdo->query('SELECT last_reset FROM inc_settings WHERE id = 1');
    $row = $stmt->fetch();

    if ($row === false || $row['last_reset'] === null) {
        resetIncidentData($pdo);
        seedIncidents($pdo);
        $pdo->exec('UPDATE inc_settings SET last_reset = NOW() WHERE id = 1');
        return;
    }

    $lastReset = strtotime($row['last_reset']);
    if ($lastReset === false || (time() - $lastReset) > DEMO_RESET_MINUTES * 60) {
        resetIncidentData($pdo);
        seedIncidents($pdo);
        $pdo->exec('UPDATE inc_settings SET last_reset = NOW() WHERE id = 1');
    }
}

/** Wist alle data die aan incidenten (via ID) hangt, zodat hergebruikte AUTO_INCREMENT-ID's na TRUNCATE geen stale koppelingen achterlaten. */
function resetIncidentData(PDO $pdo): void
{
    $pdo->exec('TRUNCATE TABLE inc_incidents');
    $pdo->exec('TRUNCATE TABLE inc_timeline');
    $pdo->exec('TRUNCATE TABLE inc_runbook_run_steps');
    $pdo->exec('TRUNCATE TABLE inc_runbook_runs');
    $pdo->exec('TRUNCATE TABLE inc_problem_incidents');
}

/**
 * Vult de (net getruncate-de) incidententabellen opnieuw. Draait in één transactie zodat
 * een fout halverwege (bv. tijdelijk verbindingsprobleem) niet een half-gevulde
 * inc_incidents-tabel achterlaat: bij een exception wordt alles teruggedraaid en blijft
 * last_reset in checkAndResetDemo() ongewijzigd, zodat de volgende request het automatisch
 * opnieuw probeert (zelfde patroon als tijdregistratie/klantportaal/esg-manager).
 */
function seedIncidents(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        seedIncidentsInner($pdo);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function seedIncidentsInner(PDO $pdo): void
{
    $incidents = [
        ['Bureau brandalarm', 'Brandalarm afgegaan op de 3e verdieping. Geen brand geconstateerd, melding per ongeluk geactiveerd.', 'kritiek', 'bezig', 'Marco de Vries', 'Hoofdkantoor - 3e verdieping', 1, 'teams'],
        ['Server storing database cluster', 'Database cluster 1 reageert niet meer. Failover geactiveerd naar cluster 2.', 'kritiek', 'bezig', 'Lieke Bakker', 'Datacenter - Rack 12', 1, 'email'],
        ['Lekkage plafond kantoor 2.12', 'Wateroverlast door kapotte leiding. Emmers geplaatst, loodgieter onderweg.', 'hoog', 'bezig', 'Jan Willems', 'Kantoor 2.12', 0, 'webform'],
        ['Netwerkstoring WiFi', 'WiFi AP op begane grond valt uit. Medewerkers kunnen niet verbinden.', 'hoog', 'open', 'David Visser', 'Begane grond - Noordvleugel', 0, 'slack'],
        ['Printer niet bereikbaar', 'Netwerkprinter in kantine geeft foutmelding. Opnieuw opgestart, probleem blijft.', 'laag', 'open', 'Sanne de Wit', 'Kantine - begane grond', 0, 'webform'],
        ['Virusmelding werkstation', 'Antivirus slaat aan op werkstation van Peter. In quarantaine geplaatst.', 'gemiddeld', 'bezig', 'Emma Jansen', 'Werkplek 4.08', 0, 'email'],
        ['Telefooncentrale storing', 'Externe gesprekken worden niet doorverbonden. Interne lijnen werken wel.', 'hoog', 'open', 'Tom Hendriks', 'Receptie - begane grond', 0, 'sms'],
        ['Beveiligingscamera defect', 'Camera bij ingang parkeergarage geeft geen beeld meer.', 'gemiddeld', 'open', 'Fatima El Amrani', 'Parkeergarage - ingang', 0, 'webform'],
        ['Airco storing serverruimte', 'Temperatuur in serverruimte loopt op naar 32 graden. Noodkoeling ingeschakeld.', 'kritiek', 'bezig', 'Lieke Bakker', 'Datacenter - Serverruimte A', 1, 'teams'],
        ['Software update mislukt', 'Automatische update van CRM-pakket mislukt. Handmatige ingreep nodig.', 'gemiddeld', 'open', 'Ruben Smit', 'ICT Afdeling', 0, 'webform'],
        ['Stroomstoring verdieping 2', 'Groep 3 en 4 uitgevallen. Elektricien ingeschakeld.', 'hoog', 'bezig', 'Jan Willems', '2e Verdieping - Oostvleugel', 0, 'email'],
        ['Email server vertraagd', 'Outgoing mail queue loopt op. Spam filter mogelijk te streng ingesteld.', 'gemiddeld', 'open', 'Lieke Bakker', 'Datacenter', 0, 'webform'],
        ['Beamer kapot vergaderzaal 3', 'Beamer geeft groene strepen. Vervangend exemplaar besteld.', 'laag', 'opgelost', 'Sanne de Wit', 'Vergaderzaal 3.05', 0, 'webform'],
        ['Toegangspas werkt niet', 'Medewerker kan niet inparkeren. Pas opnieuw geprogrammeerd.', 'laag', 'opgelost', 'Fatima El Amrani', 'Hoofdingang', 0, 'webform'],
        ['VPN verbinding traag', 'Externe medewerkers melden trage VPN verbinding sinds vanochtend.', 'gemiddeld', 'open', 'David Visser', 'Externe locaties', 0, 'slack'],
    ];

    $employeeIds = $pdo->query('SELECT id, name FROM inc_employees')->fetchAll(PDO::FETCH_KEY_PAIR);
    $employeeIds = array_flip($employeeIds); // name => id
    $locationIds = $pdo->query('SELECT id, name FROM inc_locations')->fetchAll(PDO::FETCH_KEY_PAIR);
    $locationIds = array_flip($locationIds); // name => id
    $slaPolicies = [];
    foreach ($pdo->query("SELECT * FROM inc_sla_policies") as $pol) {
        $slaPolicies[$pol['type']][$pol['severity']] = $pol;
    }

    $stmt = $pdo->prepare("INSERT INTO inc_incidents
        (title, description, severity, status, assignee, employee_id, location, location_id, category, priority, resolve_group, is_major, channel, created_at, resolved_at, sla_policy_id, ola_policy_id, sla_target_at, ola_target_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NULL, ?, ?, ?, ?)");

    $newIds = [];
    $dcProblemIncidentTitles = ['Server storing database cluster', 'Airco storing serverruimte'];
    $wifiProblemIncidentTitles = ['Netwerkstoring WiFi'];

    foreach ($incidents as $inc) {
        [$title, $description, $severity, $status, $assignee, $location, $isMajor, $channel] = $inc;
        $triage = ruleBasedTriage($title, $description);

        $employeeId = $employeeIds[$assignee] ?? null;
        $locationId = $locationIds[$location] ?? null;

        $slaPolicy = $slaPolicies['SLA'][$severity] ?? null;
        $olaPolicy = $slaPolicies['OLA'][$severity] ?? null;
        $createdNow = time();
        $slaTarget = $slaPolicy ? date('Y-m-d H:i:s', $createdNow + $slaPolicy['target_minutes'] * 60) : null;
        $olaTarget = $olaPolicy ? date('Y-m-d H:i:s', $createdNow + $olaPolicy['target_minutes'] * 60) : null;

        $stmt->execute([
            $title, $description, $severity, $status, $assignee, $employeeId, $location, $locationId,
            $triage['category'], $triage['priority'], $triage['resolve_group'], $isMajor, $channel,
            $slaPolicy['id'] ?? null, $olaPolicy['id'] ?? null, $slaTarget, $olaTarget,
        ]);

        $newId = (int) $pdo->lastInsertId();
        $newIds[$title] = $newId;

        logTimeline($pdo, $newId, 'created', "Incident aangemaakt via {$channel} en automatisch getriaged als {$triage['priority']} ({$triage['category']}).", 'systeem');

        if ($status === 'bezig') {
            logTimeline($pdo, $newId, 'status_change', "Status gewijzigd naar 'bezig', toegewezen aan {$assignee}.", $assignee !== '' ? $assignee : 'systeem');
        }

        if ($status === 'opgelost') {
            $resolvedAt = date('Y-m-d H:i:s', time() - random_int(3600, 86400));
            $pdo->prepare('UPDATE inc_incidents SET resolved_at = ? WHERE id = ?')->execute([$resolvedAt, $newId]);
            logTimeline($pdo, $newId, 'status_change', 'Status gewijzigd naar \'opgelost\'.', $assignee !== '' ? $assignee : 'systeem');
        }
    }

    // Koppel enkele incidenten aan bestaande problemen (ITIL problem management)
    $dcProblemId = (int) $pdo->query("SELECT id FROM inc_problems WHERE title LIKE 'Terugkerende storingen datacenter%' LIMIT 1")->fetchColumn();
    $wifiProblemId = (int) $pdo->query("SELECT id FROM inc_problems WHERE title LIKE 'Structurele WiFi%' LIMIT 1")->fetchColumn();

    if ($dcProblemId > 0) {
        foreach ($dcProblemIncidentTitles as $t) {
            if (isset($newIds[$t])) {
                $pdo->prepare('INSERT IGNORE INTO inc_problem_incidents (problem_id, incident_id) VALUES (?, ?)')->execute([$dcProblemId, $newIds[$t]]);
                $pdo->prepare('UPDATE inc_incidents SET problem_id = ? WHERE id = ?')->execute([$dcProblemId, $newIds[$t]]);
            }
        }
    }
    if ($wifiProblemId > 0) {
        foreach ($wifiProblemIncidentTitles as $t) {
            if (isset($newIds[$t])) {
                $pdo->prepare('INSERT IGNORE INTO inc_problem_incidents (problem_id, incident_id) VALUES (?, ?)')->execute([$wifiProblemId, $newIds[$t]]);
                $pdo->prepare('UPDATE inc_incidents SET problem_id = ? WHERE id = ?')->execute([$wifiProblemId, $newIds[$t]]);
            }
        }
    }
}
