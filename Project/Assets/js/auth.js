'use strict';

// Login guard for the pages behind a login. Load it first in <head>:
//   <script src="../Assets/js/auth.js" data-role="courier"></script>
// Without data-role the page stays public and only the Logout button is handled
// (the client page: it asks for a login when an order is submitted, see client.js).
// Frontend only for now: it stops normal navigation but is not real security,
// the server has to check the session once there is a backend.
(function () {
  const required = document.currentScript.dataset.role;

  function guard() {
    const role = sessionStorage.getItem('cmsRole');
    // data-role="any": any logged-in user (the My Account page)
    const allowed = required === 'any' ? !!role : role === required;
    if (required && !allowed) {
      // hide the page so it doesn't flash before the redirect
      document.documentElement.style.visibility = 'hidden';
      window.location.replace(required === 'any' ? 'login.html' : 'login.html?role=' + required);
    }
  }

  guard();

  // the Back button can restore a page from memory without running this script again
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) guard();
  });

  // the name of whoever logged in (the admin page shows its own editable profile)
  document.addEventListener('DOMContentLoaded', function () {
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
  });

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
