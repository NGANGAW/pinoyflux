<?php
require __DIR__ . '/auth.php';
auth_start();
if (current_user()) { header('Location: index.php'); exit; }
header('Cache-Control: no-store');

$mode     = (($_POST['action'] ?? $_GET['tab'] ?? '') === 'signup') ? 'signup' : 'login';
$error    = '';
$notice   = isset($_GET['signedout']) ? 'You have been signed out.' : '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $username = trim((string)($_POST['username'] ?? ''));
  $password = (string)($_POST['password'] ?? '');

  if (!csrf_ok($_POST['csrf'] ?? '')) {
    $error = 'This page expired. Please try again.';
  } elseif ($mode === 'signup') {
    $confirm = (string)($_POST['confirm'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_.-]{3,30}$/', $username)) {
      $error = 'Username must be 3-30 characters: letters, numbers, dot, dash or underscore.';
    } elseif (strlen($password) < 8) {
      $error = 'Password must be at least 8 characters.';
    } elseif (strlen($password) > 72) {
      $error = 'Password can be at most 72 characters.';
    } elseif ($password !== $confirm) {
      $error = 'The two passwords do not match.';
    } elseif ($SIGNUP_CODE !== '' && !hash_equals($SIGNUP_CODE, (string)($_POST['code'] ?? ''))) {
      $error = 'Wrong signup code.';
    } else {
      $db   = db();
      $hash = password_hash($password, PASSWORD_DEFAULT);
      $s    = $db->prepare("INSERT INTO users (username, password_hash) VALUES (?, ?)");
      $s->bind_param('ss', $username, $hash);
      if ($s->execute()) {
        login_user($s->insert_id, $username);
        header('Location: index.php');
        exit;
      }
      $error = ($s->errno === 1062) ? 'That username is already taken.' : 'Could not create the account.';
    }
  } else {
    $db = db();
    $s  = $db->prepare("SELECT id, username, password_hash FROM users WHERE username = ?");
    $s->bind_param('s', $username);
    $s->execute();
    $u = $s->get_result()->fetch_assoc();
    if ($u && password_verify($password, $u['password_hash'])) {
      $db->query("UPDATE users SET last_login=NOW() WHERE id=" . (int)$u['id']);
      login_user($u['id'], $u['username']);
      header('Location: index.php');
      exit;
    }
    usleep(400000);                                       // slows down password guessing
    $error = 'Wrong username or password.';
  }
}
?>
<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= $mode === 'signup' ? 'Sign up' : 'Sign in' ?> | Pinoyflux</title>
    <link rel="icon" href="data:," />
    <link rel="stylesheet" href="style.css" />
  </head>
  <body class="auth-body">
    <aside class="auth-editorial" aria-label="Pinoyflux overview">
      <div class="auth-editorial-brand">
        <svg
          class="brand-mark"
          width="30"
          height="30"
          viewBox="0 0 28 28"
          fill="none"
          aria-hidden="true"
        >
          <rect x="1.5" y="1.5" width="25" height="25" rx="7" fill="rgba(255,255,255,0.05)" stroke="rgba(255,255,255,0.16)" stroke-width="1.35" />
          <path d="M6.5 19H12V9H21.5" stroke="#f4f4f6" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" />
          <circle cx="6.5" cy="19" r="2.1" fill="#f4f4f6" />
          <circle cx="21.5" cy="9" r="2.1" fill="#34d399" />
          <circle cx="17" cy="19" r="1.9" stroke="#8b8b97" stroke-width="1.35" />
        </svg>
        <div>
          <div class="auth-wordmark">Pinoy<span>flux</span></div>
        </div>
      </div>

      <div class="auth-editorial-copy">
        <div class="auth-kicker">
          <span class="auth-kicker-dot" aria-hidden="true"></span>
          WORKSTATION TELEMETRY CONSOLE
        </div>
        <h2>Precision air quality control for the soldering bench.</h2>
        <p>
          Real-time particulate, gas, temperature and humidity monitoring, automatic fume extraction,
          remote maintenance tests, and offline-safe logging on an SD card.
        </p>

        <div class="auth-specs">
          <div class="auth-spec-item">
            <span>Sensors</span>
            <strong>PMS7003 · SGP30 · DHT22</strong>
          </div>
          <div class="auth-spec-item">
            <span>Modes</span>
            <strong>AUTO · MAINT · SLEEP</strong>
          </div>
          <div class="auth-spec-item">
            <span>Persistence</span>
            <strong>MySQL + SD backup</strong>
          </div>
        </div>
      </div>

      <div class="auth-editorial-foot">Pinoyflux · Environmental Monitoring &amp; Control</div>
    </aside>

    <main class="auth-shell">
      <div class="auth-card">
        <header class="auth-brand-mobile">
          <svg
            class="brand-mark"
            width="28"
            height="28"
            viewBox="0 0 28 28"
            fill="none"
            aria-hidden="true"
          >
            <rect x="1.5" y="1.5" width="25" height="25" rx="7" fill="rgba(255,255,255,0.05)" stroke="rgba(255,255,255,0.16)" stroke-width="1.35" />
            <path d="M6.5 19H12V9H21.5" stroke="#f4f4f6" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" />
            <circle cx="6.5" cy="19" r="2.1" fill="#f4f4f6" />
            <circle cx="21.5" cy="9" r="2.1" fill="#34d399" />
            <circle cx="17" cy="19" r="1.9" stroke="#8b8b97" stroke-width="1.35" />
          </svg>
          <div>
            <div class="auth-wordmark">Pinoy<span>flux</span></div>
            <div class="auth-system-label">Environmental Monitoring &amp; Control</div>
          </div>
        </header>

        <div class="auth-header">
          <h1 id="auth-heading"><?= $mode === 'signup' ? 'Create account' : 'Sign in' ?></h1>
          <p id="auth-subtitle" class="auth-subtitle">
            <?= $mode === 'signup' ? 'Create an account to use the console.' : 'Enter your credentials to access the console.' ?>
          </p>
        </div>

        <div class="auth-tabs">
          <a href="login.php?tab=login"  class="<?= $mode === 'login'  ? 'active' : '' ?>">Sign in</a>
          <a href="login.php?tab=signup" class="<?= $mode === 'signup' ? 'active' : '' ?>">Sign up</a>
        </div>

        <?php if ($notice): ?><div class="auth-notice" role="status"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="auth-error" role="alert"><?= h($error) ?></div><?php endif; ?>

        <form id="login-form" class="auth-form" method="post" action="login.php">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>" />
          <input type="hidden" name="action" value="<?= $mode ?>" />

          <div class="field-group">
            <label for="login-username">Username</label>
            <div class="input-icon-wrap">
              <span class="input-leading-icon" aria-hidden="true"><i data-lucide="user" class="icon-sm"></i></span>
              <input id="login-username" name="username" type="text" value="<?= h($username) ?>" placeholder="Username…"
                     autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="30" required autofocus />
            </div>
          </div>

          <div class="field-group">
            <div class="field-label-row">
              <label for="login-password">Password</label>
              <button type="button" id="toggle-password" class="password-toggle" aria-pressed="false" aria-label="Show password">
                <span id="toggle-password-text">Show</span>
              </button>
            </div>
            <?php if ($mode === 'signup'): ?><span class="field-hint">Minimum 8 characters.</span><?php endif; ?>
            <div class="input-icon-wrap">
              <span class="input-leading-icon" aria-hidden="true"><i data-lucide="lock" class="icon-sm"></i></span>
              <input id="login-password" name="password" type="password" placeholder="Password…" required
                     autocomplete="<?= $mode === 'signup' ? 'new-password' : 'current-password' ?>" />
            </div>
          </div>

          <?php if ($mode === 'signup'): ?>
          <div class="field-group">
            <label for="login-confirm">Confirm password</label>
            <div class="input-icon-wrap">
              <span class="input-leading-icon" aria-hidden="true"><i data-lucide="lock" class="icon-sm"></i></span>
              <input id="login-confirm" name="confirm" type="password" placeholder="Repeat password…" autocomplete="new-password" required />
            </div>
          </div>
          <?php if ($SIGNUP_CODE !== ''): ?>
          <div class="field-group">
            <label for="login-code">Signup code</label>
            <div class="input-icon-wrap">
              <span class="input-leading-icon" aria-hidden="true"><i data-lucide="key-round" class="icon-sm"></i></span>
              <input id="login-code" name="code" type="password" autocomplete="off" required />
            </div>
          </div>
          <?php endif; ?>
          <?php endif; ?>

          <button type="submit" id="login-submit" class="btn-primary auth-submit">
            <?= $mode === 'signup' ? 'Create Account' : 'Sign In' ?>
          </button>
        </form>

        <noscript>
          <p class="auth-error">JavaScript is required to authenticate with Pinoyflux.</p>
        </noscript>
      </div>
    </main>

    <script src="lucide_min.js"></script>
    <script src="motion.js"></script>
    <script src="motion-ui.js"></script>
    <script>
      (function () {
        if (typeof PinoyMotion !== 'undefined') { PinoyMotion.init(); PinoyMotion.animateLoginEntrance(); }
        var btn = document.getElementById('toggle-password');
        var pw = document.getElementById('login-password');
        if (btn && pw) btn.addEventListener('click', function () {
          var show = pw.type === 'password';
          pw.type = show ? 'text' : 'password';
          btn.setAttribute('aria-pressed', show ? 'true' : 'false');
          btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
          document.getElementById('toggle-password-text').textContent = show ? 'Hide' : 'Show';
        });
      })();
    </script>
  </body>
</html>
