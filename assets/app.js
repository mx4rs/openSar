(() => {
  "use strict";
    const sarText = (en, ru) => window.sarConfig.ru ? ru : en;
  const root = document.getElementById("app");
  const config = window.sarConfig;
  const state = { me: null, section: "home", message: "", page: 1 };
  let accessClosed = false;
  let checkingAccess = false;
  let serverConnection = 'unknown';
  let sendingState = '';
  const pendingWrites = new Map();
  function connectionLabel() { return serverConnection === 'connected' ? sarText('Server online', 'Сервер доступен') : serverConnection === 'failed' ? sarText('No server response', 'Нет ответа сервера') : (navigator.onLine ? sarText('Checking connection', 'Проверяем связь с сервером') : sarText('Device offline', 'Устройство сообщает об отсутствии сети')); }
  function paintConnection() { document.querySelectorAll('[data-sar-connection]').forEach(node=>{node.textContent=connectionLabel();}); }
  function paintSending() { document.querySelectorAll('[data-sar-sending]').forEach(node=>{node.textContent=sendingState;}); }
  function clearSARDrafts() {
    for (let i = sessionStorage.length - 1; i >= 0; i--) {
      const key = sessionStorage.key(i);
      if (key && key.startsWith('sar-control:')) sessionStorage.removeItem(key);
    }
  }
  function purgeExpiredDrafts() {
    try { for(let i=sessionStorage.length-1;i>=0;i--){const key=sessionStorage.key(i);if(!key || !(key.startsWith('sar-control:application:')||key.startsWith('sar-control:draft:')))continue;let draft;try{draft=JSON.parse(sessionStorage.getItem(key));}catch(_){draft=null;}if(!draft||!Number.isFinite(draft.savedAt)||draft.savedAt>Date.now()||Date.now()-draft.savedAt>86400000)sessionStorage.removeItem(key);} }catch(_){}
  }
  const applicationDraftKey = () => `sar-control:application:${state.me.id}`;
  function readApplicationDraft() {
    try {
      const draft = JSON.parse(sessionStorage.getItem(applicationDraftKey()) || 'null');
      if (!draft) return null;
      if (draft.user !== state.me.id || draft.bindings !== JSON.stringify(state.me.role_bindings) || !Number.isFinite(draft.savedAt) || Date.now() - draft.savedAt > 86400000 || draft.savedAt > Date.now()) { sessionStorage.removeItem(applicationDraftKey()); return null; }
      return draft;
    } catch (_) { return null; }
  }
  function draftKey(formId) { return `sar-control:draft:${state.me.id}:${formId}`; }
  function readDraft(formId) {
    try { const key=draftKey(formId), draft=JSON.parse(sessionStorage.getItem(key)||'null'); if (!draft) return null;
      if (draft.user!==state.me.id || draft.bindings!==JSON.stringify(state.me.role_bindings) || !Number.isFinite(draft.savedAt) || Date.now()-draft.savedAt>86400000 || draft.savedAt>Date.now()) { sessionStorage.removeItem(key); return null; } return draft;
    } catch (_) { return null; }
  }
  function draftForm(form, formId, label, build, send, done) {
    let draft=readDraft(formId), uncertain=!!draft?.uncertain;
    const status=el('p',draft?sarText('Draft restored in this tab.', 'Черновик восстановлен в этой вкладке.'):sarText('Draft kept in this tab for up to 24 hours.', 'Черновик сохраняется в этой вкладке до 24 часов.'),'muted'); status.setAttribute('role','status'); form.append(status);
    const submit=el('button',uncertain?sarText('Retry submission', 'Повторить отправку'):label,'primary'); submit.type='submit'; form.append(submit);
    const controls=()=>Array.from(form.querySelectorAll('input,textarea,select'));
    const freeze=()=>controls().forEach(control=>{control.disabled=uncertain;});
    const save=values=>{try {sessionStorage.setItem(draftKey(formId),JSON.stringify({user:state.me.id,bindings:JSON.stringify(state.me.role_bindings),savedAt:Date.now(),values,key:draft?.key||null,payload:draft?.payload||null,uncertain})); return true;}catch(_){status.textContent=sarText('Could not save draft in this tab.', 'Черновик не удалось сохранить в этой вкладке.');return false;}};
    if(draft?.values){controls().forEach(control=>{if(Object.hasOwn(draft.values,control.name))control.value=draft.values[control.name];});freeze();}
    form.addEventListener('input',()=>{if(!uncertain)save(Object.fromEntries(new FormData(form)));});
    form.addEventListener('change',()=>{if(!uncertain)save(Object.fromEntries(new FormData(form)));});
    form.addEventListener('submit',async event=>{
      event.preventDefault();form.querySelectorAll('.error').forEach(node=>node.remove());
      if(!uncertain){const values=Object.fromEntries(new FormData(form));try{draft={values,key:newRequestKey(),payload:build(values)};}catch(error){showError(form,error);return;}uncertain=true;if(!save(values)){uncertain=false;showError(form,new Error(sarText('Could not save data for safe retry.', 'Не удалось сохранить данные для безопасного повтора.')));return;}}
      freeze();submit.disabled=true;status.textContent=sarText('Sending…', 'Отправляется…');
      let response;try{response=await send(draft.payload,draft.key);}
      catch(error){if(error.status&&error.status>=400&&error.status<500&&![401,403,408,429].includes(error.status)){uncertain=false;draft={key:null};freeze();save(Object.fromEntries(new FormData(form)));submit.textContent=label;status.textContent=error.status===409?sarText('Command not saved. Your entries remain in the form.', 'Команда не сохранена. Введённые данные остались в форме.'):sarText('Submission failed. Check your entries.', 'Не удалось отправить. Исправьте данные.');}
        else {submit.textContent=sarText('Retry submission', 'Повторить отправку');status.textContent=sarText('Submission outcome unknown. Check the connection and retry manually with the same data.', 'Результат отправки неизвестен. Проверьте связь и повторите вручную с теми же данными.');}
        if(!accessClosed){showError(form,error);submit.disabled=false;}return;}
      sessionStorage.removeItem(draftKey(formId));status.textContent=sarText('Saved.', 'Сохранено.');try{await done(response);}catch(error){showError(form,error);}
    });
  }
  function closeAccess(message, preserveDrafts = false) {
    accessClosed = true;
    state.me = null;
    pendingWrites.clear();
    if (!preserveDrafts) { try { clearSARDrafts(); } catch (_) { /* Storage can be unavailable. */ } }
    document.body.classList.remove('sheet-open');
    root.replaceChildren(el('p', message, 'error'));
    const login = el('a', sarText('Sign in again', 'Войти повторно')); login.href = config.login; root.append(login);
  }
  const statuses = { NEW: sarText("New", "Новая"), CALLBACK_REQUIRED: sarText("Call needed", "Нужен звонок"), INFO_COLLECTION: sarText("Gathering information", "Сбор информации"), VERIFICATION: sarText("Under review", "Проверка"), ACCEPTED: sarText("Accepted", "Принята"), CONVERTED_TO_SEARCH: sarText("Search created", "Создан поиск"), INFORMATION_GATHERING: sarText("Gathering information", "Сбор информации"), AVAILABLE: sarText("Available", "Доступно"), ISSUED: sarText("Issued", "Выдано"), READY: sarText("Ready", "Готова"), ASSIGNED: sarText("Assigned", "Назначена"), IN_PROGRESS: sarText("In progress", "В работе"), RESULT_PENDING: sarText("Awaiting review", "Ожидает проверки"), COMPLETED: sarText("Completed", "Завершена"), AT_HQ: sarText("At base", "В штабе"), ON_TASK: sarText("On assignment", "На задаче"), ARRIVED: sarText("Arrived", "Прибыл") };
  const statusText = value => statuses[value] || value;
  function newRequestKey() { if (!globalThis.crypto?.getRandomValues) throw new Error(sarText('Your browser does not support secure submission.', 'Браузер не поддерживает безопасную отправку.')); if (crypto.randomUUID) return crypto.randomUUID(); const bytes=crypto.getRandomValues(new Uint8Array(16)); bytes[6]=(bytes[6]&15)|64; bytes[8]=(bytes[8]&63)|128; const hex=Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join(''); return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`; }
  const el = (tag, text, cls) => { const node = document.createElement(tag); if (text !== undefined && text !== null) node.textContent = String(text); if (cls) node.className = cls; return node; };
  const button = (text, fn, cls = "secondary") => { const node = el("button", text, cls); node.type = "button"; node.addEventListener("click", fn); return node; };
  async function samePayload(previous, next) {
    if (previous === next) return true;
    if (!(previous instanceof FormData) || !(next instanceof FormData)) return false;
    const a = [...previous], b = [...next];
    if (a.length !== b.length) return false;
    for (const [index, [name, value]] of a.entries()) {
      const [otherName, otherValue] = b[index];
      if (name !== otherName) return false;
      if (value === otherValue) continue;
      if (!(value instanceof File) || !(otherValue instanceof File) ||
          value.name !== otherValue.name || value.size !== otherValue.size) return false;
      const first = new Uint8Array(await value.arrayBuffer());
      const second = new Uint8Array(await otherValue.arrayBuffer());
      if (first.some((byte, offset) => byte !== second[offset])) return false;
    }
    return true;
  }
  async function api(path, options = {}) {
    const method = (options.method || 'GET').toUpperCase();
    if (method === 'GET' || options.headers?.['Idempotency-Key']) return sendRequest(path, options);
    const route = method + ' ' + path;
    let command = pendingWrites.get(route);
    if (command?.sending) throw new Error(sarText('Already sending. Wait for a response.', 'Команда уже отправляется. Дождитесь ответа.'));
    if (!command) {
      command = {key:newRequestKey(), body:options.body, sending:false};
      pendingWrites.set(route, command);
    }
    command.sending = true;
    try {
      if (!await samePayload(command.body, options.body)) {
        throw new Error(sarText('Previous submission outcome unknown. Restore previous values and retry.', 'Результат предыдущей отправки неизвестен. Верните прежние значения и повторите отправку.'));
      }
      const result = await sendRequest(path, {...options, headers:{...options.headers, 'Idempotency-Key':command.key}});
      pendingWrites.delete(route);
      return result;
    } catch (error) {
      if (error.status >= 400 && error.status < 500 && ![408,429].includes(error.status)) pendingWrites.delete(route);
      throw error;
    } finally {
      command.sending = false;
    }
  }
  async function sendRequest(path, options) {
    if (accessClosed) throw new Error(sarText('Access denied. Sign in again.', 'Доступ закрыт. Войдите повторно.'));
    const modifying = options.method && options.method.toUpperCase() !== 'GET'; if(modifying){sendingState=sarText('Sending…', 'Отправляется…');paintSending();}
    const controller=new AbortController(), timer=window.setTimeout(()=>controller.abort(),20000);
    let response; try { response = await fetch(config.api + (config.api.includes('?') ? path.replace('?', '&') : path), { credentials: "same-origin", cache: "no-store", ...options, signal:options.signal||controller.signal, headers: { "X-WP-Nonce": config.nonce, ...(options.body && !(options.body instanceof FormData) ? { "Content-Type": "application/json" } : {}), ...options.headers } }); serverConnection='connected'; paintConnection(); } catch (error) { window.clearTimeout(timer); serverConnection='failed'; paintConnection(); if(modifying){sendingState=sarText('Submission outcome unknown.', 'Результат отправки неизвестен.');paintSending();} throw new Error(sarText('Could not reach server.', 'Не удалось связаться с сервером.')); }
    let result; try { result=await response.json(); } catch (_) { if(response.ok){serverConnection='failed';paintConnection();if(modifying){sendingState=sarText('Submission outcome unknown.', 'Результат отправки неизвестен.');paintSending();}throw new Error(sarText('Could not read server response.', 'Не удалось прочитать ответ сервера.'));} result={}; } finally {window.clearTimeout(timer);}
    if(modifying){sendingState=response.ok?sarText('Saved.', 'Сохранено.'):response.status>=500?sarText('Submission outcome unknown.', 'Результат отправки неизвестен.'):sarText('Submission failed.', 'Не удалось отправить.');paintSending();}
    if (!response.ok) { const error = new Error(result.message || sarText("Request failed.", "Не удалось выполнить запрос.")); error.status = response.status; error.code = result.code; if (result.code === 'sar_access_suspended') closeAccess(sarText('Access suspended. Sign in again.', 'Доступ приостановлен. Войдите повторно.')); else if (['rest_cookie_invalid_nonce','rest_not_logged_in'].includes(result.code) || response.status === 401) closeAccess(sarText('Session expired. Sign in again to restore draft.', 'Сессия завершена. Войдите повторно, чтобы восстановить черновик.'), true); throw error; }
    if (accessClosed) throw new Error(sarText('Access denied.', 'Доступ закрыт.'));
    return result;
  }
  const post = (path, data, key) => api(path, { method: "POST", body: JSON.stringify(data), ...(key ? {headers:{'Idempotency-Key':key}} : {}) });
  function go(key) { state.section = key; state.page = 1; state.message = ""; void showSection(); window.scrollTo(0, 0); }
  function icon(name) {
    const paths = {home:'M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3z', searches:'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zm3.7-13.7-2.3 5.1-5.1 2.3 2.3-5.1z', mine:'M9 4H6v17h12V4h-3M9 3h6v3H9zM9 11h6M9 15h6', notifications:'M18 8a6 6 0 0 0-12 0c0 7-2 7-2 9h16c0-2-2-2-2-9zM10 20h4', more:'M4 6h16M4 12h16M4 18h16'};
    const svg = document.createElementNS('http://www.w3.org/2000/svg','svg'); svg.setAttribute('viewBox','0 0 24 24'); svg.setAttribute('aria-hidden','true'); svg.setAttribute('fill','none'); svg.setAttribute('stroke','currentColor'); svg.setAttribute('stroke-width','1.8'); svg.setAttribute('stroke-linecap','round'); svg.setAttribute('stroke-linejoin','round'); const path = document.createElementNS('http://www.w3.org/2000/svg','path'); path.setAttribute('d',paths[name]); svg.append(path); return svg;
  }
  function mobileNavigation(shell, links) {
    const backdrop = el('div',null,'sheet-backdrop'), sheet = el('section',null,'more-sheet'), bar = el('nav',null,'mobile-nav');
    bar.setAttribute('aria-label',sarText('Main navigation', 'Основная навигация')); sheet.setAttribute('aria-label',sarText('Additional sections', 'Дополнительные разделы')); sheet.hidden = true; backdrop.hidden = true;
    const top = el('div',null,'sheet-header'), title = el('h2',sarText('More', 'Ещё')), close = button('×', () => setOpen(false), 'sheet-close'); close.setAttribute('aria-label',sarText('Close menu', 'Закрыть меню')); top.append(title,close); sheet.append(top);
    const content = el('div',null,'sheet-content'); content.append(el('p',state.me.display_name,'sheet-profile'),el('h3',sarText('Sections', 'Разделы')));
    links.filter(([key]) => ['applications','equipment','volunteers'].includes(key)).forEach(([key,label]) => { const item = button(label,()=>{setOpen(false);go(key);},'sheet-item'); item.append(el('span','›')); content.append(item); });
    const logout = el('a',sarText('Sign out', 'Выйти'),'sheet-item sheet-logout'); logout.href=config.logout.replace(/&amp;/g, '&'); logout.addEventListener('click',()=>{try{clearSARDrafts();}catch(_){}}); content.append(logout); sheet.append(content);
    let trigger;
    function setOpen(open) { sheet.hidden=!open; backdrop.hidden=!open; trigger.setAttribute('aria-expanded', String(open)); document.body.classList.toggle('sheet-open',open); if(open) close.focus(); else trigger.focus(); }
    backdrop.addEventListener('click',()=>setOpen(false)); sheet.addEventListener('keydown',event=>{if(event.key==='Escape')setOpen(false);});
    [['home',sarText('Home', 'Главная')],['searches',sarText('Searches', 'Поиски')],['mine',sarText('Tasks', 'Задачи')],['notifications',sarText('Events', 'События')],['more',sarText('More', 'Ещё')]].forEach(([key,label])=>{
      const item=button(null,()=>key==='more'?setOpen(sheet.hidden):go(key),`mobile-nav-item ${key==='mine'?'mobile-nav-primary':''}`); item.append(icon(key),el('span',label));
      if(key===state.section)item.setAttribute('aria-current','page');
      if(key==='more'){trigger=item;item.setAttribute('aria-expanded','false');item.setAttribute('aria-controls','sar-more-sheet');}
      bar.append(item);
    });
    sheet.id='sar-more-sheet'; shell.append(backdrop,sheet,bar);
  }
  function frame(title, subtitle) {
    if (accessClosed) throw new Error(sarText('Access denied.', 'Доступ закрыт.'));
    document.body.classList.remove('sheet-open');
    root.replaceChildren();
    const shell = el("div", null, "shell"), sidebar = el("aside", null, "sidebar"), main = el("main", null, "main");
    const brand = el("div", "SAR CONTROL", "brand"); brand.append(el("small", sarText("SEARCH HQ", "ПОИСКОВЫЙ ШТАБ"))); sidebar.append(brand);
    const nav = el("nav", null, "nav"); nav.setAttribute("aria-label", sarText("Sections", "Разделы"));
    const links = [["home", sarText("Home", "Главная")], ["applications", sarText("Reports", "Заявки")], ["searches", sarText("Searches", "Поиски")], ["mine", sarText("My tasks", "Мои задачи")], ["notifications", sarText("Notifications", "Уведомления")], ["equipment", sarText("Equipment", "Оборудование")]];
    const roles = state.me.role_bindings.map(binding => binding.role_code);
    if (!roles.some(role => ['system-administrator','team-leader','search-coordinator','inforg','hotline-operator'].includes(role))) links.splice(links.findIndex(([key]) => key === 'applications'),1);
    if (!roles.some(role => ['system-administrator','hq-registrar'].includes(role))) links.splice(links.findIndex(([key]) => key === 'equipment'),1);
    if (state.me.role_bindings.some(binding => binding.scope_type === "global" && ["system-administrator", "team-leader", "search-coordinator"].includes(binding.role_code))) links.push(["volunteers", sarText("Volunteers", "Добровольцы")]);
    links.forEach(([key, label]) => {
      const item = button(label, () => { state.section = key; state.page = 1; state.message = ""; void showSection(); }, "");
      if (state.section === key) item.setAttribute("aria-current", "page"); nav.append(item);
    });
    const account = el("div", state.me.display_name, "account"), logout = el("a", sarText("Sign out", "Выйти")); logout.href = config.logout.replace(/&amp;/g, '&'); logout.addEventListener('click',()=>{try{clearSARDrafts();}catch(_){}}); account.append(logout); sidebar.append(nav, account);
    const head = el("div", null, "heading"), left = el("div"), connection=el('small',connectionLabel(),'muted'), sending=el('p',sendingState,'muted'); connection.setAttribute('data-sar-connection',''); connection.setAttribute('role','status'); sending.setAttribute('data-sar-sending',''); sending.setAttribute('aria-live','polite'); left.append(el("h1", title), el("div", subtitle, "muted"),connection,sending); head.append(left); main.append(head);
    if (state.message) { const msg = el("p", state.message, "notice"); msg.setAttribute("role", "status"); main.append(msg); state.message = ""; }
    shell.append(sidebar, main); mobileNavigation(shell,links); root.append(shell); return { main, head };
  }
  function showError(container, error) { const box = el("p", error.message || String(error), "error"); box.setAttribute("role", "alert"); container.append(box); }
  function field(form, label, name, options = {}) {
    const wrap = el("label", label), control = el(options.multiline ? "textarea" : "input"); control.name = name; control.required = !!options.required; control.maxLength = options.max || 200; wrap.append(control); form.append(wrap); return control;
  }
  async function showSection() {
    if (state.section === "home") {
      const {main} = frame(sarText("Home", "Главная"), sarText("Dashboard", "Ваш рабочий стол"));
      const welcome = el('section',null,'card welcome'); welcome.append(el('p','SAR CONTROL','eyebrow'),el('h2',sarText(`Hello, ${state.me.display_name}`, `Здравствуйте, ${state.me.display_name}`)),el('p',sarText('View your tasks, searches and events here.', 'Здесь доступны ваши задачи, поиски и события.'), 'muted'));
      const actions=el('div',null,'home-actions'); [['mine',sarText('My tasks', 'Мои задачи')],['searches',sarText('Searches', 'Поиски')],['notifications',sarText('Events', 'События')]].forEach(([key,label])=>actions.append(button(label,()=>go(key),'home-link'))); welcome.append(actions); main.append(welcome); return;
    }
    if (state.section === "mine") return myTasks();
    if (state.section === "notifications") return notifications();
    const meta = { applications: [sarText("Reports", "Заявки"), sarText("Intake and call logs", "Первичная информация и работа со звонками")], searches: [sarText("Searches", "Поиски"), sarText("Search operations", "Операции поискового штаба")], equipment: [sarText("Equipment", "Оборудование"), sarText("Inventory and status", "Инвентарь и его состояние")], volunteers: [sarText("Volunteers", "Добровольцы"), sarText("Team directory", "Справочник участников отряда")] }[state.section];
    const { main, head } = frame(...meta);
    if (state.section === "applications") head.append(button(sarText("New report", "Новая заявка"), newApplication, "primary"));
    if (state.section === "volunteers") head.append(button(sarText("Add volunteer", "Добавить добровольца"), newVolunteer, "primary"));
    const list = el("div", null, "grid"); list.append(el("p", sarText("Loading…", "Загрузка…"), "muted")); main.append(list);
    try {
      const items = await api(state.section + (state.section === "equipment" ? "" : `?page=${state.page}`)); list.replaceChildren();
      if (!items.length) list.append(el("p", sarText("No records yet.", "Записей пока нет."), "muted"));
      items.forEach(item => {
        const row = el("button", null, "row"); row.type = "button";
        const text = el("div"); text.append(el("strong", item.missing_name || item.name || item.full_name || sarText(`Search ${item.number}`, `Поиск ${item.number}`)), el("small", item.inventory_code || item.callsign || (item.number ? `№ ${item.number}` : item.created_at || "")));
        row.append(text, el("span", item.status ? statusText(item.status) : (Number(item.active) === 1 ? sarText("Active", "Активен") : sarText("Inactive", "Неактивен")), "pill"));
        if (state.section === "applications") row.addEventListener("click", () => void application(item.id));
        else if (state.section === "searches") row.addEventListener("click", () => void search(item.id));
        else if (state.section === "volunteers") row.addEventListener("click", () => volunteer(item));
        else row.disabled = true;
        list.append(row);
      });
      if (state.section !== "equipment") { const controls = el("div", null, "actions"); if (state.page > 1) controls.append(button(sarText("Previous", "Назад"), () => { state.page--; void showSection(); })); if (items.length === 50) controls.append(button(sarText("Next", "Следующие"), () => { state.page++; void showSection(); })); list.append(controls); }
    } catch (error) { list.replaceChildren(); showError(list, error); }
  }
  function newVolunteer() {
    const { main } = frame(sarText("New volunteer", "Новый доброволец"), sarText("Team member details", "Данные участника отряда")); main.append(button(sarText("← Back to volunteers", "← К добровольцам"), () => void showSection(), "back"));
    const form = el("form", null, "card form"); field(form, sarText("Full name", "Имя и фамилия"), "full_name", { required: true }); field(form, sarText("Call sign", "Позывной"), "callsign", { max: 100 }); field(form, sarText("Phone", "Телефон"), "phone", { max: 50 });
    formSubmit(form, sarText("Add", "Добавить"), async data => { await post("volunteers", Object.fromEntries(data)); state.message = sarText("Volunteer added.", "Доброволец добавлен."); await showSection(); }); main.append(form);
  }
  async function notifications() {
    const { main } = frame(sarText("Notifications", "Уведомления"), sarText("Report and group return events", "События по заявкам и возвращению групп"));
    const list = el("div", null, "grid sar-notification-list"); main.append(list);
    await refreshNotifications(list);
  }
  async function refreshNotifications(list) {
    try {
      const items = await api("notifications");
      if (!list.isConnected || state.section !== 'notifications') return;
      list.replaceChildren();
      if (!items.length) list.append(el("p", sarText("No notifications yet.", "Уведомлений пока нет."), "muted"));
      items.forEach(item => {
        const card = el("section", null, "card"), actions = el("div", null, "actions");
        card.append(el("strong", item.message), el("p", sarText(`${item.created_at} · ${item.read_at ? "Read" : "New"}`, `${item.created_at} · ${item.read_at ? "Прочитано" : "Новое"}`), "muted"));
        actions.append(button(item.kind === 'deployment.overdue' ? sarText('Open search', 'Открыть поиск') : sarText('Open report', 'Открыть заявку'), async () => { try { if (!item.read_at) await post(`notifications/${item.id}/read`, {}); if (item.kind === 'deployment.overdue') { state.section = 'searches'; await search(item.search_id); } else { state.section = "applications"; await application(item.application_id); } } catch (error) { showError(card, error); } }));
        if (!item.read_at) actions.append(button(sarText("Mark as read", "Отметить прочитанным"), async () => { try { await post(`notifications/${item.id}/read`, {}); await notifications(); } catch (error) { showError(card, error); } }));
        card.append(actions); list.append(card);
      });
    } catch (error) { showError(list, error); }
  }
  function volunteer(person) {
    const { main } = frame(person.full_name, sarText("Volunteer details", "Карточка добровольца")); main.append(button(sarText("← Back to volunteers", "← К добровольцам"), () => void showSection(), "back"));
    details(main, [[sarText("Call sign", "Позывной"), person.callsign], [sarText("Phone", "Телефон"), person.phone], [sarText("Account WordPress", "Учётная запись WordPress"), person.user_id ? `ID ${person.user_id}` : sarText("Unlinked", "Не привязана")]]);
    const canManageUsers = state.me.role_bindings.some(binding => binding.scope_type === "global" && ["system-administrator", "team-leader"].includes(binding.role_code));
    if (!canManageUsers) return;
    const section = el("section", null, "card workspace-section account-link"); section.append(el("h2", sarText("Link account", "Привязка учётной записи")), el("p", sarText("Find an existing user WordPress by username or email.", "Найдите существующего пользователя WordPress по имени входа или электронной почте."), "muted"));
    const lookup = el("form", null, "form"); field(lookup, sarText("Username or email", "Имя входа или электронная почта"), "query", { required: true, max: 100 }); const results = el("div");
    formSubmit(lookup, sarText("Find user", "Найти пользователя"), async data => {
      const query = String(data.get("query")).trim(); if (query.length < 2) throw new Error(sarText("Enter at least two characters.", "Введите не менее двух символов."));
      const users = await api(`users?q=${encodeURIComponent(query)}`); results.replaceChildren();
      if (!users.length) results.append(el("p", sarText("No users found.", "Пользователи не найдены."), "muted"));
      else {
        const form = el("form", null, "form compact-form"), label = el("label", sarText("User", "Пользователь")), select = el("select"); select.name = "user_id";
        users.forEach(user => { const option = el("option", `${user.display_name} · ${user.email}`); option.value = user.id; select.append(option); }); label.append(select); form.append(label);
        formSubmit(form, sarText("Link", "Привязать"), async values => { await post(`volunteers/${person.id}/account`, { user_id: Number(values.get("user_id")), expected_user_id: person.user_id ? Number(person.user_id) : null }); state.message = sarText("Account linked.", "Учётная запись привязана."); await showSection(); }); results.append(form);
      }
      lookup.querySelector('button[type="submit"]').disabled = false;
    });
    section.append(lookup, results);
    if (person.user_id) section.append(button(sarText("Unlink account", "Отвязать учётную запись"), async () => { try { await post(`volunteers/${person.id}/account`, { user_id: null, expected_user_id: Number(person.user_id) }); state.message = sarText("Account unlinked.", "Учётная запись отвязана."); await showSection(); } catch (error) { showError(section, error); } }));
    main.append(section);
  }
  async function newApplication() {
    const { main } = frame(sarText("New report", "Новая заявка"), sarText("Enter details of the missing person and caller", "Укажите основные сведения о пропавшем и заявителе"));
    main.append(button(sarText("← Back to reports", "← К заявкам"), () => void showSection(), "back"));
    const form = el("form", null, "card form");
    const regionLabel = el("label", sarText("Region", "Регион")), region = el("select"); region.name = "region_id"; const empty = el("option", sarText("Unspecified", "Не указан")); empty.value = ""; region.append(empty); regionLabel.append(region); form.append(regionLabel);
    field(form, sarText("Missing person’s name", "Имя пропавшего"), "missing_name", { required: true }); field(form, sarText("Caller name", "Имя заявителя"), "applicant_name", { required: true }); field(form, sarText("Caller phone", "Телефон заявителя"), "applicant_phone", { required: true, max: 50 }); field(form, sarText("Circumstances", "Обстоятельства"), "circumstances", { multiline: true, max: 10000 });
    let draft = readApplicationDraft(), uncertain = !!draft?.uncertain;
    const status = el('p', draft ? sarText('Draft restored in this tab.', 'Черновик восстановлен в этой вкладке.') : sarText('Draft kept in this tab for up to 24 hours.', 'Черновик сохраняется в этой вкладке до 24 часов.'), 'muted'); status.setAttribute('role','status'); form.append(status);
    const submit = el("button", uncertain ? sarText("Retry submission", "Повторить отправку") : sarText("Create report", "Создать заявку"), "primary"); submit.type = "submit"; form.append(submit); main.append(form);
    const controls = () => Array.from(form.querySelectorAll('input,textarea,select'));
    const save = () => { try { sessionStorage.setItem(applicationDraftKey(), JSON.stringify({user:state.me.id,bindings:JSON.stringify(state.me.role_bindings),savedAt:Date.now(),values:Object.fromEntries(new FormData(form)),key:draft?.key || null,uncertain})); return true; } catch (_) { status.textContent = sarText('Could not save draft in this tab.', 'Черновик не удалось сохранить в этой вкладке.'); return false; } };
    const freeze = () => controls().forEach(control => { control.disabled = uncertain; });
    form.addEventListener('input', () => { if (!uncertain) save(); }); form.addEventListener('change', () => { if (!uncertain) save(); });
    form.addEventListener("submit", async event => {
      event.preventDefault(); form.querySelectorAll('.error').forEach(node => node.remove());
      const values = uncertain ? draft.values : Object.fromEntries(new FormData(form));
      if (!uncertain) { try { draft = {values, key:newRequestKey()}; } catch(error) { showError(form,error); return; } uncertain = true; if (!save()) { uncertain = false; showError(form,new Error(sarText('Could not save data for safe retry.', 'Не удалось сохранить данные для безопасного повтора.'))); return; } }
      freeze(); submit.disabled = true; status.textContent = sarText('Sending…', 'Отправляем…');
      try { const result = await post('applications', values, draft.key); sessionStorage.removeItem(applicationDraftKey()); status.textContent = sarText('Saved.', 'Сохранено.'); state.message = sarText('Report created.', 'Заявка создана.'); await application(result.id); }
      catch (error) {
        if (error.status && error.status >= 400 && error.status < 500 && ![401,403,408,429].includes(error.status)) { uncertain = false; draft = {key:null}; freeze(); save(); submit.textContent = sarText('Create report', 'Создать заявку'); status.textContent = sarText('Report not saved. Your entries remain in the form.', 'Заявка не сохранена. Введённые данные остались в форме.'); }
        else { submit.textContent = sarText('Retry submission', 'Повторить отправку'); status.textContent = sarText('No response or session expired. Reconnect and retry with the same data.', 'Ответ не получен или сессия завершена. После восстановления связи повторите отправку с теми же данными.'); }
        if (!accessClosed) { showError(form,error); submit.disabled = false; }
      }
    });
    if (draft?.values) {
      controls().forEach(control=>{control.disabled=true;});submit.disabled=true;status.textContent=sarText('Checking draft access…', 'Проверяем доступ к черновику…');
      try { await api(`applications/draft-access?region_id=${encodeURIComponent(draft.values.region_id||'')}`); }
      catch(error) { if([403,404].includes(error.status)){try{sessionStorage.removeItem(applicationDraftKey());}catch(_){} status.textContent=sarText('Draft access no longer confirmed; draft deleted.', 'Доступ к черновику больше не подтверждён; черновик удалён.');} else {status.textContent=sarText('Could not verify access. Draft saved; retry after reconnecting.', 'Не удалось проверить доступ. Черновик сохранён; повторите после восстановления связи.');} if(!accessClosed)showError(form,error); return; }
      controls().filter(control => control !== region).forEach(control => { if (Object.hasOwn(draft.values, control.name)) control.value = draft.values[control.name]; });submit.disabled=false;status.textContent=sarText('Draft restored in this tab.', 'Черновик восстановлен в этой вкладке.');
    }
    try { const regions = await api("regions"); regions.forEach(item => { const option = el("option", item.name); option.value = item.id; region.append(option); }); if (draft?.values) { region.value = draft.values.region_id || ''; freeze(); } else if (regions.length === 1 && !state.me.role_bindings.some(binding => binding.scope_type === "global")) region.value = regions[0].id; }
    catch (error) { if (draft?.values?.region_id) { const option=el('option',sarText('Saved region', 'Сохранённый регион')); option.value=draft.values.region_id; region.append(option); region.value=option.value; } freeze(); showError(form, error); }
  }
  function details(container, pairs) { const card = el("div", null, "card detail"); pairs.forEach(([name, value]) => { if (value === undefined || value === null || value === "") return; const item = el("div"); item.append(el("span", name), el("strong", value)); card.append(item); }); container.append(card); }
  async function application(id) {
    const { main } = frame(sarText("Report", "Заявка"), sarText("Report details", "Карточка обращения")); main.append(button(sarText("← Back to reports", "← К заявкам"), () => void showSection(), "back"));
    try {
      const item = await api(`applications/${id}`);
      details(main, [[sarText("Missing person", "Пропавший"), item.missing_name], [sarText("Status", "Статус"), statusText(item.status)], [sarText("Caller", "Заявитель"), item.applicant_name], [sarText("Phone", "Телефон"), item.applicant_phone], [sarText("Circumstances", "Обстоятельства"), item.circumstances], [sarText("Next action", "Следующее действие"), item.next_action]]);
      const actions = el("div", null, "actions"); actions.style.marginTop = "18px";
      if (item.status !== "CONVERTED_TO_SEARCH") actions.append(button(sarText("Create search", "Создать поиск"), async () => { try { const result = await post(`applications/${id}/convert-to-search`, {}); state.section = "searches"; state.message = sarText("Search created.", "Поиск создан."); await search(result.id); } catch (error) { showError(actions, error); } }, "primary")); main.append(actions);
      const areas = el("div", null, "search-areas"); main.append(areas);
      if (item.permissions.manage) void applicationWork(areas, item);
      void applicationCalls(areas, item);
    } catch (error) { showError(main, error); }
  }
  function localDateTime(utc) {
    if (!utc) return "";
    const date = new Date(utc.replace(" ", "T") + "Z"); if (Number.isNaN(date.getTime())) return "";
    const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000); return local.toISOString().slice(0, 16);
  }
  function asUtc(value) { if (!value) return null; const date = new Date(value); if (Number.isNaN(date.getTime())) throw new Error(sarText("Invalid date.", "Некорректная дата.")); return date.toISOString().replace(/\.\d{3}Z$/, "Z"); }
  async function applicationWork(parent, item) {
    const section = el("section", null, "card workspace-section"); section.append(el("h2", sarText("Report follow-up", "Работа по заявке"))); parent.append(section);
    try {
      const assignees = await api(`application-assignees?region_id=${encodeURIComponent(item.region_id || "")}`);
      const form = el("form", null, "form"), label = el("label", sarText("Owner", "Ответственный")), select = el("select"); select.name = "assigned_to_id";
      const none = el("option", sarText("Unassigned", "Не назначен")); none.value = ""; select.append(none);
      assignees.forEach(user => { const option = el("option", user.display_name); option.value = user.id; select.append(option); });
      if (item.assigned_to_id && !assignees.some(user => Number(user.id) === Number(item.assigned_to_id))) { const option = el("option", sarText(`Staff member unavailable · ID ${item.assigned_to_id}`, `Недоступный сотрудник · ID ${item.assigned_to_id}`)); option.value = item.assigned_to_id; select.append(option); }
      select.value = item.assigned_to_id || ""; label.append(select); form.append(label);
      const action = field(form, sarText("Next action", "Следующее действие"), "next_action", {max:500}); action.value = item.next_action || "";
      const due = field(form, sarText("Due", "Срок"), "next_action_due_at"); due.type = "datetime-local"; due.value = localDateTime(item.next_action_due_at);
      const urgencyLabel = el("label", sarText("Priority", "Срочность")), urgency = el("select"); urgency.name = "urgency";
      [["low", sarText("Low", "Низкая")], ["normal", sarText("Normal", "Обычная")], ["urgent", sarText("Urgent", "Срочная")]].forEach(([value, title]) => { const option = el("option", title); option.value = value; urgency.append(option); }); urgency.value = item.urgency || "normal"; urgencyLabel.append(urgency); form.append(urgencyLabel);
      let revision = Number(item.work_revision);
      const comparison = el("div");
      formSubmit(form, sarText("Save action", "Сохранить действие"), async data => {
        try {
          await post(`applications/${item.id}/work`, {
            assigned_to_id: data.get("assigned_to_id") ? Number(data.get("assigned_to_id")) : null,
            next_action: data.get("next_action"), next_action_due_at: asUtc(data.get("next_action_due_at")),
            urgency: data.get("urgency"), work_revision: revision
          });
        } catch (error) {
          if (error.code === 'sar_conflict') {
            comparison.replaceChildren(button(sarText("Show current data", "Показать актуальные данные"), async () => {
              try {
                const current = await api(`applications/${item.id}`);
                if (!current.permissions.manage) throw new Error(sarText("Edit permissions changed.", "Права на редактирование изменились."));
                revision = Number(current.work_revision);
                const assignee = assignees.find(user => Number(user.id) === Number(current.assigned_to_id));
                comparison.replaceChildren(el("p", sarText("Another team member saved changes. Compare the values below with your entries. You can save your values after comparing.", "Другой сотрудник сохранил данные. Сравните значения ниже со своим вводом. После сравнения можно сохранить ваши значения."), "muted"));
                details(comparison, [
                  [sarText("Next action on server", "Следующее действие на сервере"), current.next_action || sarText("Unspecified", "Не указано")],
                  [sarText("Owner on server", "Ответственный на сервере"), assignee?.display_name || (current.assigned_to_id ? `ID ${current.assigned_to_id}` : sarText("Unassigned", "Не назначен"))],
                  [sarText("Due date on server", "Срок на сервере"), localDateTime(current.next_action_due_at) || sarText("Unspecified", "Не указан")],
                  [sarText("Priority on server", "Срочность на сервере"), {low:sarText("Low", "Низкая"), normal:sarText("Normal", "Обычная"), urgent:sarText("Urgent", "Срочная")}[current.urgency]]
                ]);
              } catch (refreshError) { showError(comparison, refreshError); }
            }));
          }
          throw error;
        }
        state.message = sarText("Action saved.", "Рабочее действие сохранено.");
        await application(item.id);
      });
      section.append(form, comparison);
    } catch (error) { showError(section, error); }
  }
  async function applicationCalls(parent, item) {
    const section = el("section", null, "card workspace-section"); section.append(el("h2", sarText("Call log", "Журнал звонков"))); parent.append(section);
    try {
      const calls = await api(`applications/${item.id}/calls`);
      const names = {answered:sarText("Connected", "Состоялся"),no_answer:sarText("No answer", "Нет ответа"),callback:sarText("Call back", "Перезвонить"),transferred:sarText("Referred", "Передан"),other:sarText("Other", "Другое")};
      if (!calls.length) section.append(el("p", sarText("No calls yet.", "Звонков пока нет."), "muted"));
      calls.forEach(call => { entry(section, names[call.outcome] || call.outcome, call.created_at); if (call.note) section.append(el("p", call.note)); if (call.contact) section.append(el("p", sarText(`Contact: ${call.contact}`, `Контакт: ${call.contact}`), "muted")); });
      if (!item.permissions.manage) return;
      const form = el("form", null, "form compact-form"), label = el("label", sarText("Call outcome", "Результат звонка")), outcome = el("select"); outcome.name = "outcome";
      Object.entries(names).forEach(([value, title]) => { const option = el("option", title); option.value = value; outcome.append(option); }); label.append(outcome); form.append(label);
      field(form, sarText("Call notes", "Запись разговора"), "note", {required:true,multiline:true,max:5000}); if (item.permissions.sensitive) field(form, sarText("Contact", "Контакт"), "contact", {max:200});
      const follow = field(form, sarText("Call back", "Перезвонить"), "follow_up_at"); follow.type = "datetime-local";
      draftForm(form,`call:${item.id}`,sarText("Add call", "Добавить звонок"),data=>({outcome:data.outcome,note:data.note,contact:data.contact||"",follow_up_at:asUtc(data.follow_up_at)}),(payload,key)=>post(`applications/${item.id}/calls`,payload,key),async()=>{state.message=sarText("Call added.", "Звонок добавлен.");await application(item.id);}); section.append(form);
    } catch (error) { showError(section, error); }
  }
  async function search(id) {
    const { main } = frame(sarText("Search", "Поиск"), sarText("Search details", "Рабочая карточка")); main.append(button(sarText("← Back to searches", "← К поискам"), () => void showSection(), "back"));
    try {
      const item = await api(`searches/${id}`); details(main, [[sarText("Number", "Номер"), item.number], [sarText("Status", "Статус"), statusText(item.status)], [sarText("Created", "Создан"), item.created_at]]);
      const areas = el("div", null, "search-areas"); main.append(areas);
      await Promise.all([
        searchArea(areas, id, "tasks", sarText("Tasks", "Задачи"), renderTasks),
        searchArea(areas, id, "groups", sarText("Groups", "Группы"), renderGroups),
        searchArea(areas, id, "registrations", sarText("Participants", "Участники"), renderRegistrations),
        searchArea(areas, id, "leads", sarText("Information", "Сведения"), renderLeads),
        searchArea(areas, id, "orientations", sarText("Bulletins", "Ориентировки"), (body, items, searchId) => renderOrientations(body, items, searchId, item.permissions.information_manage)),
        searchArea(areas, id, "attachments", sarText("Files", "Материалы"), (body, files, searchId) => renderFiles(body, files, searchId, item.permissions.files_manage))
      ]);
    }
    catch (error) { showError(main, error); }
  }
  async function searchArea(parent, id, path, title, render) {
    const section = el("section", null, "card workspace-section"); section.append(el("h2", title)); const body = el("div", sarText("Loading…", "Загрузка…")); section.append(body); parent.append(section);
    try { const items = await api(`searches/${id}/${path}`); body.replaceChildren(); render(body, items, id); }
    catch (error) { if (error.status === 403 || error.status === 404) section.remove(); else { body.replaceChildren(); showError(body, error); } }
  }
  function entry(container, title, meta, extra) {
    const line = el("div", null, "workspace-entry"), content = el("div"); content.append(el("strong", title)); if (meta) content.append(el("small", meta)); line.append(content); if (extra) line.append(extra); container.append(line);
  }
  function formSubmit(form, label, action) {
    const submit = el("button", label, "primary"); submit.type = "submit"; form.append(submit);
    form.addEventListener("submit", async event => { event.preventDefault(); submit.disabled = true; form.querySelectorAll(".error").forEach(node => node.remove()); try { await action(new FormData(form)); } catch (error) { showError(form, error); submit.disabled = false; } });
  }
  function renderTasks(body, items, id) {
    if (!items.length) body.append(el("p", sarText("No tasks yet.", "Задач пока нет."), "muted"));
    items.forEach(item => {
      const section = el("div"); entry(section, item.title, `${item.number ? `№ ${item.number} · ` : ""}${statusText(item.status)}`);
      if (item.instructions) section.append(el("p", item.instructions, "muted"));
      if (item.result) section.append(el("p", sarText(`Result: ${item.result}`, `Результат: ${item.result}`)));
      if (item.status === "READY") {
        const assign = button(sarText("Assign to group", "Назначить группе"), async () => {
          assign.disabled = true;
          try {
            const groups = (await api(`searches/${id}/groups`)).filter(group => group.status === "AT_HQ");
            if (!groups.length) throw new Error(sarText("No available groups at base.", "Нет свободных групп в штабе."));
            const form = el("form", null, "form compact-form"), label = el("label", sarText("Group", "Группа")), select = el("select"); select.name = "group_id";
            groups.forEach(group => { const option = el("option", group.callsign); option.value = group.id; select.append(option); }); label.append(select); form.append(label);
            formSubmit(form, sarText("Assign", "Назначить"), async data => { await post(`tasks/${item.id}/assign`, Object.fromEntries(data)); state.message = sarText("Task assigned.", "Задача назначена."); await search(id); }); section.append(form);
          } catch (error) { showError(section, error); assign.disabled = false; }
        }); section.append(assign);
      }
      if (["IN_PROGRESS", "RESULT_PENDING"].includes(item.status)) {
        const form = el("form", null, "form compact-form"); field(form, sarText("Task result", "Итог задачи"), "result", { required: true, multiline: true, max: 10000 });
        formSubmit(form, sarText("Complete task", "Завершить задачу"), async data => { await post(`tasks/${item.id}/complete`, {result:data.get("result"), expected_status:item.status}); state.message = sarText("Task completed.", "Задача завершена."); await search(id); }); section.append(form);
      }
      body.append(section);
    });
    const form = el("form", null, "form compact-form"); field(form, sarText("New task", "Новая задача"), "title", { required: true, max: 250 }); field(form, sarText("Description", "Описание"), "instructions", { multiline: true, max: 10000 });
    formSubmit(form, sarText("Add task", "Добавить задачу"), async data => { await post(`searches/${id}/tasks`, Object.fromEntries(data)); state.message = sarText("Task added.", "Задача добавлена."); await search(id); }); body.append(form);
  }
  function renderRegistrations(body, items, id) {
    if (!items.length) body.append(el("p", sarText("No participants registered yet.", "Участники ещё не зарегистрированы."), "muted"));
    items.forEach(item => entry(body, item.full_name, [item.callsign, statusText(item.status)].filter(Boolean).join(" · ")));
    const load = button(sarText("Register participant", "Зарегистрировать участника"), () => {
      load.disabled = true;
      const lookup = el("form", null, "form compact-form"); field(lookup, sarText("Volunteer name or call sign", "Имя или позывной добровольца"), "query", { required: true, max: 100 });
      const results = el("div");
      formSubmit(lookup, sarText("Find", "Найти"), async data => {
        const query = String(data.get("query")).trim(); if (query.length < 2) throw new Error(sarText("Enter at least two characters.", "Введите не менее двух символов."));
        const volunteers = await api(`searches/${id}/volunteer-candidates?q=${encodeURIComponent(query)}`);
        results.replaceChildren();
        if (!volunteers.length) results.append(el("p", sarText("No available participants found.", "Свободные участники не найдены."), "muted"));
        else {
          const form = el("form", null, "form compact-form"), label = el("label", sarText("Volunteer", "Доброволец")), select = el("select"); select.name = "volunteer_id";
          volunteers.forEach(person => { const option = el("option", [person.full_name, person.callsign].filter(Boolean).join(" · ")); option.value = person.id; select.append(option); }); label.append(select); form.append(label);
          formSubmit(form, sarText("Register", "Зарегистрировать"), async registration => { await post(`searches/${id}/registrations`, Object.fromEntries(registration)); state.message = sarText("Participant registered.", "Участник зарегистрирован."); await search(id); }); results.append(form);
        }
        lookup.querySelector('button[type="submit"]').disabled = false;
      }); body.append(lookup, results);
    }); body.append(load);
  }
  async function departureForm(parent, groupId, refresh) {
    const users = await api(`groups/${groupId}/responsibles`), form = el("form", null, "form compact-form");
    const due = field(form, sarText("Expected return (optional)", "Ожидаемое возвращение (необязательно)"), "expected_return_at"); due.type = "datetime-local";
    const label = el("label", sarText("Owner if time specified", "Ответственный при указанном времени")), select = el("select"); select.name = "responsible_user_id";
    const empty = el("option", sarText("Select owner", "Выберите ответственного")); empty.value = ""; select.append(empty);
    users.forEach(user => { const option = el("option", user.display_name); option.value = user.id; select.append(option); }); label.append(select); form.append(label);
    formSubmit(form, sarText("Confirm departure", "Подтвердить выход"), async data => {
      const expected = data.get("expected_return_at"), responsible = data.get("responsible_user_id");
      if (!!expected !== !!responsible) throw new Error(sarText("Specify both time and owner.", "Укажите время и ответственного вместе."));
      await post(`groups/${groupId}/depart`, {expected_return_at: asUtc(expected), responsible_user_id: responsible ? Number(responsible) : null});
      state.message = sarText("Departure recorded.", "Выход отмечен."); await refresh();
    }); parent.append(form);
  }
  function correctionControls(parent, record, refresh) {
    if (record.cancelled_at) return;
    const controls = el("div", null, "actions"); parent.append(controls);
    [["departed_at", sarText("Correct departure time", "Исправить время выхода")], ...(record.returned_at ? [["returned_at", sarText("Correct return time", "Исправить время возврата")]] : [])].forEach(([name, label]) => controls.append(button(label, () => {
      const form = el("form", null, "form compact-form"), time = field(form, sarText("Correct time", "Правильное время"), "value", {required:true}); time.type = "datetime-local"; time.value = localDateTime(record[name]); field(form, sarText("Reason for correction", "Причина исправления"), "reason", {required:true, multiline:true, max:2000});
      formSubmit(form, sarText("Save correction", "Сохранить исправление"), async data => { await post(`deployments/${record.id}/correct-time`, {field:name, value:asUtc(data.get("value")), expected_value:record[name], reason:data.get("reason")}); state.message = sarText("Correction saved.", "Исправление сохранено."); await refresh(); }); controls.append(form);
    })));
    const kind = record.returned_at ? "return" : "departure";
    controls.append(button(kind === "return" ? sarText("Undo return", "Отменить возврат") : sarText("Undo departure", "Отменить выход"), () => { const form = el("form", null, "form compact-form"); field(form, sarText("Reason for cancellation", "Причина отмены"), "reason", {required:true, multiline:true, max:2000}); formSubmit(form, sarText("Confirm cancellation", "Подтвердить отмену"), async data => { await post(`deployments/${record.id}/cancel`, {kind, reason:data.get("reason"), expected_departed_at:record.departed_at, expected_returned_at:record.returned_at}); state.message = sarText("Entry cancelled.", "Отметка отменена."); await refresh(); }); controls.append(form); }));
  }
  function correctionValues(value) {
    const names = {departed_at:sarText("departure", "выход"), returned_at:sarText("return", "возврат"), returned_by:sarText("return recorded by", "автор возврата"), departure:sarText("departure", "выход"), departure_cancelled_at:sarText("departure cancelled", "выход отменён")};
    try { return Object.entries(JSON.parse(value)).map(([key, item]) => sarText(`${names[key] || key}: ${item === null ? "none" : item}`, `${names[key] || key}: ${item === null ? "нет" : item}`)).join(", "); } catch (_) { return sarText("data unavailable", "данные недоступны"); }
  }
  function renderGroups(body, groups, id) {
    if (!groups.length) body.append(el("p", sarText("No groups yet.", "Групп пока нет."), "muted"));
    groups.forEach(group => {
      const actions = el("div", null, "actions group-actions");
      if (["ASSIGNED", "ON_TASK"].includes(group.status)) {
        const action = group.status === "ASSIGNED" ? "depart" : "return";
        actions.append(button(action === "depart" ? sarText("Record departure", "Отметить выход") : sarText("Record return", "Отметить возврат"), async () => { try { if (action === "depart") { await departureForm(actions, group.id, () => search(id)); } else { await post(`groups/${group.id}/return`, {}); state.message = sarText("Return recorded.", "Возврат отмечен."); await search(id); } } catch (error) { showError(actions, error); } }));
      }
      actions.append(button(sarText("History", "История"), async () => { try { const records = await api(`groups/${group.id}/deployments`); const history = el("div", null, "group-history"); if (!records.length) history.append(el("p", sarText("No departures yet.", "Выходов пока нет."), "muted")); records.forEach(record => { const item = el("section", null, "card"); item.append(el("strong", record.task_title || sarText("Task", "Задача")), el("p", sarText(`Departure: ${record.departed_at} UTC · ${record.departed_by_name || "unknown author"}`, `Выход: ${record.departed_at} UTC · ${record.departed_by_name || "автор неизвестен"}`)), el("p", record.returned_at ? sarText(`Return: ${record.returned_at} UTC · ${record.returned_by_name || "unknown author"}`, `Возврат: ${record.returned_at} UTC · ${record.returned_by_name || "автор неизвестен"}`) : record.cancelled_at ? sarText("Departure cancelled", "Выход отменён") : sarText("On assignment", "На задаче"))); if (record.expected_return_at) item.append(el("p", sarText(`Expected: ${record.expected_return_at} UTC · ${record.responsible_name || "unknown owner"}`, `Ожидается: ${record.expected_return_at} UTC · ${record.responsible_name || "ответственный неизвестен"}`))); if (record.people.length) item.append(el("p", sarText(`Roster: ${record.people.map(person => person.full_name || "Participant removed").join(", ")}`, `Состав: ${record.people.map(person => person.full_name || "Участник удалён").join(", ")}`))); record.corrections.forEach(change => item.append(el("p", sarText(`Correction: ${change.reason} · ${change.actor_name || "unknown author"} · ${change.created_at} UTC · before: ${correctionValues(change.before_data)} · after: ${correctionValues(change.after_data)}`, `Исправление: ${change.reason} · ${change.actor_name || "автор неизвестен"} · ${change.created_at} UTC · было: ${correctionValues(change.before_data)} · стало: ${correctionValues(change.after_data)}`), "muted"))); correctionControls(item, record, () => search(id)); history.append(item); }); actions.append(history); } catch (error) { showError(actions, error); } }));
      if (group.status === "AT_HQ") actions.append(button(sarText("Edit roster", "Изменить состав"), async () => { try {
        const people = await api(`searches/${id}/registrations`), form = el("form", null, "form compact-form"), label = el("label", sarText("Group leader", "Старший группы")), leader = el("select"); leader.name = "leader_registration_id";
        people.forEach(person => { const option = el("option", person.full_name); option.value = person.id; leader.append(option); }); leader.value = group.leader_registration_id; label.append(leader); form.append(label);
        const members = el("fieldset"); members.append(el("legend", sarText("Group roster", "Состав группы"))); people.forEach(person => { const row = el("label", null, "member-option"), input = el("input"); input.type = "checkbox"; input.name = "member"; input.value = person.id; input.checked = group.member_ids.includes(person.id); row.append(input, document.createTextNode(person.full_name)); members.append(row); }); form.append(members);
        formSubmit(form, sarText("Save roster", "Сохранить состав"), async data => { const ids = data.getAll("member"), leaderId = data.get("leader_registration_id"); if (!ids.includes(leaderId)) throw new Error(sarText("Include the leader in the roster.", "Добавьте старшего в состав группы.")); await post(`groups/${group.id}/members`, {leader_registration_id: leaderId, registration_ids: ids, members_revision:Number(group.members_revision)}); state.message = sarText("Roster saved.", "Состав сохранён."); await search(id); }); actions.append(form);
      } catch (error) { showError(actions, error); } }));
      const names = (group.members || []).map(person => sarText(`${person.full_name}${person.registration_id === group.leader_registration_id ? " (leader)" : ""}`, `${person.full_name}${person.registration_id === group.leader_registration_id ? " (старший)" : ""}`)).join(", ");
      const section = el("section", null, "group-entry"); entry(section, group.callsign, sarText(`${group.status === "AT_HQ" && group.last_returned_at ? "Returned to base" : statusText(group.status)} · ${names || `participants: ${group.member_ids.length}`}`, `${group.status === "AT_HQ" && group.last_returned_at ? "Вернулась в штаб" : statusText(group.status)} · ${names || `участников: ${group.member_ids.length}`}`)); section.append(actions); body.append(section);
      if (group.active_deployment) { const active = group.active_deployment; body.append(el("p", sarText(`${active.overdue ? "Overdue · " : "On assignment · "}${active.task_title || "Task"} · departure ${active.departed_at} UTC${active.expected_return_at ? ` · expected ${active.expected_return_at} UTC · ${active.responsible_name || "unknown owner"}` : ""}`, `${active.overdue ? "Просрочено · " : "На задаче · "}${active.task_title || "Задача"} · выход ${active.departed_at} UTC${active.expected_return_at ? ` · ожидали ${active.expected_return_at} UTC · ${active.responsible_name || "ответственный неизвестен"}` : ""}`), active.overdue ? "error" : "muted")); }
    });
    const create = button(sarText("Create group", "Создать группу"), async () => {
      create.disabled = true;
      try {
        const people = await api(`searches/${id}/registrations`);
        if (!people.length) throw new Error(sarText("Register participants first.", "Сначала зарегистрируйте участников поиска."));
        const form = el("form", null, "form compact-form"); field(form, sarText("Group call sign", "Позывной группы"), "callsign", { required: true, max: 100 });
        const leaderLabel = el("label", sarText("Group leader", "Старший группы")), leader = el("select"); leader.name = "leader_registration_id";
        people.forEach(person => { const option = el("option", person.full_name); option.value = person.id; leader.append(option); }); leaderLabel.append(leader); form.append(leaderLabel);
        const members = el("fieldset"), legend = el("legend", sarText("Group roster", "Состав группы")); members.append(legend);
        people.forEach(person => { const label = el("label", null, "member-option"), input = el("input"); input.type = "checkbox"; input.name = "member"; input.value = person.id; label.append(input, document.createTextNode(person.full_name)); members.append(label); }); form.append(members);
        formSubmit(form, sarText("Create", "Создать"), async data => { const selected = data.getAll("member"); const leaderId = data.get("leader_registration_id"); if (!selected.includes(leaderId)) throw new Error(sarText("Include the leader in the roster.", "Добавьте старшего в состав группы.")); await post(`searches/${id}/groups`, { callsign: data.get("callsign"), leader_registration_id: leaderId, registration_ids: selected }); state.message = sarText("Group created.", "Группа создана."); await search(id); }); body.append(form);
      } catch (error) { showError(body, error); create.disabled = false; }
    }); body.append(create);
  }
  async function myTasks() {
    const { main } = frame(sarText("My tasks", "Мои задачи"), sarText("Assignments and results", "Назначения участника и результаты")); const list = el("div", null, "grid"); main.append(list);
    try {
      const tasks = await api(`tasks/mine?page=${state.page}`);
      if (!tasks.length) list.append(el("p", sarText("No tasks assigned.", "Назначенных задач нет."), "muted"));
      tasks.forEach(task => {
        const card = el("section", null, "card"); card.append(el("h2", task.title), el("p", sarText(`Search № ${task.search_number} · ${task.group_callsign || "Individual assignment"} · ${statusText(task.status)}`, `Поиск № ${task.search_number} · ${task.group_callsign || "Личное назначение"} · ${statusText(task.status)}`), "muted"));
        if (task.instructions) card.append(el("p", task.instructions));
        if (task.can_depart || task.can_return) { const action = task.can_depart ? "depart" : "return"; card.append(button(task.can_depart ? sarText("Record group departure", "Отметить выход группы") : sarText("Record group return", "Отметить возврат группы"), async () => { try { if (action === "depart") { await departureForm(card, task.assigned_group_id, myTasks); } else { await post(`groups/${task.assigned_group_id}/return`, {}); state.message = sarText("Return recorded.", "Возврат отмечен."); await myTasks(); } } catch (error) { showError(card, error); } })); }
        if (task.status === "IN_PROGRESS" || readDraft(`result:${task.id}`)?.uncertain) { const form = el("form", null, "form compact-form"); field(form, sarText("Result", "Результат"), "result", { required: true, multiline: true, max: 10000 }); draftForm(form,`result:${task.id}`,sarText("Submit result", "Отправить результат"),data=>data,(payload,key)=>post(`tasks/${task.id}/report`,payload,key),async()=>{state.message=sarText("Result submitted.", "Результат отправлен.");await myTasks();}); card.append(form); }
        list.append(card);
      });
      const controls = el("div", null, "actions"); if (state.page > 1) controls.append(button(sarText("Previous", "Назад"), () => { state.page--; void myTasks(); })); if (tasks.length === 50) controls.append(button(sarText("Next", "Следующие"), () => { state.page++; void myTasks(); })); list.append(controls);
    } catch (error) { showError(list, error); }
  }
  async function resumeTaskDraft(id) {
    const {main}=frame(sarText('Result draft', 'Черновик результата'),sarText('Checking task access', 'Проверяем доступ к задаче'));
    try {
      const task=await api(`tasks/${encodeURIComponent(id)}/draft-access`), draft=readDraft(`result:${id}`);
      if(!draft)throw new Error(sarText('Draft missing or expired.', 'Черновик недоступен или срок его хранения истёк.'));
      main.append(el('h2',task.title));const form=el('form',null,'card form');field(form,sarText('Result', 'Результат'),'result',{required:true,multiline:true,max:10000});
      draftForm(form,`result:${id}`,sarText('Submit result', 'Отправить результат'),data=>data,(payload,key)=>post(`tasks/${id}/report`,payload,key),async()=>{state.message=sarText('Result submitted.', 'Результат отправлен.');state.section='mine';await myTasks();});
      if(task.status!=='IN_PROGRESS'&&!draft.uncertain){form.append(el('p',sarText('Task no longer accepts results. Check with HQ.', 'Задача больше не принимает новые результаты. Проверьте данные со штабом.'),'error'));form.querySelector('button[type=submit]').disabled=true;}
      main.append(form);
    }catch(error){if([403,404].includes(error.status)){try{sessionStorage.removeItem(draftKey(`result:${id}`));}catch(_){}}showError(main,error);}
  }
  function renderLeads(body, items, id) {
    if (!items.length) body.append(el("p", sarText("No information yet.", "Сведений пока нет."), "muted"));
    items.forEach(item => entry(body, item.description, sarText(`${statusText(item.status)} · reliability ${item.confidence}/5`, `${statusText(item.status)} · достоверность ${item.confidence}/5`)));
    const form = el("form", null, "form compact-form"); field(form, sarText("Message", "Сообщение"), "description", { required: true, multiline: true, max: 10000 }); field(form, sarText("Witness name", "Имя свидетеля"), "reporter_name"); field(form, sarText("Contact", "Контакт"), "reporter_contact");
    draftForm(form,`lead:${id}`,sarText("Add information", "Добавить сведения"),data=>data,(payload,key)=>post(`searches/${id}/leads`,payload,key),async()=>{state.message=sarText("Information added.", "Сведения добавлены.");await search(id);}); body.append(form);
  }
  function renderOrientations(body, items, id, canManage) {
    if (!items.length) body.append(el("p", sarText("No bulletins yet.", "Ориентировок пока нет."), "muted"));
    const names = {DRAFT:sarText("Draft", "Черновик"), REVIEW:sarText("Under review", "На проверке"), APPROVED:sarText("Approved", "Согласована"), PUBLISHED:sarText("Marked published", "Отмечена опубликованной"), OUTDATED:sarText("Outdated", "Устарела"), REMOVED:sarText("Withdrawn", "Снята")};
    const fieldNames = {missing_name:sarText("Missing person", "Пропавший"),missing_age:sarText("Age", "Возраст"),search_number:sarText("Search number", "Номер поиска"),contact_instruction:sarText("Contact", "Контакт для связи"),status_note:sarText("Note", "Примечание"),description:sarText("Description", "Описание")};
    items.forEach(item => {
      const version = item.latest_version, section = el("div", null, "orientation-entry");
      entry(section, version?.content?.title || sarText("Bulletin", "Ориентировка"), sarText(`${names[item.status] || item.status} · version ${version?.version || "—"}`, `${names[item.status] || item.status} · версия ${version?.version || "—"}`));
      if (version?.content) Object.entries(version.content).filter(([key,value]) => key !== "title" && value).forEach(([key,value]) => { const line = el("p", null, "orientation-field"); line.append(el("span", fieldNames[key] || sarText("More details", "Дополнительно")), el("strong", value)); section.append(line); });
      if (canManage && version) {
        const actions = el("div", null, "actions");
        actions.append(button(sarText("Change status", "Изменить статус"), () => {
          const form = el("form", null, "form compact-form"), label = el("label", sarText("Status", "Статус")), select = el("select"); select.name = "status";
          Object.entries(names).forEach(([value,title]) => { const option = el("option",title); option.value=value; select.append(option); }); select.value = version.status; label.append(select); form.append(label, el("p", sarText("Marking as published does not distribute the bulletin.", "Отметка о публикации не размещает ориентировку автоматически."), "muted"));
          formSubmit(form, sarText("Save status", "Сохранить статус"), async data => { await post(`orientation-versions/${version.id}/status`, {status:data.get("status"),revision:Number(version.revision)}); state.message = sarText("Bulletin status updated.", "Статус ориентировки изменён."); await search(id); }); section.append(form);
        }));
        actions.append(button(sarText("New version", "Новая версия"), () => {
          const form = el("form", null, "form compact-form"), title = field(form, sarText("Title", "Заголовок"), "title", {required:true,max:500}); title.value = version.content?.title || "";
          const info = field(form, sarText("Bulletin text", "Текст ориентировки"), "description", {multiline:true,max:10000}); info.value = version.content?.description || "";
          formSubmit(form, sarText("Save version", "Сохранить версию"), async data => { const content = {...version.content, title:data.get("title"), description:data.get("description")}; await post(`orientations/${item.id}/versions`, {latest_version:Number(version.version),format:version.format,content}); state.message = sarText("Bulletin version created.", "Версия ориентировки создана."); await search(id); }); section.append(form);
        })); section.append(actions);
      }
      body.append(section);
    });
    if (!canManage) return;
    const form=el("form",null,"form compact-form"); field(form,sarText("New bulletin title", "Заголовок новой ориентировки"),"title",{required:true,max:500}); field(form,sarText("Bulletin text", "Текст ориентировки"),"description",{multiline:true,max:10000});
    const label=el("label",sarText("Format", "Формат")), select=el("select");select.name="format";[["WEB",sarText("Web", "Веб")],["A4","A4"],["A5","A5"],["SOCIAL",sarText("Social media", "Соцсети")],["STORIES",sarText("Stories", "Истории")],["TELEGRAM","Telegram"]].forEach(([value,title])=>{const option=el("option",title);option.value=value;select.append(option);});label.append(select);form.append(label);
    formSubmit(form,sarText("Create bulletin", "Создать ориентировку"),async data=>{await post(`searches/${id}/orientations`,{format:data.get("format"),content:{title:data.get("title"),description:data.get("description")}});state.message=sarText("Bulletin draft created.", "Черновик ориентировки создан.");await search(id);});body.append(form);
  }
  function renderFiles(body, items, id, canUpload) {
    if (!items.length) body.append(el("p", sarText("No files yet.", "Материалов пока нет."), "muted"));
    items.forEach(item => entry(body, item.name, item.access_level === "team" ? sarText("Search participants", "Для участников поиска") : sarText("Restricted access", "Ограниченный доступ"), button(sarText("Download", "Скачать"), async () => {
      try {
        const response = await fetch(`${config.api}attachments/${encodeURIComponent(item.id)}/file`, { credentials: "same-origin", cache: "no-store", headers: { "X-WP-Nonce": config.nonce } });
        if (!response.ok) { const error = await response.json().catch(() => ({})); throw new Error(error.message || sarText("Download failed.", "Не удалось скачать файл.")); }
        const url = URL.createObjectURL(await response.blob()), link = el("a"); link.href = url; link.download = item.name; document.body.append(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(url), 60000);
      } catch (error) { showError(body, error); }
    })));
    if (!canUpload) return;
    const form = el("form", null, "form compact-form"), label = el("label", sarText("Add file", "Добавить файл")), file = el("input"); file.type = "file"; file.name = "file"; file.required = true; file.accept = ".jpg,.jpeg,.png,.webp,.gif,.pdf,.txt,.gpx"; label.append(file); form.append(label);
    const accessLabel = el("label", sarText("Access", "Доступ")), access = el("select"); access.name = "access_level"; [["restricted", sarText("Restricted", "Ограниченный")], ["team", sarText("Search participants", "Участники поиска")]].forEach(([value, text]) => { const option = el("option", text); option.value = value; access.append(option); }); accessLabel.append(access); form.append(accessLabel);
    formSubmit(form, sarText("Upload file", "Загрузить файл"), async data => { await api(`searches/${id}/attachments`, { method: "POST", body: data }); state.message = sarText("File uploaded.", "Материал загружен."); await search(id); }); body.append(form);
  }
  async function start() {
    try {
      state.me = await api("me"); const drafts=[];
      try { for(let i=sessionStorage.length-1;i>=0;i--) {
        const key=sessionStorage.key(i);
        if(key?.startsWith('sar-control:application:') && key!==applicationDraftKey())sessionStorage.removeItem(key);
        else if(key?.startsWith('sar-control:draft:')) {
          const prefix=`sar-control:draft:${state.me.id}:`;
          if(!key.startsWith(prefix))sessionStorage.removeItem(key);
          else {const id=key.slice(prefix.length);if(readDraft(id))drafts.push(id);}
        }
      } } catch(_){}
      const roles=state.me.role_bindings.map(binding=>binding.role_code);
      if(roles.length&&roles.every(role=>['searcher','group-leader'].includes(role)))state.section='mine';
      else if(roles.length&&roles.every(role=>['hq-registrar','cartographer','remote-helper'].includes(role)))state.section='searches';
      await showSection();
      const banner=el('div',null,'notice'); let hasDraft=false;
      if(readApplicationDraft()){banner.append(button(sarText('Open report draft', 'Открыть черновик заявки'),()=>void newApplication()));hasDraft=true;}
      drafts.forEach(id=>{const [kind,objectId]=id.split(':');if(!objectId)return;const label={call:sarText('Open call draft', 'Открыть черновик звонка'),lead:sarText('Open information draft', 'Открыть черновик сведений'),result:sarText('Open result draft', 'Открыть черновик результата')}[kind];if(!label)return;banner.append(button(label,()=>{if(kind==='call'){state.section='applications';void application(objectId);}else if(kind==='lead'){state.section='searches';void search(objectId);}else{state.section='mine';void resumeTaskDraft(objectId);}}));hasDraft=true;});
      if(hasDraft)root.querySelector('main')?.prepend(banner);
    }
    catch (error) { root.replaceChildren(); showError(root, error); }
  }
  async function checkAccess() {
    if (checkingAccess || accessClosed || !state.me || document.hidden) return;
    checkingAccess = true;
    try {
      const previous = state.me;
      const current = await api('me');
      if (current.id !== previous.id || JSON.stringify(current.role_bindings) !== JSON.stringify(previous.role_bindings)) {
        closeAccess(sarText('Your assignments changed. Data hidden. Sign in again to refresh access.', 'Ваши назначения изменились. Данные закрыты. Войдите повторно для обновления доступа.'));
      }
    } catch (error) {
      if ([401, 403].includes(error.status) && !accessClosed) closeAccess(sarText('Access changed or session expired. Sign in again.', 'Доступ изменён или сессия завершена. Войдите повторно.'));
    } finally { checkingAccess = false; }
  }
  window.addEventListener('focus', () => {purgeExpiredDrafts();void checkAccess();});
  window.addEventListener('online',()=>{serverConnection='unknown';paintConnection();});
  window.addEventListener('offline',()=>{serverConnection='unknown';paintConnection();});
  document.addEventListener('visibilitychange', () => { if (!document.hidden) void checkAccess(); });
  window.setInterval(() => void checkAccess(), 30000);
  window.setInterval(purgeExpiredDrafts,60000);
  window.setInterval(async()=>{if(document.hidden||accessClosed||!state.me)return;try{const list=root.querySelector('.sar-notification-list');if(state.section==='notifications'&&list)await refreshNotifications(list);else await api('notifications');}catch(_){/* Connection indicator is updated by api(). */}},30000);
  void start();
})();
