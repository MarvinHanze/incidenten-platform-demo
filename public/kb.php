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
        $message = 'Alleen manager/beheerder mag de kennisbank beheren (least privilege).';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'create_article') {
            $title = trim($_POST['title'] ?? '');
            $keywords = trim($_POST['keywords'] ?? '');
            $body = trim($_POST['body'] ?? '');
            $category = trim($_POST['category'] ?? '');
            if ($title !== '' && $body !== '') {
                $pdo->prepare('INSERT INTO inc_kb_articles (title, keywords, body, category) VALUES (?, ?, ?, ?)')
                    ->execute([$title, $keywords, $body, $category]);
                $message = 'Artikel toegevoegd.';
                $messageType = 'success';
            } else {
                $message = 'Titel en inhoud zijn verplicht.';
                $messageType = 'error';
            }
        } elseif ($action === 'delete_article') {
            $articleId = (int) ($_POST['article_id'] ?? 0);
            $pdo->prepare('DELETE FROM inc_kb_articles WHERE id = ?')->execute([$articleId]);
            $message = 'Artikel verwijderd.';
            $messageType = 'success';
        }
    }
}

$search = trim($_GET['q'] ?? '');
if ($search !== '') {
    $stmt = $pdo->prepare("SELECT * FROM inc_kb_articles WHERE title LIKE ? OR keywords LIKE ? OR body LIKE ? ORDER BY title");
    $like = '%' . $search . '%';
    $stmt->execute([$like, $like, $like]);
    $articles = $stmt->fetchAll();
} else {
    $articles = $pdo->query('SELECT * FROM inc_kb_articles ORDER BY category, title')->fetchAll();
}

layoutHeader('Kennisbank', 'beheer');
?>
<h1 class="text-xl font-bold mb-1" style="color:var(--hz-text);">Kennisbank</h1>
<p style="color:var(--hz-text-muted);margin-bottom:1.5rem;">Deze artikelen worden ook automatisch gesuggereerd tijdens het aanmaken van een incident (formulier-deflectie via <code>api/assist.php</code>), zodat de melder eerst zelf het probleem kan proberen op te lossen.</p>

<?php if ($message !== ''): ?>
    <div class="mb-6 px-4 py-3 <?= $messageType === 'success' ? 'hz-badge--green' : 'hz-badge--red' ?>" style="display:block;border-radius:var(--hz-radius);"><?= e($message) ?></div>
<?php endif; ?>

<form method="get" class="mb-6" style="max-width:400px;">
    <input type="text" name="q" value="<?= e($search) ?>" placeholder="Zoek op titel, trefwoord of inhoud..." style="width:100%;padding:.6rem .9rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.88rem;">
</form>

<?php if (roleAllowed(['manager', 'beheerder'])): ?>
<div class="hz-card mb-6">
    <div class="hz-card__header"><strong style="color:var(--hz-text);">Nieuw artikel toevoegen</strong></div>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_article">
        <div class="hz-flex-wrap mb-3" style="gap:.75rem;">
            <input type="text" name="title" required placeholder="Titel" style="flex:1;min-width:200px;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
            <input type="text" name="category" placeholder="Categorie" style="flex:1;min-width:150px;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;">
        </div>
        <input type="text" name="keywords" placeholder="Trefwoorden (komma-gescheiden, voor de auto-suggestie tijdens incident-invoer)" style="width:100%;padding:.55rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;margin-bottom:.75rem;">
        <textarea name="body" required rows="3" placeholder="Inhoud / oplossing" style="width:100%;padding:.6rem .75rem;border:1px solid var(--hz-border);border-radius:var(--hz-radius);background:var(--hz-surface);color:var(--hz-text);font-size:.85rem;margin-bottom:.75rem;"></textarea>
        <button type="submit" class="hz-btn hz-btn--secondary"><?= hz_icon('plus') ?> Toevoegen</button>
    </form>
</div>
<?php endif; ?>

<div class="hz-grid hz-grid--2" style="gap:1rem;">
    <?php foreach ($articles as $a): ?>
        <div class="hz-card">
            <div class="hz-card__header">
                <div>
                    <strong style="color:var(--hz-text);"><?= e($a['title']) ?></strong>
                    <div style="font-size:.75rem;color:var(--hz-text-muted);"><?= e($a['category'] ?? '') ?></div>
                </div>
                <?php if (roleAllowed(['manager', 'beheerder'])): ?>
                <form method="post" data-hz-confirm="Dit artikel verwijderen?">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_article">
                    <input type="hidden" name="article_id" value="<?= (int) $a['id'] ?>">
                    <button type="submit" class="hz-icon-btn" title="Verwijderen"><?= hz_icon('trash') ?></button>
                </form>
                <?php endif; ?>
            </div>
            <p style="color:var(--hz-text-muted);font-size:.85rem;margin-bottom:.5rem;"><?= e($a['body']) ?></p>
            <?php if (!empty($a['keywords'])): ?>
                <div class="hz-flex-wrap" style="gap:.35rem;">
                    <?php foreach (array_filter(array_map('trim', explode(',', $a['keywords']))) as $kw): ?>
                        <span class="hz-badge hz-badge--gray" style="font-size:.72rem;"><?= e($kw) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if (count($articles) === 0): ?>
        <p style="color:var(--hz-text-muted);"><?= $search !== '' ? 'Geen artikelen gevonden voor "' . e($search) . '".' : 'Nog geen artikelen.' ?></p>
    <?php endif; ?>
</div>

<?php layoutFooter(); ?>
