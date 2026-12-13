'use strict';

// Order details (order.html?id=4): asks api/order-details.php and shows where the
// parcel is on the map, the progress, the products and, for RTO, the amount due.

const menuBtn = document.getElementById('menuToggle');
const nav = document.getElementById('mainNav');
if (menuBtn && nav) {
  menuBtn.addEventListener('click', function () {
    const open = nav.classList.toggle('open');
    menuBtn.setAttribute('aria-expanded', String(open));
  });
}

const pageMsg = document.getElementById('pageMsg');
const orderId = new URLSearchParams(window.location.search).get('id');

function euro(value) {
  return '€' + Number(value).toFixed(2);
}

function when(text) {
  // "2026-12-02 03:03:38" -> local date and time
  const d = new Date(text.replace(' ', 'T'));
  return d.toLocaleString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

const STATUS_TEXT = {
  pending_payment: 'Waiting for payment', pending: 'Paid, waiting for a courier', initiated: 'Initiated',
  in_progress: 'In Progress', completed: 'Completed', cancelled: 'Cancelled', rto: 'On hold (Return to Origin)'
};

function pin(kind) {
  return L.divIcon({ className: '', html: '<div class="pin pin-' + kind + '"></div>', iconSize: [26, 26], iconAnchor: [13, 13] });
}

function drawMap(order) {
  const map = L.map('map');
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap contributors',
    referrerPolicy: 'no-referrer-when-downgrade'
  }).addTo(map);

  const points = [order.origin, order.dest];
  L.marker(order.origin, { icon: pin('origin'), title: 'Origin' }).addTo(map).bindTooltip('Origin');
  L.marker(order.dest, { icon: pin('dest'), title: 'Destination' }).addTo(map).bindTooltip('Destination');

  // the courier's GPS trail, following the real roads (OSRM through every GPS point).
  // If OSRM does not answer, the GPS points are joined with a dashed line.
  if (order.trail.length > 1) {
    const fallback = L.polyline(order.trail, { color: '#f2b705', weight: 4, dashArray: '4 8' }).addTo(map);
    const pts = order.trail.map(function (p) { return p[1] + ',' + p[0]; }).join(';');
    fetch('https://router.project-osrm.org/route/v1/driving/' + pts + '?overview=full&geometries=geojson')
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.routes || !data.routes.length) return;
        const road = data.routes[0].geometry.coordinates.map(function (p) { return [p[1], p[0]]; });
        map.removeLayer(fallback);
        L.polyline(road, { color: '#f2b705', weight: 5 }).addTo(map);
      })
      .catch(function () { /* keep the dashed line */ });
  }

  if (order.location) {
    L.marker(order.location.point, { icon: pin('parcel'), title: 'Parcel now', zIndexOffset: 1000 })
      .addTo(map).bindTooltip('Your parcel is here', { permanent: false });
    points.push(order.location.point);
  }

  map.fitBounds(points, { padding: [40, 40] });
}

function show(order) {
  document.title = 'Order #' + order.order_id + ' – CMS';
  document.getElementById('orderTitle').textContent = 'Order #' + order.order_id;

  const status = document.getElementById('orderStatus');
  status.textContent = order.label;
  status.className = 'status status-' + order.status;

  // where it is
  const where = document.getElementById('whereText');
  if (order.location) {
    where.textContent = order.location.text;
    if (order.location.at) {
      const small = document.createElement('small');
      small.textContent = 'Last update: ' + when(order.location.at);
      where.appendChild(small);
    }
  } else {
    where.textContent = 'This order was cancelled.';
  }

  // progress steps: 0 Initiated, 1 In Progress, 2 Completed
  document.querySelectorAll('#steps li').forEach(function (li, i) {
    if (i < order.stage || order.stage === 2) li.className = 'done';
    else if (i === order.stage) li.className = 'on';
  });

  const history = document.getElementById('history');
  order.history.forEach(function (h) {
    const li = document.createElement('li');
    const b = document.createElement('b');
    b.textContent = STATUS_TEXT[h.new_status] || h.new_status;
    li.append(b, ' – ' + when(h.changed_at));
    history.appendChild(li);
  });

  // details
  document.getElementById('courier').textContent = order.courier
    ? order.courier.name + ' (' + order.courier.vehicle + ')'
    : 'Not assigned yet';
  document.getElementById('distance').textContent = order.distance_km.toFixed(1) + ' km';
  document.getElementById('price').textContent = euro(order.price);
  document.getElementById('created').textContent = when(order.created_at);

  const items = document.getElementById('items');
  order.items.forEach(function (item) {
    const li = document.createElement('li');
    const small = document.createElement('small');
    li.textContent = (item.quantity > 1 ? item.quantity + ' × ' : '') + item.description;
    small.textContent = [item.category, item.weight_kg + ' kg', item.volume_m3 + ' m³'].filter(Boolean).join(' · ');
    li.appendChild(small);
    items.appendChild(li);
  });

  // WP4: on hold because the real weight was higher than declared
  if (order.rto) {
    document.getElementById('rtoCard').hidden = false;
    document.getElementById('rtoReason').textContent = order.rto.reason;
    document.getElementById('rtoDue').textContent = euro(order.rto.amount_due);
    if (order.rto.amount_due > 0) setupRtoPayment(order);
  }

  if (order.status === 'pending_payment') setupPayment(order);
  if (order.delivery_code_available) {
    document.getElementById('deliveryCodeBox').hidden = false;
    const codeUrl = '../api/delivery-code.php?id=' + encodeURIComponent(order.order_id);
    document.getElementById('downloadCode').href = codeUrl;
    // WP5: also show the code on the page, read from the same txt file
    fetch(codeUrl)
      .then(function (res) { return res.ok ? res.text() : ''; })
      .then(function (text) {
        const match = text.match(/Delivery code: (\d{6})/);
        if (!match) return;
        const codeText = document.getElementById('deliveryCodeText');
        codeText.textContent = match[1];
        codeText.hidden = false;
      })
      .catch(function () { /* the download button still works */ });
  }

  document.getElementById('orderView').hidden = false;
  drawMap(order);
}

if (!orderId || !/^\d+$/.test(orderId)) {
  pageMsg.textContent = 'No order selected. Go back and choose one of your orders.';
} else {
  fetch('../api/order-details.php?id=' + encodeURIComponent(orderId))
    .then(function (res) {
      // the PHP session ended: log in again and come back here
      if (res.status === 401) {
        window.location.replace('login.html?role=client');
        return null;
      }
      return res.json();
    })
    .then(function (json) {
      if (!json) return;
      if (!json.ok) { pageMsg.textContent = json.error; return; }
      show(json.data);
    })
    .catch(function () {
      pageMsg.textContent = 'Cannot connect to the server. Please try again later.';
    });
}

// WP1: open the hosted checkout and ask PHP to verify the result
function setupPayment(order) {
  const box = document.getElementById('paymentBox');
  const pay = document.getElementById('payBtn');
  const link = document.getElementById('checkoutLink');
  const verify = document.getElementById('verifyBtn');
  const msg = document.getElementById('paymentMsg');
  box.hidden = false;
  pay.textContent = 'Pay ' + euro(order.price);

  async function requestPayment(action) {
    pay.disabled = verify.disabled = true;
    msg.className = 'msg';
    msg.textContent = 'Contacting MockGateway…';
    try {
      const res = await fetch('../api/payments.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: action, order_id: order.order_id })
      }).catch(() => { throw new Error('Cannot connect to the server. Please try again.'); });
      const json = await res.json().catch(() => ({ ok: false, error: 'Unexpected answer from the server. Please try again.' }));
      if (!json.ok) throw new Error(json.error || 'Payment request failed');
      if (action === 'start') {
        link.href = json.data.url;
        link.hidden = false;
        msg.textContent = 'Open the test checkout, choose a result, then return here and check payment.';
      } else if (json.data.status === 'success') {
        msg.textContent = 'Payment successful!';
        window.location.reload();
      } else if (json.data.status === 'failed') {
        link.hidden = true;
        msg.textContent = 'Payment failed. You can try again.';
        msg.className = 'msg error';
      } else {
        msg.textContent = 'Payment is still pending. Complete the checkout and check again.';
      }
    } catch (err) {
      msg.textContent = err.message;
      msg.className = 'msg error';
    } finally {
      pay.disabled = verify.disabled = false;
    }
  }
  pay.addEventListener('click', () => requestPayment('start'));
  verify.addEventListener('click', () => requestPayment('verify'));
}

// WP4: pay the extra fee of an order on hold (Return to Origin) through MockGateway.
// PHP asks the gateway itself whether it was paid, then releases the order to the courier.
function setupRtoPayment(order) {
  const box = document.getElementById('rtoPayBox');
  const pay = document.getElementById('rtoPayBtn');
  const link = document.getElementById('rtoCheckoutLink');
  const verify = document.getElementById('rtoVerifyBtn');
  const msg = document.getElementById('rtoPayMsg');
  box.hidden = false;
  pay.textContent = 'Pay ' + euro(order.rto.amount_due);

  // silent = automatic check (page opened / tab focused): only speak up when it was paid
  async function request(action, silent) {
    if (!silent) {
      pay.disabled = verify.disabled = true;
      msg.className = 'msg';
      msg.textContent = 'Contacting MockGateway…';
    }
    try {
      const res = await fetch('../api/rto-payment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: action, order_id: order.order_id })
      }).catch(() => { throw new Error('Cannot connect to the server. Please try again.'); });
      const json = await res.json().catch(() => ({ ok: false, error: 'Unexpected answer from the server. Please try again.' }));
      if (!json.ok) {
        if (silent) return;
        throw new Error(json.error || 'Payment request failed');
      }
      if (action === 'start') {
        link.href = json.data.url;
        link.hidden = false;
        msg.textContent = 'Open the test checkout and choose a result. This page checks the payment when you come back.';
      } else if (json.data.status === 'success') {
        msg.className = 'msg success';
        msg.textContent = 'Fee paid! Your parcel is back on its way.';
        setTimeout(() => window.location.reload(), 1200);
      } else if (silent) {
        return;
      } else if (json.data.status === 'failed') {
        link.hidden = true;
        msg.textContent = 'Payment failed. You can try again.';
        msg.className = 'msg error';
      } else {
        msg.textContent = 'Payment is still pending. Complete the checkout and check again.';
      }
    } catch (err) {
      if (silent) return;
      msg.textContent = err.message;
      msg.className = 'msg error';
    } finally {
      pay.disabled = verify.disabled = false;
    }
  }
  pay.addEventListener('click', () => request('start'));
  verify.addEventListener('click', () => request('verify'));

  // the checkout opens in another tab: check again when the client comes back
  request('verify', true);
  window.addEventListener('focus', () => request('verify', true));
}
