(() => {
 'use strict';
 const b64 = s => Uint8Array.from(atob(s.replace(/-/g,'+').replace(/_/g,'/') + '='.repeat((4-s.length%4)%4)), c => c.charCodeAt(0));
 const enc = b => {let s='';new Uint8Array(b).forEach(x=>s+=String.fromCharCode(x));return btoa(s).replace(/\+/g,'-').replace(/\//g,'_').replace(/=/g,'');};
 const show = (id,msg) => { const e=document.getElementById(id);if(e){e.textContent=msg;e.hidden=false;} };
 async function api(action, extras, csrf) {
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 12000);
  try {
   const response = await fetch('admin/api/passkeys.php', {
    method: 'POST', credentials: 'same-origin', cache: 'no-store',
    headers: {'Content-Type': 'application/json'},
    signal: controller.signal, body: JSON.stringify({action, csrf, ...extras})
   });
   if (response.redirected) throw new Error('Sign in again and reopen passkey setup.');
   const data = await response.json().catch(() => null);
   if (!data) throw new Error('Server returned an unexpected response (HTTP ' + response.status + ').');
   if (!response.ok || !data.ok) throw new Error(data.error || 'Passkey operation failed (HTTP ' + response.status + ').');
   return data;
  } catch (error) {
   if (controller.signal.aborted) throw new Error('The server took too long to respond. Try again.');
   throw error;
  } finally {
   clearTimeout(timeout);
  }
 }
 const csrf = () => document.querySelector('input[name=login_csrf]')?.value || document.querySelector('[data-passkey-setup]')?.dataset.csrf;
 const supportReason = () => {
  if (!window.isSecureContext) return 'This page is not a secure context. Open the HTTPS address directly in Chrome or Safari.';
  if (!window.PublicKeyCredential || !navigator.credentials || typeof navigator.credentials.create !== 'function' || typeof navigator.credentials.get !== 'function')
    return 'This browser does not support Passkeys. Open PGS Centrum in Chrome (Android) or Safari (iPhone), not an in-app browser.';
  return '';
 };
 const supported = () => !supportReason();
 const login = document.getElementById('pgsPasskeyLogin');
 if(login){login.addEventListener('click',async()=>{
  if(!supported()){show('pgsPasskeyError',supportReason());return;}
  const nickname=document.getElementById('nickname')?.value?.trim();
  if(!nickname){show('pgsPasskeyError','Enter your username first.');return;}
  login.disabled=true;
  try{
   const {publicKey}=await api('login_begin',{nickname},csrf());
   publicKey.challenge=b64(publicKey.challenge);
   publicKey.allowCredentials=publicKey.allowCredentials.map(x=>({...x,id:b64(x.id)}));
   const c=await navigator.credentials.get({publicKey});
   const result=await api('login_finish',{credential:{id:c.id,response:{clientDataJSON:enc(c.response.clientDataJSON),authenticatorData:enc(c.response.authenticatorData),signature:enc(c.response.signature)}}},csrf());
   window.location.assign(result.redirect||'main.php');
  }catch(e){show('pgsPasskeyError',e.name==='NotAllowedError'?'Authentication canceled or device not available.':e.message);login.disabled=false;}
 });}
 const reg = document.getElementById('pgsRegisterPasskey');
 if (!reg) return;

 const message = document.getElementById('msg');
 const compatibility = document.getElementById('pgsCompatibility');
 const challengeLifetimeMs = 4 * 60 * 1000;
 let prepared = null;
 let expiresAt = 0;
 let busy = false;

 function setMessage(text, success = false) {
  message.style.color = success ? '#9af7c2' : '';
  message.textContent = text;
 }

 function browserError(error) {
  switch (error.name) {
   case 'NotAllowedError':
    return 'Verification was canceled, timed out, or is unavailable. Check that screen lock is active. In the app, try Safari on iPhone or Chrome on Android.';
   case 'InvalidStateError':
    return 'A matching passkey already exists on this device. Try signing in with it.';
   case 'NotSupportedError':
   case 'ConstraintError':
    return 'This browser or device could not create a device passkey. Try Safari on iPhone or Chrome on Android.';
   case 'SecurityError':
    return 'Verification was blocked. Open the official HTTPS address directly and check that the passkey domain matches the page.';
   default:
    return error.message || 'Passkey verification could not be completed.';
  }
 }

 async function prepare(previousMessage = '') {
  if (busy) return;
  busy = true;
  prepared = null;
  reg.disabled = true;
  reg.textContent = 'Preparing secure sign-in…';
  setMessage(previousMessage);
  try {
   const requestedAt = Date.now();
   const {publicKey} = await api('register_begin', {}, csrf());
   if (!publicKey?.challenge || !publicKey.user?.id || !publicKey.rp?.id) {
    throw new Error('The server did not return valid registration options.');
   }
   const hostname = window.location.hostname;
   if (hostname !== publicKey.rp.id && !hostname.endsWith('.' + publicKey.rp.id)) {
    throw new Error('The passkey domain returned by the server does not match this page.');
   }
   publicKey.challenge = b64(publicKey.challenge);
   publicKey.user.id = b64(publicKey.user.id);
   publicKey.excludeCredentials = (publicKey.excludeCredentials ?? []).map(
    entry => ({...entry, id: b64(entry.id)})
   );
   publicKey.authenticatorSelection = {
    ...publicKey.authenticatorSelection,
    authenticatorAttachment: 'platform',
    userVerification: 'required'
   };
   prepared = publicKey;
   expiresAt = requestedAt + challengeLifetimeMs;
   reg.textContent = 'Enable biometric sign-in';
  } catch (error) {
   setMessage('Could not prepare passkey setup. ' + error.message);
   reg.textContent = 'Retry setup';
  } finally {
   busy = false;
   reg.disabled = false;
  }
 }

 const reason = supportReason();
 if (reason) {
  setMessage(reason);
  reg.textContent = 'Passkeys unavailable in this browser';
  reg.disabled = true;
  return;
 }
 if (typeof PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable === 'function') {
  PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable().then(available => {
   if (!available && compatibility) {
    compatibility.textContent = 'Device verification was not detected. Check your screen lock, or open this page directly in Safari or Chrome.';
   }
  }).catch(() => {});
 }

 reg.addEventListener('click', async () => {
  if (busy) return;
  if (!prepared || Date.now() >= expiresAt) {
   await prepare(prepared ? 'Setup expired. Wait for the button to become available, then tap again.' : '');
   return;
  }

  const publicKey = prepared;
  prepared = null;
  busy = true;
  reg.disabled = true;
  reg.textContent = 'Verifying…';
  setMessage('Follow the verification prompt on your device.');
  try {
   // Call immediately within the tap handler while its user activation is available.
   const credential = await navigator.credentials.create({publicKey});
   if (!credential) throw new Error('The device did not return a passkey.');
   await api('register_finish', {
    credential: {
     id: credential.id,
     response: {
      clientDataJSON: enc(credential.response.clientDataJSON),
      attestationObject: enc(credential.response.attestationObject)
     }
    }
   }, csrf());
   setMessage('Passkey enabled.', true);
   window.location.assign('main.php');
  } catch (error) {
   busy = false;
   await prepare(browserError(error));
  }
 });

 prepare();
})();
