'use strict';

const menuBtn = document.getElementById('menuToggle');
const nav = document.getElementById('mainNav');

if (menuBtn && nav) {
  menuBtn.addEventListener('click', function () {
    nav.classList.toggle('open');
  });
}

let role = 'client';

// page opened after login for each role
const rolePages = {
  client: 'client.html',
  courier: 'CourierPage.html',
  staff: 'StaffPage.html',
  admin: 'admin.html'
};

const tabs = document.querySelectorAll('.role-tab');
tabs.forEach(function (tab) {
  tab.addEventListener('click', function () {

    tabs.forEach(function (t) {
      t.classList.remove('active');
    });

    tab.classList.add('active');
    role = tab.dataset.role;

    // change the title depending on the selected user
    document.getElementById('authTitle').textContent = tab.textContent + ' Login';

    document.getElementById('loginMsg').textContent = '';
    updateRegisterPanel();
  });
});


// what the register form asks for depends on the role: only clients don't wait
// for an approval. Staff check couriers, admins check staff and other admins.
const REGISTER_TEXT = {
  client: { title: 'Create Client Account', lead: 'You can log in right after.' },
  courier: { title: 'Request Courier Account', lead: 'Staff check your documents before you can log in.' },
  staff: { title: 'Request Staff Account', lead: 'An admin approves your account before you can log in.' },
  admin: { title: 'Request Admin Account', lead: 'An existing admin approves your account before you can log in.' }
};

function updateRegisterPanel() {

  const text = REGISTER_TEXT[role];

  document.getElementById('registerMsg').textContent = '';
  document.getElementById('registerTitle').textContent = text.title;
  document.getElementById('registerLead').textContent = text.lead;
  document.getElementById('courierDocs').hidden = role !== 'courier';
}


const loginPanel = document.getElementById('loginPanel');
const registerPanel = document.getElementById('registerPanel');

document.getElementById('showRegister').addEventListener('click', function () {
  // hide login and show register form
  loginPanel.hidden = true;
  registerPanel.hidden = false;
  renderCaptcha();
});

document.getElementById('showLogin').addEventListener('click', function () {
  registerPanel.hidden = true;
  loginPanel.hidden = false;
});

// Forgot password: the server emails a one-time link (api/password-forgot.php).
// The answer is the same whether the account exists or not.
const forgotPanel = document.getElementById('forgotPanel');

document.getElementById('showForgot').addEventListener('click', function () {
  loginPanel.hidden = true;
  forgotPanel.hidden = false;
  document.getElementById('forgotEmail').value = document.getElementById('loginEmail').value.trim();
  document.getElementById('forgotMsg').textContent = '';
  document.getElementById('forgotEmail').focus();
});

document.getElementById('forgotBack').addEventListener('click', function () {
  forgotPanel.hidden = true;
  loginPanel.hidden = false;
});

document.getElementById('forgotForm').addEventListener('submit', function (e) {
  e.preventDefault();
  const email = document.getElementById('forgotEmail').value.trim();
  const msg = document.getElementById('forgotMsg');
  const button = this.querySelector('button[type="submit"]');

  if (!validEmail(email)) {
    msg.textContent = 'Please enter a valid email address.';
    msg.className = 'msg error';
    return;
  }

  button.disabled = true;
  msg.textContent = 'Sending…';
  msg.className = 'msg';
  fetch('../api/password-forgot.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email: email })
  })
    .then(function (res) { return res.json(); })
    .then(function (json) {
      msg.textContent = json.ok ? json.data.message : json.error;
      msg.className = json.ok ? 'msg success' : 'msg error';
    })
    .catch(function () {
      msg.textContent = 'Could not reach the server. Try again.';
      msg.className = 'msg error';
    })
    .finally(function () { button.disabled = false; });
});

// the Register links on other pages point to login.html#register
if (window.location.hash === '#register') {
  loginPanel.hidden = true;
  registerPanel.hidden = false;
}

// visitors are sent here with the role they need: by auth.js when they open
// a protected page, and by client.js when they submit an order
const params = new URLSearchParams(window.location.search);
tabs.forEach(function (tab) {
  if (tab.dataset.role === params.get('role')) {
    tab.click();
    document.getElementById('loginMsg').textContent = params.get('from') === 'order'
      ? 'Log in to send your order. It is saved and will be sent after you log in.'
      : params.get('next') ? 'Log in to see where your order is.'
      : 'Please log in to access the ' + tab.textContent + ' area.';
  }
});


document.getElementById('loginForm').addEventListener('submit', function (e) {
  e.preventDefault();

  const email = document.getElementById('loginEmail').value.trim();
  const password = document.getElementById('loginPassword').value;
  const msg = document.getElementById('loginMsg');

  if (email === '' || password === '') {
    msg.textContent = 'Please complete all required fields.';
    msg.className = 'msg error';
    return;
  }

  if (!validEmail(email)) {
    msg.textContent = 'Please enter a valid email address.';
    msg.className = 'msg error';
    return;
  }

  if (password.length < 6) {
    msg.textContent = 'Password must contain at least 6 characters.';
    msg.className = 'msg error';
    return;
  }

  // email + password are checked by the server, in the database (api/login.php)
  fetch('../api/login.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email: email, password: password, role: role })
  })
    .then(function (res) {
      return res.json();
    })
    .then(function (json) {

      // wrong password, wrong tab, account waiting for approval...
      // the server sends the message, we only show it
      if (!json.ok) {
        msg.textContent = json.error;
        msg.className = 'msg error';
        return;
      }

      msg.textContent = 'Login successful.';
      msg.className = 'msg success';
      openArea(json.data, email);
    })
    .catch(function () {
      // server not running or the answer was not JSON
      msg.textContent = 'Cannot connect to the server. Please try again later.';
      msg.className = 'msg error';
    });
});


// After a login (or a register that logs in straight away): remember who it is and open their page.
function openArea(user, email) {
  // still read by auth.js until it is switched to api/me.php
  sessionStorage.setItem('cmsRole', user.role);
  sessionStorage.setItem('cmsEmail', email.toLowerCase());
  sessionStorage.setItem('cmsName', user.name);

  setTimeout(function () {
    // ?next=order.html?id=4 (from the home tracker): go back to that order.
    // Only a page of this site for clients, never an outside address.
    const next = params.get('next') || '';
    const goBack = user.role === 'client' && /^order\.html\?id=\d+$/.test(next);
    window.location.href = goBack ? next : rolePages[user.role];
  }, 700);
}


const phoneField = setupPhone(document.getElementById('registerPhone'));


// Turnstile only draws itself while visible, so it waits for the register form.
// The token is checked by the server (api/captcha-verify.php) before the account is saved.
let captchaToken = '';
let captchaWidget = null;

function renderCaptcha() {

  if (!window.turnstile || captchaWidget !== null || registerPanel.hidden) return;

  captchaWidget = window.turnstile.render('#captcha', {
    sitekey: '0x4AAAAAAGVPeC3LM0bUQa2r',
    theme: 'light',
    // same language as the rest of the site
    language: 'en',
    callback: function (token) {
      captchaToken = token;
      document.getElementById('registerMsg').textContent = '';
    },
    'expired-callback': function () {
      captchaToken = '';
    }
  });
}

window.renderCaptcha = renderCaptcha;


document.getElementById('registerForm').addEventListener('submit', function (e) {
  e.preventDefault();

  const name = document.getElementById('registerName').value.trim();
  const email = document.getElementById('registerEmail').value.trim();
  const phone = document.getElementById('registerPhone').value.trim();
  const nif = document.getElementById('registerNif').value.trim();
  const password = document.getElementById('registerPassword').value;
  const msg = document.getElementById('registerMsg');

  if (name === '' || email === '' || phone === '' || nif === '' || password === '') {
    msg.textContent = 'Please complete all required fields.';
    msg.className = 'msg error';
    return;
  }

  if (!validEmail(email)) {
    msg.textContent = 'Please enter a valid email address.';
    msg.className = 'msg error';
    return;
  }

  // checks the number against the country chosen in the picker
  if (phoneField && !phoneField.isValidNumberPrecise()) {
    msg.textContent = 'Please enter a valid phone number for the selected country.';
    msg.className = 'msg error';
    return;
  }

  // nif must have 9 digits
  if (!/^\d{9}$/.test(nif)) {
    msg.textContent = 'NIF must contain 9 digits.';
    msg.className = 'msg error';
    return;
  }

  if (password.length < 6) {
    msg.textContent = 'Password must contain at least 6 characters.';
    msg.className = 'msg error';
    return;
  }

  const idCard = document.getElementById('registerIdCard').files[0];
  const record = document.getElementById('registerRecord').files[0];

  if (role === 'courier' && (!idCard || !record)) {
    msg.textContent = 'Please add your ID card and criminal record.';
    msg.className = 'msg error';
    return;
  }

  // if Cloudflare's script couldn't load, the form still has to work
  if (captchaWidget !== null && captchaToken === '') {
    msg.textContent = "Please confirm you're not a robot.";
    msg.className = 'msg error';
    return;
  }

  const form = this;
  const button = form.querySelector('button[type="submit"]');

  // The account is created by the server, in the database (api/register.php).
  // It checks everything again, including the captcha, and stores only a hash of the password.
  // FormData because couriers also send two files.
  const data = new FormData();
  data.append('role', role);
  data.append('name', name);
  data.append('email', email);
  data.append('phone', phoneField ? phoneField.getNumber() : phone);
  data.append('nif', nif);
  data.append('password', password);
  data.append('captcha_token', captchaToken);
  if (role === 'courier') {
    data.append('id_card', idCard);
    data.append('criminal_record', record);
  }

  // a token works only once, so the widget always gets a fresh one afterwards
  function resetCaptcha() {
    captchaToken = '';
    if (captchaWidget !== null) window.turnstile.reset(captchaWidget);
  }

  button.disabled = true;
  msg.textContent = 'Creating your account…';
  msg.className = 'msg';
  fetch('../api/register.php', { method: 'POST', body: data })
    .then(function (res) { return res.json(); })
    .then(function (json) {
      if (!json.ok) {
        msg.textContent = json.error;
        msg.className = 'msg error';
        return;
      }
      form.reset();
      msg.className = 'msg success';
      if (json.data.logged_in) {
        // clients are approved at once, so the server already logged them in
        msg.textContent = 'Account created! Taking you to your area…';
        openArea(json.data, email);
      } else {
        msg.textContent = 'Request sent. You can log in once it is approved.';
      }
    })
    .catch(function () {
      msg.textContent = 'Could not reach the server. Try again.';
      msg.className = 'msg error';
    })
    .finally(function () {
      button.disabled = false;
      resetCaptcha();
    });
});


function validEmail(email) {
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
}
