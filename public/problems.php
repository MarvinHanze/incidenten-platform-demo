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
        $message = 'Alleen manager/beheerder mag problemen beheren (least privilege).';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'create_problem') {
            $title = trim($_POST['title'] ?? '');
            $description = trim($_POST['description'] ?? '');
            if ($title !== '') {
                $pdo->prepare('INSERT INTO inc_problems (title, description, status) VALUES (?, ?, ?)')
                    ->execute([$title, $description, 'open']);
                $message = 'Probleem aangemaakt.';
                $messageType = 'success';
            }
        } elseif ($action === 'update_problem') {
            $problemId = (int) ($_POST['problem_id'] ?? 0);
            $status = $_POST['status'] ?? 'open';
            $rootCause = trim($_POST['root_cause'] ?? '');
            if (!in_array($status, ['open', 'onderzoek', 'opgelost'], true)) {
                $status = 'open';
            }
            if ($status === 'opgelost') {
                $pdo->prepare('UPDATE inc_problems SET status = ?, root_cause = ?, resolved_at = COALESCE(resolved_at, NOW()) WHERE id = ?')
                    ->execute([$status, $rootCause, $problemId]);
            } else {
                $pdo->prepare('UPDATE inc_problems SET status = ?, root_cause = ?, resolved_at = NULL WHERE id = ?')
                    ->execute([$status, $rootCause, $problemId]);
            }
            $message = 'Probleem bijgewerkt.';
            $messageType = 'success';
        }
    }
}

$problems = $pdo->query("SELECT p.*,
        (SELECT COUNT(*) FROM inc_problem_incidents pi WHERE pi.problem_id = p.id) AS incident_count,
        (SELECT COUNT(*) FROM inc_changes c WHERE c.problem_id = p.id) AS change_count
    FROM inc_problems p ORDER BY FIELD(p.status,'onderzoek','open','opgelost'), p.created_at DESC")->fetchAll();

$problemStatusMap = [
    'open'      => ['hz-badge--red', '&#9711;', 'Open'],
    'onderzoek' => ['hz-badge--orange', '&#9203;', 'Onderzoek'],
    'opgelost'  => ['hz-badge--green', '&#10003;', 'Opgelost'],
];
function problemStatusBadge(string $status): string
{
    global $problemStatusMap;
    [$class, $icon, $label] = $problemStatusMap[$status] ?? ['hz-badge--gray', '&#9679;', e($status)];
    return '<span class="hz-badge ' . $class . '"><span aria-hidden="true">' . $icon . '</span> ' . $label . '</span>';
}

$selectedId = (int) ($_GET['id'] ?? 0);
$selectedProblem = null;
$linkedIncidents = [];
$linkedChanges = [];
if ($selectedId > 0) {
    foreach ($problems as $p) {
        if ((int) $p['id'] === $selectedId) { $selectedProblem = $p; break; }
    }
    if ($selectedProblem) {
        $stmt = $pdo->prepare('SELECT i.* FROM inc_incidents i JOIN inc_problem_incidents pi ON pi.incident_id = i.id WHERE pi.problem_id = ? ORDER BY i.created_at DESC');
        $stmt->execute([$selectedId]);
        $linkedIncidents = $stmt->fetchAll();

        $stmt2 = $pdo->prepare('SELECT * FROM inc_changes WHERE problem_id = ? ORDER BY created_at DESC');
        $stmt2->execute([$selectedId]);
        $linkedChanges = $stmt2->fetchAll();
    }
}

layoutHeader('Problemen (ITIL)', 'beheer');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">Problem management (ITIL)</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">Onderliggende oorzaken die meerdere incidenten kunnen veroorzaken, los bijgehouden van individuele incidenten.</p>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);"><?= e($message) ?></div>
<?php endif; ?>

<?php if (roleAllowed(['manager', 'beheerder'])): ?>
<div class="hz-card mb-6">
    <div class="hz-card__header"><strong style="color:var(--hz-text);">Nieuw probleem registreren</strong></div>
    <form method="post" class="hz-flex-wrap" style="gap:.75rem;align-items:flex-start;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_problem">
        <input type="text" name="title" required placeholder="Titel van het probleem" style="flex:1;min-width:200px;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
        <input type="text" name="description" placeholder="Korte omschrijving" style="flex:2;min-width:250px;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
        <button type="submit" class="hz-btn hz-btn--secondary"><?= hz_icon('plus') ?> Toevoegen</button>
    </form>
</div>
<?php endif; ?>

<div style="overflow-x:auto;margin-bottom:2rem;">
    <table class="hz-table">
        <thead><tr><th>Titel</th><th>Status</th><th>Gekoppelde incidenten</th><th>Gekoppelde changes</th><th>Aangemaakt</th><th></th></tr></thead>
        <tbody>
            <?php foreach ($problems as $p): ?>
                <tr>
                    <td><?= e($p['title']) ?></td>
                    <td><?= problemStatusBadge($p['status']) ?></td>
                    <td><?= (int) $p['incident_count'] ?></td>
                    <td><?= (int) $p['change_count'] ?></td>
                    <td style="white-space:nowrap;color:var(--hz-text-muted);"><?= date('d-m-Y', strtotime($p['created_at'])) ?></td>
                    <td><a href="<?= BASE ?>/problems.php?id=<?= (int) $p['id'] ?>" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Bekijken</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (count($problems) === 0): ?><tr><td colspan="6" style="text-align:center;color:var(--hz-text-muted);padding:1.5rem;">Nog geen problemen geregistreerd.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php if ($selectedProblem): ?>
<div class="hz-card mb-8">
    <div class="hz-card__header">
        <h2 class="text-lg font-bold" style="color:var(--hz-text);"><?= e($selectedProblem['title']) ?></h2>
        <a href="<?= BASE ?>/problems.php" class="hz-btn hz-btn--ghost">Sluiten</a>
    </div>
    <p style="color:var(--hz-text-muted);margin-bottom:1rem;"><?= e($selectedProblem['description'] ?? '') ?></p>

    <?php if (roleAllowed(['manager', 'beheerder'])): ?>
    <form method="post" class="mb-6" style="padding-bottom:1rem;border-bottom:1px solid var(--hz-border);">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_problem">
        <input type="hidden" name="problem_id" value="<?= (int) $selectedProblem['id'] ?>">
        <div class="hz-flex-wrap mb-3" style="gap:.75rem;">
            <select name="status" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
                <?php foreach (['open' => 'Open', 'onderzoek' => 'Onderzoek', 'opgelost' => 'Opgelost'] as $val => $label): ?>
                    <option value="<?= $val ?>" <?= $selectedProblem['status'] === $val ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <textarea name="root_cause" placeholder="Grondoorzaak (root cause)" rows="3" style="width:100%;padding:.6rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;margin-bottom:.75rem;"><?= e($selectedProblem['root_cause'] ?? '') ?></textarea>
        <button type="submit" class="hz-btn hz-btn--secondary">Bijwerken</button>
    </form>
    <?php else: ?>
        <?php if (!empty($selectedProblem['root_cause'])): ?>
            <div class="mb-6"><strong style="color:var(--hz-text);">Grondoorzaak:</strong> <span style="color:var(--hz-text-muted);"><?= e($selectedProblem['root_cause']) ?></span></div>
        <?php endif; ?>
    <?php endif; ?>

    <h3 class="font-bold mb-2" style="color:var(--hz-text);">Gekoppelde incidenten</h3>
    <div style="overflow-x:auto;margin-bottom:1.5rem;">
        <table class="hz-table">
            <thead><tr><th>Titel</th><th>Ernst</th><th>Status</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($linkedIncidents as $inc): ?>
                    <tr>
                        <td><?= e($inc['title']) ?></td>
                        <td><?= severityBadge($inc['severity']) ?></td>
                        <td><?= statusBadge($inc['status']) ?></td>
                        <td><a href="<?= BASE ?>/incident.php?id=<?= (int) $inc['id'] ?>" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Openen</a></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (count($linkedIncidents) === 0): ?><tr><td colspan="4" style="text-align:center;color:var(--hz-text-muted);padding:1rem;">Geen gekoppelde incidenten.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <h3 class="font-bold mb-2" style="color:var(--hz-text);">Gekoppelde changes</h3>
    <div style="overflow-x:auto;">
        <table class="hz-table">
            <thead><tr><th>Titel</th><th>Type</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($linkedChanges as $c): ?>
                    <tr>
                        <td><a href="<?= BASE ?>/changes.php?id=<?= (int) $c['id'] ?>" style="color:var(--hz-primary);"><?= e($c['title']) ?></a></td>
                        <td><?= e(ucfirst($c['change_type'])) ?></td>
                        <td><?= e(ucfirst($c['status'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (count($linkedChanges) === 0): ?><tr><td colspan="3" style="text-align:center;color:var(--hz-text-muted);padding:1rem;">Geen gekoppelde changes.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php layoutFooter(); ?>
