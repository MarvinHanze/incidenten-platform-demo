<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
secureSessionStart();
requireAuth();

$pdo = getDb();
checkAndResetDemo();
require_once __DIR__ . '/inc/layout.php';

$id = (int) ($_GET['id'] ?? 0);
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRF()) {
        $message = 'Ongeldige CSRF token.';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        $postId = (int) ($_POST['id'] ?? $id);

        if ($action === 'add_note') {
            $note = trim($_POST['note'] ?? '');
            if ($note !== '') {
                logTimeline($pdo, $postId, 'note', $note, DEMO_ADMIN_EMAIL);
                $message = 'Notitie toegevoegd aan de tijdlijn.';
                $messageType = 'success';
            }
        }

        if ($action === 'escalate') {
            $stmt = $pdo->prepare('SELECT escalation_level FROM inc_incidents WHERE id = ?');
            $stmt->execute([$postId]);
            $level = (int) $stmt->fetchColumn();
            if ($level < 2) {
                $level++;
                $pdo->prepare('UPDATE inc_incidents SET escalation_level = ? WHERE id = ?')->execute([$level, $postId]);
                $lineLabel = $level === 1 ? '2e lijn' : '3e lijn';
                logTimeline($pdo, $postId, 'escalated', "Handmatig geëscaleerd naar {$lineLabel}.", DEMO_ADMIN_EMAIL);
                $message = "Geëscaleerd naar {$lineLabel}.";
                $messageType = 'success';
            } else {
                $message = 'Incident is al op het hoogste escalatieniveau (3e lijn).';
                $messageType = 'error';
            }
        }

        if ($action === 'save_video_link') {
            $link = trim($_POST['video_link'] ?? '');
            $pdo->prepare('UPDATE inc_incidents SET video_link = ? WHERE id = ?')->execute([$link, $postId]);
            $message = 'Videobel-link opgeslagen.';
            $messageType = 'success';
        }

        if ($action === 'start_runbook') {
            $runbookId = (int) ($_POST['runbook_id'] ?? 0);
            if ($runbookId > 0) {
                $pdo->prepare('INSERT INTO inc_runbook_runs (runbook_id, incident_id) VALUES (?, ?)')->execute([$runbookId, $postId]);
                $runId = (int) $pdo->lastInsertId();
                $steps = $pdo->prepare('SELECT id FROM inc_runbook_steps WHERE runbook_id = ? ORDER BY step_order');
                $steps->execute([$runbookId]);
                $insertStep = $pdo->prepare('INSERT INTO inc_runbook_run_steps (run_id, step_id, done) VALUES (?, ?, 0)');
                foreach ($steps->fetchAll(PDO::FETCH_COLUMN) as $stepId) {
                    $insertStep->execute([$runId, $stepId]);
                }
                $rbTitle = $pdo->prepare('SELECT title FROM inc_runbooks WHERE id = ?');
                $rbTitle->execute([$runbookId]);
                logTimeline($pdo, $postId, 'runbook', 'Runbook gestart: ' . $rbTitle->fetchColumn(), DEMO_ADMIN_EMAIL);
                $message = 'Runbook gestart.';
                $messageType = 'success';
            }
        }

        if ($action === 'toggle_step') {
            $runStepId = (int) ($_POST['run_step_id'] ?? 0);
            $stmt = $pdo->prepare('SELECT done FROM inc_runbook_run_steps WHERE id = ?');
            $stmt->execute([$runStepId]);
            $done = (int) $stmt->fetchColumn();
            $newDone = $done ? 0 : 1;
            $pdo->prepare('UPDATE inc_runbook_run_steps SET done = ?, done_at = ? WHERE id = ?')
                ->execute([$newDone, $newDone ? date('Y-m-d H:i:s') : null, $runStepId]);

            // Als alle stappen van een run voltooid zijn, markeer de run als voltooid.
            $runRow = $pdo->prepare('SELECT run_id FROM inc_runbook_run_steps WHERE id = ?');
            $runRow->execute([$runStepId]);
            $runId = (int) $runRow->fetchColumn();
            $remaining = $pdo->prepare('SELECT COUNT(*) FROM inc_runbook_run_steps WHERE run_id = ? AND done = 0');
            $remaining->execute([$runId]);
            if ((int) $remaining->fetchColumn() === 0) {
                $pdo->prepare('UPDATE inc_runbook_runs SET completed_at = NOW() WHERE id = ? AND completed_at IS NULL')->execute([$runId]);
            }
        }

        if ($action === 'generate_postmortem') {
            $incStmt = $pdo->prepare('SELECT * FROM inc_incidents WHERE id = ?');
            $incStmt->execute([$postId]);
            $incRow = $incStmt->fetch();
            if ($incRow && $incRow['severity'] === 'kritiek' && $incRow['status'] === 'opgelost') {
                $tlStmt = $pdo->prepare('SELECT * FROM inc_timeline WHERE incident_id = ? ORDER BY created_at ASC');
                $tlStmt->execute([$postId]);
                $events = $tlStmt->fetchAll();

                $duration = '-';
                if ($incRow['resolved_at']) {
                    $secs = strtotime($incRow['resolved_at']) - strtotime($incRow['created_at']);
                    $duration = round($secs / 60) . ' minuten';
                }

                $lines = [];
                $lines[] = '# Postmortem: ' . $incRow['title'];
                $lines[] = '';
                $lines[] = 'Automatisch gegenereerd op ' . date('d-m-Y H:i');
                $lines[] = '';
                $lines[] = '## Samenvatting';
                $lines[] = '- Ernst: ' . $incRow['severity'] . ' (' . ($incRow['priority'] ?: '-') . ')';
                $lines[] = '- Categorie: ' . ($incRow['category'] ?: '-');
                $lines[] = '- Locatie: ' . ($incRow['location'] ?: '-');
                $lines[] = '- Toegewezen aan: ' . ($incRow['assignee'] ?: '-');
                $lines[] = '- Gemeld: ' . $incRow['created_at'];
                $lines[] = '- Opgelost: ' . ($incRow['resolved_at'] ?: '-');
                $lines[] = '- Doorlooptijd: ' . $duration;
                $lines[] = '';
                $lines[] = '## Chronologisch verloop (tijdlijn)';
                foreach ($events as $ev) {
                    $lines[] = '- [' . $ev['created_at'] . '] (' . $ev['event_type'] . ') ' . $ev['description'] . ' - ' . $ev['actor'];
                }
                $lines[] = '';
                $lines[] = '## Vervolgacties';
                $lines[] = '- Root cause vastleggen in een Probleem-record indien nog niet gekoppeld.';
                $lines[] = '- Beoordelen of een Change nodig is om herhaling te voorkomen.';

                $postmortem = implode("\n", $lines);
                $pdo->prepare('UPDATE inc_incidents SET postmortem = ? WHERE id = ?')->execute([$postmortem, $postId]);
                $message = 'Postmortem gegenereerd.';
                $messageType = 'success';
            } else {
                $message = 'Postmortem kan alleen automatisch gegenereerd worden voor opgeloste kritieke incidenten.';
                $messageType = 'error';
            }
        }
    }
}

$stmt = $pdo->prepare('SELECT * FROM inc_incidents WHERE id = ?');
$stmt->execute([$id]);
$incident = $stmt->fetch();

if ($incident === false) {
    header('Location: ' . BASE . '/index.php');
    exit;
}

$tlStmt = $pdo->prepare('SELECT * FROM inc_timeline WHERE incident_id = ? ORDER BY created_at DESC');
$tlStmt->execute([$id]);
$timeline = $tlStmt->fetchAll();

$problem = null;
if ($incident['problem_id']) {
    $pStmt = $pdo->prepare('SELECT * FROM inc_problems WHERE id = ?');
    $pStmt->execute([$incident['problem_id']]);
    $problem = $pStmt->fetch() ?: null;
}

$runbooks = $pdo->query('SELECT id, title FROM inc_runbooks ORDER BY title')->fetchAll();
$runsStmt = $pdo->prepare('SELECT * FROM inc_runbook_runs WHERE incident_id = ? ORDER BY started_at DESC');
$runsStmt->execute([$id]);
$runs = $runsStmt->fetchAll();
foreach ($runs as &$run) {
    $rbStmt = $pdo->prepare('SELECT title FROM inc_runbooks WHERE id = ?');
    $rbStmt->execute([$run['runbook_id']]);
    $run['runbook_title'] = $rbStmt->fetchColumn();
    $stepsStmt = $pdo->prepare('SELECT rrs.*, rs.instruction, rs.step_order FROM inc_runbook_run_steps rrs
        JOIN inc_runbook_steps rs ON rs.id = rrs.step_id WHERE rrs.run_id = ? ORDER BY rs.step_order');
    $stepsStmt->execute([$run['id']]);
    $run['steps'] = $stepsStmt->fetchAll();
}
unset($run);

layoutHeader('Incident #' . $id, '');
?>

<a href="<?= BASE ?>/index.php" style="color:var(--hz-text-muted);font-size:.85rem;text-decoration:none;">&larr; Terug naar dashboard</a>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);margin-top:1rem;" role="alert"><?= e($message) ?></div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:2fr 1fr;gap:1.5rem;margin-top:1rem;" class="incident-grid">
    <div>
        <div class="hz-card mb-6">
            <div class="hz-card__header" style="align-items:flex-start;">
                <div>
                    <h1 class="text-xl font-bold" style="color:var(--hz-text);"><?= $incident['is_major'] ? '&#128680; ' : '' ?><?= e($incident['title']) ?></h1>
                    <p style="color:var(--hz-text-muted);margin-top:.25rem;"><?= nl2br(e($incident['description'])) ?></p>
                </div>
            </div>
            <div class="hz-flex-wrap" style="margin-bottom:1rem;">
                <?= severityBadge($incident['severity']) ?>
                <?= statusBadge($incident['status']) ?>
                <?= priorityBadge($incident['priority']) ?>
                <span class="hz-badge hz-badge--gray"><?= e($incident['category'] ?: 'Overig') ?></span>
                <span class="hz-badge hz-badge--gray">Kanaal: <?= e($incident['channel']) ?></span>
                <?php if ($incident['escalation_level'] > 0): ?>
                    <span class="hz-badge hz-badge--orange">Escalatie: <?= (int) $incident['escalation_level'] === 1 ? '2e lijn' : '3e lijn' ?></span>
                <?php endif; ?>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;font-size:.88rem;color:var(--hz-text);">
                <div><strong>Medewerker:</strong> <?= e($incident['assignee'] ?: '-') ?></div>
                <div><strong>Locatie:</strong> <?= e($incident['location'] ?: '-') ?></div>
                <div><strong>Oplosgroep:</strong> <?= e($incident['resolve_group'] ?: '-') ?></div>
                <div><strong>Aangemaakt:</strong> <?= date('d-m-Y H:i', strtotime($incident['created_at'])) ?></div>
                <div><strong>SLA-doel (klant):</strong> <?php if ($incident['sla_target_at']): ?><span data-sla-countdown="<?= e($incident['sla_target_at']) ?>">-</span> (<?= date('d-m-Y H:i', strtotime($incident['sla_target_at'])) ?>)<?php else: ?>-<?php endif; ?></div>
                <div><strong>OLA-doel (intern):</strong> <?php if ($incident['ola_target_at']): ?><span data-sla-countdown="<?= e($incident['ola_target_at']) ?>">-</span> (<?= date('d-m-Y H:i', strtotime($incident['ola_target_at'])) ?>)<?php else: ?>-<?php endif; ?></div>
            </div>
            <?php if ($problem): ?>
                <div style="margin-top:1rem;padding:.75rem;border-radius:var(--hz-radius);background:var(--hz-bg);font-size:.85rem;">
                    Gekoppeld aan probleem: <a href="<?= BASE ?>/problems.php" style="color:var(--hz-primary);"><?= e($problem['title']) ?></a> (<?= e($problem['status']) ?>)
                </div>
            <?php endif; ?>
            <div class="hz-flex-wrap" style="margin-top:1rem;">
                <form method="post">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="escalate">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <button type="submit" class="hz-btn hz-btn--secondary" <?= $incident['escalation_level'] >= 2 ? 'disabled' : '' ?>>Escaleer nu</button>
                </form>
                <?php if ($incident['severity'] === 'kritiek' && $incident['status'] === 'opgelost'): ?>
                <form method="post">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="generate_postmortem">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <button type="submit" class="hz-btn hz-btn--outline">Genereer postmortem</button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($incident['is_major']): ?>
        <div class="hz-card mb-6">
            <div class="hz-card__header"><h2 class="text-lg font-bold" style="color:var(--hz-text);">War Room — videobel</h2></div>
            <form method="post" class="hz-flex-wrap">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_video_link">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="url" name="video_link" value="<?= e($incident['video_link'] ?? '') ?>" placeholder="https://meet.example.com/oorlogskamer-<?= $id ?>"
                       style="flex:1;min-width:220px;padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);">
                <button type="submit" class="hz-btn hz-btn--secondary">Opslaan</button>
                <?php if (!empty($incident['video_link'])): ?>
                    <a href="<?= e($incident['video_link']) ?>" target="_blank" rel="noopener" class="hz-btn hz-btn--primary">Deelnemen &#8599;</a>
                <?php endif; ?>
            </form>
            <p style="font-size:.75rem;color:var(--hz-text-muted);margin-top:.5rem;">Placeholder-veld: geen echte videobel-integratie in deze demo.</p>
        </div>
        <?php endif; ?>

        <div class="hz-card mb-6">
            <div class="hz-card__header"><h2 class="text-lg font-bold" style="color:var(--hz-text);">Runbooks / playbooks</h2></div>
            <form method="post" class="hz-flex-wrap" style="margin-bottom:1rem;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="start_runbook">
                <input type="hidden" name="id" value="<?= $id ?>">
                <select name="runbook_id" style="padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);">
                    <?php foreach ($runbooks as $rb): ?>
                        <option value="<?= (int) $rb['id'] ?>"><?= e($rb['title']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="hz-btn hz-btn--secondary">Runbook uitvoeren</button>
            </form>
            <?php if (count($runs) === 0): ?>
                <p style="color:var(--hz-text-muted);font-size:.85rem;">Nog geen runbook uitgevoerd voor dit incident.</p>
            <?php endif; ?>
            <?php foreach ($runs as $run): ?>
                <div style="border:1px solid var(--hz-border);border-radius:var(--hz-radius);padding:.75rem;margin-bottom:.75rem;">
                    <div class="hz-flex-wrap" style="justify-content:space-between;">
                        <strong><?= e($run['runbook_title']) ?></strong>
                        <?= $run['completed_at'] ? '<span class="hz-badge hz-badge--green">&#10003; Voltooid</span>' : '<span class="hz-badge hz-badge--orange">Bezig</span>' ?>
                    </div>
                    <ul style="list-style:none;margin-top:.5rem;padding:0;">
                        <?php foreach ($run['steps'] as $step): ?>
                            <li style="display:flex;align-items:center;gap:.5rem;padding:.25rem 0;font-size:.85rem;">
                                <form method="post" style="display:inline;">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_step">
                                    <input type="hidden" name="id" value="<?= $id ?>">
                                    <input type="hidden" name="run_step_id" value="<?= (int) $step['id'] ?>">
                                    <button type="submit" class="hz-icon-btn" style="width:22px;height:22px;" title="Markeer als voltooid/niet-voltooid">
                                        <?= $step['done'] ? '&#9745;' : '&#9744;' ?>
                                    </button>
                                </form>
                                <span style="<?= $step['done'] ? 'text-decoration:line-through;color:var(--hz-text-muted);' : '' ?>"><?= e($step['instruction']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($incident['postmortem'])): ?>
        <div class="hz-card mb-6">
            <div class="hz-card__header"><h2 class="text-lg font-bold" style="color:var(--hz-text);">Postmortem</h2></div>
            <pre style="white-space:pre-wrap;font-family:inherit;font-size:.85rem;color:var(--hz-text);"><?= e($incident['postmortem']) ?></pre>
        </div>
        <?php endif; ?>
    </div>

    <div>
        <div class="hz-card mb-6">
            <div class="hz-card__header"><h2 class="text-lg font-bold" style="color:var(--hz-text);">Audit-trail / tijdlijn</h2></div>
            <form method="post" class="hz-flex-wrap" style="margin-bottom:1rem;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add_note">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="text" name="note" placeholder="Notitie toevoegen..." required
                       style="flex:1;padding:.5rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
                <button type="submit" class="hz-btn hz-btn--secondary">Toevoegen</button>
            </form>
            <ul style="list-style:none;padding:0;margin:0;">
                <?php foreach ($timeline as $ev): ?>
                    <li style="border-left:2px solid var(--hz-border);padding:.4rem 0 .4rem .75rem;margin-bottom:.25rem;font-size:.85rem;">
                        <div style="color:var(--hz-text-muted);font-size:.75rem;"><?= date('d-m-Y H:i', strtotime($ev['created_at'])) ?> - <?= e($ev['actor']) ?> - <span class="hz-badge hz-badge--gray" style="font-size:.65rem;"><?= e($ev['event_type']) ?></span></div>
                        <div style="color:var(--hz-text);"><?= e($ev['description']) ?></div>
                    </li>
                <?php endforeach; ?>
                <?php if (count($timeline) === 0): ?><li style="color:var(--hz-text-muted);">Nog geen gebeurtenissen.</li><?php endif; ?>
            </ul>
        </div>
    </div>
</div>

<style>
@media (max-width: 900px) { .incident-grid { grid-template-columns: 1fr !important; } }
</style>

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
            el.textContent = (overdue ? '-' : '') + hrs + 'u ' + mins + 'm';
            el.style.color = overdue ? 'var(--hz-danger)' : (hrs < 1 ? 'var(--hz-warning)' : 'var(--hz-success)');
            el.style.fontWeight = '600';
        });
    }
    updateCountdowns();
    setInterval(updateCountdowns, 30000);
</script>

<?php layoutFooter(); ?>
