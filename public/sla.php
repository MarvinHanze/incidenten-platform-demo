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
        $message = 'Alleen manager/beheerder mag SLA/OLA-beleid wijzigen (least privilege).';
        $messageType = 'error';
    } elseif (($_POST['action'] ?? '') === 'update_policy') {
        $policyId = (int) ($_POST['policy_id'] ?? 0);
        $targetMinutes = (int) ($_POST['target_minutes'] ?? 0);
        if ($targetMinutes > 0) {
            $pdo->prepare('UPDATE inc_sla_policies SET target_minutes = ? WHERE id = ?')->execute([$targetMinutes, $policyId]);
            $message = 'Beleid bijgewerkt.';
            $messageType = 'success';
        }
    }
}

$policies = $pdo->query("SELECT * FROM inc_sla_policies ORDER BY type, FIELD(severity,'kritiek','hoog','gemiddeld','laag')")->fetchAll();

$slaTotal = (int) $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'opgelost' AND sla_target_at IS NOT NULL")->fetchColumn();
$slaMet   = (int) $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'opgelost' AND sla_target_at IS NOT NULL AND resolved_at <= sla_target_at")->fetchColumn();
$slaPct   = $slaTotal > 0 ? round(($slaMet / $slaTotal) * 100) : 100;

$breachedActive = $pdo->query(
    "SELECT * FROM inc_incidents WHERE status != 'opgelost' AND sla_target_at IS NOT NULL AND sla_target_at < NOW() ORDER BY sla_target_at ASC"
)->fetchAll();

$severityMap = [
    'laag' => 'hz-badge--green', 'gemiddeld' => 'hz-badge--gray', 'hoog' => 'hz-badge--orange', 'kritiek' => 'hz-badge--red',
];

layoutHeader('SLA / OLA', 'beheer');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">SLA- en OLA-beleid</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">SLA = afspraak met de klant/organisatie. OLA = interne reactietijd-afspraak tussen teams. Beide gekoppeld aan ernstniveau.</p>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);"><?= e($message) ?></div>
<?php endif; ?>

<div class="hz-grid hz-grid--3 mb-8">
    <div class="hz-card hz-card--stat">
        <div class="hz-card__label">SLA-naleving (opgelost)</div>
        <div class="hz-card__value"><?= $slaPct ?>%</div>
    </div>
    <div class="hz-card hz-card--stat">
        <div class="hz-card__label">Opgelost binnen/buiten SLA</div>
        <div class="hz-card__value"><?= $slaMet ?> / <?= $slaTotal ?></div>
    </div>
    <div class="hz-card hz-card--stat">
        <div class="hz-card__label">Actieve SLA-overschrijdingen</div>
        <div class="hz-card__value" style="<?= count($breachedActive) > 0 ? 'color:var(--hz-danger);' : '' ?>"><?= count($breachedActive) ?></div>
    </div>
</div>

<?php if (count($breachedActive) > 0): ?>
<div class="hz-card mb-8" style="border-left:4px solid var(--hz-danger);">
    <div class="hz-card__header"><strong style="color:var(--hz-text);">Actieve incidenten met SLA-overschrijding</strong></div>
    <div style="overflow-x:auto;">
        <table class="hz-table">
            <thead><tr><th>Titel</th><th>Ernst</th><th>SLA-target</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($breachedActive as $inc): ?>
                    <tr>
                        <td><?= e($inc['title']) ?></td>
                        <td><?= severityBadge($inc['severity']) ?></td>
                        <td style="color:var(--hz-danger);"><?= date('d-m-Y H:i', strtotime($inc['sla_target_at'])) ?></td>
                        <td><a href="<?= BASE ?>/incident.php?id=<?= (int) $inc['id'] ?>" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Openen</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<div class="hz-grid hz-grid--2" style="gap:1.5rem;">
    <?php foreach (['SLA' => 'SLA-beleid (klantafspraken)', 'OLA' => 'OLA-beleid (interne afspraken)'] as $type => $heading): ?>
    <div>
        <h2 class="text-lg font-bold mb-3" style="color:var(--hz-text);"><?= $heading ?></h2>
        <div style="display:flex;flex-direction:column;gap:.6rem;">
            <?php foreach ($policies as $p): if ($p['type'] !== $type) continue; ?>
                <div class="hz-card">
                    <div class="hz-flex-wrap" style="justify-content:space-between;margin-bottom:.4rem;">
                        <span class="hz-badge <?= $severityMap[$p['severity']] ?? 'hz-badge--gray' ?>"><?= e(ucfirst($p['severity'])) ?></span>
                        <?php if (roleAllowed(['manager', 'beheerder'])): ?>
                        <form method="post" class="hz-flex-wrap" style="gap:.4rem;align-items:center;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update_policy">
                            <input type="hidden" name="policy_id" value="<?= (int) $p['id'] ?>">
                            <input type="number" name="target_minutes" value="<?= (int) $p['target_minutes'] ?>" min="1" style="width:80px;padding:.3rem .5rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.8rem;"> min
                            <button type="submit" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Opslaan</button>
                        </form>
                        <?php else: ?>
                            <strong style="color:var(--hz-text);"><?= (int) $p['target_minutes'] ?> min</strong>
                        <?php endif; ?>
                    </div>
                    <p style="color:var(--hz-text-muted);font-size:.82rem;"><?= e($p['description'] ?? '') ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php layoutFooter(); ?>
