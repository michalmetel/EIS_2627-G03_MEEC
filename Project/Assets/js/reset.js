'use strict';

// reset.html – opened from the link in the "Reset your CMS password" email.
// The token from the link is sent with the new password to api/password-reset.php.

const menuBtn = document.getElementById('menuToggle');
const nav = document.getElementById('mainNav');
if (menuBtn && nav) {
  menuBtn.addEventListener('click', function () { nav.classList.toggle('open'); });
}

const token = new URLSearchParams(window.location.search).get('token') || '';
const form = document.getElementById('resetForm');
const msg = document.getElementById('resetMsg');

function show(text, type) {
  msg.textContent = text;
  msg.className = 'msg ' + type;
}

if (!/^[a-f0-9]{64}$/.test(token)) {
  show('This link is not valid. Ask for a new one from the login page.', 'error');
  form.querySelectorAll('input, button').forEach(function (el) { el.disabled = true; });
}

form.addEventListener('submit', function (e) {
  e.preventDefault();
  const password = document.getElementById('resetPassword').value;
  const confirm = document.getElementById('resetConfirm').value;

  if (password.length < 6) { show('Password must contain at least 6 characters.', 'error'); return; }
  if (password !== confirm) { show('The two passwords are different.', 'error'); return; }

  const button = form.querySelector('button[type="submit"]');
  button.disabled = true;
  show('Saving…', '');
  fetch('../api/password-reset.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token: token, password: password })
  })
    .then(function (res) { return res.json(); })
    .then(function (json) {
      if (!json.ok) { show(json.error, 'error'); button.disabled = false; return; }
      form.reset();
      form.querySelectorAll('input, button').forEach(function (el) { el.disabled = true; });
      show(json.data.message + ' Taking you to the login page…', 'success');
      setTimeout(function () { window.location.href = 'login.html'; }, 2500);
    })
    .catch(function () {
      show('Could not reach the server. Try again.', 'error');
      button.disabled = false;
    });
});
