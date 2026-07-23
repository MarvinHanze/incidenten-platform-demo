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
        $message = 'Alleen manager/beheerder mag changes beheren (least privilege).';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'create_change') {
            $title = trim($_POST['title'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $changeType = $_POST['change_type'] ?? 'normaal';
            $risk = $_POST['risk'] ?? 'gemiddeld';
            $problemId = (int) ($_POST['problem_id'] ?? 0) ?: null;
            $scheduledAt = trim($_POST['scheduled_at'] ?? '');
            if (!in_array($changeType, ['standaard', 'normaal', 'noodwijziging'], true)) $changeType = 'normaal';
            if (!in_array($risk, ['laag', 'gemiddeld', 'hoog'], true)) $risk = 'gemiddeld';
            if ($title !== '') {
                $pdo->prepare('INSERT INTO inc_changes (title, description, change_type, status, risk, problem_id, scheduled_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$title, $description, $changeType, 'gepland', $risk, $problemId, $scheduledAt !== '' ? $scheduledAt : null]);
                $message = 'Change aangemaakt.';
                $messageType = 'success';
            }
        } elseif ($action === 'update_change') {
            $changeId = (int) ($_POST['change_id'] ?? 0);
            $status = $_POST['status'] ?? 'gepland';
            if (!in_array($status, ['gepland', 'doorgevoerd', 'mislukt', 'teruggedraaid'], true)) {
                $status = 'gepland';
            }
            if ($status === 'doorgevoerd') {
                $pdo->prepare('UPDATE inc_changes SET status = ?, implemented_at = COALESCE(implemented_at, NOW()) WHERE id = ?')->execute([$status, $changeId]);
            } else {
                $pdo->prepare('UPDATE inc_changes SET status = ? WHERE id = ?')->execute([$status, $changeId]);
            }
            $message = 'Change bijgewerkt.';
            $messageType = 'success';
        }
    }
}

$changes = $pdo->query('SELECT * FROM inc_changes ORDER BY FIELD(status,\'gepland\',\'doorgevoerd\',\'mislukt\',\'teruggedraaid\'), created_at DESC')->fetchAll();
$problems = $pdo->query('SELECT id, title FROM inc_problems ORDER BY title')->fetchAll();

$changeStatusMap = [
    'gepland'       => ['hz-badge--gray', '&#128197;', 'Gepland'],
    'doorgevoerd'   => ['hz-badge--green', '&#10003;', 'Doorgevoerd'],
    'mislukt'       => ['hz-badge--red', '&#10005;', 'Mislukt'],
    'teruggedraaid' => ['hz-badge--orange', '&#8630;', 'Teruggedraaid'],
];
function changeStatusBadge(string $status): string
{
    global $changeStatusMap;
    [$class, $icon, $label] = $changeStatusMap[$status] ?? ['hz-badge--gray', '&#9679;', e($status)];
    return '<span class="hz-badge ' . $class . '"><span aria-hidden="true">' . $icon . '</span> ' . $label . '</span>';
}
$riskMap = ['laag' => 'hz-badge--green', 'gemiddeld' => 'hz-badge--orange', 'hoog' => 'hz-badge--red'];

$problemTitles = [];
foreach ($problems as $p) { $problemTitles[(int) $p['id']] = $p['title']; }

$selectedId = (int) ($_GET['id'] ?? 0);
$selectedChange = null;
foreach ($changes as $c) {
    if ((int) $c['id'] === $selectedId) { $selectedChange = $c; break; }
}

layoutHeader('Changes (ITIL)', 'beheer');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">Change management (ITIL)</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">Geplande, doorgevoerde en teruggedraaide wijzigingen, optioneel gekoppeld aan een probleem.</p>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);"><?= e($message) ?></div>
<?php endif; ?>

<?php if (roleAllowed(['manager', 'beheerder'])): ?>
<div class="hz-card mb-6">
    <div class="hz-card__header"><strong style="color:var(--hz-text);">Nieuwe change aanvragen</strong></div>
    <form method="post" class="hz-flex-wrap" style="gap:.75rem;align-items:flex-start;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_change">
        <input type="text" name="title" required placeholder="Titel" style="flex:2;min-width:200px;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
        <input type="text" name="description" placeholder="Omschrijving" style="flex:2;min-width:200px;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
        <select name="change_type" style="padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <option value="standaard">Standaard</option>
            <option value="normaal" selected>Normaal</option>
            <option value="noodwijziging">Noodwijziging</option>
        </select>
        <select name="risk" style="padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <option value="laag">Laag risico</option>
            <option value="gemiddeld" selected>Gemiddeld risico</option>
            <option value="hoog">Hoog risico</option>
        </select>
        <select name="problem_id" style="padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <option value="0">Geen gekoppeld probleem</option>
            <?php foreach ($problems as $p): ?>
                <option value="<?= (int) $p['id'] ?>"><?= e($p['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="datetime-local" name="scheduled_at" style="padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
        <button type="submit" class="hz-btn hz-btn--secondary"><?= hz_icon('plus') ?> Aanvragen</button>
    </form>
</div>
<?php endif; ?>

<div style="overflow-x:auto;margin-bottom:2rem;">
    <table class="hz-table">
        <thead><tr><th>Titel</th><th>Type</th><th>Risico</th><th>Status</th><th>Gepland</th><th>Probleem</th><th></th></tr></thead>
        <tbody>
            <?php foreach ($changes as $c): ?>
                <tr>
                    <td><?= e($c['title']) ?></td>
                    <td><?= e(ucfirst($c['change_type'])) ?></td>
                    <td><span class="hz-badge <?= $riskMap[$c['risk']] ?? 'hz-badge--gray' ?>"><?= e(ucfirst($c['risk'])) ?></span></td>
                    <td><?= changeStatusBadge($c['status']) ?></td>
                    <td style="white-space:nowrap;color:var(--hz-text-muted);"><?= $c['scheduled_at'] ? date('d-m-Y H:i', strtotime($c['scheduled_at'])) : '-' ?></td>
                    <td><?= $c['problem_id'] && isset($problemTitles[(int) $c['problem_id']]) ? '<a href="' . BASE . '/problems.php?id=' . (int) $c['problem_id'] . '" style="color:var(--hz-primary);">' . e($problemTitles[(int) $c['problem_id']]) . '</a>' : '-' ?></td>
                    <td><a href="<?= BASE ?>/changes.php?id=<?= (int) $c['id'] ?>" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Bekijken</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (count($changes) === 0): ?><tr><td colspan="7" style="text-align:center;color:var(--hz-text-muted);padding:1.5rem;">Nog geen changes geregistreerd.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php if ($selectedChange): ?>
<div class="hz-card mb-8">
    <div class="hz-card__header">
        <h2 class="text-lg font-bold" style="color:var(--hz-text);"><?= e($selectedChange['title']) ?></h2>
        <a href="<?= BASE ?>/changes.php" class="hz-btn hz-btn--ghost">Sluiten</a>
    </div>
    <p style="color:var(--hz-text-muted);margin-bottom:1rem;"><?= e($selectedChange['description'] ?? '') ?></p>
    <div class="hz-flex-wrap mb-4" style="gap:1.5rem;font-size:.85rem;color:var(--hz-text-muted);">
        <span>Type: <strong style="color:var(--hz-text);"><?= e(ucfirst($selectedChange['change_type'])) ?></strong></span>
        <span>Risico: <span class="hz-badge <?= $riskMap[$selectedChange['risk']] ?? 'hz-badge--gray' ?>"><?= e(ucfirst($selectedChange['risk'])) ?></span></span>
        <span>Gepland: <strong style="color:var(--hz-text);"><?= $selectedChange['scheduled_at'] ? date('d-m-Y H:i', strtotime($selectedChange['scheduled_at'])) : '-' ?></strong></span>
        <span>Doorgevoerd: <strong style="color:var(--hz-text);"><?= $selectedChange['implemented_at'] ? date('d-m-Y H:i', strtotime($selectedChange['implemented_at'])) : '-' ?></strong></span>
    </div>
    <?php if (roleAllowed(['manager', 'beheerder'])): ?>
    <form method="post" class="hz-flex-wrap" style="gap:.75rem;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_change">
        <input type="hidden" name="change_id" value="<?= (int) $selectedChange['id'] ?>">
        <select name="status" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <?php foreach (['gepland' => 'Gepland', 'doorgevoerd' => 'Doorgevoerd', 'mislukt' => 'Mislukt', 'teruggedraaid' => 'Teruggedraaid'] as $val => $label): ?>
                <option value="<?= $val ?>" <?= $selectedChange['status'] === $val ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="hz-btn hz-btn--secondary">Status bijwerken</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php layoutFooter(); ?>
