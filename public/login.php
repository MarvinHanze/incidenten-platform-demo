<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
secureSessionStart();

$error = '';
$pdo = getDb();
checkAndResetDemo();

$ip = $_SERVER['REMOTE_ADDR'] ?? 'onbekend';
$mfaPendingEmail = $_SESSION['mfa_pending_user'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRF()) {
        $error = 'Ongeldige CSRF token.';
    } elseif (!checkLoginLockout($pdo, $ip)) {
        // Brute-force bescherming: max 5 mislukte pogingen per IP per 5 minuten.
        $error = 'Te veel mislukte inlogpogingen. Probeer het over enkele minuten opnieuw.';
    } elseif (($_POST['action'] ?? '') === 'verify_mfa' && $mfaPendingEmail !== null) {
        $code = trim($_POST['mfa_code'] ?? '');
        $mfaRow = getMfaSecret($pdo, $mfaPendingEmail);

        if ($mfaRow !== null && totpVerify($mfaRow['secret'], $code)) {
            clearFailedLogins($pdo, $ip);
            $_SESSION['user'] = $mfaPendingEmail;
            unset($_SESSION['mfa_pending_user']);
            session_regenerate_id(true);
            header('Location: ' . BASE . '/index.php');
            exit;
        }

        recordFailedLogin($pdo, $ip);
        $error = 'Ongeldige of verlopen verificatiecode.';
    } else {
        $email    = trim($_POST['email'] ?? '');
        $password = trim($_POST['password'] ?? '');

        if ($email === DEMO_ADMIN_EMAIL && password_verify($password, DEMO_PASSWORD_HASH)) {
            $mfaRow = getMfaSecret($pdo, $email);

            if ($mfaRow !== null && (int) $mfaRow['enabled'] === 1) {
                // Zero-trust: wachtwoord alleen is niet genoeg, tweede factor is verplicht.
                $_SESSION['mfa_pending_user'] = $email;
                $mfaPendingEmail = $email;
            } else {
                clearFailedLogins($pdo, $ip);
                $_SESSION['user'] = $email;
                session_regenerate_id(true);
                seedIncidents($pdo);
                header('Location: ' . BASE . '/index.php');
                exit;
            }
        } else {
            recordFailedLogin($pdo, $ip);
            $error = 'Ongeldige inloggegevens.';
        }
    }
}

if (isAuthenticated()) {
    header('Location: ' . BASE . '/index.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inloggen - Incidenten Platform</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        brand: { DEFAULT: '#ea580c', 50: '#fff7ed', 100: '#ffedd5', 200: '#fed7aa', 300: '#fdba74', 400: '#fb923c', 500: '#ea580c', 600: '#c2410c', 700: '#9a3412', 800: '#7c2d12', 900: '#431407' }
                    },
                    fontFamily: {
                        mono: ['"JetBrains Mono"', 'ui-monospace', 'SFMono-Regular', 'Menlo', 'monospace']
                    }
                }
            }
        }
    </script>
    <style>
        body.ops-body {
            background:
                repeating-linear-gradient(0deg, rgba(234,88,12,.035) 0px, rgba(234,88,12,.035) 1px, transparent 1px, transparent 3px),
                radial-gradient(circle at 50% 0%, rgba(234,88,12,.10) 0%, transparent 55%),
                #0a0b0d;
            position: relative;
        }
        .ops-grid-overlay {
            position: absolute; inset: 0;
            background-image:
                linear-gradient(rgba(234,88,12,.06) 1px, transparent 1px),
                linear-gradient(90deg, rgba(234,88,12,.06) 1px, transparent 1px);
            background-size: 42px 42px;
            pointer-events: none;
            mask-image: radial-gradient(circle at 50% 30%, black 0%, transparent 75%);
        }
        .ops-badge {
            display: inline-flex; align-items: center; gap: .4rem;
            font-family: ui-monospace, monospace; font-size: .68rem; letter-spacing: .08em;
            text-transform: uppercase; color: #fb923c; margin-bottom: .9rem;
            border: 1px solid rgba(234,88,12,.35); border-radius: 999px; padding: .25rem .7rem;
            background: rgba(234,88,12,.08);
        }
        .ops-badge::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: #fb923c; box-shadow: 0 0 8px 1px #ea580c; animation: ops-pulse 1.6s infinite; }
        @keyframes ops-pulse { 0%,100% { opacity: 1; } 50% { opacity: .35; } }
        .ops-panel { background: #111318; border: 1px solid #26292f; box-shadow: 0 0 0 1px rgba(234,88,12,.04), 0 20px 50px -20px rgba(0,0,0,.6); }
        .ops-label { font-family: ui-monospace, monospace; letter-spacing: .05em; text-transform: uppercase; font-size: .68rem; color: #8b8f98; }
        .ops-input {
            background: #0d0e11; border: 1px solid #2a2d33; color: #e5e7eb; font-family: ui-monospace, monospace;
        }
        .ops-input:focus { border-color: #ea580c; box-shadow: 0 0 0 3px rgba(234,88,12,.15); }
        .ops-input::placeholder { color: #4b4f58; }
    </style>
</head>
<body class="ops-body min-h-screen flex items-center justify-center p-4">
    <div class="ops-grid-overlay"></div>
    <div class="w-full max-w-md relative z-10">
        <div class="text-center mb-8">
            <span class="ops-badge">Live &middot; NOC Zero-Trust</span>
            <div>
                <svg class="inline-block w-12 h-12 text-brand-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                </svg>
            </div>
            <h1 class="text-2xl font-bold text-gray-100 mt-4 font-mono tracking-tight">Incidenten Platform</h1>
            <p class="text-gray-500 mt-1 font-mono text-sm">&gt; <?= $mfaPendingEmail !== null ? 'verificatiecode vereist' : 'log in om het dashboard te bekijken' ?></p>
        </div>

        <div class="ops-panel rounded-xl p-8">
            <?php if ($error !== ''): ?>
                <div class="bg-red-950/40 border border-red-800/60 text-red-300 px-4 py-3 rounded-lg mb-6 text-sm font-mono" role="alert">
                    <span class="font-medium text-red-200">[FOUT]</span> <?= e($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($mfaPendingEmail !== null): ?>
                <form method="post" class="space-y-5">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="verify_mfa">
                    <p class="text-sm text-gray-400">Zero-trust MFA is actief voor dit account. Voer de 6-cijferige code uit je authenticator-app in (TOTP, RFC 6238).</p>
                    <div>
                        <label for="mfa_code" class="ops-label block mb-1.5">Verificatiecode</label>
                        <input type="text" id="mfa_code" name="mfa_code" required autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6"
                               class="ops-input w-full px-4 py-2.5 rounded-lg outline-none transition text-center tracking-[0.5em] text-lg">
                    </div>
                    <button type="submit" class="w-full bg-brand-500 hover:bg-brand-600 text-black font-semibold font-mono uppercase tracking-wide text-sm py-2.5 px-4 rounded-lg transition focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2 focus:ring-offset-[#111318]">
                        Verifiëren
                    </button>
                </form>
                <p class="text-xs text-gray-600 text-center mt-6 font-mono">
                    MFA staat standaard uit in deze demo. Schakel 'm in via Instellingen &rarr; Beveiliging (na inloggen) om deze stap live te zien.
                </p>
            <?php else: ?>
                <form method="post" class="space-y-5">
                    <?= csrfField() ?>
                    <div>
                        <label for="email" class="ops-label block mb-1.5">E-mailadres</label>
                        <input type="email" id="email" name="email" required autocomplete="email" value="admin@demo.nl"
                               class="ops-input w-full px-4 py-2.5 rounded-lg outline-none transition">
                    </div>
                    <div>
                        <label for="password" class="ops-label block mb-1.5">Wachtwoord</label>
                        <input type="password" id="password" name="password" required autocomplete="current-password" value="demo123"
                               class="ops-input w-full px-4 py-2.5 rounded-lg outline-none transition">
                    </div>
                    <button type="submit"
                            class="w-full bg-brand-500 hover:bg-brand-600 text-black font-semibold font-mono uppercase tracking-wide text-sm py-2.5 px-4 rounded-lg transition focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2 focus:ring-offset-[#111318]">
                        Inloggen
                    </button>
                </form>

                <p class="text-xs text-gray-600 text-center mt-6 font-mono">
                    Demo: admin@demo.nl / demo123
                </p>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
