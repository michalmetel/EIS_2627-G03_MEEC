/* =========================================================
   CMS – Courier Management System
   staff.js: behaviour for StaffPage.html (staff panel).
   Data comes from the backend: api/couriers.php and api/vehicles.php.
   ========================================================= */

'use strict';

// Filled from the server. status: 'pending' until staff decide ('approved' | 'rejected').
let couriers = [];
let vehicles = [];
let alerts = [];

const STATUS_LABEL = { pending: 'Pending', review: 'In review', approved: 'Approved', rejected: 'Rejected' };

/* ---------- Helpers ---------- */
const $ = id => document.getElementById(id);

// Build elements with textContent (never innerHTML with data) to avoid XSS.
function el(tag, props = {}, ...children){
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(props)){
    if (k === 'class') node.className = v;
    else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
    else node.setAttribute(k, v);
  }
  node.append(...children);
  return node;
}

function parseISO(iso){
  const [y, m, d] = iso.split('-').map(Number);
  return new Date(y, m - 1, d);
}

function formatDate(iso){
  const [y, m, d] = iso.split('-');
  return `${d}/${m}/${y}`;
}

function isExpired(iso){
  if (!iso) return false;
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  return parseISO(iso) < today;
}

/* ---------- Mobile menu ---------- */
(() => {
  const toggle = $('menuToggle');
  const nav = $('mainNav');
  if (!toggle || !nav) return;
  toggle.addEventListener('click', () => {
    const open = nav.classList.toggle('open');
    toggle.setAttribute('aria-expanded', String(open));
  });
})();

/* ---------- Toast ---------- */
let toastTimer;
function toast(text){
  const t = $('toast');
  if (!t) return;
  t.textContent = text;
  t.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('show'), 2600);
}

/* ---------- Couriers table ---------- */
const FILE_ICON = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h6"/></svg>`;

function docButton(courier, doc){
  const link = el('a', {
    class: 'doc',
    href: '../api/courier-document.php?id=' + encodeURIComponent(doc.document_id),
    target: '_blank',
    rel: 'noopener',
    'aria-label': `Open ${doc.label} of ${courier.name}`
  });
  link.innerHTML = FILE_ICON;              // static, trusted markup only
  link.append(el('span', {}, doc.label));
  return link;
}

function renderCouriers(){
  const body = $('couriersBody');
  body.replaceChildren();

  if (!couriers.length){
    body.append(el('tr', {}, el('td', { class: 'empty', colspan: '6' }, 'No pending courier approvals.')));
    return;
  }

  couriers.forEach(c => {
    const done = c.status !== 'pending';
    const approve = el('button', { class: 'btn', type: 'button', onclick: () => decideCourier(c, 'approve') }, 'Approve');
    const reject = el('button', { class: 'btn btn-red', type: 'button', onclick: () => decideCourier(c, 'reject') }, 'Reject');
    if (done){ approve.disabled = true; reject.disabled = true; }

    const docs = c.documents.length
      ? el('div', { class: 'docs' }, ...c.documents.map(d => docButton(c, d)))
      : el('span', { class: 'muted' }, 'No documents');

    body.append(el('tr', {},
      el('td', {}, c.name),
      el('td', {}, c.email),
      el('td', {}, docs),
      el('td', {}, formatDate(c.requested)),
      el('td', {}, el('span', { class: `status status-${c.status}` }, STATUS_LABEL[c.status])),
      el('td', {}, el('div', { class: 'actions' }, approve, reject))
    ));
  });
}

async function decideCourier(c, action){
  const r = await api('couriers.php', { user_id: c.user_id, action });
  if (!r.ok){ toast(r.error); return; }
  c.status = r.data.status;
  renderCouriers();
  toast(`${c.name} was ${c.status}`);
}

/* ---------- Vehicles table ---------- */
function validityBadge(iso){
  if (!iso) return el('span', { class: 'badge' }, 'No date');
  const expired = isExpired(iso);
  return el('span', { class: `badge ${expired ? 'badge-err' : 'badge-ok'}` },
    `${expired ? 'Expired' : 'Valid'} (${formatDate(iso)})`);
}

function renderVehicles(){
  const body = $('vehiclesBody');
  body.replaceChildren();

  if (!vehicles.length){
    body.append(el('tr', {}, el('td', { class: 'empty', colspan: '7' }, 'No pending vehicle approvals.')));
    return;
  }

  vehicles.forEach(v => {
    // A vehicle can only be allocated with valid insurance and inspection
    const expired = isExpired(v.insurance) || isExpired(v.inspection);
    const done = v.status !== 'pending';

    const approve = el('button', {
      class: 'btn', type: 'button',
      onclick: () => decideVehicle(v, 'approve')
    }, 'Approve');
    const reject = el('button', {
      class: 'btn btn-red', type: 'button',
      onclick: () => decideVehicle(v, 'reject')
    }, 'Reject');
    if (done || expired) approve.disabled = true;
    if (done) reject.disabled = true;

    const actions = el('div', { class: 'actions' }, approve, reject);
    if (expired && !done) actions.append(el('p', { class: 'action-note' }, 'Expired document: can\'t be approved'));

    body.append(el('tr', {},
      el('td', {}, v.plate),
      el('td', {}, v.model, el('br'), el('small', { class: 'muted' }, v.courier)),
      el('td', {}, v.type),
      el('td', {}, validityBadge(v.insurance)),
      el('td', {}, validityBadge(v.inspection)),
      el('td', {}, el('span', { class: `status status-${v.status}` }, STATUS_LABEL[v.status])),
      el('td', {}, actions)
    ));
  });
}

async function decideVehicle(vehicle, action){
  const r = await api('vehicles.php', { vehicle_id: vehicle.vehicle_id, action });
  if (!r.ok){ toast(r.error); return; }
  vehicle.status = r.data.status;
  renderVehicles();
  toast(`Vehicle ${vehicle.plate} was ${vehicle.status}`);
}

/* ---------- Alerts ---------- */
// New certificates sent from the courier page, plus documents expired or ending within 30 days
function renderAlerts(){
  const items = alerts.map(a => {
    const li = el('li', { class: `alert alert-${a.kind}` }, el('span', {}, a.text));
    if (a.kind === 'new'){
      li.append(el('button', {
        class: 'alert-dismiss', type: 'button',
        onclick: async () => {
          const r = await api('vehicles.php', { alert_id: a.id, action: 'dismiss' });
          if (!r.ok){ toast(r.error); return; }
          alerts = alerts.filter(x => x !== a);
          renderAlerts();
        }
      }, 'Dismiss'));
    }
    return li;
  });
  $('alertsList').replaceChildren(...items);
  $('alertsSection').hidden = items.length === 0;
}

/* ---------- Server ---------- */
// GET when body is missing, JSON POST otherwise. Returns { ok, data, error }.
async function api(file, body){
  try {
    const res = await fetch('../api/' + file, body ? {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    } : { credentials: 'same-origin' });
    if (res.status === 401){ window.location.replace('login.html?role=staff'); return { ok: false, error: '' }; }
    return await res.json();
  } catch (e) {
    return { ok: false, error: 'Could not reach the server. Try again.' };
  }
}

async function load(){
  const [c, v] = await Promise.all([api('couriers.php'), api('vehicles.php')]);
  if (!c.ok || !v.ok){ toast((c.ok ? v : c).error || 'Could not load the data.'); }
  if (c.ok) couriers = c.data.map(x => ({ ...x, status: 'pending' }));
  if (v.ok){
    vehicles = v.data.vehicles.map(x => ({ ...x, status: 'pending' }));
    alerts = v.data.alerts;
  }
  renderAlerts();
  renderCouriers();
  renderVehicles();
}

/* ---------- Init ---------- */
load();
