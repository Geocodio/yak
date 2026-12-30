(() => {
  const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const calm = matchMedia('(prefers-reduced-motion: reduce)').matches, wait = ms => new Promise(done => setTimeout(done, calm ? 0 : ms));
  const player = $('.player'), stage = $('.stage'), slides = $$('.slide'); let at = -1, opener;
  const address = hash => { try { history.replaceState(null, '', hash); } catch { /* no address of its own inside a frame */ } };
  const parts = $$('.part'), partOf = id => $(`#about-${id}`), goTo = el => { el.scrollIntoView(); const h = $('h1,h2', el); h.tabIndex = -1; h.focus({preventScroll: true}); };

  const after = story => { const home = partOf(story); return home && parts[parts.indexOf(home) + 1]; };
  // The deeper slides
  function show(i) {
    at = i; const s = slides[i], d = s.dataset, same = slides.filter(x => x.dataset.story === d.story), n = same.indexOf(s), last = n === same.length - 1;
    slides.forEach((x, j) => { x.hidden = j !== i; }); s.scrollTop = 0; $('.head>b').textContent = d.name;
    $(`[data-open=${d.story}][data-at="${n}"]`).classList.add('seen');
    $('.segs').replaceChildren(...same.map((x, j) => { const b = document.createElement('button'); b.type = 'button'; b.className = j <= n ? 'past' : ''; b.setAttribute('aria-label', x.dataset.q); if (j === n) b.setAttribute('aria-current', 'step'); b.onclick = () => show(slides.indexOf(x)); return b; }));
    const then = after(d.story);
    $('[data-next]').textContent = last ? then ? `Back to the day, ${then.dataset.atTime}` : 'Back to the page' : same[n + 1].dataset.q; $('[data-back]').style.visibility = n ? '' : 'hidden';
    address(`#${d.story}/${n + 1}`); $('h2', s).focus({preventScroll: true});
  }
  function open(id, n = 0, from) { const same = slides.filter(s => s.dataset.story === id); if (!same.length) return; opener = from || $(`[data-open=${id}]`); document.body.classList.add('playing'); $$('body>:not(.player,script)').forEach(e => { e.inert = true; }); show(slides.indexOf(same[Math.min(Math.max(n, 0), same.length - 1)])); }
  function close(next) { document.body.classList.remove('playing'); $$('body>[inert]').forEach(e => { e.inert = false; }); at = -1; address('#'); if (next) goTo(next); else opener?.focus(); }
  function step(d) { const to = slides[at + d], story = slides[at].dataset.story; if (to?.dataset.story === story) return show(at + d); if (d > 0) close(after(story)); }
  $$('[data-open]').forEach(b => { b.onclick = () => open(b.dataset.open, +b.dataset.at, b); });
  $('[data-next]').onclick = () => step(1); $('[data-back]').onclick = () => step(-1); $('[data-close]').onclick = () => close();
  const hoods = $$('.hood'); hoods.forEach(h => { $('summary', h).onclick = e => { e.preventDefault(); const to = !h.open; hoods.forEach(x => { x.open = to; }); }; }); // open once, open everywhere
  addEventListener('keydown', e => { if (at < 0) return; if (e.key === 'Escape') return close(); if (e.altKey || e.metaKey || e.ctrlKey) return; if (e.key === 'ArrowRight') step(1); if (e.key === 'ArrowLeft') step(-1); });
  let x0, y0; stage.addEventListener('touchstart', e => { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, {passive: true});
  stage.addEventListener('touchend', e => { const dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0; if (Math.abs(dx) > 60 && Math.abs(dx) > 2 * Math.abs(dy)) step(dx < 0 ? 1 : -1); });

  // The clock in the header runs with the page, through the night
  const clock = $('[data-clock]'), minutes = parts.reduce((all, p) => { const [h, m] = p.dataset.atTime.split(':').map(Number); let t = h * 60 + m; while (all.length && t < all.at(-1)) t += 1440; return [...all, t]; }, []), navs = $$('[data-nav]'); let queued = false;
  function tick() { queued = false; const line = scrollY + innerHeight * .4, tops = parts.map(p => p.offsetTop); let i = tops.findLastIndex(t => t <= line); if (i < 0) i = 0; const end = tops[i + 1] ?? tops[i] + 1e9, f = Math.max(0, ((line - tops[i]) / (end - tops[i]) - .6) / .4), t = Math.round(minutes[i] + ((minutes[i + 1] ?? minutes[i]) - minutes[i]) * f) % 1440;
    clock.textContent = `${String(t / 60 | 0).padStart(2, '0')}:${String(t % 60).padStart(2, '0')}`; navs.forEach(a => { if (parts[i].id === `about-${a.dataset.nav}`) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current'); }); }
  const ask = () => { if (!queued) { queued = true; requestAnimationFrame(tick); } }; addEventListener('scroll', ask, {passive: true}); addEventListener('resize', ask); tick();

  const press = (all, one) => all.forEach(b => b.setAttribute('aria-pressed', b === one));
  // Every full yak on the page. It only moves while you can see it.
  const herd = new Map(), dress = (y, name, extra = {}) => { const v = name === 'shrug' ? {parts: [], pose: {armL: 44, armR: 44, capR: 4}} : YAK_VARIATIONS[name] || {parts: [], pose: {}}; y.dress(v.parts); y.pose({...v.pose, ...extra}); };
  $$('[data-yak]').forEach(svg => { const y = new Yak(svg), name = svg.dataset.yak; svg.setAttribute('viewBox', '-50 -106 100 112'); herd.set(svg, y); dress(y, name); if (name === 'sleeps') y.mood({asleep: true}); if (calm) y.wake(); else y.advance(3); });
  const seeing = new IntersectionObserver(all => all.forEach(({target, isIntersecting}) => { const y = herd.get(target); if (isIntersecting) y.wake(); else y.stop(); })); herd.forEach((y, svg) => seeing.observe(svg));
  const yakIn = el => herd.get($('.yak', el));

  // Hero: any tool wakes the yak
  { const el = $('[data-desk]'), tabs = $$('[data-way]', el), chats = $$('[data-chat]', el), say = $('[data-say]', el), yak = yakIn($('.perch', el));
    const sleep = () => { el.classList.remove('up'); dress(yak, ''); yak.mood({asleep: true}); say.textContent = ''; chats.forEach(c => { $('.after', c).hidden = true; $('.composer', c).hidden = false; $$('br:has(+ .eyes), .eyes', c).forEach(x => x.remove()); }); };
    tabs.forEach((t, i) => { t.onclick = () => { press(tabs, t); sleep(); chats.forEach((c, j) => { c.hidden = i !== j; }); }; });
    chats.forEach(c => { const after = $('.after', c), reply = after.lastElementChild; $('[data-send]', c).onclick = async () => { $('.composer', c).hidden = true; after.hidden = false; reply.hidden = true; await wait(450); if (c.hidden) return; el.classList.add('up'); yak.mood({fresh: true}); yak.play('hop'); const e = document.createElement('span'); e.className = 'eyes'; e.textContent = '👀'; e.setAttribute('aria-label', 'Yak has seen it'); after.firstElementChild.append(document.createElement('br'), e); await wait(800); if (c.hidden || after.hidden) return; reply.hidden = false; say.innerHTML = c.dataset.chat === '6' ? '<a href="#about-observations">See what Yak finds by itself</a>' : c.dataset.chat === '1' ? '<a href="#about-teleport">Same session, now on Yak. See how it travels</a>' : '<a href="#about-sandboxes">Thread 4812 starts at 10:42</a>'; await wait(700); if (c.hidden || after.hidden) return; dress(yak, 'laptop'); yak.mood({working: true}); }; }); }

  // Sandboxes
  { const el = $('[data-rack]'), cells = $('.cells', el), say = t => { $('[data-say]', el).textContent = t; }, start = $('[data-start]', el), lunch = $('[data-lunch]', el), first = cells.innerHTML, extra = ['Dark mode', 'Slow search', 'Invoice typo']; let yaks = new Map(), away = false, seen = false;
    const WORD = {on: ['Working', 'ok'], bad: ['Database gone', 'fail'], off: ['Paused', ''], new: ['Copying', 'hot']};
    const set = (c, state) => { c.dataset.state = state; const s = $('[data-status]', c), b = $('[data-wreck]', c); [s.textContent, s.className] = [WORD[state][0], `st ${WORD[state][1]}`]; b.textContent = state === 'bad' ? 'Put it back' : 'Drop database'; b.hidden = state === 'off' || state === 'new'; mood(c); };
    const mood = c => { const s = c.dataset.state; yaks.get(c)?.mood(s === 'off' ? {asleep: true} : s === 'bad' ? {bad: true} : {working: seen && !calm && s === 'on'}); };
    const wire = c => { const y = new Yak($('.head-yak', c), {quiet: true}); yaks.set(c, y); $('.head-yak', c).onclick = () => y.play('breeze'); $('[data-wreck]', c).onclick = () => { const broke = c.dataset.state !== 'bad'; set(c, broke ? 'bad' : 'on'); say(broke ? `Only “${$('b', c).textContent}” noticed. The others have their own.` : 'Back to a clean copy.'); }; mood(c); };
    const all = () => $$('[data-cell]', cells); all().forEach(wire);
    new IntersectionObserver(([e]) => { seen = e.isIntersecting; all().forEach(mood); }).observe(el);
    start.onclick = async () => { if (all().length === 6) { yaks.forEach(y => y.stop?.()); yaks = new Map(); cells.innerHTML = first; all().forEach(wire); start.textContent = 'Start a thread'; return say('Three threads, three separate machines.'); }
      const n = all().length - 3, c = all()[1].cloneNode(true); $('.head-yak', c).replaceChildren(); $('b', c).textContent = extra[n]; $('code', c).textContent = `yak-thread-${4813 + n}`; c.classList.add('new'); cells.append(c); wire(c); set(c, 'new'); start.disabled = lunch.disabled = true;
      const t0 = performance.now(), status = $('[data-status]', c); if (!calm) await new Promise(done => { const run = now => { const t = Math.min(1.9, (now - t0) / 1000); status.textContent = `${t.toFixed(1)} s`; if (t < 1.9) requestAnimationFrame(run); else done(); }; requestAnimationFrame(run); });
      set(c, 'on'); start.disabled = lunch.disabled = false; start.textContent = all().length === 6 ? 'Clear the extras' : 'Start a thread'; say('App, database and tests, ready in 1.9 seconds.'); };
    lunch.onclick = () => { away = !away; all().forEach(c => { if (away) { c.dataset.was = c.dataset.state; set(c, 'off'); } else set(c, c.dataset.was || 'on'); }); start.disabled = away; lunch.textContent = away ? 'Back from lunch' : 'Everyone goes to lunch'; say(away ? 'Paused with their memory kept. After 30 minutes they give that back too.' : 'Each one goes on where it stopped.'); }; }

  // A thread: talk, app, changes, terminal and agents belong to one piece of work
  { const el = $('[data-session]'), feed = $('[data-feed]', el), docks = $$('[data-dock]', el), show = k => { press(docks, docks.find(d => d.dataset.dock === k)); $$('[data-pane]', el).forEach(p => { p.hidden = p.dataset.pane !== k; }); };
    docks.forEach(d => { d.onclick = () => show(d.dataset.dock); });
    const add = (cls, who, text) => { const m = document.createElement(who ? 'div' : 'p'); m.className = `${cls} in`; if (who) { const b = document.createElement('b'), p = document.createElement('p'); b.textContent = who; p.textContent = text; m.append(b, p); } else m.textContent = text; feed.append(m); feed.scrollTop = feed.scrollHeight; return m; };
    const yak = t => add('msg', 'Yak', t), did = t => add('did', '', t); let name = 'orders.csv';
    const EFFECT = {
      date: async () => { show('diff'); await wait(700); name = 'orders-2026-12-29.csv'; const n = $('[data-name]', el); n.textContent = name; n.closest('button').classList.add('lit'); did('Edited 1 file'); yak('Done. Export it in the app and look at the name.'); },
      agents: async () => { show('agents'); $('[data-noagents]', el).hidden = true; $('[data-crew]', el).hidden = false; await Promise.all($$('.agent', el).map(async (a, i) => { const ms = [1500, 3000, 2200][i]; if (!calm) await $('u', a).animate({width: ['0%', '100%']}, {duration: ms, easing: 'ease-in-out'}).finished; $('u', a).style.width = '100%'; const s = $('.st', a); s.textContent = 'Done'; s.className = 'st ok'; })); did('Three agents reported back'); yak('All three are done. 14 tests pass.'); },
      sentry: async () => { await wait(700); did('Looked it up in Sentry'); await wait(500); yak('The orders page was slow 38 times this week, always in big shops. The export runs apart from it, so it adds nothing to that.'); },
      own: async () => { await wait(700); yak('This thread is a drawing, so I can’t do that here. In a real one I would have started already.'); }};
    const send = (text, kind) => { const m = add('msg you waiting', 'You', text), now = document.createElement('button'); now.type = 'button'; now.className = 'now'; now.textContent = 'Waiting. Send it in now'; m.append(now); feed.scrollTop = feed.scrollHeight; let gone = false; const go = async () => { if (gone) return; gone = true; if (document.activeElement === now) $('[data-compose] input', el).focus({preventScroll: true}); now.remove(); m.classList.remove('waiting'); await EFFECT[kind](); }; now.onclick = go; wait(3000).then(go); };
    $$('[data-try]', el).forEach(b => { b.onclick = () => { b.hidden = true; send(b.textContent, b.dataset.try); }; });
    $('[data-compose]', el).onsubmit = e => { e.preventDefault(); const i = $('input', e.target); if (!i.value.trim()) return i.focus(); send(i.value.trim(), 'own'); i.value = ''; };
    const b = $('[data-export]', el), r = $('[data-result]', el); b.onclick = async () => { b.disabled = true; r.className = 'result'; r.innerHTML = '<span class="spin"></span>Preparing 10,000 orders'; await wait(1100); r.className = 'result good'; r.innerHTML = `<b>${name}</b> is ready.`; b.disabled = false; };
    const nf = $('[data-noteform]', el), ns = $('[data-notesay]', el), lines = $$('[data-note]', el); let line = 0;
    lines.forEach(l => { l.onclick = () => { lines.forEach(x => x.classList.toggle('on', x === l)); line = l.dataset.note; nf.hidden = false; ns.textContent = `Note on line ${line}`; $('input', nf).focus(); }; });
    nf.onsubmit = async e => { e.preventDefault(); const i = $('input', nf), text = i.value.trim(); if (!text) return i.focus(); nf.hidden = true; i.value = ''; lines.forEach(x => x.classList.remove('on')); ns.textContent = 'Yak is working on 1 note.'; add('msg you', 'You', `Note on line ${line}: ${text}`); await wait(1300); ns.textContent = 'Click a line to leave another note.'; yak(`Read your note on line ${line}. In a real thread, each note comes back as done or not done, with the reason.`); };
    const out = $('[data-out]', el), CMD = {ls: 'app  database  resources  routes  tests  docker-compose.yml', 'git status': 'On branch yak/orders-csv-export\nChanges not staged for commit:\n  modified:  app/Exports/OrderExport.php', 'php artisan test': 'PASS  Tests\\Feature\\OrderExportTest\n14 passed (2.31s)', clear: ''};
    $('[data-shell]', el).onsubmit = e => { e.preventDefault(); const i = $('input', e.target), c = i.value.trim(); if (!c) return; if (c === 'clear') out.textContent = ''; else out.textContent += `\n$ ${c}\n${CMD[c] ?? (/^git |^php /.test(c) ? 'Not in this drawing. Try git status or php artisan test.' : `${c.split(' ')[0]}: not in this drawing. Try ls.`)}`; i.value = ''; const p = e.target.parentElement; p.scrollTop = p.scrollHeight; }; }

  // Ideas and Ask Yak
  { const el = $('[data-idea]'), f = $('[data-ideaform]', el), c = $('[data-calc]', el), i = $('input', c), money = n => `$${n.toLocaleString('en-US')}`;
    f.onsubmit = async e => { e.preventDefault(); const b = $('button', f); b.disabled = true; yakIn(el).play('hop'); await wait(900); c.hidden = false; el.querySelector('.win').classList.add('has-page'); b.hidden = true; i.focus({preventScroll: true}); };
    i.oninput = () => { const share = Math.round(100 * Math.exp(-i.value / 56)); $('[data-t]', c).textContent = `$${i.value}`; $('[data-share]', c).textContent = `${share}%`; $('[data-cost]', c).textContent = money(share * 240); };
    $('[data-buildit]', c).onclick = () => { $('[data-say]', c).textContent = `A new thread opens with your limit of $${i.value} in it.`; }; }
  { const el = $('[data-askyak]'), box = $('.desk2', el), p = $('[data-palette]', el), h = $('[data-head]', el), badge = $('[data-badge]', el), say = t => { $('[data-say]', el).textContent = t; }, y = new Yak($('.head-yak2', el), {quiet: true}), q = $('.answer .you', el); let state = 'idle';
    p.onsubmit = async e => { e.preventDefault(); const text = $('input', p).value.trim(); if (!text) return $('input', p).focus(); const known = /round/i.test(text); q.textContent = text; q.nextElementSibling.textContent = known ? 'In Money.php, once, after tax. The export and the invoice both use it.' : 'I only know one answer on this page. The real one reads your code.'; p.hidden = true; state = 'busy'; y.mood({working: true}); h.focus({preventScroll: true}); say('Yak looks it up. You keep working.'); await wait(1900); y.mood({}); y.play('hop'); badge.hidden = false; state = 'ready'; say('There is an answer. Click the yak.'); };
    h.onclick = () => { if (state === 'busy') return; if (state === 'idle') { p.hidden = false; return $('input', p).focus(); } if (state === 'ready') { badge.hidden = true; box.classList.add('answered'); state = 'open'; return say('Click the yak again to go back to your page.'); } box.classList.remove('answered'); state = 'idle'; say('Back where you were. Click the yak to ask again.'); };
    $('[data-thread]', el).onclick = () => say('The form for a new thread opens, already filled in.'); }

  // The walkthrough
  { const el = $('[data-reel]'), range = $('input', el), toggle = $('[data-toggle]', el), big = $('[data-play]', el), sub = $('[data-sub]', el), cur = $('.cursor', el), END = 13; let t = 0, on = false, before;
    const path = [[0, 18, 72], [1.6, 90, 9], [2.6, 90, 9], [4.6, 80, 33], [6.2, 80, 33], [7.6, 24, 30], [10, 60, 30]], subs = [[0, 'The orders page has a new Export button.'], [2, '10,000 orders take a moment, so the file is made in the background.'], [4.4, 'The file is ready.'], [6.2, 'Every order is in it, and the header row is there.'], [10, 'What this video showed, and what it did not.']];
    const fade = (a, b) => Math.max(0, Math.min(1, (t - a) * 5, (b - t) * 5));
    const draw = () => { let k = path.findLastIndex(p => p[0] <= t); const a = path[k], b = path[k + 1] ?? a, f = b === a ? 0 : (t - a[0]) / (b[0] - a[0]), e = f * f * (3 - 2 * f); cur.style.left = `${a[1] + (b[1] - a[1]) * e}%`; cur.style.top = `${a[2] + (b[2] - a[2]) * e}%`; cur.style.scale = (t > 1.9 && t < 2.1) || (t > 5.8 && t < 6) ? .8 : 1; cur.style.opacity = t < 10 ? 1 : 0;
      $('[data-toast]', el).style.opacity = fade(2.1, 4.5); $('[data-toast] u', el).style.width = `${Math.min(100, (t - 2.2) / 2 * 100)}%`; $('[data-ready]', el).style.opacity = fade(4.4, 6.2); $('[data-sheet]', el).style.opacity = fade(6.1, 10.2); $('[data-recap]', el).style.opacity = fade(10, 99);
      const text = subs.findLast(s => s[0] <= t)[1]; if (sub.textContent !== text) sub.textContent = text; range.value = t; $('time', el).textContent = `0:${String(t | 0).padStart(2, '0')}`; };
    const run = now => { if (!on) return; t = Math.min(END, t + Math.max(0, now - before) / 1000); before = now; /* the first frame can carry a time from before the click */ draw(); if (t >= END) return play(false); requestAnimationFrame(run); };
    const play = to => { on = to; if (to && t >= END) t = 0; big.hidden = true; toggle.textContent = to ? 'Pause' : t >= END ? 'Again' : 'Play'; if (to) { before = performance.now(); requestAnimationFrame(run); } };
    big.onclick = () => { play(true); toggle.focus(); }; toggle.onclick = () => play(!on); range.oninput = () => { play(false); t = +range.value; draw(); toggle.textContent = 'Play'; }; draw(); }

  // Find the bug
  { const el = $('[data-hunt]'), all = $$('[data-line]', el), say = h => { $('[data-say]', el).innerHTML = h; }, tell = $('[data-tell]', el), HINT = {0: 'That one is fine. A new shop simply gets an empty list.', 2: 'That one only writes what it is given. Look one step earlier.', 3: 'With no orders, this does nothing. No harm done.', 4: 'With no orders, it never gets here.', 5: 'Innocent. It is a bracket.'};
    const found = own => { all.forEach((b, i) => { b.disabled = true; b.classList.toggle('hit', i === 1); }); tell.hidden = true; yakIn(el).play('hop'); say(`<b>${own ? 'Found it.' : 'Line 42.'}</b> A new shop has no first order to take the names from. Yak found it as well, and wrote a test to be sure.`); $('[data-crash]', el).hidden = false; };
    all.forEach((b, i) => { b.onclick = () => { if (i === 1) return found(true); b.classList.add('ok'); yakIn(el).play('shake'); say(HINT[i]); }; }); tell.onclick = () => found(false);
    $('[data-repair]', el).onclick = () => { $('[data-crash]', el).hidden = true; $('[data-lgtm]', el).hidden = false; say('<b>Fixed, and reviewed once more.</b> When nothing is left, the review is four letters long.'); stampIt(); };
    const stampIt = async () => { const box = $('.stamp', el), y = yakIn(box); box.classList.remove('inked', 'hit-now'); dress(y, 'stamp'); await wait(800); dress(y, 'stamp', {armR: 34, capY: -8, lean: 5}); await wait(190); box.classList.add('inked', 'hit-now'); if (!calm) y.springs.squash.v += 4; await wait(700); dress(y, 'stamp', {armR: 104, smile: 1}); }; }

  // Today and the preview
  { const el = $('[data-shop=preview]'), b = $('[data-export]', el), r = $('[data-result]', el), old = $('[data-shop=live] [data-result]'), page = $('.page', el), wishes = $$('[data-change]'); let round = 0;
    b.onclick = async () => { const mine = ++round; b.disabled = true; r.className = 'result'; r.innerHTML = '<span class="spin"></span>Preparing 10,000 orders'; await wait(1300); if (mine !== round) return; r.className = 'result good'; r.innerHTML = '<b>orders.csv is ready.</b> 10,000 rows.'; old.textContent = 'No button here yet. The live shop did not change.'; b.disabled = false; };
    wishes.forEach(w => { w.onclick = async () => { const mine = ++round, on = w.getAttribute('aria-pressed') !== 'true'; w.setAttribute('aria-pressed', on); b.disabled = true; page.classList.add('loading'); r.className = 'result'; r.innerHTML = '<span class="spin"></span>New push, updating the preview'; await wait(1100); if (mine !== round) return;
      const is = k => $(`[data-change=${k}]`).getAttribute('aria-pressed') === 'true'; b.textContent = is('name') ? 'Download' : 'Export'; b.classList.toggle('green', is('green')); $$('.tr', el)[2].hidden = is('total'); page.classList.remove('loading'); b.disabled = false; r.className = 'result good'; r.textContent = 'Updated. The live shop did not change.'; }; });
    const door = $('[data-door]'), tabs = $$('[data-access]', door); tabs.forEach(t => { t.onclick = () => { press(tabs, t); $('[data-say]', door).textContent = t.dataset.access === 'team' ? 'Teammates sign in to Yak and the page opens. Everybody else sees a sign-in page.' : 'Now a customer can try it too. The link stops after 7 days, or when you say so.'; }; }); }

  // Your reviews
  { const el = $('[data-rv]'), tabs = $$('[data-rvtab]', el), cases = $$('[data-case]', el), viewed = $$('[data-viewed]', el), done = $('[data-approve]', el), say = t => { $('[data-say]', el).textContent = t; };
    const open = k => { press(tabs, tabs.find(t => t.dataset.rvtab === k)); $$('[data-rvpane]', el).forEach(p => { p.hidden = p.dataset.rvpane !== k; }); };
    tabs.forEach(t => { t.onclick = () => open(t.dataset.rvtab); });
    cases.forEach((c, i) => { c.onclick = () => { press(cases, c); $('[data-off]', el).lastElementChild.textContent = ['None', '-$8.40', 'None'][i]; $('[data-total]', el).textContent = ['$84.00', '$75.60', '$0.00, refunded'][i]; }; });
    viewed.forEach(v => { v.onchange = () => { v.closest('.rvfile').classList.toggle('seen', v.checked); say(`${viewed.filter(x => x.checked).length} of 2 files viewed.`); }; });
    $('[data-askline]', el).onclick = () => { $('[data-none]', el).hidden = true; $('[data-answer]', el).hidden = false; $('[data-count]', el).textContent = 1; open('asked'); tabs[2].focus({preventScroll: true}); };
    done.onclick = () => { const s = $('.rvlist .on .st', el), was = s.textContent === 'Approved'; s.textContent = was ? 'Open' : 'Approved'; s.className = was ? 'st hot' : 'st ok'; done.textContent = was ? 'Approve' : 'Undo'; say(was ? 'Not approved.' : 'Approved. Two more, and the night is dealt with.'); }; }

  // Teleport
  { const el = $('[data-yard]'), home = el.parentElement, both = $$('[data-beam]', home), ufo = $('[data-saucer]', el), yak = $('.flyer', el), who = herd.get(yak), ray = $('[data-ray]', el), say = t => { $('[data-say]', home).textContent = t; }; let up = false;
    const move = (e, frames, ms) => calm ? Promise.resolve() : e.animate(frames, {duration: ms, easing: 'cubic-bezier(.4,0,.2,1)', fill: 'forwards'}).finished;
    both.forEach(b => { b.onclick = async () => { const from = up ? '76%' : '24%', to = up ? '24%' : '76%', lift = `translateY(${-(el.clientHeight * .33)}px) scale(.35)`; both.forEach(x => { x.disabled = true; }); say('Conversation, branch and unfinished changes on board.');
      await move(ufo, {left: from}, 650); ray.style.left = from; await move(ray, {opacity: 1}, 180); who.mood({catching: true}); dress(who, 'suitcase', {armL: 140, capY: -18}); await move(yak, {transform: lift}, 700); await move(ray, {opacity: 0}, 120); yak.style.opacity = 0; await move(ufo, {left: to}, 900);
      yak.getAnimations().forEach(a => a.cancel()); yak.style.left = ray.style.left = to; yak.style.opacity = 1; const down = move(yak, {transform: [lift, 'none']}, 700); await move(ray, {opacity: 1}, 150); await down; dress(who, 'suitcase'); who.mood({}); who.play('hop'); await move(ray, {opacity: 0}, 250); move(ufo, {left: '50%'}, 800);
      up = !up; const next = both[up ? 1 : 0]; next.disabled = false; if (document.activeElement === document.body) next.focus({preventScroll: true}); say(up ? 'Yak has it. You can close the laptop.' : 'The session is on your laptop.'); }; }); }

  // Phone and shortcut
  { const el = $('[data-phone]'), view = name => { $$('[data-view]', el).forEach(v => { v.hidden = v.dataset.view !== name; }); $(`[data-view=${name}] button`, el)?.focus({preventScroll: true}); };
    $('[data-push]', el).onclick = () => view('ask'); $$('[data-reply]', el).forEach(b => { b.onclick = () => { $('[data-said]', el).textContent = b.dataset.reply; view('merge'); }; }); $('[data-mergeit]', el).onclick = () => { view('done'); yakIn(el).play('hop'); };
    new IntersectionObserver(([e], o) => { if (e.isIntersecting) { $('[data-push]', el).classList.add('ring'); o.disconnect(); } }, {threshold: .9}).observe(el);
    const q = $('[data-quick]'), f = $('form', q), k = $('[data-keys]', q), say = t => { $('[data-say]', q).textContent = t; };
    k.onclick = () => { k.classList.add('down'); setTimeout(() => k.classList.remove('down'), 140); f.hidden = !f.hidden; say(f.hidden ? 'Closed. Your text is kept.' : 'It opens over whatever you were doing.'); if (!f.hidden) $('input', f).focus(); };
    f.onsubmit = e => { e.preventDefault(); if (!$('input', f).value.trim()) return say('Yak needs at least one word.'); f.hidden = true; say('Sent. A new thread has started.'); k.focus(); }; }

  // The night watch: six entries go by, and the yak dresses for each of them
  { const el = $('[data-watch]'), all = $$('[data-entry]', el), b = $('[data-pass]', el), clockFace = $('[data-watchclock]', el), y = yakIn(el), say = t => { $('[data-say]', el).textContent = t; }, COSTUME = ['fixer', 'shrug', 'bug-catcher', 'die', 'shrug', 'shrug'], mins = t => { const [h, m] = t.split(':').map(Number); return (h * 60 + m + 720) % 1440; }, face = m => { const t = Math.round(m + 720) % 1440; clockFace.textContent = `${String(t / 60 | 0).padStart(2, '0')}:${String(t % 60).padStart(2, '0')}`; };
    const run = (from, to, ms) => calm ? face(to) : new Promise(done => { const t0 = performance.now(), f = now => { const k = Math.min(1, (now - t0) / ms); face(from + (to - from) * k); if (k < 1) requestAnimationFrame(f); else done(); }; requestAnimationFrame(f); });
    const LINES = ['', 'Not a bug. Yak writes down why, and moves on.', 'A new bug. Yak is on it.', 'A test that depends on luck. Not for long.', 'Could be chance. Yak waits and sees.', 'Yak knows. The fix is already open.'];
    all.forEach(li => { const h = $('button', li), more = $('.because', li); h.onclick = () => { more.hidden = !more.hidden; h.setAttribute('aria-expanded', !more.hidden); }; });
    b.onclick = async () => { b.disabled = true; all.forEach((li, i) => { li.hidden = i > 0; li.classList.remove('fresh'); $('.because', li).hidden = true; $('button', li).setAttribute('aria-expanded', false); }); let at = mins('23:48'); dress(y, 'lantern'); say('Quiet so far.');
      for (let i = 1; i < all.length; i++) { const to = mins($('time', all[i]).textContent); dress(y, 'lantern'); await run(at, to, 1100); at = to; all[i].hidden = false; all[i].classList.add('fresh'); dress(y, COSTUME[i]); y.play(COSTUME[i] === 'shrug' ? 'gulp' : 'hop'); say(LINES[i]); await wait(1500); }
      dress(y, 'lantern'); await run(at, mins('07:00'), 1000); dress(y, 'shipped'); y.play('hop'); say('Three pull requests to review, three things left alone.'); b.textContent = 'Watch again'; b.disabled = false; }; }

  // An automation and its notes
  { const el = $('[data-nights]'), notes = $$('li', el), b = $('[data-nextnight]', el), y = yakIn(el), TEXT = ['The CSV export was merged, and the docs did not mention it. Opened a pull request.', 'Only tests were merged. Nothing to do, so nobody got a message.', 'A new setting was merged. The notes said to keep it short, so the text is two lines.']; let n = 0;
    b.onclick = () => { n = (n + 1) % 3; y.play('shake'); notes.forEach((l, i) => { l.hidden = i > n; l.classList.toggle('fresh', i === n && n > 0); }); $('[data-night]', el).textContent = `Run ${n + 1}`; $('[data-say]', el).textContent = TEXT[n]; b.textContent = n === 2 ? 'Start again' : 'Next run'; }; }

  // The parts to try inside the slides
  const each = (sel, run) => slides.forEach(s => $$(sel, s).forEach(el => run(el, t => { $('[data-say]', s).textContent = t; }, s))), done = (s, text) => { const r = $('[data-row]', s); r.textContent = text; r.className = 'st ok'; };
  each('[data-pick]', el => { const tabs = $$('[data-tab]', el); tabs.forEach(t => { t.onclick = () => { press(tabs, t); $$('[data-pane]', el).forEach(p => { p.hidden = p.dataset.pane !== t.dataset.tab; }); }; }); });
  each('[data-clone-button]', (el, say, s) => { const own = [[3, 9], [5, 11, 12], [0]], home = $('[data-clones]', s); el.onclick = () => { const n = home.children.length; if (n === own.length) { home.replaceChildren(); el.textContent = 'Start a thread'; return say('One template, no threads yet.'); } const row = document.createElement('div'); row.className = 'clone'; row.innerHTML = `<code>yak-thread-${4812 + n}</code><div class="blocks">${Array.from({length: 16}, (_, i) => `<i${own[n].includes(i) ? ' class="new"' : ''}></i>`).join('')}</div>`; home.append(row); const used = own.slice(0, n + 1).flat().length; el.textContent = n + 1 === own.length ? 'Start over' : 'Start a thread'; say(`${n + 1} ${n ? 'threads' : 'thread'}, only ${used} extra blocks on disk.`); }; el.click(); });
  each('[data-decide]', (el, say) => { el.onchange = () => { const n = $$('input:checked', el).length; $('[data-deep]', el).classList.toggle('on', n > 0); say(n ? 'A deep review follows after the fast one.' : 'The fast review is enough.'); }; });
  each('[data-answer]', (el, say, s) => $$('button', el).forEach(b => { b.onclick = () => { $$('button', el).forEach(x => { x.disabled = true; }); done(s, 'Fixed'); say('Change made and reviewed again. Nothing is open.'); }; }));
  each('[data-merge] button', (b, say, s) => { b.onclick = () => { b.disabled = true; b.textContent = 'Merged'; done(s, 'Done'); say('Merged with your GitHub account.'); }; });
  each('[data-on]', (b, say) => { b.onclick = () => { const on = b.getAttribute('aria-pressed') !== 'true'; b.setAttribute('aria-pressed', on); b.textContent = on ? 'Turn off' : 'Turn on'; say(on ? 'On. First run: Monday at 8:30.' : 'Off. Nothing runs.'); }; });

  const link = location.hash.slice(1).split('/'); if (link[1]) open(link[0], (parseInt(link[1], 10) || 1) - 1);
})();
