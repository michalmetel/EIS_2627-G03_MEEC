/* =========================================================
   CMS – Courier Management System
   admin.js: behaviour for admin.html
   All data comes from api/admin.php (and api/csv.php for the CSV files).
   ========================================================= */

'use strict';

/* ---------- 1. Helpers ---------- */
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

function svgEl(tag, attrs = {}){
  const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
  for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v);
  return node;
}

const fmt = n => Number(n).toLocaleString('en-US');
const fmtEur = n => '€' + Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtPct = n => Number(n).toFixed(1).replace('.', ',') + '%';

function formatDate(value){            // '2026-10-14 09:30:00' -> '14/10/2026'
  const [y, m, d] = String(value).slice(0, 10).split('-');
  return `${d}/${m}/${y}`;
}

// Axis scale with "nice" steps (1, 2, 5, 10 ...). integer = true keeps whole-number steps (counts).
function niceScale(maxValue, integer, ticks = 4){
  if (maxValue <= 0) return { max: ticks, step: 1 };
  const raw = maxValue / ticks;
  const mag = Math.pow(10, Math.floor(Math.log10(raw)));
  const norm = raw / mag;
  let step = (norm <= 1 ? 1 : norm <= 2 ? 2 : norm <= 5 ? 5 : 10) * mag;
  if (integer) step = Math.max(1, Math.round(step));
  return { max: step * Math.ceil(maxValue / step), step };
}

/* Mobile menu */
(() => {
  const toggle = $('menuToggle');
  const nav = $('mainNav');
  if (!toggle || !nav) return;
  toggle.addEventListener('click', () => {
    const open = nav.classList.toggle('open');
    toggle.setAttribute('aria-expanded', String(open));
  });
})();

/* Toast */
let toastTimer;
function toast(text, isError = false){
  const t = $('toast');
  if (!t) return;
  t.textContent = text;
  t.classList.toggle('error', isError);
  t.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('show'), 2600);
}

/* ---------- 2. API ---------- */
function sessionExpired(){
  sessionStorage.removeItem('cmsRole');
  window.location.replace('login.html?role=admin');
  return new Error('Session expired');
}

// Calls api/admin.php?action=... and returns json.data (or throws an Error with the server message).
async function api(action, { method = 'GET', body } = {}){
  let res;
  try {
    res = await fetch(`../api/admin.php?action=${action}`, {
      method,
      credentials: 'same-origin',
      headers: body ? { 'Content-Type': 'application/json' } : undefined,
      body: body ? JSON.stringify(body) : undefined
    });
  } catch (e) {
    throw new Error('Cannot connect to the server.');
  }

  let json;
  try { json = await res.json(); }
  catch (e) { throw new Error('Unexpected answer from the server.'); }

  if (res.status === 401) throw sessionExpired();
  if (!json.ok) throw new Error(json.error || 'Request failed');
  return json.data;
}

/* ---------- 3. KPI rendering ---------- */
function renderUsers(u){
  $('totalUsers').textContent = fmt(u.clients + u.couriers + u.staff);
  $('clientsCount').textContent = fmt(u.clients);
  $('couriersCount').textContent = fmt(u.couriers);
  $('staffCount').textContent = fmt(u.staff);
  $('usersDelta').textContent = '+' + fmt(u.newThisMonth);
}

function renderDonut(routes){
  const circle = $('donutValue');
  const r = Number(circle.getAttribute('r'));
  const circumference = 2 * Math.PI * r;
  const pct = Math.round(routes.completedPct);

  circle.style.strokeDasharray = circumference;
  circle.style.strokeDashoffset = circumference;           // start empty
  requestAnimationFrame(() => requestAnimationFrame(() => {
    circle.style.strokeDashoffset = circumference * (1 - pct / 100);
  }));

  $('donutPct').textContent = pct + '%';
  $('routesDonut').setAttribute('aria-label', `Target routes: ${pct}% completed`);
  $('routesText').textContent = `${routes.completed} of ${routes.total} routes`;
}

function renderFleet(fleet, couriers){
  $('activeOrders').textContent = fmt(fleet.activeOrders);
  $('activeVehicles').textContent = fmt(fleet.activeVehicles);
  $('activeCouriers').textContent = fmt(couriers.onRoute);
  $('approvedCouriers').textContent = `of ${fmt(couriers.approved)} approved`;
}

function renderRevenue(rev){
  $('revenueValue').textContent = fmtEur(rev.thisMonth);
  $('revenueTotal').textContent = fmtEur(rev.total);

  const delta = $('revenueDelta');
  if (rev.lastMonth > 0){
    const pct = (rev.thisMonth - rev.lastMonth) / rev.lastMonth * 100;
    delta.textContent = (pct >= 0 ? '+' : '') + fmtPct(pct);
    delta.classList.toggle('down', pct < 0);
    $('revenueCompare').textContent = 'vs last month';
  } else {
    delta.textContent = '';
    $('revenueCompare').textContent = 'no revenue last month';
  }
}

function renderTasks(t){
  const pct = Math.round(t.completedPct);
  $('taskPct').textContent = pct + '%';
  $('taskBar').setAttribute('aria-valuenow', pct);
  $('deliveriesText').textContent = `${t.inTransit}/${t.active} Deliveries on route`;
  requestAnimationFrame(() => { $('taskFill').style.width = pct + '%'; });
}

function renderTripsChart(d){
  const W = 340, H = 190;
  const m = { l: 30, r: 12, t: 10, b: 28 };
  const iw = W - m.l - m.r;
  const ih = H - m.t - m.b;
  const scale = niceScale(Math.max(...d.request, ...d.completed), true);
  const max = scale.max;
  const n = d.labels.length;

  const x = i => m.l + (i * iw) / (n - 1);
  const y = v => m.t + ih - (v / max) * ih;

  const svg = svgEl('svg', {
    viewBox: `0 0 ${W} ${H}`,
    role: 'img',
    'aria-label': `Line chart comparing requested and completed trips over ${n} weeks`
  });

  // Horizontal grid + y labels
  for (let v = 0; v <= max; v += scale.step){
    svg.append(svgEl('line', { x1: m.l, x2: W - m.r, y1: y(v), y2: y(v), class: 'grid-line' }));
    const t = svgEl('text', { x: m.l - 6, y: y(v) + 3, 'text-anchor': 'end', class: 'axis-text' });
    t.textContent = v;
    svg.append(t);
  }

  // x labels
  d.labels.forEach((label, i) => {
    const t = svgEl('text', { x: x(i), y: H - 8, 'text-anchor': 'middle', class: 'axis-text' });
    t.textContent = label;
    svg.append(t);
  });

  // Series
  [{ key: 'request', name: 'Request' }, { key: 'completed', name: 'Completed' }].forEach(s => {
    const pts = d[s.key].map((val, i) => `${x(i)},${y(val)}`).join(' ');
    svg.append(svgEl('polyline', { points: pts, class: `line-${s.key}` }));

    d[s.key].forEach((val, i) => {
      const dot = svgEl('circle', { cx: x(i), cy: y(val), r: 3, class: `dot-${s.key}` });
      const tip = svgEl('title');
      tip.textContent = `${s.name} – ${d.labels[i]}: ${val}`;
      dot.append(tip);
      svg.append(dot);
    });
  });

  $('tripsChart').replaceChildren(svg);
}

const STATUS_LABEL_ORDER = {
  pending_payment: 'Awaiting payment',
  pending: 'Waiting for courier',
  initiated: 'Initiated',
  in_progress: 'In progress',
  completed: 'Completed',
  cancelled: 'Cancelled',
  rto: 'Return to origin'
};

function barRow(label, value, maxValue, cssClass, tooltip){
  const width = maxValue > 0 ? Math.round(value / maxValue * 100) : 0;
  const row = el('li', { class: 'bar-row' },
    el('span', {}, label),
    el('span', { class: 'bar-track' }, el('span', { class: `bar-fill ${cssClass}`, style: `width:${width}%` })),
    el('span', { class: 'bar-count' }, String(value))
  );
  if (tooltip) row.setAttribute('title', tooltip);
  return row;
}

function renderStatusBars(orders){
  const max = Math.max(...orders.byStatus.map(s => s.count), 0);
  $('statusBars').replaceChildren(...orders.byStatus.map(s =>
    barRow(STATUS_LABEL_ORDER[s.status] || s.status, s.count, max, s.status)
  ));
  $('ordersTotal').textContent = fmt(orders.total);
}

function renderVehicleBars(types){
  const max = Math.max(...types.map(t => t.total), 0);
  $('vehicleBars').replaceChildren(...types.map(t =>
    barRow(t.type_name, t.total, max, '', `${t.approved} of ${t.total} approved`)
  ));
}

function renderGainsChart(months){
  const W = 340, H = 190;
  const m = { l: 36, r: 12, t: 16, b: 28 };
  const iw = W - m.l - m.r;
  const ih = H - m.t - m.b;
  const scale = niceScale(Math.max(...months.map(x => x.amount)), false);
  const max = scale.max;
  const n = months.length;
  const slot = iw / n;
  const barW = slot * 0.6;

  const y = v => m.t + ih - (v / max) * ih;

  const svg = svgEl('svg', {
    viewBox: `0 0 ${W} ${H}`,
    role: 'img',
    'aria-label': `Bar chart with the gains of the last ${n} months`
  });

  for (let v = 0; v <= max + 1e-9; v += scale.step){
    svg.append(svgEl('line', { x1: m.l, x2: W - m.r, y1: y(v), y2: y(v), class: 'grid-line' }));
    const t = svgEl('text', { x: m.l - 6, y: y(v) + 3, 'text-anchor': 'end', class: 'axis-text' });
    t.textContent = '€' + Number(v.toFixed(2));
    svg.append(t);
  }

  months.forEach((item, i) => {
    const cx = m.l + slot * i + slot / 2;
    const [yy, mm] = item.month.split('-').map(Number);
    const label = new Date(yy, mm - 1, 1).toLocaleString('en-US', { month: 'short' });

    const t = svgEl('text', { x: cx, y: H - 8, 'text-anchor': 'middle', class: 'axis-text' });
    t.textContent = label;
    svg.append(t);

    const top = y(item.amount);
    const bar = svgEl('rect', {
      x: cx - barW / 2, y: top, width: barW, height: Math.max(0, m.t + ih - top), rx: 3, class: 'bar-gain'
    });
    const tip = svgEl('title');
    tip.textContent = `${label} ${yy}: ${fmtEur(item.amount)}`;
    bar.append(tip);
    svg.append(bar);

    if (item.amount > 0){
      const v = svgEl('text', { x: cx, y: top - 4, 'text-anchor': 'middle', class: 'bar-value' });
      v.textContent = Math.round(item.amount);
      svg.append(v);
    }
  });

  $('gainsChart').replaceChildren(svg);
}

function renderPerformance(p){
  const mins = p.avgDeliveryMinutes;
  if (mins === null) $('avgDelivery').textContent = '–';
  else if (mins >= 60) $('avgDelivery').textContent = `${Math.floor(mins / 60)}h ${mins % 60}min`;
  else $('avgDelivery').textContent = `${mins} min`;

  $('rtoRate').textContent = fmtPct(p.rtoRatePct);
  $('rtoText').textContent = `${p.rtoOrders} of ${p.totalOrders} orders`;
}

async function loadDashboard(){
  const d = await api('dashboard');
  renderUsers(d.users);
  renderDonut(d.routes);
  renderFleet(d.fleet, d.couriers);
  renderRevenue(d.revenue);
  renderTasks(d.tasks);
  renderTripsChart(d.trips);
  renderStatusBars(d.orders);
  renderGainsChart(d.revenue.byMonth);
  renderVehicleBars(d.fleet.vehiclesByType);
  renderPerformance(d.performance);
}

/* ---------- 4. Pending approvals (staff and admin accounts) ---------- */
const STATUS_LABEL = { pending: 'Pending', approved: 'Approved', rejected: 'Rejected' };
const ROLE_LABEL = { staff: 'Staff', admin: 'Admin' };

let approvals = [];
let deciding = false;

async function decide(a, status){
  if (deciding) return;                       // ignore double clicks while the server answers
  deciding = true;
  try {
    await api('decide', { method: 'POST', body: { user_id: a.user_id, status } });
    await Promise.all([loadApprovals(), loadDashboard()]);

    const role = ROLE_LABEL[a.role] || a.role;
    if (status === 'approved') toast(`${a.name} approved as ${role}`);
    else if (status === 'rejected') toast(`${a.name} was rejected`);
    else toast(`Decision for ${a.name} undone`);
  } catch (e) {
    toast(e.message, true);
  } finally {
    deciding = false;
  }
}

function renderApprovals(){
  const body = $('approvalsBody');
  body.replaceChildren();

  const pending = approvals.filter(a => a.account_status === 'pending').length;
  $('pendingCount').textContent = `${pending} pending`;

  if (!approvals.length){
    body.append(el('tr', {}, el('td', { class: 'empty', colspan: '6' }, 'No pending approvals.')));
    return;
  }

  approvals.forEach(a => {
    const status = a.account_status;

    const actions = el('div', { class: 'actions' });
    if (status === 'pending'){
      actions.append(
        el('button', { class: 'btn', type: 'button', 'aria-label': `Approve ${a.name}`,
          onclick: () => decide(a, 'approved') }, 'Approve'),
        el('button', { class: 'btn btn-red', type: 'button', 'aria-label': `Reject ${a.name}`,
          onclick: () => decide(a, 'rejected') }, 'Reject')
      );
    } else {
      actions.append(
        el('button', { class: 'btn btn-ghost', type: 'button', 'aria-label': `Undo decision for ${a.name}`,
          onclick: () => decide(a, 'pending') }, 'Undo')
      );
    }

    body.append(el('tr', {},
      el('td', {}, a.name),
      el('td', {}, a.email),
      el('td', {}, ROLE_LABEL[a.role] || a.role),
      el('td', {}, formatDate(a.created_at)),
      el('td', {}, el('span', { class: `status status-${status}` }, STATUS_LABEL[status] || status)),
      el('td', {}, actions)
    ));
  });
}

async function loadApprovals(){
  approvals = await api('approvals');
  renderApprovals();
}

/* ---------- 5. Edit personal information ---------- */
let profile = { name: '', email: '', phone: '', nif: '' };

function renderProfile(){
  const first = profile.name.trim().split(/\s+/)[0] || 'Admin';
  $('greeting').textContent = `Hello ${first}!`;
  $('avatarInitial').textContent = first.charAt(0).toUpperCase();
}

async function loadProfile(){
  profile = await api('profile');
  renderProfile();
}

// Portuguese NIF: 9 digits, valid first digits and mod-11 check digit
// (api/admin.php checks the same rule again)
function isValidNif(nif){
  if (!/^\d{9}$/.test(nif)) return false;
  if (!/^(1|2|3|5|6|8|9|45|70|71|72|74|75|77|78|79)/.test(nif)) return false;
  let sum = 0;
  for (let i = 0; i < 8; i++) sum += Number(nif[i]) * (9 - i);
  let check = 11 - (sum % 11);
  if (check >= 10) check = 0;
  return check === Number(nif[8]);
}

let phoneField = null;

const validators = {
  name(v){
    if (!v) return 'Enter your full name.';
    if (v.length < 3) return 'The name needs at least 3 characters.';
    if (/\d/.test(v)) return 'The name cannot contain numbers.';
    return '';
  },
  email(v){
    if (!v) return 'Enter your email address.';
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v)) return 'Enter a valid email, like name@example.com.';
    return '';
  },
  phone(v){
    if (!v) return 'Enter your phone number.';
    if (phoneField && !phoneField.isValidNumberPrecise()) return 'Enter a valid number for the selected country.';
    return '';
  },
  nif(v){
    if (!v) return 'Enter your NIF.';
    if (!/^\d+$/.test(v)) return 'The NIF must contain only digits.';
    if (v.length !== 9) return 'The NIF must have exactly 9 digits.';
    if (!isValidNif(v)) return 'This NIF is not valid. Check the digits.';
    return '';
  },
  password(v){
    if (!v) return '';                                   // optional
    if (v.length < 8 || !/[A-Za-z]/.test(v) || !/\d/.test(v)) return 'Use at least 8 characters, with letters and numbers.';
    return '';
  },
  confirm(v, all){
    if (all.password && !v) return 'Confirm the new password.';
    if (all.password && v !== all.password) return 'The passwords do not match.';
    return '';
  }
};

const fieldId = name => 'pf' + name.charAt(0).toUpperCase() + name.slice(1);

function readValues(){
  const values = {};
  for (const name of Object.keys(validators)){
    const raw = $(fieldId(name)).value;
    values[name] = (name === 'password' || name === 'confirm') ? raw : raw.trim();
  }
  return values;
}

function showError(name, message){
  const input = $(fieldId(name));
  const error = $(fieldId(name) + 'Error');
  error.textContent = message;
  input.setAttribute('aria-invalid', message ? 'true' : 'false');
  if (message) input.setAttribute('aria-describedby', error.id);
  else input.removeAttribute('aria-describedby');
}

function validateField(name){
  const values = readValues();
  const message = validators[name](values[name], values);
  showError(name, message);
  return message;
}

function validateForm(){
  return Object.keys(validators).filter(name => validateField(name));
}

function setupProfileForm(){
  phoneField = setupPhone($('pfPhone'));
  const dialog = $('profileDialog');
  const form = $('profileForm');
  const alertBox = $('formAlert');
  let saving = false;

  function fillForm(){
    $('pfName').value = profile.name;
    $('pfEmail').value = profile.email;
    if (phoneField) phoneField.setNumber(profile.phone);
    else $('pfPhone').value = profile.phone;
    $('pfNif').value = profile.nif;
    $('pfPassword').value = '';
    $('pfConfirm').value = '';
    Object.keys(validators).forEach(n => showError(n, ''));
    alertBox.hidden = true;
  }

  $('profileBtn').addEventListener('click', () => {
    fillForm();
    dialog.showModal();
    $('pfName').focus();
  });

  dialog.querySelectorAll('[data-close]').forEach(b => {
    b.addEventListener('click', () => dialog.close());
  });

  // Validate when the user leaves a field; clear the error as they fix it
  Object.keys(validators).forEach(name => {
    const input = $(fieldId(name));
    input.addEventListener('blur', () => validateField(name));
    input.addEventListener('input', () => {
      if (name === 'nif') input.value = input.value.replace(/\D/g, '');
      if (input.getAttribute('aria-invalid') === 'true') validateField(name);
    });
  });

  form.addEventListener('submit', async e => {
    e.preventDefault();                       // empty/invalid fields never get submitted
    if (saving) return;
    const invalid = validateForm();

    if (invalid.length){
      alertBox.textContent = invalid.length === 1
        ? 'Fix 1 field before saving your changes.'
        : `Fix ${invalid.length} fields before saving your changes.`;
      alertBox.hidden = false;
      $(fieldId(invalid[0])).focus();
      toast('Some fields need your attention', true);
      return;
    }

    const v = readValues();
    saving = true;
    try {
      profile = await api('profile', {
        method: 'POST',
        body: {
          name: v.name,
          email: v.email,
          phone: phoneField ? phoneField.getNumber() : v.phone.replace(/\s+/g, ''),
          nif: v.nif,
          password: v.password
        }
      });
      renderProfile();
      dialog.close();
      toast(v.password ? 'Profile and password saved' : 'Profile saved');
    } catch (err) {
      alertBox.textContent = err.message;      // the server checks everything again
      alertBox.hidden = false;
      toast(err.message, true);
    } finally {
      saving = false;
    }
  });

  // Close when clicking the dimmed backdrop
  dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });
}

/* ---------- 6. Order pricing ---------- */
const PRICE_FIELDS = [
  { name: 'fee_base', input: 'prFeeBase', label: 'base fee' },
  { name: 'rate_km',  input: 'prRateKm',  label: 'rate per km' },
  { name: 'rate_kg',  input: 'prRateKg',  label: 'rate per kg' }
];

// "2,5" and "2.5" both work
function readRate(id){
  const raw = $(id).value.trim().replace(',', '.');
  if (raw === '' || !/^\d+(\.\d{1,2})?$/.test(raw)) return null;
  const n = Number(raw);
  return n <= 10000 ? n : null;
}

// Same formula as the spec (and PricingService.php), with the spec's example order
function updatePricingExample(){
  const fee = readRate('prFeeBase'), km = readRate('prRateKm'), kg = readRate('prRateKg');
  const out = $('pricingExample');
  const price = (fee === null || km === null || kg === null)
    ? '–'
    : fmtEur(fee + 15 * km + Math.max(3, 0.02 * 200) * kg);
  out.replaceChildren('Example order: 15 km, 3 kg, 0.02 m³ = ', el('b', {}, price));
}

function fillPricing(p){
  $('prFeeBase').value = Number(p.fee_base).toFixed(2);
  $('prRateKm').value = Number(p.rate_km).toFixed(2);
  $('prRateKg').value = Number(p.rate_kg).toFixed(2);
  PRICE_FIELDS.forEach(f => { $(f.input + 'Error').textContent = ''; $(f.input).setAttribute('aria-invalid', 'false'); });
  updatePricingExample();
}

async function loadPricing(){
  fillPricing(await api('pricing'));
}

function setupPricingForm(){
  const form = $('pricingForm');
  let saving = false;

  PRICE_FIELDS.forEach(f => $(f.input).addEventListener('input', updatePricingExample));

  form.addEventListener('submit', async e => {
    e.preventDefault();
    if (saving) return;

    const body = {};
    let firstInvalid = null;
    PRICE_FIELDS.forEach(f => {
      const value = readRate(f.input);
      const input = $(f.input);
      const error = $(f.input + 'Error');
      if (value === null){
        error.textContent = `Enter the ${f.label} as a number, like 2.50 (max 2 decimals).`;
        input.setAttribute('aria-invalid', 'true');
        firstInvalid = firstInvalid || input;
      } else {
        error.textContent = '';
        input.setAttribute('aria-invalid', 'false');
        body[f.name] = value;
      }
    });
    if (firstInvalid){
      firstInvalid.focus();
      toast('Some fields need your attention', true);
      return;
    }

    saving = true;
    try {
      fillPricing(await api('pricing', { method: 'POST', body }));
      toast('Prices saved');
    } catch (err) {
      toast(err.message, true);
    } finally {
      saving = false;
    }
  });
}

/* ---------- 7. CSV import (export buttons are plain links to api/csv.php) ---------- */
// Messages: "items" is an optional list of lines (one error per line)
function csvShow(type, text, items){
  const msg = $('csvMsg');
  msg.className = 'csv-msg ' + type;
  msg.replaceChildren(document.createTextNode(text));
  if (items && items.length){
    const ul = document.createElement('ul');
    items.forEach(item => {
      const li = document.createElement('li');
      li.textContent = item;                 // textContent: never inject server text as HTML
      ul.appendChild(li);
    });
    msg.appendChild(ul);
  }
  msg.hidden = false;
}

function setupImport(){
  const btn = $('csvImportBtn');
  const msg = $('csvMsg');

  btn.addEventListener('click', async () => {
    const fileInput = $('csvFile');
    const table = $('csvTable').value;
    const file = fileInput.files[0];

    if (!file){
      csvShow('err', 'Choose a .csv file first.');
      return;
    }

    const body = new FormData();
    body.append('file', file);

    btn.disabled = true;
    msg.hidden = true;
    try {
      const res = await fetch('../api/csv.php?action=import&table=' + encodeURIComponent(table), {
        method: 'POST',
        credentials: 'same-origin',
        body
      });
      if (res.status === 401) throw sessionExpired();
      const json = await res.json();

      if (json.ok){
        const n = json.data.imported;
        csvShow('ok', n + (n === 1 ? ' row' : ' rows') + ' imported (' + table + ').');
        fileInput.value = '';
        toast('CSV imported: ' + n + ' row(s)');
        // imported users and orders change the numbers on this page
        Promise.all([loadDashboard(), loadApprovals()]).catch(() => {});
      } else {
        const lines = String(json.error).split(' | ');   // the server joins errors with " | "
        csvShow('err', lines.length > 1
          ? 'Import failed, nothing was saved. Fix these lines and try again:'
          : 'Import failed, nothing was saved.', lines);
      }
    } catch (e) {
      if (e.message !== 'Session expired') csvShow('err', 'Could not reach the server.');
    } finally {
      btn.disabled = false;
    }
  });
}

/* ---------- Init ---------- */
async function init(){
  setupProfileForm();
  setupPricingForm();
  setupImport();

  const results = await Promise.allSettled([loadProfile(), loadDashboard(), loadApprovals(), loadPricing()]);
  const failed = results.find(r => r.status === 'rejected');
  if (failed && failed.reason && failed.reason.message !== 'Session expired'){
    toast(failed.reason.message, true);
  }
}

init();
