<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
secureSessionStart();
requireAuth();

$pdo = getDb();
checkAndResetDemo();
require_once __DIR__ . '/inc/layout.php';

$activeMajor = $pdo->query(
    "SELECT * FROM inc_incidents WHERE is_major = 1 AND status != 'opgelost' ORDER BY FIELD(status,'open','bezig'), created_at ASC"
)->fetchAll();

$resolvedMajor = $pdo->query(
    "SELECT * FROM inc_incidents WHERE is_major = 1 AND status = 'opgelost' ORDER BY resolved_at DESC LIMIT 10"
)->fetchAll();

$problemTitles = [];
foreach ($pdo->query('SELECT id, title FROM inc_problems') as $p) {
    $problemTitles[(int) $p['id']] = $p['title'];
}

layoutHeader('War Room', 'major');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">War Room — actieve major incidents</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">Geaggregeerd overzicht van alle incidenten die als "major" zijn gemarkeerd, voor gezamenlijke opvolging tijdens een crisis.</p>

<div class="hz-grid hz-grid--3 mb-8">
    <div class="hz-card hz-card--stat">
        <div class="hz-card__label">Actieve major incidents</div>
        <div class="hz-card__value"><?= count($activeMajor) ?></div>
    </div>
    <div class="hz-card hz-card--stat">
        <div class="hz-card__label">Waarvan geëscaleerd</div>
        <div class="hz-card__value"><?= count(array_filter($activeMajor, fn($i) => (int) $i['escalation_level'] > 0)) ?></div>
    </div>
    <div class="hz-card hz-card--stat">
        <div class="hz-card__label">Opgelost (recent)</div>
        <div class="hz-card__value"><?= count($resolvedMajor) ?></div>
    </div>
</div>

<?php if (count($activeMajor) === 0): ?>
    <div class="hz-card mb-8" style="text-align:center;">
        <p style="color:var(--hz-text-muted);">Er zijn momenteel geen actieve major incidents. Goed nieuws!</p>
    </div>
<?php else: ?>
    <div class="mb-8" style="display:flex;flex-direction:column;gap:1rem;">
        <?php foreach ($activeMajor as $inc): ?>
            <div class="hz-card" style="border-left:4px solid var(--hz-danger);">
                <div class="hz-flex-wrap" style="justify-content:space-between;margin-bottom:.5rem;">
                    <div class="hz-flex-wrap" style="gap:.5rem;align-items:center;">
                        <span aria-hidden="true">&#128680;</span>
                        <strong style="color:var(--hz-text);font-size:1.05rem;"><?= e($inc['title']) ?></strong>
                        <?= severityBadge($inc['severity']) ?>
                        <?= statusBadge($inc['status']) ?>
                        <?= priorityBadge($inc['priority']) ?>
                        <?php if ((int) $inc['escalation_level'] > 0): ?>
                            <span class="hz-badge hz-badge--orange">Escalatie: <?= (int) $inc['escalation_level'] === 1 ? '2e lijn' : '3e lijn' ?></span>
                        <?php endif; ?>
                    </div>
                    <a href="<?= BASE ?>/incident.php?id=<?= (int) $inc['id'] ?>" class="hz-btn hz-btn--secondary" style="font-size:.85rem;">Open incident &rarr;</a>
                </div>
                <p style="color:var(--hz-text-muted);font-size:.88rem;margin-bottom:.5rem;"><?= e(mb_strimwidth($inc['description'] ?? '', 0, 180, '…')) ?></p>
                <div class="hz-flex-wrap" style="gap:1.25rem;font-size:.82rem;color:var(--hz-text-muted);">
                    <span>Toegewezen: <strong style="color:var(--hz-text);"><?= e($inc['assignee'] ?? '-') ?></strong></span>
                    <span>Locatie: <strong style="color:var(--hz-text);"><?= e($inc['location'] ?? '-') ?></strong></span>
                    <span>Resolve-groep: <strong style="color:var(--hz-text);"><?= e($inc['resolve_group'] ?? '-') ?></strong></span>
                    <?php if ($inc['sla_target_at'] && $inc['status'] !== 'opgelost'): ?>
                        <span>SLA: <span data-sla-countdown="<?= e($inc['sla_target_at']) ?>">-</span></span>
                    <?php endif; ?>
                    <?php if ($inc['problem_id'] && isset($problemTitles[(int) $inc['problem_id']])): ?>
                        <span>Gekoppeld probleem: <a href="<?= BASE ?>/problems.php?id=<?= (int) $inc['problem_id'] ?>" style="color:var(--hz-primary);"><?= e($problemTitles[(int) $inc['problem_id']]) ?></a></span>
                    <?php endif; ?>
                    <?php if (!empty($inc['video_link'])): ?>
                        <span><a href="<?= e($inc['video_link']) ?>" target="_blank" rel="noopener" style="color:var(--hz-primary);">Join video-bridge &#8599;</a></span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if (count($resolvedMajor) > 0): ?>
    <h2 class="text-lg font-bold mb-3" style="color:var(--hz-text);">Recent opgeloste major incidents</h2>
    <div style="overflow-x:auto;">
        <table class="hz-table">
            <thead><tr><th>Titel</th><th>Ernst</th><th>Locatie</th><th>Opgelost op</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($resolvedMajor as $inc): ?>
                    <tr>
                        <td><?= e($inc['title']) ?></td>
                        <td><?= severityBadge($inc['severity']) ?></td>
                        <td><?= e($inc['location'] ?? '') ?></td>
                        <td style="white-space:nowrap;color:var(--hz-text-muted);"><?= $inc['resolved_at'] ? date('d-m-Y H:i', strtotime($inc['resolved_at'])) : '-' ?></td>
                        <td><a href="<?= BASE ?>/incident.php?id=<?= (int) $inc['id'] ?>" class="hz-btn hz-btn--ghost" style="font-size:.78rem;">Openen</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<script>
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
