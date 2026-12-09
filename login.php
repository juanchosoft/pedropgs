<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
  session_start();
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Permissions-Policy: publickey-credentials-get=(), publickey-credentials-create=()');

$mensaje = '';
$nickname = '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$pgsAjaxLogin = $isPost && ($_SERVER['HTTP_X_PGS_LOGIN'] ?? '') === '1';

function pgsLoginJson(bool $ok, string $message = '', string $redirect = ''): void
{
  header('Content-Type: application/json; charset=utf-8');
  header('X-Content-Type-Options: nosniff');
  echo json_encode(['success' => $ok, 'message' => $message, 'redirect' => $redirect], JSON_UNESCAPED_SLASHES);
  exit;
}

function pgsOpenDashboard(bool $ajaxLogin): void
{
  unset($_SESSION['pgs_passkey_offer']);
  session_write_close();

  if ($ajaxLogin) {
    pgsLoginJson(true, '', 'main.php');
  }

  header('Location: main.php', true, 303);
  exit;
}

include './admin/classes/SessionData.php';
include './admin/classes/DbConection.php';
include './admin/classes/Util.php';
include './admin/classes/Usuario.php';
require_once __DIR__ . '/admin/classes/PgsRememberSession.php';

PgsRememberSession::resume(!$isPost);

if (isset($_SESSION['session_user'])) {
  pgsOpenDashboard($pgsAjaxLogin);
}

if ($isPost && ($_POST['op'] ?? '') === 'pms_usrlogin') {
  $nickname = is_string($_POST['nickname'] ?? null) ? $_POST['nickname'] : '';
  $password = is_string($_POST['hashpass'] ?? null) ? $_POST['hashpass'] : '';
  $csrf = $_POST['login_csrf'] ?? null;

  if (!is_string($csrf) || empty($_SESSION['login_csrf']) || !hash_equals($_SESSION['login_csrf'], $csrf)) {
    http_response_code(403);
    $mensaje = 'Your session expired. Refresh the page and try again.';
  } elseif ($nickname === '' || $password === '') {
    $mensaje = 'Username and password are required.';
  } else {
    $res = Usuario::login(['nickname' => $nickname, 'hashpass' => md5($password)]);
    $output = $res['output'];

    if ($output['valid']) {
      session_regenerate_id(true);
      PgsRememberSession::forget();
      PgsRememberSession::setUser($output);
      if (($_POST['remember_session'] ?? '') === '1') {
        PgsRememberSession::remember($output['response'][0]);
      }

      pgsOpenDashboard($pgsAjaxLogin);
    }

    $mensaje = (string) ($output['response']['content'] ?? 'Incorrect username or password.');
  }

  if ($pgsAjaxLogin) {
    pgsLoginJson(false, $mensaje);
  }
}

if (empty($_SESSION['login_csrf'])) {
  $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>PGS CENTRUM ADMINISTRATIVE TOOL</title>
  <link rel="apple-touch-icon" sizes="76x76" href="assets/img/apple-icon.png">
  <link rel="icon" type="image/png" href="assets/img/favicon.png">

  <style>
    :root{
      --brand-1:#20427F;
      --brand-2:#2e58a8;
      --brand-3:#132b52;
      --soft-bg:#0b1220;
      --card: rgba(255,255,255,.08);
      --card2: rgba(255,255,255,.12);
      --stroke: rgba(255,255,255,.16);
      --stroke2: rgba(255,255,255,.24);
      --text: rgba(255,255,255,.92);
      --muted: rgba(255,255,255,.65);
      --danger:#ff5a7a;
      --success:#37d67a;
      --shadow: 0 18px 60px rgba(0,0,0,.45);
      --radius: 18px;
    }

    *, *::before, *::after { box-sizing: border-box; }

    body{
      margin: 0;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
      line-height: 1.5;
      background: radial-gradient(1200px 600px at 15% 10%, rgba(46,88,168,.45), transparent 60%),
                  radial-gradient(900px 500px at 85% 20%, rgba(32,66,127,.45), transparent 55%),
                  radial-gradient(900px 700px at 60% 95%, rgba(19,43,82,.55), transparent 60%),
                  linear-gradient(180deg, #070b14 0%, #0b1220 45%, #070b14 100%);
      color: var(--text);
      min-height: 100vh;
    }

    button, input { font: inherit; }
    button { cursor: pointer; }
    button:focus-visible, input[type="checkbox"]:focus-visible {
      outline: 2px solid #a1beff;
      outline-offset: 3px;
    }
    [hidden] { display: none !important; }

    .authincation{
      min-height: 100vh;
      display:flex;
      align-items:center;
    }

    .saas-wrap{
      position: relative;
      width: 100%;
      max-width: 950px;
      margin-inline: auto;
      padding: 24px 12px;
    }

    @media (min-width: 576px) and (max-width: 991.98px) {
      .saas-wrap { max-width: 720px; }
    }

    .saas-card{
      position: relative;
      border-radius: calc(var(--radius) + 6px);
      background: linear-gradient(180deg, var(--card) 0%, rgba(255,255,255,.06) 100%);
      border: 1px solid var(--stroke);
      box-shadow: var(--shadow);
      overflow: hidden;
    }

    .saas-card::before{
      content:'';
      position:absolute;
      inset:-2px;
      background: radial-gradient(800px 240px at 20% 0%, rgba(46,88,168,.35), transparent 60%),
                  radial-gradient(700px 260px at 90% 10%, rgba(32,66,127,.35), transparent 55%),
                  radial-gradient(700px 320px at 60% 110%, rgba(255,255,255,.08), transparent 55%);
      pointer-events:none;
    }

    .saas-grid{
      position: relative;
      display: grid;
      grid-template-columns: 1.1fr .9fr;
      min-height: 520px;
    }

    @media (max-width: 991.98px){
      .saas-grid{
        grid-template-columns: 1fr;
        min-height: auto;
      }
      .saas-side{
        display:none;
      }
    }

    .saas-side{
      position: relative;
      padding: 34px 34px;
      border-right: 1px solid rgba(255,255,255,.10);
      background:
        linear-gradient(180deg, rgba(0,0,0,.10), rgba(0,0,0,.20)),
        radial-gradient(900px 500px at 25% 15%, rgba(46,88,168,.35), transparent 60%),
        radial-gradient(700px 420px at 85% 25%, rgba(32,66,127,.30), transparent 55%);
    }

    .brand-chip{
      display: inline-flex;
      align-items:center;
      gap:10px;
      padding: 10px 14px;
      border-radius: 999px;
      border: 1px solid rgba(255,255,255,.14);
      background: rgba(255,255,255,.08);
      color: var(--text);
      font-weight: 600;
      letter-spacing: .2px;
    }

    .side-title{
      margin-top: 18px;
      font-size: 28px;
      line-height: 1.15;
      font-weight: 800;
      letter-spacing: -.3px;
    }

    .side-sub{
      margin-top: 10px;
      color: var(--muted);
      font-size: 14px;
      line-height: 1.5;
      max-width: 420px;
    }

    .side-feats{
      margin-top: 22px;
      display: grid;
      gap: 10px;
    }

    .feat{
      display:flex;
      gap: 10px;
      align-items:flex-start;
      padding: 10px 12px;
      border: 1px solid rgba(255,255,255,.10);
      background: rgba(255,255,255,.06);
      border-radius: 14px;
    }

    .feat b{
      display:block;
      font-size: 13px;
      line-height: 1.2;
    }

    .feat small{
      display:block;
      color: var(--muted);
      font-size: 12px;
      line-height: 1.4;
      margin-top: 2px;
    }

    .dot{
      width: 10px;
      height: 10px;
      border-radius: 999px;
      margin-top: 4px;
      background: linear-gradient(180deg, rgba(255,255,255,.9), rgba(255,255,255,.2));
      box-shadow: 0 0 0 3px rgba(46,88,168,.15);
    }

    .saas-form{
      position: relative;
      padding: 34px 34px;
    }

    @media (max-width: 575.98px){
      .saas-form{ padding: 22px 18px; }
    }

    .logo-wrap{
      display:flex;
      justify-content:center;
      margin-bottom: 14px;
    }

    .logo-wrap img{
      display: block;
      width: 190px;
      max-width: 70vw;
      height: auto;
      filter: drop-shadow(0 10px 20px rgba(0,0,0,.35));
    }

    .headline{
      text-align:center;
      font-weight: 800;
      font-size: 18px;
      margin: 8px 0 2px;
      letter-spacing: -.2px;
    }
    .subline{
      text-align:center;
      color: var(--muted);
      font-size: 13px;
      margin: 0 0 18px;
    }

    .form-group { margin-bottom: 12px; }
    .form-group:first-of-type { margin-bottom: 16px; }

    .form-label{
      display: inline-block;
      font-weight: 700;
      font-size: 12px;
      color: rgba(255,255,255,.80);
      margin-bottom: 8px;
    }

    .input-wrap{
      position: relative;
    }

    .saas-input{
      width: 100%;
      border-radius: 14px;
      border: 1px solid rgba(255,255,255,.16);
      background: rgba(0,0,0,.18);
      color: var(--text);
      padding: 12px 44px 12px 14px;
      outline: none;
      transition: .18s ease;
      box-shadow: inset 0 1px 0 rgba(255,255,255,.06);
    }

    .saas-input::placeholder{ color: rgba(255,255,255,.40); }

    .saas-input:focus{
      border-color: rgba(46,88,168,.65);
      box-shadow: 0 0 0 4px rgba(46,88,168,.18);
      background: rgba(0,0,0,.22);
    }

    .icon-btn{
      position:absolute;
      top:50%;
      right:10px;
      transform: translateY(-50%);
      border: 0;
      width: 34px;
      height: 34px;
      border-radius: 10px;
      background: rgba(255,255,255,.08);
      color: rgba(255,255,255,.85);
      display:flex;
      align-items:center;
      justify-content:center;
      cursor:pointer;
      transition: .18s ease;
    }
    .icon-btn:hover{ background: rgba(255,255,255,.12); transform: translateY(-50%) scale(1.03); }
    .icon-btn:active{ transform: translateY(-50%) scale(.98); }

    .row-actions{
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap: 10px;
      margin: 10px 0 12px;
      flex-wrap: wrap;
    }

    .remember{
      display:flex;
      align-items:center;
      gap: 10px;
      color: rgba(255,255,255,.75);
      font-size: 13px;
      user-select:none;
    }

    .remember input{
      flex: none;
      width: 18px;
      height: 18px;
      margin: 0;
      accent-color: var(--brand-2);
      cursor:pointer;
    }

    .btn-saas{
      width: 100%;
      border: 0;
      border-radius: 14px;
      padding: 12px 14px;
      font-weight: 800;
      letter-spacing: .2px;
      background: linear-gradient(135deg, var(--brand-2), var(--brand-1));
      color: white;
      box-shadow: 0 14px 30px rgba(46,88,168,.28);
      transition: .18s ease;
      position: relative;
      overflow:hidden;
    }

    .btn-saas:hover{
      transform: translateY(-1px);
      box-shadow: 0 18px 38px rgba(46,88,168,.34);
    }

    .btn-saas:active{
      transform: translateY(0);
      box-shadow: 0 10px 24px rgba(46,88,168,.25);
    }

    .btn-saas[disabled]{
      opacity: .7;
      cursor: not-allowed;
      transform:none !important;
    }

    .btn-loading{
      display:none;
      align-items:center;
      justify-content:center;
      gap:10px;
    }

    .spinner{
      width: 16px;
      height: 16px;
      border-radius: 999px;
      border: 2px solid rgba(255,255,255,.35);
      border-top-color: rgba(255,255,255,.95);
      animation: spin .8s linear infinite;
    }
    @keyframes spin { to { transform: rotate(360deg);} }

    .alert-saas{
      margin-top: 12px;
      border-radius: 14px;
      border: 1px solid rgba(255,90,122,.35);
      background: rgba(255,90,122,.10);
      color: rgba(255,255,255,.92);
      padding: 10px 12px;
      font-size: 13px;
      line-height: 1.35;
    }

    .alert-saas b{
      display:inline-block;
      margin-right:6px;
    }

    .mini-footer{
      margin-top: 14px;
      text-align:center;
      color: rgba(255,255,255,.55);
      font-size: 12px;
    }

    .mini-footer a{
      color: rgba(255,255,255,.78);
      text-decoration:none;
      border-bottom: 1px dashed rgba(255,255,255,.28);
    }
    .mini-footer a:hover{ color: rgba(255,255,255,.95); border-bottom-color: rgba(255,255,255,.55); }

    .secure-hint { margin-top:15px; padding:11px 12px; border:1px solid rgba(255,255,255,.12); background:rgba(255,255,255,.045); border-radius:12px; color:var(--muted); font-size:12px; line-height:1.55; }
    .secure-hint-icon { margin-right:4px; }
    .saas-input { font-size:16px; min-height:48px; }
    .btn-saas { min-height:49px; touch-action: manipulation; }
    .icon-btn { min-width:42px; min-height:42px; right:5px; }
    html { -webkit-text-size-adjust:100%; }
    @media (max-width:575.98px) {
      body { min-height:100dvh; }
      .authincation { min-height:100dvh; align-items:center; }
      .saas-wrap { padding:14px 12px calc(14px + env(safe-area-inset-bottom)); }
      .saas-card { border-radius:19px; }
      .saas-form { padding:25px 20px 22px; }
      .logo-wrap img { width:155px; }
      .headline { font-size:21px; }
      .subline { margin-bottom:21px; }
      .row-actions { align-items:flex-start; }
      .remember { min-height:35px; }
    }
    @media (prefers-reduced-motion: reduce) { .spinner { animation:none; } * { transition:none !important; } }

  </style>
</head>

<body>
  <main class="authincation">
    <div class="saas-wrap">
      <div class="saas-card">
        <div class="saas-grid">

              <!-- LEFT / BRAND SIDE -->
             <div class="saas-side">
  <div class="brand-chip">
    <span style="width:10px;height:10px;border-radius:999px;background:linear-gradient(135deg,#2e58a8,#20427F);display:inline-block;"></span>
    PGS Centrum · Property Services
  </div>

  <div class="side-title">
    Property Maintenance<br/>Renovations & Repairs
  </div>

  <div class="side-sub">
    Trusted services for condominiums, associations and commercial properties across Central Florida.
    Quality work, clear safety standards, and reliable execution—no matter the project size.
  </div>

  <div class="side-feats">
    <div class="feat">
      <span class="dot"></span>
      <div>
        <b>Tailored solutions</b>
        <small>Customized maintenance and improvement services to enhance and protect your investment.</small>
      </div>
    </div>

    <div class="feat">
      <span class="dot"></span>
      <div>
        <b>Professional team</b>
        <small>Skilled staff delivering consistent, high-quality results with attention to detail.</small>
      </div>
    </div>

    <div class="feat">
      <span class="dot"></span>
      <div>
        <b>Safety-first operations</b>
        <small>Every job is carried out with clear signage and organized execution for safer environments.</small>
      </div>
    </div>

    <div class="feat">
      <span class="dot"></span>
      <div>
        <b>Fast response & logistics</b>
        <small>Vehicles and equipment support for quick transport of personnel, materials, and tools.</small>
      </div>
    </div>
  </div>

  <div style="position:absolute;left:34px;right:34px;bottom:26px;color:rgba(255,255,255,.55);font-size:12px;">
    © <?php echo date('Y'); ?> PGS Centrum · Orlando, FL · All rights reserved
  </div>
</div>

              <!-- RIGHT / FORM -->
              <div class="saas-form">
                <div class="logo-wrap">
                  <picture>
                    <source type="image/webp" srcset="assets/img/logo1a-login.webp">
                    <img src="assets/img/logo1a.png" width="658" height="255" fetchpriority="high" alt="PGS Centrum">
                  </picture>
                </div>

                <div class="headline">Welcome back</div>
                <div class="subline">Enter your credentials to continue</div>

                <form id="loginForm" class="form" method="POST" action="login.php" autocomplete="on">
                  <input type="hidden" id="op" name="op" value="pms_usrlogin">
                  <input type="hidden" name="login_csrf" value="<?php echo htmlspecialchars($_SESSION['login_csrf'], ENT_QUOTES, 'UTF-8'); ?>">

                  <div class="form-group">
                    <label class="form-label" for="nickname">User</label>
                    <div class="input-wrap">
                      <input
                        type="text"
                        id="nickname"
                        name="nickname"
                        class="saas-input"
                        placeholder="Type your username"
                        required
                        autocomplete="username" autocapitalize="none" spellcheck="false" inputmode="text" enterkeyhint="next"
                        value="<?php echo htmlspecialchars($nickname, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                      />
                    </div>
                  </div>

                  <div class="form-group">
                    <label class="form-label" for="hashpass">Password</label>
                    <div class="input-wrap">
                      <input
                        type="password"
                        id="hashpass"
                        name="hashpass"
                        class="saas-input"
                        placeholder="Type your password"
                        required
                        autocomplete="current-password" autocapitalize="none" spellcheck="false" enterkeyhint="go"
                      />
                      <button type="button" class="icon-btn" id="togglePass" aria-label="Show password" title="Show password" aria-pressed="false">
                        <!-- simple eye icon (inline svg) -->
                        <svg id="eyeIcon" width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                          <path d="M2 12C2 12 5.5 5 12 5C18.5 5 22 12 22 12C22 12 18.5 19 12 19C5.5 19 2 12 2 12Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                          <path d="M12 15C13.6569 15 15 13.6569 15 12C15 10.3431 13.6569 9 12 9C10.3431 9 9 10.3431 9 12C9 13.6569 10.3431 15 12 15Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                      </button>
                    </div>
                  </div>

                  <div class="row-actions">
                    <label class="remember" for="basic_checkbox_1">
                      <input type="checkbox" id="basic_checkbox_1" name="remember_username" checked>
                      Remember my username
                    </label>
                    <label class="remember" for="remember_session">
                      <input type="checkbox" id="remember_session" name="remember_session" value="1"<?php echo (($_POST['remember_session'] ?? '') === '1') ? ' checked' : ''; ?>>
                      Keep me signed in on this device
                    </label>
                  </div>

                  <button id="btnLogin" type="submit" class="btn-saas">
                    <span class="btn-text">Login</span>
                    <span class="btn-loading"><span class="spinner"></span> Signing in...</span>
                  </button>

                  <div id="pgsLoginStatus" role="status" aria-live="polite" class="alert-saas" hidden></div>

                  <?php if (!empty($mensaje)) { ?>
                    <div class="alert-saas" role="alert">
                      <b>Login error:</b> <?php echo htmlspecialchars((string)$mensaje); ?>
                    </div>
                  <?php } ?>

                  <div class="secure-hint" aria-live="polite">
                    <span class="secure-hint-icon" aria-hidden="true">&#128274;</span>
                    <span id="passwordHelp">Use your password manager to save and fill in your password.</span>
                  </div>

                  <div class="mini-footer">
                    Need help? Contact your system administrator.
                  </div>
                </form>
              </div>

        </div>
      </div>
    </div>
  </main>

  <script>
    (function () {
      'use strict';

      const form = document.getElementById('loginForm');
      const button = document.getElementById('btnLogin');
      const buttonText = button.querySelector('.btn-text');
      const buttonLoading = button.querySelector('.btn-loading');
      const status = document.getElementById('pgsLoginStatus');
      const nickname = document.getElementById('nickname');
      const password = document.getElementById('hashpass');
      const remember = document.getElementById('basic_checkbox_1');
      const toggle = document.getElementById('togglePass');
      const usernameKey = 'pgscentrum.remembered_username.v1';
      const rememberKey = 'pgscentrum.remember_username_enabled.v1';

      const ua = navigator.userAgent;
      const webToApp = /App-WebView \((android|ios)\)/i.exec(ua);
      const webToAppPlatform = webToApp ? webToApp[1].toLowerCase() : '';
      const isAndroid = webToAppPlatform === 'android' || /Android/i.test(ua);
      const appleMobileWebView = /iPhone|iPad|iPod/.test(ua) && /AppleWebKit/.test(ua) && !/Safari/.test(ua);
      const isAppleApp = webToAppPlatform === 'ios' || appleMobileWebView;
      const installedApp = navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
      const useAppRequest = typeof window.fetch === 'function' && (isAppleApp || (installedApp && !isAndroid));

      if (isAppleApp) {
        document.getElementById('passwordHelp').textContent = 'Save your PGS password in Safari first. Use Passwords on your keyboard to fill it in here.';
      }

      function rememberUsername() {
        try {
          localStorage.setItem(rememberKey, String(remember.checked));
          if (remember.checked) {
            localStorage.setItem(usernameKey, nickname.value.trim());
          } else {
            localStorage.removeItem(usernameKey);
          }
        } catch (_) { /* Storage may be unavailable in private mode. */ }
      }

      try {
        remember.checked = localStorage.getItem(rememberKey) !== 'false';
        if (remember.checked && !nickname.value) {
          nickname.value = localStorage.getItem(usernameKey) || '';
        }
      } catch (_) { /* Browser autofill also works with storage disabled. */ }

      function showPassword(show) {
        password.type = show ? 'text' : 'password';
        const label = show ? 'Hide password' : 'Show password';
        toggle.setAttribute('aria-label', label);
        toggle.setAttribute('aria-pressed', String(show));
        toggle.title = label;
      }

      toggle.addEventListener('click', function () {
        showPassword(password.type === 'password');
      });
      remember.addEventListener('change', rememberUsername);

      function setLoading(loading) {
        button.disabled = loading;
        buttonText.style.display = loading ? 'none' : '';
        buttonLoading.style.display = loading ? 'inline-flex' : 'none';
      }

      function openDashboard() {
        password.value = '';
        try {
          sessionStorage.setItem('pgscentrum.app-unlocked', '1');
          sessionStorage.setItem('pgscentrum.app-sign-in-at', String(Date.now()));
        } catch (_) { /* The authenticated PHP session is already available. */ }
        window.location.replace('main.php');
      }

      async function signInInApp() {
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        const timeout = controller ? setTimeout(() => controller.abort(), 16000) : null;

        try {
          const response = await fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {'X-PGS-Login': '1', 'Accept': 'application/json'},
            body: new FormData(form),
            ...(controller ? {signal: controller.signal} : {})
          });

          const result = await response.json();
          if (result.success === true) {
            openDashboard();
            return;
          }

          status.textContent = result.message || 'Unable to sign in. Check your credentials.';
        } catch (_) {
          // A connection interruption may occur after PHP has saved the session.
          try {
            const recovery = await fetch('auth_status.php', {
              credentials: 'same-origin',
              cache: 'no-store',
              headers: {'Accept': 'application/json'}
            });
            const result = await recovery.json();
            if (result.authenticated === true) {
              openDashboard();
              return;
            }
          } catch (_) {}
          status.textContent = 'Could not confirm your sign-in. Check your connection and try again.';
        } finally {
          clearTimeout(timeout);
        }

        status.hidden = false;
        setLoading(false);
      }

      form.addEventListener('submit', function (event) {
        if (button.disabled) {
          event.preventDefault();
          return;
        }

        rememberUsername();
        showPassword(false);
        status.hidden = true;
        setLoading(true);

        // Android uses the native form submission so its password manager can detect the sign-in.
        if (useAppRequest) {
          event.preventDefault();
          void signInInApp();
        }
      });

      window.addEventListener('pageshow', function () {
        setLoading(false);
        status.hidden = true;
      });
    })();
  </script>
</body>
</html>
