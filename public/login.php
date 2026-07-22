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
                        brand: { DEFAULT: '#ef4444', 50: '#fef2f2', 100: '#fee2e2', 200: '#fecaca', 300: '#fca5a5', 400: '#f87171', 500: '#ef4444', 600: '#dc2626', 700: '#b91c1c', 800: '#991b1b', 900: '#7f1d1d' }
                    }
                }
            }
        }
    </script>
</head>
<body class="bg-gray-50 min-h-screen flex items-center justify-center p-4">
    <div class="w-full max-w-md">
        <div class="text-center mb-8">
            <svg class="inline-block w-12 h-12 text-brand-500" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/>
            </svg>
            <h1 class="text-2xl font-bold text-gray-900 mt-4">Incidenten Platform</h1>
            <p class="text-gray-500 mt-1"><?= $mfaPendingEmail !== null ? 'Voer je verificatiecode in' : 'Log in om het dashboard te bekijken' ?></p>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-8">
            <?php if ($error !== ''): ?>
                <div class="bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg mb-6 text-sm" role="alert">
                    <span class="font-medium">Fout:</span> <?= e($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($mfaPendingEmail !== null): ?>
                <form method="post" class="space-y-5">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="verify_mfa">
                    <p class="text-sm text-gray-600">Zero-trust MFA is actief voor dit account. Voer de 6-cijferige code uit je authenticator-app in (TOTP, RFC 6238).</p>
                    <div>
                        <label for="mfa_code" class="block text-sm font-medium text-gray-700 mb-1">Verificatiecode</label>
                        <input type="text" id="mfa_code" name="mfa_code" required autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6"
                               class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none transition text-center tracking-[0.5em] text-lg">
                    </div>
                    <button type="submit" class="w-full bg-brand-500 hover:bg-brand-600 text-white font-medium py-2.5 px-4 rounded-lg transition focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2">
                        Verifiëren
                    </button>
                </form>
                <p class="text-xs text-gray-400 text-center mt-6">
                    MFA staat standaard uit in deze demo. Schakel 'm in via Instellingen &rarr; Beveiliging (na inloggen) om deze stap live te zien.
                </p>
            <?php else: ?>
                <form method="post" class="space-y-5">
                    <?= csrfField() ?>
                    <div>
                        <label for="email" class="block text-sm font-medium text-gray-700 mb-1">E-mailadres</label>
                        <input type="email" id="email" name="email" required autocomplete="email" value="admin@demo.nl"
                               class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none transition">
                    </div>
                    <div>
                        <label for="password" class="block text-sm font-medium text-gray-700 mb-1">Wachtwoord</label>
                        <input type="password" id="password" name="password" required autocomplete="current-password" value="demo123"
                               class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none transition">
                    </div>
                    <button type="submit"
                            class="w-full bg-brand-500 hover:bg-brand-600 text-white font-medium py-2.5 px-4 rounded-lg transition focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2">
                        Inloggen
                    </button>
                </form>

                <p class="text-xs text-gray-400 text-center mt-6">
                    Demo: admin@demo.nl / demo123
                </p>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
