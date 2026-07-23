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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRF()) {
        $message = 'Ongeldige CSRF token.';
        $messageType = 'error';
    } elseif (!roleAllowed(['manager', 'beheerder'])) {
        $message = 'Alleen manager/beheerder mag locatiestatus wijzigen (least privilege).';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'update_location_status') {
            $locId = (int) ($_POST['location_id'] ?? 0);
            $status = $_POST['status'] ?? 'operationeel';
            if (!in_array($status, ['operationeel', 'verstoord', 'uitval'], true)) {
                $status = 'operationeel';
            }
            $pdo->prepare('UPDATE inc_locations SET status = ? WHERE id = ?')->execute([$status, $locId]);
            $message = 'Locatiestatus bijgewerkt.';
            $messageType = 'success';
        }
    }
}

$locations = $pdo->query("SELECT l.*,
        (SELECT COUNT(*) FROM inc_incidents i WHERE i.location_id = l.id AND i.status != 'opgelost') AS open_count,
        (SELECT COUNT(*) FROM inc_incidents i WHERE i.location_id = l.id) AS total_count
    FROM inc_locations l ORDER BY FIELD(l.status,'uitval','verstoord','operationeel'), l.name")->fetchAll();

$selectedId = (int) ($_GET['id'] ?? 0);
$selectedLocation = null;
$selectedIncidents = [];
if ($selectedId > 0) {
    foreach ($locations as $loc) {
        if ((int) $loc['id'] === $selectedId) { $selectedLocation = $loc; break; }
    }
    if ($selectedLocation) {
        $stmt = $pdo->prepare("SELECT * FROM inc_incidents WHERE location_id = ? ORDER BY FIELD(status,'open','bezig','opgelost'), created_at DESC");
        $stmt->execute([$selectedId]);
        $selectedIncidents = $stmt->fetchAll();
    }
}

layoutHeader('Locaties', 'locations');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">Incidenten per locatie</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">Overzicht van alle locaties, hun huidige status en toegewezen incidenten.</p>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);"><?= e($message) ?></div>
<?php endif; ?>

<div class="hz-grid hz-grid--3 mb-8">
    <?php foreach ($locations as $loc): ?>
        <div class="hz-card">
            <div class="hz-card__header">
                <div>
                    <div style="font-weight:600;color:var(--hz-text);"><?= e($loc['name']) ?></div>
                    <div style="font-size:.75rem;color:var(--hz-text-muted);"><?= e($loc['address'] ?? '') ?></div>
                </div>
                <?php
                $statusMap = [
                    'operationeel' => ['hz-badge--green', '&#10003;', 'Operationeel'],
                    'verstoord'    => ['hz-badge--orange', '&#9888;', 'Verstoord'],
                    'uitval'       => ['hz-badge--red', '&#10005;', 'Uitval'],
                ];
                [$sClass, $sIcon, $sLabel] = $statusMap[$loc['status']] ?? ['hz-badge--gray', '&#9679;', e($loc['status'])];
                ?>
                <span class="hz-badge <?= $sClass ?>"><span aria-hidden="true"><?= $sIcon ?></span> <?= $sLabel ?></span>
            </div>
            <div class="hz-flex-wrap" style="justify-content:space-between;font-size:.82rem;color:var(--hz-text-muted);margin-bottom:.75rem;">
                <span>Open: <strong style="color:var(--hz-text);"><?= (int) $loc['open_count'] ?></strong></span>
                <span>Totaal: <strong style="color:var(--hz-text);"><?= (int) $loc['total_count'] ?></strong></span>
            </div>
            <div class="hz-card__footer">
                <a href="<?= BASE ?>/locations.php?id=<?= (int) $loc['id'] ?>" class="hz-btn hz-btn--outline" style="width:100%;justify-content:center;">Bekijk incidenten</a>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($selectedLocation): ?>
<div class="hz-card mb-6">
    <div class="hz-card__header">
        <h2 class="text-lg font-bold" style="color:var(--hz-text);">Incidenten op <?= e($selectedLocation['name']) ?></h2>
        <a href="<?= BASE ?>/locations.php" class="hz-btn hz-btn--ghost">Sluiten</a>
    </div>

    <?php if (roleAllowed(['manager', 'beheerder'])): ?>
    <form method="post" class="hz-flex-wrap mb-6" style="padding-bottom:1rem;border-bottom:1px solid var(--hz-border);">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_location_status">
        <input type="hidden" name="location_id" value="<?= (int) $selectedLocation['id'] ?>">
        <select name="status" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <?php foreach (['operationeel' => 'Operationeel', 'verstoord' => 'Verstoord', 'uitval' => 'Uitval'] as $val => $label): ?>
                <option value="<?= $val ?>" <?= $selectedLocation['status'] === $val ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="hz-btn hz-btn--secondary">Status bijwerken</button>
    </form>
    <?php endif; ?>

    <div style="overflow-x:auto;">
        <table class="hz-table">
            <thead><tr><th>Titel</th><th>Ernst</th><th>Status</th><th>Toegewezen</th><th>Aangemaakt</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($selectedIncidents as $inc): ?>
                    <tr>
                        <td><?= e($inc['title']) ?></td>
                        <td><?= severityBadge($inc['severity']) ?></td>
                        <td><?= statusBadge($inc['status']) ?></td>
                        <td><?= e($inc['assignee'] ?? '') ?></td>
                        <td style="white-space:nowrap;color:var(--hz-text-muted);"><?= date('d-m-Y H:i', strtotime($inc['created_at'])) ?></td>
                        <td><a href="<?= BASE ?>/incident.php?id=<?= (int) $inc['id'] ?>" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Openen</a></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (count($selectedIncidents) === 0): ?><tr><td colspan="6" style="text-align:center;color:var(--hz-text-muted);padding:1.5rem;">Geen incidenten op deze locatie.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php layoutFooter(); ?>
