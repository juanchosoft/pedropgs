(() => {
  'use strict';

  const profileKey = 'pgscentrum.passkey-account.v1';
  const challengeLifetimeMs = 4 * 60 * 1000;
  let form;
  let nickname;
  let passwordButton;
  let signIn;
  let status;
  let loginPreparation;
  let preparedLogin;
  let biometricBusy = false;

  const loadAccount = () => {
    try { return localStorage.getItem(profileKey) || ''; } catch (_) { return ''; }
  };
  function saveAccount(name) {
    try { localStorage.setItem(profileKey, name); } catch (_) {}
  }
  const supported = () => window.isSecureContext && window.PublicKeyCredential &&
    typeof navigator.credentials?.create === 'function' && typeof navigator.credentials?.get === 'function';

  function decode(value) {
    return Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
  }
  function encode(buffer) {
    let value = '';
    for (const byte of new Uint8Array(buffer)) value += String.fromCharCode(byte);
    return btoa(value).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  async function api(action, extras = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 10000);
    try {
      const response = await fetch('admin/api/passkeys.php', {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        signal: controller.signal, headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({action, csrf: form.elements.login_csrf.value, ...extras})
      });
      const data = await response.json().catch(() => null);
      if (!response.ok || data?.ok !== true) {
        throw new Error(data?.error || 'PGS could not reach the passkey service (HTTP ' + response.status + ').');
      }
      return data;
    } finally {
      clearTimeout(timer);
    }
  }

  async function verifyOnDevice(action, publicKey, controller) {
    const timeoutMs = 30000;
    let timer;
    const deadline = new Promise((_, reject) => {
      timer = setTimeout(() => {
        reject(new Error('The device did not finish verification. You can try again.'));
        controller.abort();
      }, timeoutMs);
    });

    try {
      // Call WebAuthn immediately from the button handler.
      const nativeRequest = navigator.credentials[action]({
        publicKey: {...publicKey, timeout: timeoutMs},
        signal: controller.signal
      });
      return await Promise.race([nativeRequest, deadline]);
    } finally {
      clearTimeout(timer);
    }
  }

  function describe(error) {
    switch (error.name) {
      case 'NotAllowedError': return 'Verification was canceled or unavailable on this device. Try again or use your password.';
      case 'NotSupportedError':
      case 'ConstraintError':
      case 'SecurityError': return 'Passkeys are unavailable here. Try Chrome on Android or Safari on iPhone.';
      case 'InvalidStateError': return 'A matching passkey already exists. Try signing in with it.';
      case 'AbortError': return 'The server took too long to respond. Try again.';
      default: return error.message || 'Passkey verification could not be completed.';
    }
  }

  async function prepareLogin(name, explicit = false) {
    if (loginPreparation) return;
    preparedLogin = null;
    if (!name) {
      status.hidden = false;
      status.textContent = 'Enter your username to use a passkey.';
      return;
    }
    signIn.disabled = true;
    loginPreparation = (async () => {
      try {
        const {publicKey} = await api('login_begin', {nickname: name});
        publicKey.challenge = decode(publicKey.challenge);
        publicKey.allowCredentials = publicKey.allowCredentials.map(credential => ({
          ...credential, id: decode(credential.id)
        }));
        preparedLogin = {name, publicKey, expires: Date.now() + challengeLifetimeMs};
        if (explicit) {
          status.hidden = false;
          status.textContent = 'Passkey ready. Tap the biometric sign-in button again.';
        }
      } catch (error) {
        if (explicit) {
          status.hidden = false;
          status.textContent = describe(error);
        }
      } finally {
        loginPreparation = null;
        signIn.disabled = false;
      }
    })();
    await loginPreparation;
  }

  function init({form: loginForm, nickname: userInput, button}) {
    form = loginForm;
    nickname = userInput;
    passwordButton = button;
    signIn = document.getElementById('pgsBiometricLogin');
    status = document.getElementById('pgsLoginStatus');
    if (!supported()) return;

    // When this device is enrolled, bring its account back even if “Remember my username” was off.
    const saved = loadAccount();
    if (saved && !nickname.value) nickname.value = saved;
    if (saved && nickname.value.trim() === saved) prepareLogin(saved);
    signIn.hidden = false;

    form.addEventListener('submit', event => {
      if (biometricBusy) {
        event.preventDefault();
        event.stopImmediatePropagation();
      }
    }, true);
    signIn.addEventListener('click', async () => {
      if (passwordButton.disabled || biometricBusy) return;
      const name = nickname.value.trim();
      if (!preparedLogin || preparedLogin.name !== name || Date.now() >= preparedLogin.expires) {
        await prepareLogin(name, true);
        return;
      }

      const {publicKey} = preparedLogin;
      preparedLogin = null;
      biometricBusy = true;
      signIn.disabled = true;
      status.hidden = false;
      status.textContent = 'Confirm on your device.';
      try {
        const credential = await verifyOnDevice('get', publicKey, new AbortController());
        if (!credential) throw new Error('The device did not return a passkey.');
        status.textContent = 'Verifying with the PGS server…';
        await api('login_finish', {credential: {id: credential.id, response: {
          clientDataJSON: encode(credential.response.clientDataJSON),
          authenticatorData: encode(credential.response.authenticatorData),
          signature: encode(credential.response.signature)
        }}});
        saveAccount(name);
        try {
          sessionStorage.setItem('pgscentrum.app-unlocked', '1');
          sessionStorage.setItem('pgscentrum.app-sign-in-at', String(Date.now()));
        } catch (_) {}
        document.getElementById('pgsContinueDashboard').hidden = false;
        status.textContent = 'Signed in. Opening your dashboard…';
        location.replace('main.php');
      } catch (error) {
        status.textContent = describe(error);
        biometricBusy = false;
        signIn.disabled = false;
        await prepareLogin(name);
      }
    });
  }

  async function offer(name) {
    if (!supported() || !name || loadAccount() === name) return;
    const panel = document.getElementById('pgsBiometricOffer');
    const enable = document.getElementById('pgsBiometricEnable');
    const skip = document.getElementById('pgsBiometricSkip');
    const feedback = document.getElementById('pgsBiometricSetupStatus');
    panel.hidden = false;
    signIn.hidden = true;
    nickname.readOnly = true;
    status.hidden = true;
    let publicKey;
    let expires = 0;
    let finished = false;
    let registrationController;

    async function prepareRegistration() {
      enable.disabled = true;
      feedback.textContent = 'Preparing setup…';
      try {
        await loginPreparation;
        const {publicKey: options} = await api('register_begin');
        if (finished) return;
        options.challenge = decode(options.challenge);
        options.user.id = decode(options.user.id);
        options.excludeCredentials = (options.excludeCredentials || []).map(credential => ({
          ...credential, id: decode(credential.id)
        }));
        options.authenticatorSelection = {
          ...options.authenticatorSelection, authenticatorAttachment: 'platform', userVerification: 'required'
        };
        publicKey = options;
        expires = Date.now() + challengeLifetimeMs;
        feedback.textContent = 'Ready to enable on your device.';
      } catch (error) {
        feedback.textContent = describe(error);
      } finally {
        if (!finished) enable.disabled = false;
      }
    }

    return new Promise(resolve => {
      function finish() {
        finished = true;
        panel.hidden = true;
        resolve();
      }
      skip.addEventListener('click', event => {
        event.preventDefault();
        finish();
        registrationController?.abort();
      }, {once: true});
      enable.addEventListener('click', async () => {
        if (finished) return;
        if (!publicKey || Date.now() >= expires) {
          await prepareRegistration();
          return;
        }
        enable.disabled = true;
        feedback.textContent = 'Waiting for confirmation on your device…';
        registrationController = new AbortController();
        let creatingCredential = true;
        try {
          const credential = await verifyOnDevice('create', publicKey, registrationController);
          creatingCredential = false;
          if (finished) return;
          if (!credential) throw new Error('The device did not return a passkey.');
          skip.textContent = 'Continue to dashboard';
          feedback.textContent = 'Saving your passkey on the PGS server…';
          await api('register_finish', {credential: {id: credential.id, response: {
            clientDataJSON: encode(credential.response.clientDataJSON),
            attestationObject: encode(credential.response.attestationObject)
          }}});
          if (finished) return;
          saveAccount(name);
          finish();
        } catch (error) {
          if (finished) return;
          if (creatingCredential && error.name === 'InvalidStateError' &&
              publicKey.excludeCredentials.length > 0) {
            // The password already opened the account. Only remember the username
            // for the next sign-in, which still requires a server-verified assertion.
            saveAccount(name);
            finish();
            return;
          }
          publicKey = null;
          skip.textContent = 'Continue without enabling';
          feedback.textContent = describe(error);
        } finally {
          registrationController = null;
          if (!finished) enable.disabled = false;
        }
      });
      prepareRegistration();
    });
  }

  window.PGSInlinePasskeys = {init, offer};
})();
