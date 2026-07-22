<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
secureSessionStart();
requireAuth();

$pdo = getDb();
checkAndResetDemo();
require_once __DIR__ . '/inc/layout.php';

$message = '';
$messageType = '';

$employees = $pdo->query('SELECT * FROM inc_employees WHERE active = 1 ORDER BY name')->fetchAll();
$locations = $pdo->query('SELECT * FROM inc_locations ORDER BY name')->fetchAll();
$problemsList = $pdo->query("SELECT id, title FROM inc_problems WHERE status != 'opgelost' ORDER BY title")->fetchAll();

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRF()) {
        $message = 'Ongeldige CSRF token.';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'set_role') {
            setActingRole($_POST['acting_role'] ?? '');
            header('Location: ' . BASE . '/index.php');
            exit;
        }

        if ($action === 'add' || $action === 'edit') {
            $id          = (int) ($_POST['id'] ?? 0);
            $title       = trim($_POST['title'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $severity    = $_POST['severity'] ?? 'gemiddeld';
            $status      = $_POST['status'] ?? 'open';
            $employeeId  = (int) ($_POST['employee_id'] ?? 0) ?: null;
            $locationId  = (int) ($_POST['location_id'] ?? 0) ?: null;
            $category    = trim($_POST['category'] ?? '');
            $priority    = $_POST['priority'] ?? 'P3';
            $resolveGroup = trim($_POST['resolve_group'] ?? '');
            $channel     = $_POST['channel'] ?? 'webform';
            $isMajor     = isset($_POST['is_major']) ? 1 : 0;
            $problemId   = (int) ($_POST['problem_id'] ?? 0) ?: null;

            $allowedSeverities = ['laag', 'gemiddeld', 'hoog', 'kritiek'];
            $allowedStatuses = ['open', 'bezig', 'opgelost'];
            $allowedPriorities = ['P1', 'P2', 'P3', 'P4'];
            $allowedChannels = ['webform', 'email', 'teams', 'slack', 'sms', 'webhook'];
            if (!in_array($severity, $allowedSeverities, true)) $severity = 'gemiddeld';
            if (!in_array($status, $allowedStatuses, true)) $status = 'open';
            if (!in_array($priority, $allowedPriorities, true)) $priority = 'P3';
            if (!in_array($channel, $allowedChannels, true)) $channel = 'webform';

            $assigneeName = '';
            foreach ($employees as $emp) {
                if ((int) $emp['id'] === $employeeId) { $assigneeName = $emp['name']; break; }
            }
            $locationName = '';
            foreach ($locations as $loc) {
                if ((int) $loc['id'] === $locationId) { $locationName = $loc['name']; break; }
            }

            if ($category === '') {
                $triage = ruleBasedTriage($title, $description);
                $category = $triage['category'];
                if ($resolveGroup === '') $resolveGroup = $triage['resolve_group'];
            }

            if ($title === '') {
                $message = 'Titel is verplicht.';
                $messageType = 'error';
            } else {
                $slaStmt = $pdo->prepare("SELECT * FROM inc_sla_policies WHERE type = 'SLA' AND severity = ? LIMIT 1");
                $slaStmt->execute([$severity]);
                $sla = $slaStmt->fetch();
                $olaStmt = $pdo->prepare("SELECT * FROM inc_sla_policies WHERE type = 'OLA' AND severity = ? LIMIT 1");
                $olaStmt->execute([$severity]);
                $ola = $olaStmt->fetch();

                if ($action === 'add') {
                    $slaTarget = $sla ? date('Y-m-d H:i:s', time() + $sla['target_minutes'] * 60) : null;
                    $olaTarget = $ola ? date('Y-m-d H:i:s', time() + $ola['target_minutes'] * 60) : null;

                    $stmt = $pdo->prepare("INSERT INTO inc_incidents
                        (title, description, severity, status, assignee, employee_id, location, location_id, category, priority, resolve_group, channel, is_major, problem_id, sla_policy_id, ola_policy_id, sla_target_at, ola_target_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $title, $description, $severity, $status, $assigneeName, $employeeId, $locationName, $locationId,
                        $category, $priority, $resolveGroup, $channel, $isMajor, $problemId,
                        $sla['id'] ?? null, $ola['id'] ?? null, $slaTarget, $olaTarget,
                    ]);
                    $newId = (int) $pdo->lastInsertId();
                    logTimeline($pdo, $newId, 'created', "Incident handmatig aangemaakt (prioriteit {$priority}, categorie {$category}).", DEMO_ADMIN_EMAIL);
                    if ($problemId) {
                        $pdo->prepare('INSERT IGNORE INTO inc_problem_incidents (problem_id, incident_id) VALUES (?, ?)')->execute([$problemId, $newId]);
                    }
                    $message = 'Incident aangemaakt.';
                } else {
                    $oldStmt = $pdo->prepare('SELECT * FROM inc_incidents WHERE id = ?');
                    $oldStmt->execute([$id]);
                    $old = $oldStmt->fetch();

                    $slaTarget = $old['sla_target_at'] ?? null;
                    $olaTarget = $old['ola_target_at'] ?? null;
                    if ($old && $old['severity'] !== $severity) {
                        $slaTarget = $sla ? date('Y-m-d H:i:s', strtotime($old['created_at']) + $sla['target_minutes'] * 60) : null;
                        $olaTarget = $ola ? date('Y-m-d H:i:s', strtotime($old['created_at']) + $ola['target_minutes'] * 60) : null;
                    }

                    if ($status === 'opgelost') {
                        $stmt = $pdo->prepare("UPDATE inc_incidents SET title=?, description=?, severity=?, status=?, assignee=?, employee_id=?, location=?, location_id=?, category=?, priority=?, resolve_group=?, channel=?, is_major=?, problem_id=?, sla_policy_id=?, ola_policy_id=?, sla_target_at=?, ola_target_at=?, resolved_at = COALESCE(resolved_at, NOW()) WHERE id = ?");
                    } else {
                        $stmt = $pdo->prepare("UPDATE inc_incidents SET title=?, description=?, severity=?, status=?, assignee=?, employee_id=?, location=?, location_id=?, category=?, priority=?, resolve_group=?, channel=?, is_major=?, problem_id=?, sla_policy_id=?, ola_policy_id=?, sla_target_at=?, ola_target_at=?, resolved_at = NULL WHERE id = ?");
                    }
                    $stmt->execute([
                        $title, $description, $severity, $status, $assigneeName, $employeeId, $locationName, $locationId,
                        $category, $priority, $resolveGroup, $channel, $isMajor, $problemId,
                        $sla['id'] ?? null, $ola['id'] ?? null, $slaTarget, $olaTarget, $id,
                    ]);

                    if ($problemId) {
                        $pdo->prepare('INSERT IGNORE INTO inc_problem_incidents (problem_id, incident_id) VALUES (?, ?)')->execute([$problemId, $id]);
                    }

                    if ($old && $old['status'] !== $status) {
                        logTimeline($pdo, $id, 'status_change', "Status gewijzigd van '{$old['status']}' naar '{$status}'.", DEMO_ADMIN_EMAIL);
                    }
                    if ($old && (int) $old['employee_id'] !== $employeeId && $assigneeName !== '') {
                        logTimeline($pdo, $id, 'assigned', "Toegewezen aan {$assigneeName}.", DEMO_ADMIN_EMAIL);
                    }
                    $message = 'Incident bijgewerkt.';
                }
                $messageType = 'success';
            }
        }

        if ($action === 'delete') {
            if (!roleAllowed(['manager', 'beheerder'])) {
                $message = 'Geen rechten om incidenten te verwijderen (alleen manager/beheerder).';
                $messageType = 'error';
            } else {
                $id = (int) ($_POST['id'] ?? 0);
                $stmt = $pdo->prepare('DELETE FROM inc_incidents WHERE id = ?');
                $stmt->execute([$id]);
                $message = 'Incident verwijderd.';
                $messageType = 'success';
            }
        }
    }
}

// Fetch data
$search  = trim($_GET['search'] ?? '');
$sevFilter = $_GET['severity'] ?? '';
$statFilter = $_GET['status'] ?? '';
$empFilter = (int) ($_GET['employee'] ?? 0);
$locFilter = (int) ($_GET['location'] ?? 0);

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(title LIKE ? OR description LIKE ? OR assignee LIKE ? OR location LIKE ?)';
    $params = array_merge($params, ["%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%"]);
}
if ($sevFilter !== '') { $where[] = 'severity = ?'; $params[] = $sevFilter; }
if ($statFilter !== '') { $where[] = 'status = ?'; $params[] = $statFilter; }
if ($empFilter > 0) { $where[] = 'employee_id = ?'; $params[] = $empFilter; }
if ($locFilter > 0) { $where[] = 'location_id = ?'; $params[] = $locFilter; }

$whereClause = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

$stmt = $pdo->prepare("SELECT * FROM inc_incidents {$whereClause} ORDER BY FIELD(severity, 'kritiek','hoog','gemiddeld','laag'), created_at DESC");
$stmt->execute($params);
$incidents = $stmt->fetchAll();

// Stats
$stats = [];
$stats['open']    = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'open'")->fetchColumn();
$stats['bezig']   = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'bezig'")->fetchColumn();
$stats['kritiek'] = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE severity = 'kritiek' AND status != 'opgelost'")->fetchColumn();
$stats['opgelost_maand'] = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'opgelost' AND resolved_at >= DATE_SUB(NOW(), INTERVAL 1 MONTH)")->fetchColumn();
$stats['major'] = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE is_major = 1 AND status != 'opgelost'")->fetchColumn();

$role = currentRole();

// Rolgebonden data
$priorityWorklist = [];
$slaStats = ['sla_total' => 0, 'sla_met' => 0, 'ola_total' => 0, 'ola_met' => 0];
$locationHealth = [];

if ($role === 'helpdesk') {
    $priorityWorklist = $pdo->query("SELECT * FROM inc_incidents WHERE status != 'opgelost' ORDER BY FIELD(priority,'P1','P2','P3','P4'), sla_target_at ASC LIMIT 8")->fetchAll();
} elseif ($role === 'manager' || $role === 'beheerder') {
    $slaStats['sla_total'] = (int) $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'opgelost' AND sla_target_at IS NOT NULL")->fetchColumn();
    $slaStats['sla_met']   = (int) $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'opgelost' AND sla_target_at IS NOT NULL AND resolved_at <= sla_target_at")->fetchColumn();
    $slaStats['ola_total'] = (int) $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'opgelost' AND ola_target_at IS NOT NULL")->fetchColumn();
    $slaStats['ola_met']   = (int) $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'opgelost' AND ola_target_at IS NOT NULL AND resolved_at <= ola_target_at")->fetchColumn();
    $locationHealth = $pdo->query("SELECT l.id, l.name, l.status, COUNT(i.id) AS open_count
        FROM inc_locations l LEFT JOIN inc_incidents i ON i.location_id = l.id AND i.status != 'opgelost'
        GROUP BY l.id, l.name, l.status ORDER BY open_count DESC LIMIT 8")->fetchAll();
}

layoutHeader('Dashboard', 'dashboard');
?>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 rounded-lg text-sm font-medium <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);" role="alert">
        <?= e($message) ?>
    </div>
<?php endif; ?>

<?php if ($role === 'helpdesk'): ?>
    <div class="hz-card mb-6">
        <div class="hz-card__header">
            <h2 class="text-lg font-bold" style="color:var(--hz-text);">Mijn prioriteitenlijst (Helpdeskmedewerker-weergave)</h2>
            <a href="<?= BASE ?>/major-incidents.php" class="hz-btn hz-btn--outline" style="font-size:.8rem;">War Room &rarr;</a>
        </div>
        <?php if (count($priorityWorklist) === 0): ?>
            <p style="color:var(--hz-text-muted);">Geen openstaande incidenten. Goed bezig!</p>
        <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="hz-table">
                <thead><tr><th>Prio</th><th>Titel</th><th>Ernst</th><th>SLA-doel</th><th>Toegewezen</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($priorityWorklist as $inc): ?>
                    <tr>
                        <td><?= priorityBadge($inc['priority']) ?></td>
                        <td><?= e($inc['title']) ?></td>
                        <td><?= severityBadge($inc['severity']) ?></td>
                        <td><?php if ($inc['sla_target_at']): ?><span data-sla-countdown="<?= e($inc['sla_target_at']) ?>">-</span><?php else: ?>-<?php endif; ?></td>
                        <td><?= e($inc['assignee'] ?: '-') ?></td>
                        <td><a href="<?= BASE ?>/incident.php?id=<?= (int) $inc['id'] ?>" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Openen</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
<?php elseif ($role === 'manager' || $role === 'beheerder'): ?>
    <div class="hz-grid hz-grid--3 mb-6">
        <div class="hz-card hz-card--stat">
            <p class="hz-card__label">SLA-naleving (klant)</p>
            <p class="hz-card__value"><?= $slaStats['sla_total'] > 0 ? round($slaStats['sla_met'] / $slaStats['sla_total'] * 100) : 100 ?>%</p>
            <p style="color:var(--hz-text-muted);font-size:.8rem;"><?= (int) $slaStats['sla_met'] ?> / <?= (int) $slaStats['sla_total'] ?> opgelost binnen SLA-doel</p>
        </div>
        <div class="hz-card hz-card--stat">
            <p class="hz-card__label">OLA-naleving (interne teams)</p>
            <p class="hz-card__value"><?= $slaStats['ola_total'] > 0 ? round($slaStats['ola_met'] / $slaStats['ola_total'] * 100) : 100 ?>%</p>
            <p style="color:var(--hz-text-muted);font-size:.8rem;"><?= (int) $slaStats['ola_met'] ?> / <?= (int) $slaStats['ola_total'] ?> opgelost binnen OLA-doel</p>
        </div>
        <div class="hz-card hz-card--stat">
            <p class="hz-card__label">Major incidents actief</p>
            <p class="hz-card__value"><?= (int) $stats['major'] ?></p>
            <a href="<?= BASE ?>/major-incidents.php" style="font-size:.8rem;color:var(--hz-primary);text-decoration:none;">Naar War Room &rarr;</a>
        </div>
    </div>
    <div class="hz-card mb-6">
        <div class="hz-card__header"><h2 class="text-lg font-bold" style="color:var(--hz-text);">Systeembeschikbaarheid per locatie (Manager-weergave)</h2></div>
        <div style="overflow-x:auto;">
            <table class="hz-table">
                <thead><tr><th>Locatie</th><th>Status</th><th>Open incidenten</th></tr></thead>
                <tbody>
                <?php foreach ($locationHealth as $loc): ?>
                    <tr>
                        <td><a href="<?= BASE ?>/locations.php?id=<?= (int) $loc['id'] ?>" style="color:var(--hz-text);text-decoration:none;"><?= e($loc['name']) ?></a></td>
                        <td>
                            <?php if ($loc['status'] === 'operationeel'): ?><span class="hz-badge hz-badge--green">&#10003; Operationeel</span>
                            <?php elseif ($loc['status'] === 'verstoord'): ?><span class="hz-badge hz-badge--orange">&#9650; Verstoord</span>
                            <?php else: ?><span class="hz-badge hz-badge--red">&#9888; Uitval</span><?php endif; ?>
                        </td>
                        <td><?= (int) $loc['open_count'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<!-- Stats -->
<div class="hz-grid hz-grid--3 mb-6" style="grid-template-columns:repeat(auto-fit,minmax(180px,1fr));">
    <div class="hz-card hz-card--stat"><p class="hz-card__label">Open incidenten</p><p class="hz-card__value"><?= (int) $stats['open'] ?></p></div>
    <div class="hz-card hz-card--stat"><p class="hz-card__label">In behandeling</p><p class="hz-card__value"><?= (int) $stats['bezig'] ?></p></div>
    <div class="hz-card hz-card--stat"><p class="hz-card__label">Kritiek</p><p class="hz-card__value"><?= (int) $stats['kritiek'] ?></p></div>
    <div class="hz-card hz-card--stat"><p class="hz-card__label">Opgelost (deze maand)</p><p class="hz-card__value"><?= (int) $stats['opgelost_maand'] ?></p></div>
</div>

<!-- Filters + Add button -->
<div class="hz-card mb-6">
    <div class="hz-flex-wrap" style="justify-content:space-between;">
        <form method="get" class="hz-flex-wrap">
            <input type="text" name="search" placeholder="Zoeken..." value="<?= e($search) ?>"
                   style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <select name="severity" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
                <option value="">Alle ernstniveaus</option>
                <?php foreach (['laag','gemiddeld','hoog','kritiek'] as $s): ?>
                    <option value="<?= $s ?>" <?= $sevFilter === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="status" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
                <option value="">Alle statussen</option>
                <?php foreach (['open','bezig','opgelost'] as $s): ?>
                    <option value="<?= $s ?>" <?= $statFilter === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="employee" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
                <option value="0">Alle medewerkers</option>
                <?php foreach ($employees as $emp): ?>
                    <option value="<?= (int) $emp['id'] ?>" <?= $empFilter === (int) $emp['id'] ? 'selected' : '' ?>><?= e($emp['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="location" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
                <option value="0">Alle locaties</option>
                <?php foreach ($locations as $loc): ?>
                    <option value="<?= (int) $loc['id'] ?>" <?= $locFilter === (int) $loc['id'] ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="hz-btn hz-btn--secondary">Filter</button>
            <?php if ($search !== '' || $sevFilter !== '' || $statFilter !== '' || $empFilter > 0 || $locFilter > 0): ?>
                <a href="<?= BASE ?>/index.php" class="hz-btn hz-btn--ghost">Reset</a>
            <?php endif; ?>
        </form>
        <button data-hz-modal-open="incidentModalBackdrop" onclick="openIncidentModal('add')" class="hz-btn hz-btn--primary">+ Nieuw incident</button>
    </div>
</div>

<!-- Table -->
<div class="hz-card" style="padding:0;overflow:hidden;">
    <div style="overflow-x:auto;">
        <table class="hz-table">
            <thead>
                <tr>
                    <th>Titel</th><th>Ernst</th><th>Status</th><th>Prio</th><th>Medewerker</th><th>Locatie</th><th>SLA</th><th>Aangemaakt</th><th style="text-align:right;">Acties</th>
                </tr>
            </thead>
            <tbody>
                <?php if (count($incidents) === 0): ?>
                    <tr><td colspan="9" style="text-align:center;padding:2rem;color:var(--hz-text-muted);">Geen incidenten gevonden.</td></tr>
                <?php endif; ?>
                <?php foreach ($incidents as $inc): ?>
                    <tr>
                        <td style="max-width:220px;">
                            <a href="<?= BASE ?>/incident.php?id=<?= (int) $inc['id'] ?>" style="color:var(--hz-text);text-decoration:none;font-weight:600;" title="<?= e($inc['title']) ?>">
                                <?= $inc['is_major'] ? '&#128680; ' : '' ?><?= e($inc['title']) ?>
                            </a>
                        </td>
                        <td><?= severityBadge($inc['severity']) ?></td>
                        <td><?= statusBadge($inc['status']) ?></td>
                        <td><?= priorityBadge($inc['priority']) ?></td>
                        <td><?= e($inc['assignee'] ?? '') ?></td>
                        <td><?= e($inc['location'] ?? '') ?></td>
                        <td><?php if ($inc['status'] !== 'opgelost' && $inc['sla_target_at']): ?><span data-sla-countdown="<?= e($inc['sla_target_at']) ?>" style="font-size:.78rem;">-</span><?php else: ?>-<?php endif; ?></td>
                        <td style="white-space:nowrap;color:var(--hz-text-muted);font-size:.82rem;"><?= date('d-m-Y H:i', strtotime($inc['created_at'])) ?></td>
                        <td style="text-align:right;white-space:nowrap;">
                            <button onclick='openIncidentModal("edit", <?= json_encode($inc, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' class="hz-icon-btn" title="Bewerken">&#9998;</button>
                            <?php if (roleAllowed(['manager', 'beheerder'])): ?>
                            <button onclick='openDeleteModal(<?= (int) $inc['id'] ?>, <?= json_encode($inc['title'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' class="hz-icon-btn" title="Verwijderen" style="color:var(--hz-danger);">&#128465;</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add/Edit Modal -->
<div id="incidentModalBackdrop" class="hz-modal__backdrop">
    <div class="hz-modal" style="max-width:640px;">
        <div class="hz-modal__header">
            <h2 id="modal-title" class="text-lg font-bold" style="color:var(--hz-text);">Incident</h2>
            <button data-hz-modal-close class="hz-icon-btn">&times;</button>
        </div>
        <form method="post" id="incidentForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" id="formAction" value="add">
            <input type="hidden" name="id" id="formId" value="0">
            <div class="hz-field">
                <input type="text" id="title" name="title" required maxlength="255" placeholder=" ">
                <label for="title">Titel</label>
            </div>
            <div class="hz-field">
                <textarea id="description" name="description" rows="3" placeholder=" "></textarea>
                <label for="description">Beschrijving</label>
            </div>
            <div id="kbSuggestions" style="display:none;margin:-.5rem 0 1rem;padding:.75rem;border:1px dashed var(--hz-border);border-radius:var(--hz-radius);font-size:.82rem;background:var(--hz-bg);">
                <div id="triageSuggestion" style="margin-bottom:.5rem;"></div>
                <div id="kbList"></div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
                <div class="hz-field">
                    <select id="severity" name="severity">
                        <option value="laag">Laag</option>
                        <option value="gemiddeld">Gemiddeld</option>
                        <option value="hoog">Hoog</option>
                        <option value="kritiek">Kritiek</option>
                    </select>
                    <label for="severity">Ernst</label>
                </div>
                <div class="hz-field">
                    <select id="status" name="status">
                        <option value="open">Open</option>
                        <option value="bezig">Bezig</option>
                        <option value="opgelost">Opgelost</option>
                    </select>
                    <label for="status">Status</label>
                </div>
                <div class="hz-field">
                    <select id="priority" name="priority">
                        <option value="P1">P1 - Kritiek</option>
                        <option value="P2">P2 - Hoog</option>
                        <option value="P3" selected>P3 - Normaal</option>
                        <option value="P4">P4 - Laag</option>
                    </select>
                    <label for="priority">Prioriteit</label>
                </div>
                <div class="hz-field">
                    <input type="text" id="category" name="category" placeholder=" ">
                    <label for="category">Categorie</label>
                </div>
                <div class="hz-field">
                    <select id="employee_id" name="employee_id">
                        <option value="0">- Geen -</option>
                        <?php foreach ($employees as $emp): ?>
                            <option value="<?= (int) $emp['id'] ?>"><?= e($emp['name']) ?> (<?= e($emp['team']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <label for="employee_id">Medewerker</label>
                </div>
                <div class="hz-field">
                    <select id="location_id" name="location_id">
                        <option value="0">- Geen -</option>
                        <?php foreach ($locations as $loc): ?>
                            <option value="<?= (int) $loc['id'] ?>"><?= e($loc['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="location_id">Locatie</label>
                </div>
                <div class="hz-field">
                    <select id="channel" name="channel">
                        <option value="webform">Webformulier</option>
                        <option value="email">E-mail</option>
                        <option value="teams">Teams</option>
                        <option value="slack">Slack</option>
                        <option value="sms">SMS</option>
                    </select>
                    <label for="channel">Kanaal</label>
                </div>
                <div class="hz-field">
                    <select id="problem_id" name="problem_id">
                        <option value="0">- Geen -</option>
                        <?php foreach ($problemsList as $p): ?>
                            <option value="<?= (int) $p['id'] ?>"><?= e($p['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="problem_id">Gekoppeld probleem</label>
                </div>
            </div>
            <label style="display:flex;align-items:center;gap:.5rem;font-size:.88rem;margin-bottom:1rem;">
                <input type="checkbox" id="is_major" name="is_major" class="hz-checkbox">
                Markeren als Major Incident (War Room)
            </label>
            <div class="hz-modal__footer">
                <button type="button" data-hz-modal-close class="hz-btn hz-btn--secondary">Annuleren</button>
                <button type="submit" class="hz-btn hz-btn--primary">Opslaan</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Modal -->
<div id="deleteModalBackdrop" class="hz-modal__backdrop">
    <div class="hz-modal">
        <div class="hz-modal__header">
            <h2 class="text-lg font-bold" style="color:var(--hz-text);">Incident verwijderen</h2>
            <button data-hz-modal-close class="hz-icon-btn">&times;</button>
        </div>
        <p style="font-size:.9rem;color:var(--hz-text-muted);">Weet je zeker dat je "<span id="deleteTitle" style="font-weight:600;color:var(--hz-text);"></span>" wilt verwijderen?</p>
        <form method="post" class="hz-modal__footer">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="deleteId" value="0">
            <button type="button" data-hz-modal-close class="hz-btn hz-btn--secondary">Annuleren</button>
            <button type="submit" class="hz-btn hz-btn--danger">Verwijderen</button>
        </form>
    </div>
</div>

<script>
    function openIncidentModal(action, data) {
        document.getElementById('formAction').value = action;
        document.getElementById('formId').value = data ? data.id : 0;
        document.getElementById('title').value = data ? data.title : '';
        document.getElementById('description').value = data ? data.description : '';
        document.getElementById('severity').value = data ? data.severity : 'gemiddeld';
        document.getElementById('status').value = data ? data.status : 'open';
        document.getElementById('priority').value = data && data.priority ? data.priority : 'P3';
        document.getElementById('category').value = data && data.category ? data.category : '';
        document.getElementById('employee_id').value = data && data.employee_id ? data.employee_id : 0;
        document.getElementById('location_id').value = data && data.location_id ? data.location_id : 0;
        document.getElementById('channel').value = data && data.channel ? data.channel : 'webform';
        document.getElementById('problem_id').value = data && data.problem_id ? data.problem_id : 0;
        document.getElementById('is_major').checked = !!(data && Number(data.is_major) === 1);
        document.getElementById('modal-title').textContent = action === 'add' ? 'Nieuw incident' : 'Incident bewerken';
        document.getElementById('kbSuggestions').style.display = 'none';
        document.getElementById('incidentModalBackdrop').classList.add('hz-is-open');
    }
    function openDeleteModal(id, title) {
        document.getElementById('deleteId').value = id;
        document.getElementById('deleteTitle').textContent = title;
        document.getElementById('deleteModalBackdrop').classList.add('hz-is-open');
    }

    // --- Dynamische formulieren & deflectie: KB-suggesties + triage tijdens typen ---
    (function () {
        var titleEl = document.getElementById('title');
        var descEl = document.getElementById('description');
        var box = document.getElementById('kbSuggestions');
        var kbList = document.getElementById('kbList');
        var triageBox = document.getElementById('triageSuggestion');
        var timer = null;

        function query() {
            var q = (titleEl.value + ' ' + descEl.value).trim();
            if (q.length < 3) { box.style.display = 'none'; return; }
            fetch('<?= BASE ?>/api/assist.php?q=' + encodeURIComponent(q))
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    kbList.innerHTML = '';
                    if (data.kb && data.kb.length > 0) {
                        var title = document.createElement('p');
                        title.style.fontWeight = '600';
                        title.style.marginBottom = '.25rem';
                        title.textContent = 'Mogelijk lost dit je melding al op:';
                        kbList.appendChild(title);
                        data.kb.forEach(function (art) {
                            var p = document.createElement('p');
                            p.style.marginBottom = '.25rem';
                            var strong = document.createElement('strong');
                            strong.textContent = art.title;
                            p.appendChild(strong);
                            p.appendChild(document.createTextNode(' — ' + art.body));
                            kbList.appendChild(p);
                        });
                    }
                    if (data.suggestion) {
                        triageBox.innerHTML = 'Automatische triage-suggestie: <strong>' + data.suggestion.priority + '</strong> / ' +
                            data.suggestion.category + ' / ' + data.suggestion.resolve_group +
                            ' <button type="button" id="applySuggestion" class="hz-btn hz-btn--ghost" style="font-size:.75rem;padding:.15rem .5rem;">Toepassen</button>';
                        document.getElementById('applySuggestion').onclick = function () {
                            document.getElementById('priority').value = data.suggestion.priority;
                            document.getElementById('category').value = data.suggestion.category;
                            document.getElementById('severity').value = data.suggestion.severity;
                        };
                    }
                    box.style.display = (data.kb && data.kb.length > 0) || data.suggestion ? 'block' : 'none';
                })
                .catch(function () { box.style.display = 'none'; });
        }
        [titleEl, descEl].forEach(function (el) {
            el.addEventListener('input', function () {
                clearTimeout(timer);
                timer = setTimeout(query, 400);
            });
        });
    })();

    // --- SLA countdown timers ---
    function updateCountdowns() {
        document.querySelectorAll('[data-sla-countdown]').forEach(function (el) {
            var target = new Date(el.getAttribute('data-sla-countdown').replace(' ', 'T')).getTime();
            var diff = target - Date.now();
            var overdue = diff < 0;
            var abs = Math.abs(diff);
            var mins = Math.floor(abs / 60000);
            var hrs = Math.floor(mins / 60);
            mins = mins % 60;
            var text = (overdue ? '-' : '') + hrs + 'u ' + mins + 'm';
            el.textContent = text;
            el.style.color = overdue ? 'var(--hz-danger)' : (hrs < 1 ? 'var(--hz-warning)' : 'var(--hz-success)');
            el.style.fontWeight = '600';
        });
    }
    updateCountdowns();
    setInterval(updateCountdowns, 30000);
</script>

<?php layoutFooter(); ?>
