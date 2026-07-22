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
        $message = 'Alleen manager/beheerder mag medewerkergegevens wijzigen (least privilege).';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'update_employee') {
            $empId = (int) ($_POST['employee_id'] ?? 0);
            $skill = trim($_POST['skill'] ?? '');
            $role = $_POST['role'] ?? 'helpdesk';
            $onCall = isset($_POST['on_call']) ? 1 : 0;
            if (!in_array($role, ['helpdesk', 'manager', 'beheerder'], true)) $role = 'helpdesk';
            $pdo->prepare('UPDATE inc_employees SET skill = ?, role = ?, on_call = ? WHERE id = ?')
                ->execute([$skill, $role, $onCall, $empId]);
            $message = 'Medewerker bijgewerkt.';
            $messageType = 'success';
        }
    }
}

$employees = $pdo->query("SELECT e.*,
        (SELECT COUNT(*) FROM inc_incidents i WHERE i.employee_id = e.id AND i.status != 'opgelost') AS open_count,
        (SELECT COUNT(*) FROM inc_incidents i WHERE i.employee_id = e.id) AS total_count,
        (SELECT COUNT(*) FROM inc_incidents i WHERE i.employee_id = e.id AND i.status = 'opgelost' AND i.resolved_at >= DATE_SUB(NOW(), INTERVAL 1 MONTH)) AS resolved_month
    FROM inc_employees e ORDER BY open_count DESC, e.name")->fetchAll();

$selectedId = (int) ($_GET['id'] ?? 0);
$selectedEmployee = null;
$selectedIncidents = [];
if ($selectedId > 0) {
    foreach ($employees as $emp) {
        if ((int) $emp['id'] === $selectedId) { $selectedEmployee = $emp; break; }
    }
    if ($selectedEmployee) {
        $stmt = $pdo->prepare("SELECT * FROM inc_incidents WHERE employee_id = ? ORDER BY FIELD(status,'open','bezig','opgelost'), created_at DESC");
        $stmt->execute([$selectedId]);
        $selectedIncidents = $stmt->fetchAll();
    }
}

layoutHeader('Medewerkers', 'employees');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">Incidenten per medewerker</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">Persoonsgebonden tracking: werkbelasting, vaardigheden, rooster (aanwezigheid) en toegewezen incidenten per medewerker.</p>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);"><?= e($message) ?></div>
<?php endif; ?>

<div class="hz-grid hz-grid--3 mb-8">
    <?php foreach ($employees as $emp): ?>
        <div class="hz-card">
            <div class="hz-card__header">
                <div class="hz-flex-wrap" style="gap:.5rem;">
                    <span class="hz-avatar"><?= e(mb_strtoupper(mb_substr($emp['name'], 0, 1) . mb_substr(strrchr($emp['name'], ' ') ?: '', 1, 1))) ?></span>
                    <div>
                        <div style="font-weight:600;color:var(--hz-text);"><?= e($emp['name']) ?></div>
                        <div style="font-size:.75rem;color:var(--hz-text-muted);"><?= e($emp['team']) ?> - <?= e($emp['skill']) ?></div>
                    </div>
                </div>
                <?php if ($emp['on_call']): ?><span class="hz-badge hz-badge--green">&#9679; On-call</span><?php else: ?><span class="hz-badge hz-badge--gray">Niet on-call</span><?php endif; ?>
            </div>
            <div class="hz-flex-wrap" style="justify-content:space-between;font-size:.82rem;color:var(--hz-text-muted);margin-bottom:.5rem;">
                <span>Open: <strong style="color:var(--hz-text);"><?= (int) $emp['open_count'] ?></strong></span>
                <span>Totaal: <strong style="color:var(--hz-text);"><?= (int) $emp['total_count'] ?></strong></span>
                <span>Opgelost (mnd): <strong style="color:var(--hz-text);"><?= (int) $emp['resolved_month'] ?></strong></span>
            </div>
            <span class="hz-badge hz-badge--gray" style="margin-bottom:.75rem;display:inline-block;">Rol: <?= e(ucfirst($emp['role'])) ?></span>
            <div class="hz-card__footer">
                <a href="<?= BASE ?>/employees.php?id=<?= (int) $emp['id'] ?>" class="hz-btn hz-btn--outline" style="width:100%;justify-content:center;">Bekijk incidenten</a>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($selectedEmployee): ?>
<div class="hz-card mb-6">
    <div class="hz-card__header">
        <h2 class="text-lg font-bold" style="color:var(--hz-text);">Incidenten toegewezen aan <?= e($selectedEmployee['name']) ?></h2>
        <a href="<?= BASE ?>/employees.php" class="hz-btn hz-btn--ghost">Sluiten</a>
    </div>

    <?php if (roleAllowed(['manager', 'beheerder'])): ?>
    <form method="post" class="hz-flex-wrap mb-6" style="padding-bottom:1rem;border-bottom:1px solid var(--hz-border);">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_employee">
        <input type="hidden" name="employee_id" value="<?= (int) $selectedEmployee['id'] ?>">
        <input type="text" name="skill" value="<?= e($selectedEmployee['skill']) ?>" placeholder="Vaardigheid/categorie"
               style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
        <select name="role" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <?php foreach (['helpdesk', 'manager', 'beheerder'] as $r): ?>
                <option value="<?= $r ?>" <?= $selectedEmployee['role'] === $r ? 'selected' : '' ?>><?= ucfirst($r) ?></option>
            <?php endforeach; ?>
        </select>
        <label style="display:flex;align-items:center;gap:.4rem;font-size:.85rem;">
            <input type="checkbox" name="on_call" class="hz-checkbox" <?= $selectedEmployee['on_call'] ? 'checked' : '' ?>> On-call / rooster actief
        </label>
        <button type="submit" class="hz-btn hz-btn--secondary">Bijwerken</button>
    </form>
    <?php endif; ?>

    <div style="overflow-x:auto;">
        <table class="hz-table">
            <thead><tr><th>Titel</th><th>Ernst</th><th>Status</th><th>Locatie</th><th>Aangemaakt</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($selectedIncidents as $inc): ?>
                    <tr>
                        <td><?= e($inc['title']) ?></td>
                        <td><?= severityBadge($inc['severity']) ?></td>
                        <td><?= statusBadge($inc['status']) ?></td>
                        <td><?= e($inc['location'] ?? '') ?></td>
                        <td style="white-space:nowrap;color:var(--hz-text-muted);"><?= date('d-m-Y H:i', strtotime($inc['created_at'])) ?></td>
                        <td><a href="<?= BASE ?>/incident.php?id=<?= (int) $inc['id'] ?>" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Openen</a></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (count($selectedIncidents) === 0): ?><tr><td colspan="6" style="text-align:center;color:var(--hz-text-muted);padding:1.5rem;">Geen incidenten toegewezen.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php layoutFooter(); ?>
