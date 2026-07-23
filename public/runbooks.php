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
        $message = 'Alleen manager/beheerder mag runbooks beheren (least privilege).';
        $messageType = 'error';
    } elseif (($_POST['action'] ?? '') === 'create_runbook') {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $category = trim($_POST['category'] ?? '');
        $stepsRaw = trim($_POST['steps'] ?? '');
        $steps = array_values(array_filter(array_map('trim', explode("\n", $stepsRaw)), fn($s) => $s !== ''));

        if ($title !== '' && count($steps) > 0) {
            $pdo->prepare('INSERT INTO inc_runbooks (title, description, category) VALUES (?, ?, ?)')
                ->execute([$title, $description, $category]);
            $runbookId = (int) $pdo->lastInsertId();
            $stepStmt = $pdo->prepare('INSERT INTO inc_runbook_steps (runbook_id, step_order, instruction) VALUES (?, ?, ?)');
            foreach ($steps as $i => $instruction) {
                $stepStmt->execute([$runbookId, $i + 1, $instruction]);
            }
            $message = 'Runbook aangemaakt met ' . count($steps) . ' stap(pen).';
            $messageType = 'success';
        } else {
            $message = 'Titel en minstens 1 stap zijn verplicht.';
            $messageType = 'error';
        }
    }
}

$runbooks = $pdo->query('SELECT * FROM inc_runbooks ORDER BY title')->fetchAll();
$stepsByRunbook = [];
foreach ($pdo->query('SELECT * FROM inc_runbook_steps ORDER BY runbook_id, step_order') as $step) {
    $stepsByRunbook[(int) $step['runbook_id']][] = $step;
}
$runCounts = [];
foreach ($pdo->query('SELECT runbook_id, COUNT(*) AS c, SUM(completed_at IS NOT NULL) AS done FROM inc_runbook_runs GROUP BY runbook_id') as $row) {
    $runCounts[(int) $row['runbook_id']] = $row;
}

layoutHeader('Runbooks', 'beheer');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">Runbooks / playbooks</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">Herbruikbare stappenplannen die vanuit een incident gestart kunnen worden (zie de knop "Runbook starten" op een incidentpagina). Hieronder de bibliotheek met alle runbooks en hun gebruiksgeschiedenis.</p>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);"><?= e($message) ?></div>
<?php endif; ?>

<?php if (roleAllowed(['manager', 'beheerder'])): ?>
<div class="hz-card mb-6">
    <div class="hz-card__header"><strong style="color:var(--hz-text);">Nieuw runbook toevoegen</strong></div>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_runbook">
        <div class="hz-flex-wrap mb-3" style="gap:.75rem;">
            <input type="text" name="title" required placeholder="Titel" style="flex:1;min-width:200px;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <input type="text" name="category" placeholder="Categorie" style="flex:1;min-width:150px;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
        </div>
        <input type="text" name="description" placeholder="Korte omschrijving" style="width:100%;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;margin-bottom:.75rem;">
        <textarea name="steps" required rows="4" placeholder="Eén stap per regel, bv.:&#10;Controleer monitoring&#10;Initieer failover&#10;Informeer stakeholders" style="width:100%;padding:.6rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;margin-bottom:.75rem;"></textarea>
        <button type="submit" class="hz-btn hz-btn--secondary"><?= hz_icon('plus') ?> Toevoegen</button>
    </form>
</div>
<?php endif; ?>

<div class="hz-grid hz-grid--2" style="gap:1rem;">
    <?php foreach ($runbooks as $rb): ?>
        <?php $rbId = (int) $rb['id']; $steps = $stepsByRunbook[$rbId] ?? []; $runInfo = $runCounts[$rbId] ?? null; ?>
        <div class="hz-card">
            <div class="hz-card__header">
                <div>
                    <strong style="color:var(--hz-text);"><?= e($rb['title']) ?></strong>
                    <div style="font-size:.75rem;color:var(--hz-text-muted);"><?= e($rb['category'] ?? '') ?></div>
                </div>
                <span class="hz-badge hz-badge--gray"><?= count($steps) ?> stappen</span>
            </div>
            <p style="color:var(--hz-text-muted);font-size:.85rem;margin-bottom:.75rem;"><?= e($rb['description'] ?? '') ?></p>
            <ol style="padding-left:1.2rem;font-size:.85rem;color:var(--hz-text);margin-bottom:.75rem;">
                <?php foreach ($steps as $step): ?>
                    <li style="margin-bottom:.25rem;"><?= e($step['instruction']) ?></li>
                <?php endforeach; ?>
            </ol>
            <div style="font-size:.78rem;color:var(--hz-text-muted);border-top:1px solid var(--hz-border);padding-top:.6rem;">
                <?php if ($runInfo): ?>
                    Gebruikt bij <?= (int) $runInfo['c'] ?> incident(en), <?= (int) $runInfo['done'] ?> volledig afgerond.
                <?php else: ?>
                    Nog niet gebruikt bij een incident.
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if (count($runbooks) === 0): ?>
        <p style="color:var(--hz-text-muted);">Nog geen runbooks aangemaakt.</p>
    <?php endif; ?>
</div>

<?php layoutFooter(); ?>
