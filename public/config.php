<?php

declare(strict_types=1);

define('BASE', '/incidenten-platform');
define('DEMO_RESET_MINUTES', 30);
define('DEMO_PASSWORD_HASH', '$2y$10$pX1BqY.H3hCtcUiBFHJ1WOv4k6LS/FpD.PlX4Hok4OmnXfAATF7.e');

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

function checkAndResetDemo(): void
{
    $pdo = getDb();

    // Create tables if they don't exist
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

    // Seed default settings row
    $pdo->exec("INSERT IGNORE INTO inc_settings (id, last_reset) VALUES (1, NULL)");

    // Check if reset is needed
    $stmt = $pdo->query("SELECT last_reset FROM inc_settings WHERE id = 1");
    $row = $stmt->fetch();

    if ($row === false || $row['last_reset'] === null) {
        seedIncidents($pdo);
        $pdo->exec("UPDATE inc_settings SET last_reset = NOW() WHERE id = 1");
        return;
    }

    $lastReset = strtotime($row['last_reset']);
    if ($lastReset === false || (time() - $lastReset) > DEMO_RESET_MINUTES * 60) {
        $pdo->exec("TRUNCATE TABLE inc_incidents");
        seedIncidents($pdo);
        $pdo->exec("UPDATE inc_settings SET last_reset = NOW() WHERE id = 1");
    }
}

function seedIncidents(PDO $pdo): void
{
    $incidents = [
        ['Bureau brandalarm', 'Brandalarm afgegaan op de 3e verdieping. Geen brand geconstateerd, melding per ongeluk geactiveerd.', 'kritiek', 'bezig', 'Marco de Vries', 'Hoofdkantoor - 3e verdieping'],
        ['Server storing database cluster', 'Database cluster 1 reageert niet meer. Failover geactiveerd naar cluster 2.', 'kritiek', 'bezig', 'Lieke Bakker', 'Datacenter - Rack 12'],
        ['Lekkage plafond kantoor 2.12', 'Wateroverlast door kapotte leiding. Emmers geplaatst, loodgieter onderweg.', 'hoog', 'bezig', 'Jan Willems', 'Kantoor 2.12'],
        ['Netwerkstoring WiFi', 'WiFi AP op begane grond valt uit. Medewerkers kunnen niet verbinden.', 'hoog', 'open', 'David Visser', 'Begane grond - Noordvleugel'],
        ['Printer niet bereikbaar', 'Netwerkprinter in kantine geeft foutmelding. Opnieuw opgestart, probleem blijft.', 'laag', 'open', 'Sanne de Wit', 'Kantine - begane grond'],
        ['Virusmelding werkstation', 'Antivirus slaat aan op werkstation van Peter. In quarantaine geplaatst.', 'gemiddeld', 'bezig', 'Emma Jansen', 'Werkplek 4.08'],
        ['Telefooncentrale storing', 'Externe gesprekken worden niet doorverbonden. Interne lijnen werken wel.', 'hoog', 'open', 'Tom Hendriks', 'Receptie - begane grond'],
        ['Beveiligingscamera defect', 'Camera bij ingang parkeergarage geeft geen beeld meer.', 'gemiddeld', 'open', 'Fatima El Amrani', 'Parkeergarage - ingang'],
        ['Airco storing serverruimte', 'Temperatuur in serverruimte loopt op naar 32 graden. Noodkoeling ingeschakeld.', 'kritiek', 'bezig', 'Lieke Bakker', 'Datacenter - Serverruimte A'],
        ['Software update mislukt', 'Automatische update van CRM-pakket mislukt. Handmatige ingreep nodig.', 'gemiddeld', 'open', 'Ruben Smit', 'ICT Afdeling'],
        ['Stroomstoring verdieping 2', 'Groep 3 en 4 uitgevallen. Elektricien ingeschakeld.', 'hoog', 'bezig', 'Jan Willems', '2e Verdieping - Oostvleugel'],
        ['Email server vertraagd', 'Outgoing mail queue loopt op. Spam filter mogelijk te streng ingesteld.', 'gemiddeld', 'open', 'Lieke Bakker', 'Datacenter'],
        ['Beamer kapot vergaderzaal 3', 'Beamer geeft groene strepen. Vervangend exemplaar besteld.', 'laag', 'opgelost', 'Sanne de Wit', 'Vergaderzaal 3.05'],
        ['Toegangspas werkt niet', 'Medewerker kan niet inparkeren. Pas opnieuw geprogrammeerd.', 'laag', 'opgelost', 'Fatima El Amrani', 'Hoofdingang'],
        ['VPN verbinding traag', 'Externe medewerkers melden trage VPN verbinding sinds vanochtend.', 'gemiddeld', 'open', 'David Visser', 'Externe locaties'],
    ];

    $stmt = $pdo->prepare("INSERT INTO inc_incidents (title, description, severity, status, assignee, location, created_at, resolved_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NULL)");

    foreach ($incidents as $inc) {
        $status = $inc[3];
        $resolvedAt = null;

        if ($status === 'opgelost') {
            $resolvedAt = date('Y-m-d H:i:s', time() - random_int(3600, 86400));
        }

        $stmt->execute([$inc[0], $inc[1], $inc[2], $status, $inc[4], $inc[5]]);

        if ($resolvedAt !== null) {
            $stmtResolved = $pdo->prepare("UPDATE inc_incidents SET resolved_at = ? WHERE id = LAST_INSERT_ID()");
            $stmtResolved->execute([$resolvedAt]);
        }
    }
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

function isAuthenticated(): bool
{
    return isset($_SESSION['user']) && $_SESSION['user'] === 'admin@demo.nl';
}

function requireAuth(): void
{
    if (!isAuthenticated()) {
        header('Location: ' . BASE . '/login.php');
        exit;
    }
}
