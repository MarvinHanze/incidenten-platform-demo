<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
secureSessionStart();
requireAuth();

$pdo = getDb();
checkAndResetDemo();
require_once __DIR__ . '/inc/layout.php';

$rules = triageRules();

$onCallByTeam = [];
foreach ($pdo->query("SELECT * FROM inc_employees WHERE active = 1 ORDER BY team, name") as $emp) {
    $onCallByTeam[$emp['team'] ?: 'Overig'][] = $emp;
}

$escalationDistribution = $pdo->query(
    "SELECT escalation_level, COUNT(*) AS c FROM inc_incidents WHERE status != 'opgelost' GROUP BY escalation_level"
)->fetchAll(PDO::FETCH_KEY_PAIR);

$severityMap = ['laag' => 'hz-badge--green', 'gemiddeld' => 'hz-badge--gray', 'hoog' => 'hz-badge--orange', 'kritiek' => 'hz-badge--red'];
$escalationLabels = [0 => 'Geen escalatie (1e lijn)', 1 => '2e lijn', 2 => '3e lijn'];

layoutHeader('Routering & escalatie', 'beheer');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">Routering & escalatie</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">Zo routeert het platform nieuwe incidenten automatisch, en wie momenteel on-call/beschikbaar is per team.</p>

<div class="hz-grid hz-grid--3 mb-8">
    <?php foreach ($escalationLabels as $level => $label): ?>
        <div class="hz-card hz-card--stat">
            <div class="hz-card__label"><?= e($label) ?></div>
            <div class="hz-card__value"><?= (int) ($escalationDistribution[$level] ?? 0) ?></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="hz-card mb-8">
    <div class="hz-card__header"><strong style="color:var(--hz-text);">Automatische triageregels</strong> <span class="hz-badge hz-badge--gray">regel-gebaseerd, geen externe AI</span></div>
    <p style="color:var(--hz-text-muted);font-size:.85rem;margin-bottom:1rem;">Bij het aanmaken van een incident wordt titel + omschrijving vergeleken met onderstaande trefwoorden. De eerste match bepaalt categorie, ernst, prioriteit en resolve-groep.</p>
    <div style="overflow-x:auto;">
        <table class="hz-table">
            <thead><tr><th>Trefwoorden</th><th>Categorie</th><th>Ernst</th><th>Prioriteit</th><th>Resolve-groep</th></tr></thead>
            <tbody>
                <?php foreach ($rules as $rule): ?>
                    <tr>
                        <td style="font-family:monospace;font-size:.82rem;"><?= e(implode(', ', $rule['keywords'])) ?></td>
                        <td><?= e($rule['category']) ?></td>
                        <td><span class="hz-badge <?= $severityMap[$rule['severity']] ?? 'hz-badge--gray' ?>"><?= e(ucfirst($rule['severity'])) ?></span></td>
                        <td><?= priorityBadge($rule['priority']) ?></td>
                        <td><?= e($rule['resolve_group']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr>
                    <td style="color:var(--hz-text-muted);font-style:italic;">(geen match)</td>
                    <td>Overig</td>
                    <td><span class="hz-badge hz-badge--gray">Gemiddeld</span></td>
                    <td><?= priorityBadge('P3') ?></td>
                    <td>Servicedesk 1e lijn</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="hz-card">
    <div class="hz-card__header"><strong style="color:var(--hz-text);">On-call / rooster per team</strong></div>
    <div class="hz-grid hz-grid--3" style="gap:1rem;">
        <?php foreach ($onCallByTeam as $team => $members): ?>
            <div>
                <h3 class="font-bold mb-2" style="color:var(--hz-text);font-size:.9rem;"><?= e($team) ?></h3>
                <?php foreach ($members as $m): ?>
                    <div class="hz-flex-wrap" style="justify-content:space-between;padding:.35rem 0;border-bottom:1px solid var(--hz-border);font-size:.85rem;">
                        <span style="color:var(--hz-text);"><?= e($m['name']) ?></span>
                        <?php if ($m['on_call']): ?>
                            <span class="hz-badge hz-badge--green">&#9679; On-call</span>
                        <?php else: ?>
                            <span class="hz-badge hz-badge--gray">Niet on-call</span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php layoutFooter(); ?>
