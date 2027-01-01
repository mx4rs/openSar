/* Scope selection for the existing role-assignment form. */
(() => {
    'use strict';
    const sarText = (en, ru) => SARAdmin.ru ? ru : en;
    const type = document.querySelector('select[name="scope_type"]');
    const original = document.querySelector('input[name="scope_id"]');
    if (!type || !original) return;
    const select = document.createElement('select');
    select.name = 'scope_id';
    select.setAttribute('aria-label', sarText('Matching scope', 'Найденная область доступа'));
    const search = document.createElement('input');
    search.type = 'search';
    search.maxLength = 100;
    search.placeholder = sarText('Name or number', 'Название или номер');
    search.setAttribute('aria-label', sarText('Search access scopes', 'Поиск области доступа'));
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'button';
    button.textContent = sarText('Find scope', 'Найти область');
    const status = document.createElement('span');
    status.setAttribute('role', 'status');
    const wrapper = original.closest('p');
    wrapper.replaceChildren(search, document.createTextNode(' '), button, document.createElement('br'), select, document.createElement('br'), status);
    let generation = 0;
    const reset = () => {
        generation++;
        select.replaceChildren(new Option(sarText('Select a matching scope', 'Выберите найденную область'), ''));
        const global = type.value === 'global';
        select.disabled = global;
        select.required = !global;
        search.disabled = global;
        button.disabled = global;
        status.textContent = global ? sarText('Entire team.', 'Доступ ко всему отряду.') : sarText('Enter a name or number and select a result.', 'Введите название или номер и выберите результат.');
    };
    type.addEventListener('change', reset);
    reset();
    button.addEventListener('click', async () => {
        const current = ++generation;
        select.replaceChildren(new Option(sarText('Select a matching scope', 'Выберите найденную область'), ''));
        if (search.value.trim().length < 2 && ! /^\d+$/.test(search.value.trim())) { status.textContent = sarText('Enter at least two characters or a number.', 'Введите название от двух символов или номер.'); return; }
        button.disabled = true;
        status.textContent = sarText('Search…', 'Поиск…');
        try {
            const response = await fetch(SARAdmin.rest + 'access-scopes' + (SARAdmin.rest.includes('?') ? '&' : '?') + new URLSearchParams({type: type.value, q: search.value.trim()}), {headers: {'X-WP-Nonce': SARAdmin.nonce}, credentials: 'same-origin'});
            const data = await response.json();
            if (current !== generation) return;
            if (!response.ok) throw new Error(data.message || sarText('Search failed.', 'Не удалось выполнить поиск.'));
            for (const item of data) select.add(new Option(item.label + (String(item.label) === String(item.number) ? '' : ' — ' + item.number), item.id));
            status.textContent = data.length ? sarText('Found: ', 'Найдено: ') + data.length + sarText('. Select scope. Refine the search if needed.', '. Выберите область. Если нужной нет, уточните поиск.') : sarText('No matches.', 'Ничего не найдено.');
        } catch (error) {
            if (current === generation) status.textContent = error.message || sarText('Connection error. Search again.', 'Ошибка связи. Повторите поиск.');
        } finally {
            if (current === generation) button.disabled = false;
        }
    });
})();
