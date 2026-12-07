/* =========================================================
   CMS – routes.js: WP2 route pooling on CourierPage.html.
   Talks to api/routes.php. Needs Leaflet loaded first.

   The checks done here (weight/volume against the vehicle) only give the courier
   instant feedback. The server checks everything again, because the browser
   can be bypassed – the backend is the one that decides.
   ========================================================= */

(() => {
  'use strict';

  const API = '../api/routes.php';
  const $ = id => document.getElementById(id);
  const section = $('poolSection');
  if (!section || !window.L) return;

  let data = null;            // last answer of GET routes.php
  const selected = new Set(); // order_ids ticked by the courier
  let shownRouteId = null;    // pooled route drawn on the map (null = preview)
  let previewTimer = null, previewReq = 0;
  let armedSplit = null, armedTimer = null; // route waiting for the 2nd click on Split

  /* ---------- Server ---------- */
  async function api(method, body){
    try {
      const res = await fetch(API, {
        method, credentials:'same-origin',
        headers: body ? { 'Content-Type':'application/json' } : {},
        body: body ? JSON.stringify(body) : undefined
      });
      return await res.json();
    } catch (e) {
      return { ok:false, error:'Could not reach the server. Is XAMPP running?' };
    }
  }

  /* ---------- Small helpers ---------- */
  const fmtKg = n => (Math.round(n * 100) / 100).toLocaleString('en-US') + ' kg';
  const fmtM3 = n => (Math.round(n * 1000) / 1000).toLocaleString('en-US') + ' m³';
  const coordText = c => `${c[0].toFixed(4)}, ${c[1].toFixed(4)}`;

  function el(tag, props = {}, ...children){
    const node = document.createElement(tag);
    for (const [k, v] of Object.entries(props)){
      if (k === 'class') node.className = v;
      else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
      else if (k in node && typeof v === 'boolean') node[k] = v;
      else node.setAttribute(k, v);
    }
    node.append(...children.filter(c => c !== null && c !== undefined));
    return node;
  }

  function msg(text, type = 'error'){
    const m = $('poolMsg');
    m.textContent = text || '';
    m.className = 'msg' + (text ? ' show ' + type : '');
  }

  function notify(text){
    if (typeof window.toast === 'function') window.toast(text); else msg(text, 'success');
  }

  // Street names from OpenStreetMap (reuses courier.js placeName), one at a time and cached,
  // so we respect Nominatim's limit of one request per second.
  const names = new Map();
  const nameQueue = [];
  let naming = false;
  function placeLabel(c, onReady){
    const key = coordText(c);
    if (names.has(key)) return names.get(key);
    if (typeof window.placeName === 'function'){
      names.set(key, key);
      nameQueue.push({ c, key, onReady });
      runNames();
    }
    return key;
  }
  async function runNames(){
    if (naming) return;
    naming = true;
    while (nameQueue.length){
      const { c, key, onReady } = nameQueue.shift();
      try { names.set(key, await window.placeName(c)); onReady && onReady(); } catch (e) { /* keep coords */ }
      await new Promise(r => setTimeout(r, 1100));
    }
    naming = false;
  }

  /* ---------- Map ---------- */
  const map = L.map('poolMap', { scrollWheelZoom:false }).setView([41.1780, -8.5980], 12);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
  }).addTo(map);
  const layer = L.layerGroup().addTo(map);

  const marker = (latlng, text, cls, title) => L.marker(latlng, {
    title,
    icon: L.divIcon({ className:'pool-marker', html:`<span class="stop-num ${cls}">${text}</span>`, iconSize:[26, 26], iconAnchor:[13, 13] })
  });

  function clearMap(text){
    layer.clearLayers();
    $('poolStops').replaceChildren();
    $('poolSummary').textContent = text;
    if (data && data.start) map.setView([data.start.lat, data.start.lng], 12);
  }

  // route = answer of preview/pool, or one of data.routes
  function drawRoute(route){
    layer.clearLayers();
    const start = [data.start.lat, data.start.lng];
    L.polyline(route.geometry, { color:'#14284b', weight:5, opacity:.85, dashArray: route.road ? null : '8 8' }).addTo(layer);
    marker(start, 'S', 'start', 'Your position (last drop-off)').addTo(layer);
    route.stops.forEach(s => {
      const what = s.type === 'pickup' ? 'Pickup' : 'Drop-off';
      marker([s.lat, s.lng], s.n, s.type, `${s.n}. ${what} #${s.order_id}`).addTo(layer);
    });
    map.fitBounds(L.latLngBounds([start, ...route.stops.map(s => [s.lat, s.lng])]), { padding:[30, 30] });

    // Summary line
    const sum = $('poolSummary');
    sum.replaceChildren(
      el('b', {}, `${route.km.toLocaleString('en-US')} km`), ' · ~', el('b', {}, `${route.minutes} min`),
      ` · ${route.stops.length} stops · ${route.vehicle ? route.vehicle.model : ''} · ${fmtKg(route.load.weight_kg)}, ${fmtM3(route.load.volume_m3)}`
    );
    if (!route.road){
      sum.append(el('br'), el('span', { class:'warn' }, 'Road route unavailable (OSRM): straight lines between stops.'));
    }

    // Stop list
    const list = $('poolStops');
    const render = () => {
      list.replaceChildren(...route.stops.map(s => el('li', {},
        el('span', { class:`stop-num ${s.type}`, 'aria-hidden':'true' }, String(s.n)),
        el('span', {}, el('b', {}, `${s.type === 'pickup' ? 'Pickup' : 'Drop-off'} #${s.order_id}`), ' ',
          el('small', {}, placeLabel([s.lat, s.lng], () => { if (list.isConnected) render(); })))
      )));
    };
    render();
  }

  /* ---------- What will be on the route (mirror of the server rules) ---------- */
  function plan(){
    const open = data.orders;
    if (selected.size === 0) return { orders:[] };

    const chosen = open.filter(o => selected.has(o.order_id));
    const involved = [...new Set(chosen.map(o => o.route_id))];
    const started = [...new Set(chosen.filter(o => o.route_status === 'in_progress').map(o => o.route_id))];
    if (started.length > 1) return { error:'Only one of the chosen orders can be on a route that already started.', orders:[] };

    const target = started.length ? started[0] : Math.min(...involved);
    const orders = open.filter(o => selected.has(o.order_id) || o.route_id === target);
    const load = orders.reduce((t, o) => ({ kg:t.kg + o.weight_kg, m3:t.m3 + o.volume_m3 }), { kg:0, m3:0 });
    const lockedVehicle = started.length ? open.find(o => o.route_id === target).vehicle_id : null;
    return { orders, load, target, lockedVehicle };
  }

  const fits = (v, load) => v.usable && load.kg <= v.max_kg + 1e-9 && load.m3 <= v.max_m3 + 1e-9;

  /* ---------- Render the left side ---------- */
  function renderOrders(){
    const list = $('poolOrders');
    if (!data.orders.length){
      list.replaceChildren(el('li', { class:'pool-empty' }, 'No accepted orders yet. Accept delivery requests and they appear here.'));
      return;
    }
    list.replaceChildren(...data.orders.map(o => {
      const pickedUp = o.status === 'in_progress';
      const id = 'poolOrder' + o.order_id;
      const tag = o.route_status === 'in_progress'
        ? el('span', { class:'pool-tag started' }, `route #${o.route_id} · started`)
        : el('span', { class:'pool-tag' }, `route #${o.route_id}`);
      const label = el('small', {}, '');
      const updateLabel = () => {
        label.textContent = `${placeLabel(o.origin, updateLabel)} → ${placeLabel(o.dest, updateLabel)}`;
      };
      updateLabel();
      return el('li', { 'data-id': String(o.order_id) },
        el('label', { for:id },
          el('input', {
            type:'checkbox', id,
            checked: selected.has(o.order_id),
            onchange: e => { e.target.checked ? selected.add(o.order_id) : selected.delete(o.order_id); onSelectionChange(); }
          }),
          el('span', { class:'pool-order' },
            el('strong', {}, `#${o.order_id}`), tag,
            el('span', { class:'pool-tag auto pool-auto', hidden:true }, 'included: same route'),
            el('small', {}, `${fmtKg(o.weight_kg)} · ${fmtM3(o.volume_m3)}${pickedUp ? ' · picked up: tick it to add other orders to this route' : ''}`),
            label
          )
        )
      );
    }));
  }

  function renderVehicles(p){
    const sel = $('poolVehicle');
    const keep = sel.value;
    const load = p.load || { kg:0, m3:0 };
    sel.replaceChildren(el('option', { value:'' }, '— Choose a vehicle —'), ...data.vehicles.map(v => el('option', {
      value: String(v.vehicle_id),
      disabled: !v.usable
    }, `${v.model} (${v.type}) · max ${fmtKg(v.max_kg)}, ${fmtM3(v.max_m3)}${v.usable ? '' : ' · not usable'}`)));

    const hint = $('poolVehicleHint');
    if (p.lockedVehicle){
      sel.value = String(p.lockedVehicle);
      sel.disabled = true;
      hint.textContent = 'This route already started, so it keeps its vehicle (the parcels are inside it).';
      return;
    }
    sel.disabled = false;
    const current = data.vehicles.find(v => String(v.vehicle_id) === keep);
    if (current && fits(current, load)){
      sel.value = keep;
      hint.textContent = '';
    } else {
      // smallest vehicle that can carry everything (the list comes sorted by capacity)
      const best = data.vehicles.find(v => fits(v, load));
      sel.value = best ? String(best.vehicle_id) : keep;
      hint.textContent = best && p.orders.length ? `Suggested: the smallest vehicle that fits (${best.model}).` : '';
    }
  }

  function renderCapacity(p){
    const v = data.vehicles.find(x => String(x.vehicle_id) === $('poolVehicle').value);
    const load = p.load || { kg:0, m3:0 };
    const bar = (textId, barId, value, max, fmt) => {
      const pct = max ? value / max * 100 : 0;
      $(textId).textContent = max ? `${fmt(value)} / ${fmt(max)}` : fmt(value);
      const b = $(barId);
      b.style.width = Math.min(pct, 100) + '%';
      b.className = pct > 100 ? 'over' : pct > 85 ? 'near' : '';
      b.closest('.cap-row').classList.toggle('over', pct > 100);
    };
    bar('capKgText', 'capKgBar', load.kg, v ? v.max_kg : 0, fmtKg);
    bar('capM3Text', 'capM3Bar', load.m3, v ? v.max_m3 : 0, fmtM3);
    return v;
  }

  function renderPooledRoutes(){
    const box = $('poolRoutesBox');
    box.hidden = !data.routes.length;
    $('poolRoutes').replaceChildren(...data.routes.map(r => {
      // Two clicks to confirm (no browser dialog). The "armed" route is kept outside the
      // button, so a list refresh between the two clicks does not lose it.
      const split = el('button', { type:'button', class:'btn btn-light' }, armedSplit === r.route_id ? 'Confirm?' : 'Split');
      split.addEventListener('click', async () => {
        if (armedSplit !== r.route_id){
          armedSplit = r.route_id;
          clearTimeout(armedTimer);
          armedTimer = setTimeout(() => { armedSplit = null; renderPooledRoutes(); }, 3000);
          renderPooledRoutes();
          return;
        }
        clearTimeout(armedTimer);
        armedSplit = null;
        split.disabled = true;
        const res = await api('POST', { action:'split', route_id:r.route_id });
        if (!res.ok){ msg(res.error); renderPooledRoutes(); return; }
        notify(`Route #${r.route_id} split: ${res.data.moved_orders} order(s) back on their own route`);
        shownRouteId = null;
        await load();
      });
      return el('li', { class: r.route_id === shownRouteId ? 'shown' : '' },
        el('span', {}, el('b', {}, `Route #${r.route_id}`), ` · ${r.orders.length} orders`,
          el('small', {}, `${r.vehicle ? r.vehicle.model : '—'} · ${r.km} km · ${r.status === 'in_progress' ? 'started' : 'not started'}`)),
        el('button', { type:'button', class:'btn btn-blue', onclick: () => showRoute(r.route_id) }, 'Show'),
        split
      );
    }));
  }

  function showRoute(routeId){
    const r = data.routes.find(x => x.route_id === routeId);
    if (!r) return;
    shownRouteId = routeId;
    drawRoute(r);
    renderPooledRoutes();
  }

  // An order that is not ticked but goes on the route anyway (it is already on the receiving
  // route) gets a note, so the courier sees exactly what the totals include.
  function markIncluded(p){
    const ids = new Set((p.orders || []).map(o => o.order_id));
    document.querySelectorAll('#poolOrders li[data-id]').forEach(li => {
      const id = Number(li.dataset.id);
      const note = li.querySelector('.pool-auto');
      note.hidden = !(ids.has(id) && !selected.has(id));
    });
  }

  /* ---------- Reacting to the courier ---------- */
  function onSelectionChange(){
    msg('');
    const p = plan();
    renderVehicles(p);
    update(p);
  }

  function update(p = plan()){
    const v = renderCapacity(p);
    const button = $('poolCombine');
    button.disabled = true;
    markIncluded(p);
    msg(''); // start clean: an old error must not stay next to a valid selection
    previewReq++; // any preview still on its way is now out of date
    clearTimeout(previewTimer);
    const invalid = text => { msg(text); clearMap('Fix the selection to see the route.'); };

    if (p.error){ invalid(p.error); return; }
    if (p.orders.length < 2){
      if (!shownRouteId) clearMap('Choose at least 2 orders to see the route.');
      return;
    }
    if (p.orders.length > data.max_orders){ invalid(`A route can have at most ${data.max_orders} orders.`); return; }
    if (!v){ msg('Choose a vehicle.', 'info'); clearMap('Choose a vehicle to see the route.'); return; }
    if (p.load.kg > v.max_kg + 1e-9){ invalid(`Too heavy for the ${v.model}: ${fmtKg(p.load.kg)} of ${fmtKg(v.max_kg)}. Remove an order or pick a larger vehicle.`); return; }
    if (p.load.m3 > v.max_m3 + 1e-9){ invalid(`Too bulky for the ${v.model}: ${fmtM3(p.load.m3)} of ${fmtM3(v.max_m3)}. Remove an order or pick a larger vehicle.`); return; }

    // Fits: ask the server for the itinerary (it validates again) – short delay so quick
    // clicks send one request instead of many.
    previewTimer = setTimeout(() => preview(v), 350);
  }

  async function preview(v){
    const req = previewReq;
    $('poolSummary').textContent = 'Planning the route…';
    const res = await api('POST', { action:'preview', order_ids:[...selected], vehicle_id:v.vehicle_id });
    if (req !== previewReq) return; // an older answer arriving late: ignore it
    if (!res.ok){ msg(res.error); clearMap('—'); return; }
    shownRouteId = null;
    renderPooledRoutes();
    drawRoute(res.data);
    $('poolCombine').disabled = false;
  }

  async function combine(){
    const button = $('poolCombine');
    button.disabled = true;
    const vehicleId = Number($('poolVehicle').value) || null;
    const res = await api('POST', { action:'pool', order_ids:[...selected], vehicle_id:vehicleId });
    if (!res.ok){ msg(res.error); button.disabled = false; return; }
    notify(`Route #${res.data.route_id}: ${res.data.orders.length} orders, ${res.data.km} km`);
    selected.clear();
    await load(res.data.route_id);
    msg(`Saved: orders ${res.data.orders.map(id => '#' + id).join(', ')} are now on route #${res.data.route_id} `
      + `(${res.data.vehicle.model}). It is in "Your pooled routes" below.`, 'success');
    // the cockpit above shows the next order of the route (the original function, so this
    // section is not reloaded again and the "Saved" message stays)
    if (typeof original === 'function') original();
  }

  /* ---------- Loading ---------- */
  async function load(showId = shownRouteId){
    const res = await api('GET');
    if (!res.ok){
      section.querySelector('.pool-card').replaceChildren(el('p', { class:'pool-empty' },
        'Route pooling needs the server: open this page through XAMPP and log in as a courier.'));
      return;
    }
    data = res.data;
    // forget ticks of orders that are no longer open
    const openIds = new Set(data.orders.map(o => o.order_id));
    [...selected].forEach(id => { if (!openIds.has(id)) selected.delete(id); });

    renderOrders();
    const p = plan();
    renderVehicles(p);
    renderPooledRoutes();
    if (showId && data.routes.some(r => r.route_id === showId)) showRoute(showId);
    else if (!selected.size && data.routes.length) showRoute(data.routes[0].route_id);
    else { shownRouteId = null; renderPooledRoutes(); }
    update(p);
  }

  $('poolCombine').addEventListener('click', combine);
  $('poolVehicle').addEventListener('change', () => { msg(''); update(); });

  // Refresh when an offer is accepted (dispatch.js calls this) or the courier comes back to the tab.
  const original = window.loadServerActiveOrder;
  if (typeof original === 'function'){
    window.loadServerActiveOrder = async (...args) => { const r = await original(...args); load(); return r; };
  }
  let lastFocus = Date.now();
  window.addEventListener('focus', () => { if (Date.now() - lastFocus > 5000){ lastFocus = Date.now(); load(); } });
  window.addEventListener('resize', () => map.invalidateSize());

  load();
})();
