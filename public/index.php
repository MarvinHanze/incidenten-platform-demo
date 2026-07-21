<?php

declare(strict_types=1);

session_start();
require_once __DIR__ . '/config.php';
requireAuth();

$pdo = getDb();
checkAndResetDemo();

$message = '';
$messageType = '';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRF()) {
        $message = 'Ongeldige CSRF token.';
        $messageType = 'error';
    } else {
    $action = $_POST['action'] ?? '';

    if ($action === 'add' || $action === 'edit') {
        $id          = (int) ($_POST['id'] ?? 0);
        $title       = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $severity    = $_POST['severity'] ?? 'gemiddeld';
        $status      = $_POST['status'] ?? 'open';
        $assignee    = trim($_POST['assignee'] ?? '');
        $location    = trim($_POST['location'] ?? '');

        $allowedSeverities = ['laag', 'gemiddeld', 'hoog', 'kritiek'];
        $allowedStatuses = ['open', 'bezig', 'opgelost'];
        if (!in_array($severity, $allowedSeverities, true)) $severity = 'gemiddeld';
        if (!in_array($status, $allowedStatuses, true)) $status = 'open';

        if ($title === '') {
            $message = 'Titel is verplicht.';
            $messageType = 'error';
        } else {
            if ($action === 'add') {
                $stmt = $pdo->prepare("INSERT INTO inc_incidents (title, description, severity, status, assignee, location) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$title, $description, $severity, $status, $assignee, $location]);
                $message = 'Incident aangemaakt.';
            } else {
                if ($status === 'opgelost') {
                    $stmt = $pdo->prepare("UPDATE inc_incidents SET title = ?, description = ?, severity = ?, status = ?, assignee = ?, location = ?, resolved_at = COALESCE(resolved_at, NOW()) WHERE id = ?");
                } else {
                    $stmt = $pdo->prepare("UPDATE inc_incidents SET title = ?, description = ?, severity = ?, status = ?, assignee = ?, location = ?, resolved_at = NULL WHERE id = ?");
                }
                $stmt->execute([$title, $description, $severity, $status, $assignee, $location, $id]);
                $message = 'Incident bijgewerkt.';
            }
            $messageType = 'success';
        }
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM inc_incidents WHERE id = ?");
        $stmt->execute([$id]);
        $message = 'Incident verwijderd.';
        $messageType = 'success';
    }
    }
}

// Fetch data
$search  = trim($_GET['search'] ?? '');
$sevFilter = $_GET['severity'] ?? '';
$statFilter = $_GET['status'] ?? '';

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(title LIKE ? OR description LIKE ? OR assignee LIKE ? OR location LIKE ?)';
    $params = array_merge($params, ["%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%"]);
}
if ($sevFilter !== '') {
    $where[] = 'severity = ?';
    $params[] = $sevFilter;
}
if ($statFilter !== '') {
    $where[] = 'status = ?';
    $params[] = $statFilter;
}

$whereClause = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

$stmt = $pdo->prepare("SELECT * FROM inc_incidents {$whereClause} ORDER BY FIELD(severity, 'kritiek','hoog','gemiddeld','laag'), created_at DESC");
$stmt->execute($params);
$incidents = $stmt->fetchAll();

// Stats
$stats = [];
$stats['open']    = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'open'")->fetchColumn();
$stats['bezig']   = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'bezig'")->fetchColumn();
$stats['kritiek'] = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE severity = 'kritiek' AND status != 'opgelost'")->fetchColumn();
$stats['opgelost_maand'] = $pdo->query("SELECT COUNT(*) FROM inc_incidents WHERE status = 'opgelost' AND resolved_at >= DATE_SUB(NOW(), INTERVAL 1 MONTH)")->fetchColumn();

$severityColors = ['laag' => 'green', 'gemiddeld' => 'yellow', 'hoog' => 'orange', 'kritiek' => 'red'];
$statusColors   = ['open' => 'red', 'bezig' => 'blue', 'opgelost' => 'green'];
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Incidenten Platform</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        brand: { DEFAULT: '#ef4444', 50: '#fef2f2', 100: '#fee2e2', 200: '#fecaca', 300: '#fca5a5', 400: '#f87171', 500: '#ef4444', 600: '#dc2626', 700: '#b91c1c', 800: '#991b1b', 900: '#7f1d1d' }
                    }
                }
            }
        }
    </script>
</head>
<body class="bg-gray-50 min-h-screen">
    <!-- Nav -->
    <nav class="bg-white border-b border-gray-200 shadow-sm">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-16">
                <div class="flex items-center gap-3">
                    <svg class="w-8 h-8 text-brand-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                    </svg>
                    <span class="text-xl font-bold text-gray-900">Incidenten Platform</span>
                </div>
                <div class="flex items-center gap-4">
                    <span class="text-sm text-gray-500">admin@demo.nl</span>
                    <a href="<?= BASE ?>/logout.php" class="text-sm text-gray-500 hover:text-brand-500 transition">Uitloggen</a>
                </div>
            </div>
        </div>
    </nav>

    <main class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
        <!-- Flash message -->
        <?php if ($message !== ''): ?>
            <div class="mb-6 px-4 py-3 rounded-lg text-sm font-medium <?= $messageType === 'success' ? 'bg-green-50 text-green-700 border border-green-200' : 'bg-red-50 text-red-700 border border-red-200' ?>" role="alert">
                <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <!-- Stats -->
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-500">Open incidenten</p>
                        <p class="text-3xl font-bold text-gray-900 mt-1"><?= (int) $stats['open'] ?></p>
                    </div>
                    <div class="w-12 h-12 bg-red-50 rounded-lg flex items-center justify-center">
                        <svg class="w-6 h-6 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                    </div>
                </div>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-500">In behandeling</p>
                        <p class="text-3xl font-bold text-gray-900 mt-1"><?= (int) $stats['bezig'] ?></p>
                    </div>
                    <div class="w-12 h-12 bg-blue-50 rounded-lg flex items-center justify-center">
                        <svg class="w-6 h-6 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                        </svg>
                    </div>
                </div>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-500">Kritiek</p>
                        <p class="text-3xl font-bold text-gray-900 mt-1"><?= (int) $stats['kritiek'] ?></p>
                    </div>
                    <div class="w-12 h-12 bg-orange-50 rounded-lg flex items-center justify-center">
                        <svg class="w-6 h-6 text-orange-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                        </svg>
                    </div>
                </div>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-500">Opgelost (deze maand)</p>
                        <p class="text-3xl font-bold text-gray-900 mt-1"><?= (int) $stats['opgelost_maand'] ?></p>
                    </div>
                    <div class="w-12 h-12 bg-green-50 rounded-lg flex items-center justify-center">
                        <svg class="w-6 h-6 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filters + Add button -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 mb-6">
            <div class="flex flex-col sm:flex-row gap-3 items-start sm:items-center justify-between">
                <form method="get" class="flex flex-col sm:flex-row gap-3 w-full sm:w-auto">
                    <div class="relative">
                        <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                        </svg>
                        <input type="text" name="search" placeholder="Zoeken..." value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
                               class="pl-9 pr-4 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none w-full sm:w-64">
                    </div>
                    <select name="severity" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none">
                        <option value="">Alle ernstniveaus</option>
                        <option value="laag" <?= $sevFilter === 'laag' ? 'selected' : '' ?>>Laag</option>
                        <option value="gemiddeld" <?= $sevFilter === 'gemiddeld' ? 'selected' : '' ?>>Gemiddeld</option>
                        <option value="hoog" <?= $sevFilter === 'hoog' ? 'selected' : '' ?>>Hoog</option>
                        <option value="kritiek" <?= $sevFilter === 'kritiek' ? 'selected' : '' ?>>Kritiek</option>
                    </select>
                    <select name="status" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none">
                        <option value="">Alle statussen</option>
                        <option value="open" <?= $statFilter === 'open' ? 'selected' : '' ?>>Open</option>
                        <option value="bezig" <?= $statFilter === 'bezig' ? 'selected' : '' ?>>Bezig</option>
                        <option value="opgelost" <?= $statFilter === 'opgelost' ? 'selected' : '' ?>>Opgelost</option>
                    </select>
                    <button type="submit" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-sm font-medium transition">Filter</button>
                    <?php if ($search !== '' || $sevFilter !== '' || $statFilter !== ''): ?>
                        <a href="<?= BASE ?>/index.php" class="px-4 py-2 text-sm text-gray-500 hover:text-gray-700 transition">Reset</a>
                    <?php endif; ?>
                </form>
                <button onclick="openModal('add')" class="px-4 py-2 bg-brand-500 hover:bg-brand-600 text-white rounded-lg text-sm font-medium transition flex items-center gap-2 whitespace-nowrap">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                    </svg>
                    Nieuw incident
                </button>
            </div>
        </div>

        <!-- Table -->
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="bg-gray-50 border-b border-gray-200">
                            <th class="text-left px-4 py-3 font-semibold text-gray-600">Titel</th>
                            <th class="text-left px-4 py-3 font-semibold text-gray-600">Ernst</th>
                            <th class="text-left px-4 py-3 font-semibold text-gray-600">Status</th>
                            <th class="text-left px-4 py-3 font-semibold text-gray-600">Toegewezen aan</th>
                            <th class="text-left px-4 py-3 font-semibold text-gray-600">Locatie</th>
                            <th class="text-left px-4 py-3 font-semibold text-gray-600">Aangemaakt</th>
                            <th class="text-right px-4 py-3 font-semibold text-gray-600">Acties</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php if (count($incidents) === 0): ?>
                            <tr>
                                <td colspan="7" class="px-4 py-8 text-center text-gray-400">Geen incidenten gevonden.</td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($incidents as $inc): ?>
                            <tr class="hover:bg-gray-50 transition">
                                <td class="px-4 py-3 font-medium text-gray-900 max-w-xs">
                                    <div class="truncate" title="<?= htmlspecialchars($inc['title'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($inc['title'], ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td class="px-4 py-3">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-<?= $severityColors[$inc['severity']] ?>-100 text-<?= $severityColors[$inc['severity']] ?>-800">
                                        <?= htmlspecialchars($inc['severity'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td class="px-4 py-3">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-<?= $statusColors[$inc['status']] ?>-100 text-<?= $statusColors[$inc['status']] ?>-800">
                                        <?= htmlspecialchars($inc['status'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-gray-600"><?= htmlspecialchars($inc['assignee'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="px-4 py-3 text-gray-600"><?= htmlspecialchars($inc['location'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="px-4 py-3 text-gray-500 whitespace-nowrap"><?= date('d-m-Y H:i', strtotime($inc['created_at'])) ?></td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <button onclick='openModal("edit", <?= json_encode($inc, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' class="text-blue-600 hover:text-blue-800 transition mr-3" title="Bewerken">
                                        <svg class="w-4 h-4 inline" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                                        </svg>
                                    </button>
                                    <button onclick='openDeleteModal(<?= (int) $inc['id'] ?>, <?= json_encode($inc['title'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' class="text-red-600 hover:text-red-800 transition" title="Verwijderen">
                                        <svg class="w-4 h-4 inline" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                        </svg>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <!-- Add/Edit Modal -->
    <div id="incidentModal" class="fixed inset-0 z-50 hidden" role="dialog" aria-modal="true" aria-labelledby="modal-title">
        <div class="absolute inset-0 bg-black/40" onclick="closeModal()"></div>
        <div class="relative min-h-screen flex items-center justify-center p-4">
            <div class="bg-white rounded-xl shadow-xl w-full max-w-lg p-6">
                <div class="flex items-center justify-between mb-4">
                    <h2 id="modal-title" class="text-lg font-bold text-gray-900">Incident</h2>
                    <button onclick="closeModal()" class="text-gray-400 hover:text-gray-600 transition">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>
                <form method="post" class="space-y-4">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" id="formAction" value="add">
                    <input type="hidden" name="id" id="formId" value="0">
                    <div>
                        <label for="title" class="block text-sm font-medium text-gray-700 mb-1">Titel</label>
                        <input type="text" id="title" name="title" required maxlength="255"
                               class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none text-sm">
                    </div>
                    <div>
                        <label for="description" class="block text-sm font-medium text-gray-700 mb-1">Beschrijving</label>
                        <textarea id="description" name="description" rows="3"
                                  class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none text-sm"></textarea>
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label for="severity" class="block text-sm font-medium text-gray-700 mb-1">Ernst</label>
                            <select id="severity" name="severity"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none text-sm">
                                <option value="laag">Laag</option>
                                <option value="gemiddeld">Gemiddeld</option>
                                <option value="hoog">Hoog</option>
                                <option value="kritiek">Kritiek</option>
                            </select>
                        </div>
                        <div>
                            <label for="status" class="block text-sm font-medium text-gray-700 mb-1">Status</label>
                            <select id="status" name="status"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none text-sm">
                                <option value="open">Open</option>
                                <option value="bezig">Bezig</option>
                                <option value="opgelost">Opgelost</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label for="assignee" class="block text-sm font-medium text-gray-700 mb-1">Toegewezen aan</label>
                        <input type="text" id="assignee" name="assignee" maxlength="100"
                               class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none text-sm">
                    </div>
                    <div>
                        <label for="location" class="block text-sm font-medium text-gray-700 mb-1">Locatie</label>
                        <input type="text" id="location" name="location" maxlength="100"
                               class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none text-sm">
                    </div>
                    <div class="flex justify-end gap-3 pt-2">
                        <button type="button" onclick="closeModal()" class="px-4 py-2 text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 rounded-lg transition">Annuleren</button>
                        <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-brand-500 hover:bg-brand-600 rounded-lg transition">Opslaan</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Delete Modal -->
    <div id="deleteModal" class="fixed inset-0 z-50 hidden" role="dialog" aria-modal="true" aria-labelledby="delete-modal-title">
        <div class="absolute inset-0 bg-black/40" onclick="closeDeleteModal()"></div>
        <div class="relative min-h-screen flex items-center justify-center p-4">
            <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6">
                <div class="flex items-center justify-between mb-4">
                    <h2 id="delete-modal-title" class="text-lg font-bold text-gray-900">Incident verwijderen</h2>
                    <button onclick="closeDeleteModal()" class="text-gray-400 hover:text-gray-600 transition">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>
                <p class="text-gray-600 text-sm mb-6">Weet je zeker dat je "<span id="deleteTitle" class="font-semibold"></span>" wilt verwijderen?</p>
                <form method="post" class="flex justify-end gap-3">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" id="deleteId" value="0">
                    <button type="button" onclick="closeDeleteModal()" class="px-4 py-2 text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 rounded-lg transition">Annuleren</button>
                    <button type="submit" class="px-4 py-2 text-sm font-medium text-white bg-red-600 hover:bg-red-700 rounded-lg transition">Verwijderen</button>
                </form>
            </div>
        </div>
    </div>

    <script>
        function openModal(action, data) {
            document.getElementById('formAction').value = action;
            document.getElementById('formId').value = data ? data.id : 0;
            document.getElementById('title').value = data ? data.title : '';
            document.getElementById('description').value = data ? data.description : '';
            document.getElementById('severity').value = data ? data.severity : 'gemiddeld';
            document.getElementById('status').value = data ? data.status : 'open';
            document.getElementById('assignee').value = data ? data.assignee : '';
            document.getElementById('location').value = data ? data.location : '';
            document.getElementById('modal-title').textContent = action === 'add' ? 'Nieuw incident' : 'Incident bewerken';
            document.getElementById('incidentModal').classList.remove('hidden');
        }

        function closeModal() {
            document.getElementById('incidentModal').classList.add('hidden');
        }

        function openDeleteModal(id, title) {
            document.getElementById('deleteId').value = id;
            document.getElementById('deleteTitle').textContent = title;
            document.getElementById('deleteModal').classList.remove('hidden');
        }

        function closeDeleteModal() {
            document.getElementById('deleteModal').classList.add('hidden');
        }

        // Close modals on Escape
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeModal();
                closeDeleteModal();
            }
        });
    </script>
</body>
</html>
