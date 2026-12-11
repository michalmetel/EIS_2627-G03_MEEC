'use strict';

// Login guard for the pages behind a login. Load it first in <head>:
//   <script src="../Assets/js/auth.js" data-role="courier"></script>
// Without data-role the page stays public and only the Logout button is handled
// (the client page: it asks for a login when an order is submitted, see client.js).
// The server decides who is logged in: the page asks api/me.php (it reads the PHP session)
// and stays hidden until the server confirms the right role. data-role="any" = any logged-in user.
(function () {
  const required = document.currentScript.dataset.role;

  function goToLogin() {
    ['cmsRole', 'cmsName', 'cmsEmail'].forEach(function (key) {
      sessionStorage.removeItem(key);
    });
    window.location.replace(required === 'any' ? 'login.html' : 'login.html?role=' + required);
  }

  function onReady(fn) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', fn);
    } else {
      fn();
    }
  }

  function guard() {
    if (!required) return;

    // hide the page so it doesn't flash before the server answers
    document.documentElement.style.visibility = 'hidden';

    fetch('../api/me.php', { credentials: 'same-origin' })
      .then(function (res) { return res.json(); })
      .then(function (json) {
        if (!json.ok || (required !== 'any' && json.data.role !== required)) {
          goToLogin(); // not logged in (401) or logged in with another role
          return;
        }
        // other scripts (client.js, home.js) still read these
        sessionStorage.setItem('cmsRole', json.data.role);
        sessionStorage.setItem('cmsName', json.data.name);
        sessionStorage.setItem('cmsEmail', json.data.email);
        document.documentElement.style.visibility = '';
        onReady(showUser);
      })
      .catch(goToLogin); // server not reachable
  }

  guard();
  if (!required) onReady(showUser);

  // the Back button can restore a page from memory without running this script again
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) guard();
  });

  // the name of whoever logged in (the admin page shows its own editable profile)
  function showUser() {
    const name = sessionStorage.getItem('cmsName');
    const text = document.querySelector('.user-text strong:not(#greeting)');
    const avatar = document.querySelector('span.avatar');

    if (name && text) text.textContent = 'Hello ' + name.split(' ')[0] + '!';
    if (name && avatar) avatar.textContent = name.charAt(0).toUpperCase();

    // The name and the photo open My Account (account.html). The admin page keeps its own
    // profile button, so only a plain <span class="avatar"> is turned into a link.
    if (name && avatar && text && !avatar.closest('a')) {
      const link = document.createElement('a');
      link.href = 'account.html';
      link.className = 'account-link';
      link.title = 'My account';
      link.setAttribute('aria-label', 'My account');
      const box = text.closest('.user-text');
      avatar.parentNode.insertBefore(link, box || avatar);
      if (box) link.appendChild(box);
      link.appendChild(avatar);
    }
  }

  document.addEventListener('click', function (e) {
    if (e.target.closest('.logout')) {
      // end the PHP session too (sendBeacon is a POST that survives leaving the page)
      if (navigator.sendBeacon) navigator.sendBeacon('../api/logout.php');
      ['cmsRole', 'cmsName', 'cmsEmail'].forEach(function (key) {
        sessionStorage.removeItem(key);
      });
    }
  });
})();
