// Mobile menu
const menuToggle=document.getElementById('menuToggle'),mainNav=document.getElementById('mainNav');
menuToggle.addEventListener('click',()=>{const o=mainNav.classList.toggle('open');menuToggle.setAttribute('aria-expanded',String(o));});

// Logged in? Ask the server (api/me.php) – the PHP session is the real login.
// The browser copy in sessionStorage (read by auth.js) is kept in sync with it,
// so the pages never disagree about who is logged in.
const AREA_PAGES={client:'client.html',courier:'CourierPage.html',staff:'StaffPage.html',admin:'admin.html'};
function clearBrowserLogin(){['cmsRole','cmsName','cmsEmail'].forEach(k=>sessionStorage.removeItem(k));}
fetch('../api/me.php')
  .then(res=>res.json())
  .then(json=>{
    if(!json.ok){clearBrowserLogin();return;}
    const me=json.data;
    sessionStorage.setItem('cmsRole',me.role);sessionStorage.setItem('cmsName',me.name);sessionStorage.setItem('cmsEmail',me.email);
    document.getElementById('authHello').textContent='Hello '+me.name.split(' ')[0];
    document.getElementById('myArea').href=AREA_PAGES[me.role]||'client.html';
    document.getElementById('authLinks').hidden=true;
    document.getElementById('accountLinks').hidden=false;
  })
  .catch(()=>{/* server down: keep Login/Register */});
document.getElementById('logoutBtn').addEventListener('click',()=>{
  fetch('../api/logout.php',{method:'POST'}).catch(()=>{}).then(()=>{clearBrowserLogin();location.reload();});
});

// Search: an order number goes to tracking, words go to the page they belong to
const SEARCH_PAGES=[
  {url:'#trackTitle',words:['track','tracking','shipment','status']},
  {url:'client.html',words:['ship','send','parcel','order','client','map','coordinates']},
  {url:'#services',words:['service','services','delivery','vehicle','how','works','proof']},
  {url:'login.html',words:['login','log in','sign in','account','password']},
  {url:'login.html#register',words:['register','sign up','create']},
  {url:'CourierPage.html',words:['courier','couriers','driver','cockpit']},
  {url:'StaffPage.html',words:['staff','approval','approvals','insurance','inspection']},
  {url:'admin.html',words:['admin','dashboard','statistics','kpi']},
  {url:'TeamPage.html',words:['team','about','members','students','group']},
  {url:'support.html',words:['support','help','contact','faq','question']},
  {url:'HomePage.html',words:['home','start']}
];
const searchInput=document.getElementById('searchInput'),searchMsg=document.getElementById('searchMsg');
searchInput.addEventListener('input',()=>{searchMsg.textContent='';});
document.getElementById('searchForm').addEventListener('submit',e=>{
  e.preventDefault();
  const term=searchInput.value.trim().toLowerCase();
  if(term==='')return;
  if(/^#?\d{1,10}$/.test(term)){
    trackInput.value=term;
    document.getElementById('trackForm').requestSubmit();
    document.getElementById('trackTitle').scrollIntoView();
    return;
  }
  const page=term.length>=3&&SEARCH_PAGES.find(p=>p.words.some(w=>w.startsWith(term)||term.includes(w)));
  if(page)location.href=page.url;
  else searchMsg.textContent='Nothing found for "'+searchInput.value.trim()+'".';
});

// Reduced motion: stop the background dot
const reduceMotion=matchMedia('(prefers-reduced-motion:reduce)').matches;
if(reduceMotion){const s=document.getElementById('routeSvg');if(s.pauseAnimations)s.pauseAnimations();}

// Tracking: asks the server (api/track.php). Anyone sees the status only;
// the client who owns the order also gets a link to the full details.
const trackResult=document.getElementById('trackResult'),tlFill=document.getElementById('tlFill'),
      tlSteps=[...document.querySelectorAll('.tl-steps li')],trackBtn=document.querySelector('.track-row button'),
      trackInput=document.getElementById('trackingNumber'),trackRow=document.querySelector('.track-row'),
      trackMsg=document.getElementById('trackMsg'),trackStatus=document.getElementById('trackStatus'),
      trackMore=document.getElementById('trackMore');
let tlTimers=[];

function resetTracking(){
  tlTimers.forEach(clearTimeout);tlTimers=[];
  tlSteps.forEach(li=>li.className='');tlFill.style.width='0%';
  trackStatus.textContent='';trackMore.textContent='';trackBtn.textContent='Track';
}
function trackError(text){
  resetTracking();
  trackResult.classList.remove('show');
  trackMsg.textContent=text;
  trackRow.classList.add('invalid');
  trackInput.setAttribute('aria-invalid','true');
  trackInput.focus();
}
trackInput.addEventListener('input',()=>{
  trackMsg.textContent='';
  trackRow.classList.remove('invalid');
  trackInput.removeAttribute('aria-invalid');
});

function showMoreLink(order){
  const a=document.createElement('a');
  if(order.is_owner){a.href='order.html?id='+order.order_id;a.textContent='See where it is on the map';}
  else if(!order.logged_in){a.href='login.html?role=client&next='+encodeURIComponent('order.html?id='+order.order_id);a.textContent='Is this your order? Log in to see full details';}
  else{
    // logged in with another account: let them switch to the right one
    a.href='login.html?role=client&next='+encodeURIComponent('order.html?id='+order.order_id);
    a.textContent='Log in with the account that placed this order';
    trackMore.replaceChildren('Not your order? ',a,' to see more.');
    return;
  }
  trackMore.replaceChildren(a);
}

document.getElementById('trackForm').addEventListener('submit',e=>{
  e.preventDefault();
  const value=trackInput.value.trim();
  if(value===''){trackError('Please enter your order number.');return;}
  if(!/^#?\d{1,10}$/.test(value)){trackError('Order numbers only have digits, for example #4.');return;}
  const id=value.replace('#','');

  trackInput.dispatchEvent(new Event('input'));
  resetTracking();
  trackBtn.textContent='Tracking…';
  fetch('../api/track.php?id='+encodeURIComponent(id))
    .then(res=>res.json())
    .then(json=>{
      if(!json.ok){trackError(json.error);return;}
      const order=json.data,stage=order.stage,at=(ms,fn)=>tlTimers.push(setTimeout(fn,ms));
      const finish=()=>{trackStatus.textContent='Order #'+order.order_id+': '+order.status;trackBtn.textContent='Track';showMoreLink(order);};
      trackResult.classList.add('show');
      if(stage<0){finish();return;} // waiting for payment/courier, cancelled or on hold: no step lit
      at(150,()=>tlSteps[0].classList.add('on'));
      if(stage>=1)at(1000,()=>{tlSteps[0].className='done';tlSteps[1].classList.add('on');tlFill.style.width='50%';});
      if(stage>=2)at(2100,()=>{tlSteps[1].className='done';tlSteps[2].classList.add('on');tlFill.style.width='100%';});
      if(stage===2)at(3100,()=>{tlSteps[2].className='done';finish();});
      else at(stage===1?1500:500,finish);
    })
    .catch(()=>trackError('Could not reach the server. Try again in a moment.'));
});

// Public numbers from the database (api/public-stats.php), then the count-up animation
const counters=document.querySelectorAll('[data-count]');
function animateCount(el){
  const target=Number(el.dataset.count),duration=2400,start=performance.now();
  (function tick(now){
    const p=Math.min((now-start)/duration,1),eased=1-Math.pow(1-p,3);
    el.textContent=Math.round(target*eased).toLocaleString('en-US');
    if(p<1)requestAnimationFrame(tick);
  })(start);
}
fetch('../api/public-stats.php')
  .then(res=>res.json())
  .then(json=>{
    if(!json.ok)return;
    const st=json.data,types=Object.entries(st.vehicles);
    document.getElementById('statRoutes').dataset.count=st.routes_today;
    document.getElementById('statCouriers').dataset.count=st.couriers;
    document.getElementById('statVehicles').dataset.count=types.reduce((sum,[,n])=>sum+n,0);
    document.getElementById('statTypes').textContent=types.map(([t,n])=>n+' '+t).join(' · ');
    counters.forEach(c=>{if(reduceMotion)c.textContent=Number(c.dataset.count).toLocaleString('en-US');else animateCount(c);});
  })
  .catch(()=>counters.forEach(c=>{c.textContent='–';}));

// Scroll reveal
const reveals=document.querySelectorAll('.reveal');
if('IntersectionObserver' in window){
  const ro=new IntersectionObserver((es,o)=>es.forEach(e=>{if(e.isIntersecting){e.target.classList.add('visible');o.unobserve(e.target);}}),{threshold:.15});
  reveals.forEach(el=>ro.observe(el));
}else{reveals.forEach(el=>el.classList.add('visible'));}


// ---------- AI chat assistant (bottom right) ----------
// Talks only to our server (api/chat.php); the AI key never reaches the browser.
// The conversation is kept for this tab only (sessionStorage).
(function () {
  const toggle = document.getElementById('chatToggle');
  const panel = document.getElementById('chatPanel');
  const log = document.getElementById('chatLog');
  const form = document.getElementById('chatForm');
  const input = document.getElementById('chatInput');
  const sendBtn = form.querySelector('button');
  const KEY = 'cmsChat';
  let history = [];
  try { history = JSON.parse(sessionStorage.getItem(KEY)) || []; } catch (e) { history = []; }

  function add(role, text, extraClass) {
    const div = document.createElement('div');
    div.className = 'chat-msg ' + (role === 'user' ? 'user' : 'bot') + (extraClass ? ' ' + extraClass : '');
    div.textContent = text; // text only, never HTML
    log.appendChild(div);
    log.scrollTop = log.scrollHeight;
    return div;
  }
  function save() {
    try { sessionStorage.setItem(KEY, JSON.stringify(history.slice(-20))); } catch (e) { /* ignore */ }
  }
  function open(show) {
    panel.hidden = !show;
    toggle.setAttribute('aria-expanded', String(show));
    if (show) input.focus();
  }

  add('assistant', 'Hi! I can help with prices, sending a parcel or tracking an order (for example #4).');
  history.forEach(function (m) { add(m.role, m.content); });

  toggle.addEventListener('click', function () { open(panel.hidden); });
  document.getElementById('chatClose').addEventListener('click', function () { open(false); toggle.focus(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) open(false); });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    const text = input.value.trim();
    if (text === '') return;
    input.value = '';
    add('user', text);
    history.push({ role: 'user', content: text });
    save();

    const typing = add('assistant', 'Typing…', 'typing');
    sendBtn.disabled = true;
    fetch('../api/chat.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ messages: history.slice(-10) })
    })
      .then(function (res) { return res.json(); })
      .then(function (json) {
        typing.remove();
        const reply = json.ok ? json.data.reply : json.error;
        add('assistant', reply);
        if (json.ok) { history.push({ role: 'assistant', content: reply }); save(); }
      })
      .catch(function () {
        typing.remove();
        add('assistant', 'Sorry, I cannot reach the server right now.');
      })
      .then(function () { sendBtn.disabled = false; input.focus(); });
  });
})();
