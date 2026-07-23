<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
secureSessionStart();

$pdo = getDb();
checkAndResetDemo();

/** Badge voor het statusupdate-enum (onderzoek/geidentificeerd/oplossing_bezig/opgelost) — losstaand
 *  van statusBadge() in inc/layout.php, dat een ander enum (open/bezig/opgelost) verwacht. */
function updateStatusBadge(string $status): string
{
    $map = [
        'onderzoek'       => ['hz-badge--red', '&#9888;', 'Onderzoek'],
        'geidentificeerd' => ['hz-badge--orange', '&#9679;', 'Oorzaak geïdentificeerd'],
        'oplossing_bezig' => ['hz-badge--orange', '&#9199;', 'Oplossing wordt doorgevoerd'],
        'opgelost'        => ['hz-badge--green', '&#10003;', 'Opgelost'],
    ];
    [$class, $icon, $label] = $map[$status] ?? ['hz-badge--gray', '&#9679;', e($status)];
    return '<span class="hz-badge ' . $class . '"><span aria-hidden="true">' . $icon . '</span> ' . $label . '</span>';
}

function locationStatusBadge(string $status): string
{
    $map = [
        'operationeel' => ['hz-badge--green', '&#10003;', 'Operationeel'],
        'verstoord'    => ['hz-badge--orange', '&#9888;', 'Verstoord'],
        'uitval'       => ['hz-badge--red', '&#10005;', 'Uitval'],
    ];
    [$class, $icon, $label] = $map[$status] ?? ['hz-badge--gray', '&#9679;', e($status)];
    return '<span class="hz-badge ' . $class . '"><span aria-hidden="true">' . $icon . '</span> ' . $label . '</span>';
}

$activeUpdates = $pdo->query(
    "SELECT * FROM inc_status_updates WHERE audience = 'publiek' AND status != 'opgelost' ORDER BY created_at DESC"
)->fetchAll();

$resolvedUpdates = $pdo->query(
    "SELECT * FROM inc_status_updates WHERE audience = 'publiek' AND status = 'opgelost' ORDER BY created_at DESC LIMIT 10"
)->fetchAll();

$locations = $pdo->query('SELECT name, status FROM inc_locations ORDER BY FIELD(status,\'uitval\',\'verstoord\',\'operationeel\'), name')->fetchAll();

$overallStatus = 'operationeel';
if (count($activeUpdates) > 0) {
    $overallStatus = 'verstoord';
}
foreach ($locations as $loc) {
    if ($loc['status'] === 'uitval') {
        $overallStatus = 'uitval';
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Statuspagina - Incidenten Platform</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="<?= BASE ?>/assets/css/components.css">
    <style>body { background: var(--hz-bg); color: var(--hz-text); }</style>
</head>
<body class="min-h-screen">
    <nav class="hz-navbar">
        <a href="<?= BASE ?>/status.php" class="hz-navbar__logo" style="display:flex;align-items:center;gap:.5rem;">
            <svg style="width:22px;height:22px;color:#ef4444;" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/>
            </svg>
            Incidenten Platform — Statuspagina
        </a>
        <div class="hz-navbar__actions">
            <a href="<?= BASE ?>/login.php" class="hz-btn hz-btn--ghost" style="font-size:.85rem;">Beheerder inloggen</a>
        </div>
    </nav>
    <main class="hz-container" style="padding-top:2rem;padding-bottom:3rem;">

        <?php if ($overallStatus === 'operationeel'): ?>
            <div class="hz-card mb-8" style="text-align:center;background:var(--hz-surface);">
                <div style="font-size:2rem;line-height:1;">&#9989;</div>
                <h1 class="text-xl font-bold" style="color:var(--hz-text);margin-top:.5rem;">Alle systemen operationeel</h1>
                <p style="color:var(--hz-text-muted);">Er zijn momenteel geen bekende verstoringen.</p>
            </div>
        <?php elseif ($overallStatus === 'verstoord'): ?>
            <div class="hz-card mb-8" style="text-align:center;border-color:#f97316;">
                <div style="font-size:2rem;line-height:1;">&#9888;</div>
                <h1 class="text-xl font-bold" style="color:var(--hz-text);margin-top:.5rem;">Verstoorde dienstverlening</h1>
                <p style="color:var(--hz-text-muted);">We zijn op de hoogte van één of meer verstoringen. Zie hieronder voor details.</p>
            </div>
        <?php else: ?>
            <div class="hz-card mb-8" style="text-align:center;border-color:#ef4444;">
                <div style="font-size:2rem;line-height:1;">&#10060;</div>
                <h1 class="text-xl font-bold" style="color:var(--hz-text);margin-top:.5rem;">Uitval van dienstverlening</h1>
                <p style="color:var(--hz-text-muted);">Eén of meer locaties/diensten ondervinden momenteel uitval.</p>
            </div>
        <?php endif; ?>

        <h2 class="text-lg font-bold mb-3" style="color:var(--hz-text);">Actieve meldingen</h2>
        <?php if (count($activeUpdates) === 0): ?>
            <p style="color:var(--hz-text-muted);margin-bottom:2rem;">Geen actieve meldingen.</p>
        <?php else: ?>
            <div class="hz-grid mb-8" style="grid-template-columns:1fr;gap:.75rem;">
                <?php foreach ($activeUpdates as $u): ?>
                    <div class="hz-card">
                        <div class="hz-flex-wrap" style="justify-content:space-between;margin-bottom:.4rem;">
                            <strong style="color:var(--hz-text);"><?= e($u['title']) ?></strong>
                            <?= updateStatusBadge($u['status']) ?>
                        </div>
                        <p style="color:var(--hz-text-muted);font-size:.9rem;margin-bottom:.4rem;"><?= nl2br(e($u['message'] ?? '')) ?></p>
                        <p style="color:var(--hz-text-muted);font-size:.75rem;">Laatst bijgewerkt: <?= date('d-m-Y H:i', strtotime($u['created_at'])) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h2 class="text-lg font-bold mb-3" style="color:var(--hz-text);">Status per locatie</h2>
        <div style="overflow-x:auto;margin-bottom:2rem;">
            <table class="hz-table">
                <thead><tr><th>Locatie</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($locations as $loc): ?>
                        <tr>
                            <td><?= e($loc['name']) ?></td>
                            <td><?= locationStatusBadge($loc['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if (count($resolvedUpdates) > 0): ?>
            <h2 class="text-lg font-bold mb-3" style="color:var(--hz-text);">Eerdere meldingen (opgelost)</h2>
            <div class="hz-grid" style="grid-template-columns:1fr;gap:.5rem;">
                <?php foreach ($resolvedUpdates as $u): ?>
                    <div class="hz-card" style="opacity:.75;">
                        <div class="hz-flex-wrap" style="justify-content:space-between;margin-bottom:.3rem;">
                            <strong style="color:var(--hz-text);"><?= e($u['title']) ?></strong>
                            <?= updateStatusBadge($u['status']) ?>
                        </div>
                        <p style="color:var(--hz-text-muted);font-size:.85rem;"><?= nl2br(e($u['message'] ?? '')) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    </main>
</body>
</html>
