'use strict';

// My Account (account.html): every logged-in user sees and edits their own data.
// The server (api/account.php) checks everything again; this file only shows its answers.

const $ = id => document.getElementById(id);
const AREA = { client: 'client.html', courier: 'CourierPage.html', staff: 'StaffPage.html', admin: 'admin.html' };

const menuBtn = $('menuToggle'), nav = $('mainNav');
if (menuBtn && nav) menuBtn.addEventListener('click', () => nav.classList.toggle('open'));

function say(el, text, type) {
  el.textContent = text;
  el.className = 'msg' + (type ? ' ' + type : '');
}

// One place for all server calls. Always resolves to { ok, data, error } with a readable error.
async function api(body) {
  let res;
  try {
    res = await fetch('../api/account.php', body ? {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    } : { credentials: 'same-origin' });
  } catch (e) {
    return { ok: false, error: 'Cannot connect to the server. Please try again.' };
  }
  if (res.status === 401) {                // the PHP session ended
    window.location.replace('login.html');
    return { ok: false, error: '' };
  }
  try { return await res.json(); }
  catch (e) { return { ok: false, error: 'Unexpected answer from the server. Please try again.' }; }
}

function fillFacts(p) {
  $('factEmail').textContent = p.email;
  $('factRole').textContent = p.role_label;
  const [y, m, d] = p.member_since.split('-');
  $('factSince').textContent = `${d}/${m}/${y}`;
  $('pendingBox').hidden = !p.pending_email;
  $('pendingEmail').textContent = p.pending_email || '';
}

function show(p) {
  $('name').value = p.name;
  $('phone').value = p.phone;
  $('nif').value = p.nif;
  $('roleLabel').textContent = p.role_label;
  $('backLink').href = AREA[p.role] || 'HomePage.html';
  fillFacts(p);
  $('accountView').hidden = false;
}

// header greeting follows a name change
function rename(name) {
  sessionStorage.setItem('cmsName', name);
  const strong = document.querySelector('.user-text strong');
  const avatar = document.querySelector('.avatar');
  if (strong) strong.textContent = 'Hello ' + name.split(' ')[0] + '!';
  if (avatar) avatar.textContent = name.charAt(0).toUpperCase();
}

async function load() {
  const r = await api();
  if (!r.ok) { if (r.error) say($('pageMsg'), r.error, 'error'); return; }
  show(r.data);
}

$('profileForm').addEventListener('submit', async e => {
  e.preventDefault();
  const msg = $('profileMsg'), btn = e.target.querySelector('button');
  if ($('name').value.trim().length < 2) { say(msg, 'Enter your name.', 'error'); return; }
  if (!/^\d{9}$/.test($('nif').value.trim())) { say(msg, 'NIF must contain 9 digits.', 'error'); return; }
  btn.disabled = true; say(msg, 'Saving…');
  const r = await api({ action: 'profile', name: $('name').value, phone: $('phone').value, nif: $('nif').value });
  btn.disabled = false;
  if (!r.ok) { say(msg, r.error, 'error'); return; }
  show(r.data);
  rename(r.data.name);
  say(msg, 'Your information was saved.', 'success');
});

$('emailForm').addEventListener('submit', async e => {
  e.preventDefault();
  const msg = $('emailMsg'), btn = e.target.querySelector('button');
  const email = $('newEmail').value.trim();
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { say(msg, 'Please enter a valid email address.', 'error'); return; }
  if (!$('emailPassword').value) { say(msg, 'Enter your current password.', 'error'); return; }
  btn.disabled = true; say(msg, 'Sending…');
  const r = await api({ action: 'email', new_email: email, current_password: $('emailPassword').value });
  btn.disabled = false;
  if (!r.ok) { say(msg, r.error, 'error'); return; }
  e.target.reset();
  $('pendingBox').hidden = false;
  $('pendingEmail').textContent = r.data.pending_email;
  say(msg, `We sent a confirmation link to ${r.data.pending_email}. Open it to finish the change.`, 'success');
});

$('cancelEmail').addEventListener('click', async () => {
  const r = await api({ action: 'cancel_email' });
  if (!r.ok) { say($('emailMsg'), r.error, 'error'); return; }
  $('pendingBox').hidden = true;
  say($('emailMsg'), 'The email change was cancelled.', 'success');
});

$('passwordForm').addEventListener('submit', async e => {
  e.preventDefault();
  const msg = $('passwordMsg'), btn = e.target.querySelector('button');
  const current = $('currentPassword').value, next = $('newPassword').value;
  if (!current) { say(msg, 'Enter your current password.', 'error'); return; }
  if (next.length < 6) { say(msg, 'The new password must contain at least 6 characters.', 'error'); return; }
  if (next !== $('repeatPassword').value) { say(msg, 'The two new passwords are different.', 'error'); return; }
  btn.disabled = true; say(msg, 'Saving…');
  const r = await api({ action: 'password', current_password: current, new_password: next });
  btn.disabled = false;
  if (!r.ok) { say(msg, r.error, 'error'); return; }
  e.target.reset();
  say(msg, 'Your password was changed. We sent you an email about it.', 'success');
});

load();
