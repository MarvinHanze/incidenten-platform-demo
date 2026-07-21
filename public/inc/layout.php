<?php

declare(strict_types=1);

/**
 * Gedeelde pagina-layout (nav + dark mode + component-library includes).
 * Plain PHP include, geen framework/templating-engine.
 */
function layoutHeader(string $title, string $active = ''): void
{
    $role = function_exists('currentRole') ? currentRole() : 'helpdesk';
    $navItems = [
        'dashboard' => ['index.php', 'Dashboard'],
        'employees' => ['employees.php', 'Medewerkers'],
        'locations' => ['locations.php', 'Locaties'],
        'major'     => ['major-incidents.php', 'War Room'],
    ];
    $beheerItems = [
        'problems.php'  => 'Problemen (ITIL)',
        'changes.php'   => 'Changes (ITIL)',
        'runbooks.php'  => 'Runbooks',
        'sla.php'       => 'SLA / OLA',
        'routing.php'   => 'Routering & escalatie',
        'kb.php'        => 'Kennisbank',
    ];
    ?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - Incidenten Platform</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    colors: {
                        brand: { DEFAULT: '#ef4444', 50: '#fef2f2', 100: '#fee2e2', 200: '#fecaca', 300: '#fca5a5', 400: '#f87171', 500: '#ef4444', 600: '#dc2626', 700: '#b91c1c', 800: '#991b1b', 900: '#7f1d1d' }
                    }
                }
            }
        }
    </script>
    <link rel="stylesheet" href="<?= BASE ?>/assets/css/components.css">
    <script>
        // Dark mode vroeg toepassen om flits te voorkomen
        (function () {
            var saved = localStorage.getItem('hz-theme');
            if (saved === 'dark' || (!saved && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                document.documentElement.setAttribute('data-theme', 'dark');
                document.documentElement.classList.add('dark');
            }
        })();
    </script>
    <style>
        body { background: var(--hz-bg); color: var(--hz-text); }
        .hz-app-nav a.hz-is-active { color: var(--hz-primary); font-weight: 700; }
    </style>
</head>
<body class="min-h-screen">
    <nav class="hz-navbar hz-navbar--sticky">
        <div class="hz-flex-wrap" style="gap:1.5rem;">
            <a href="<?= BASE ?>/index.php" class="hz-navbar__logo" style="display:flex;align-items:center;gap:.5rem;">
                <svg class="w-6 h-6 text-brand-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true" style="width:22px;height:22px;color:#ef4444;">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                </svg>
                Incidenten Platform
            </a>
            <div class="hz-app-nav hz-flex-wrap" style="gap:1rem;font-size:.88rem;">
                <?php foreach ($navItems as $key => [$href, $label]): ?>
                    <a href="<?= BASE . '/' . $href ?>" class="<?= $active === $key ? 'hz-is-active' : '' ?>" style="text-decoration:none;color:var(--hz-text-muted);"><?= e($label) ?></a>
                <?php endforeach; ?>
                <div class="hz-dropdown">
                    <button data-hz-dropdown-trigger="beheerMenu" class="hz-btn hz-btn--ghost" style="padding:.2rem .5rem;font-size:.88rem;">
                        Beheer <span aria-hidden="true">&#9662;</span>
                    </button>
                    <div id="beheerMenu" class="hz-dropdown__menu">
                        <?php foreach ($beheerItems as $href => $label): ?>
                            <a href="<?= BASE . '/' . $href ?>"><?= e($label) ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <a href="<?= BASE ?>/status.php" target="_blank" rel="noopener" style="text-decoration:none;color:var(--hz-text-muted);">Statuspagina &#8599;</a>
            </div>
        </div>
        <div class="hz-navbar__actions">
            <form method="post" action="<?= BASE ?>/index.php" style="display:inline;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="set_role">
                <select name="acting_role" onchange="this.form.submit()" class="hz-icon-btn" style="width:auto;font-size:.8rem;padding:.3rem .5rem;" title="Rol wisselen (demonstreert Role-Based Dashboards)">
                    <option value="helpdesk" <?= $role === 'helpdesk' ? 'selected' : '' ?>>Rol: Helpdeskmedewerker</option>
                    <option value="manager" <?= $role === 'manager' ? 'selected' : '' ?>>Rol: Manager</option>
                    <option value="beheerder" <?= $role === 'beheerder' ? 'selected' : '' ?>>Rol: Beheerder</option>
                </select>
            </form>
            <button type="button" class="hz-icon-btn" id="darkModeToggle" title="Donkere modus" aria-label="Donkere modus schakelen">&#9789;</button>
            <span style="font-size:.8rem;color:var(--hz-text-muted);"><?= e(DEMO_ADMIN_EMAIL) ?></span>
            <a href="<?= BASE ?>/logout.php" class="hz-btn hz-btn--ghost" style="font-size:.8rem;">Uitloggen</a>
        </div>
    </nav>
    <main class="hz-container" style="padding-top:2rem;padding-bottom:3rem;">
    <?php
}

function layoutFooter(): void
{
    ?>
    </main>
    <div class="hz-toast-container" aria-live="polite"></div>
    <script src="<?= BASE ?>/assets/js/components.js"></script>
    <script>
        (function () {
            var btn = document.getElementById('darkModeToggle');
            if (!btn) return;
            btn.addEventListener('click', function () {
                var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
                if (isDark) {
                    document.documentElement.removeAttribute('data-theme');
                    document.documentElement.classList.remove('dark');
                    localStorage.setItem('hz-theme', 'light');
                } else {
                    document.documentElement.setAttribute('data-theme', 'dark');
                    document.documentElement.classList.add('dark');
                    localStorage.setItem('hz-theme', 'dark');
                }
            });
        })();
    </script>
</body>
</html>
<?php
}

/** Kleurenblind-vriendelijke badge: kleur + icoon, nooit kleur alleen. */
function severityBadge(string $severity): string
{
    $map = [
        'laag'      => ['hz-badge--green', '&#9679;', 'Laag'],
        'gemiddeld' => ['hz-badge--gray', '&#9670;', 'Gemiddeld'],
        'hoog'      => ['hz-badge--orange', '&#9650;', 'Hoog'],
        'kritiek'   => ['hz-badge--red', '&#9888;', 'Kritiek'],
    ];
    [$class, $icon, $label] = $map[$severity] ?? ['hz-badge--gray', '&#9679;', e($severity)];
    return '<span class="hz-badge ' . $class . '"><span aria-hidden="true">' . $icon . '</span>' . $label . '</span>';
}

function statusBadge(string $status): string
{
    $map = [
        'open'     => ['hz-badge--red', '&#9711;', 'Open'],
        'bezig'    => ['hz-badge--orange', '&#9199;', 'Bezig'],
        'opgelost' => ['hz-badge--green', '&#10003;', 'Opgelost'],
    ];
    [$class, $icon, $label] = $map[$status] ?? ['hz-badge--gray', '&#9679;', e($status)];
    return '<span class="hz-badge ' . $class . '"><span aria-hidden="true">' . $icon . '</span>' . $label . '</span>';
}

function priorityBadge(?string $priority): string
{
    if ($priority === null || $priority === '') {
        return '<span class="hz-badge hz-badge--gray">-</span>';
    }
    $map = [
        'P1' => 'hz-badge--red',
        'P2' => 'hz-badge--orange',
        'P3' => 'hz-badge--gray',
        'P4' => 'hz-badge--green',
    ];
    $class = $map[$priority] ?? 'hz-badge--gray';
    return '<span class="hz-badge ' . $class . '">' . e($priority) . '</span>';
}
