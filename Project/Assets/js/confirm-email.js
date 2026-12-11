'use strict';

// confirm-email.html – opened from the "Confirm your new CMS email" link.
const menuBtn = document.getElementById('menuToggle');
const nav = document.getElementById('mainNav');
if (menuBtn && nav) menuBtn.addEventListener('click', function () { nav.classList.toggle('open'); });

const msg = document.getElementById('confirmMsg');
const token = new URLSearchParams(window.location.search).get('token') || '';

function show(text, type) { msg.textContent = text; msg.className = 'msg ' + type; }

if (!/^[a-f0-9]{64}$/.test(token)) {
  show('This link is not valid. Ask for a new one on the My Account page.', 'error');
} else {
  fetch('../api/email-confirm.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token: token })
  })
    .then(function (res) { return res.json(); })
    .then(function (json) {
      if (!json.ok) { show(json.error, 'error'); return; }
      // a logged-in tab shows the new email too
      if (sessionStorage.getItem('cmsEmail')) sessionStorage.setItem('cmsEmail', json.data.email);
      show('Done! Your email is now ' + json.data.email + '. Use it the next time you log in.', 'success');
    })
    .catch(function () { show('Could not reach the server. Please try again.', 'error'); });
}
