//the project chat page (plugins/ProjectChat: views/chat/index.php, ChatController): one conversation, its answers built by util\Agent (a daemon job). What changed is announced by
//projectchat::changed (app.live): the conversation is read again (ChatController::view); without live events it is polled while the chat works. Each answer: its text (the server's
//safe HTML: util\Markdown), a card per tool call (arguments, result, its rows as a table: CSV, Save as data table; Run / Skip when it waits for the person), charts (Chart.js), the
//workflow changes (added / removed / changed steps; Open in designer, Revert). The input: Ask / Agent mode, Allow changes, @-mentions (ChatController::mentions)
window.ProjectChat = (function() {
    const POLL = 2000;
    const SAFETY = 15000;
    const MENTION_DELAY = 200;
    const KIND_ICONS = { table: 'bi-table', workflow: 'bi-diagram-3', kb: 'bi-journal-bookmark', file: 'bi-file-earmark', execution: 'bi-play-circle', integration: 'bi-plug' };
    const STATUS = {
	running: '<span class="spinner-border spinner-border-sm text-secondary"></span>',
	ok: '<i class="bi bi-check-circle text-success"></i>',
	error: '<i class="bi bi-x-circle text-danger"></i>',
	asked: '<i class="bi bi-question-circle text-warning"></i>',
	skipped: '<i class="bi bi-slash-circle text-muted"></i>',
    };
    const esc = (s) => app.utils.escapeHtml(s);

    function start(o) {
	const root = document.getElementById(o.root);
	if (!root)
	    return;
	const storeKey = 'qflows.projectchat.mode';
	const state = {
	    conv: o.conversation || null,
	    mode: localStorage.getItem(storeKey) === 'agent' ? 'agent' : 'ask',
	    context: [],
	    decisions: {},
	    open: new Set(),
	    charts: [],
	    timer: null,
	    busy: false,
	    error: '',
	};

	root.innerHTML = `
	    <div class="d-flex align-items-center gap-2 border-bottom px-3 py-2">
		<strong class="flex-fill text-truncate pc-title"></strong>
		<div class="form-check form-switch mb-0 small pc-allow-wrap" title="Changes run without asking you first, until the chat reads data or something from outside in the same request">
		    <input class="form-check-input pc-allow" type="checkbox" role="switch" id="${o.root}-allow">
		    <label class="form-check-label" for="${o.root}-allow">Allow changes</label>
		</div>
		<button type="button" class="btn btn-sm btn-link text-danger pc-remove d-none" title="Delete this conversation"><i class="bi bi-trash"></i></button>
	    </div>
	    <div class="pc-list wf-assistant flex-fill overflow-y-auto p-3" style="min-height: 0" aria-live="polite"></div>
	    <div class="border-top p-2 wf-assistant position-relative">
		<div class="small text-danger pc-error px-1"></div>
		<div class="d-flex flex-wrap gap-1 mb-1 pc-chips"></div>
		<div class="list-group position-absolute shadow-sm pc-mentions d-none" style="bottom: 100%; left: .5rem; width: 24rem; max-height: 18rem; overflow-y: auto; z-index: 1050"></div>
		<div class="d-flex gap-2 align-items-end">
		    <div class="btn-group btn-group-sm flex-shrink-0" role="group" aria-label="Mode">
			<input type="radio" class="btn-check" name="${o.root}-mode" id="${o.root}-ask" value="ask">
			<label class="btn btn-outline-primary" for="${o.root}-ask" title="Reads only: nothing is changed">Ask</label>
			<input type="radio" class="btn-check" name="${o.root}-mode" id="${o.root}-agent" value="agent">
			<label class="btn btn-outline-primary" for="${o.root}-agent" title="May also change things: you run or skip each change">Agent</label>
		    </div>
		    <textarea class="form-control wfa-input pc-input" rows="2" maxlength="8000" placeholder="Ask about ${esc(o.project)}, or what to build. @ to point at a table, workflow, file..." aria-label="Your message"></textarea>
		    <button type="button" class="btn btn-primary pc-send" title="Send"><i class="bi bi-send"></i></button>
		    <button type="button" class="btn btn-outline-danger pc-stop d-none" title="Stop"><i class="bi bi-stop-fill"></i></button>
		</div>
	    </div>`;
	const q = (sel) => root.querySelector(sel);
	const list = q('.pc-list');
	const input = q('.pc-input');
	const chips = q('.pc-chips');
	const menu = q('.pc-mentions');
	q(`#${o.root}-${state.mode}`).checked = true;

	const working = () => state.conv && state.conv.state === 'working';
	const waiting = () => state.conv && state.conv.state === 'waiting';

	async function call(action, body, method) {
	    const r = await fetch(`${o.base}/${action}`, {
		method: method || 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/json', 'X-Csrf-Token': app.utils.csrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
		body: method === 'GET' ? undefined : JSON.stringify(body || {}),
	    });
	    const data = await r.json().catch(() => ({ ok: false, error: 'The server did not answer.' }));
	    if (!r.ok || !data.ok)
		throw new Error(data.error || 'The request failed.');
	    return data;
	}

	// ---------------------------------------------------------------------------------
	//rendering

	function render() {
	    const c = state.conv;
	    const nearBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 80;
	    q('.pc-title').textContent = c ? c.title : 'New conversation';
	    q('.pc-remove').classList.toggle('d-none', !c);
	    q('.pc-allow').checked = !!(c && c.allow_writes);
	    q('.pc-allow-wrap').classList.toggle('d-none', state.mode !== 'agent');
	    for (const ch of state.charts)
		ch.destroy();
	    state.charts = [];
	    let html = '';
	    if (!c || !c.messages.length)
		html += `<div class="text-muted small text-center mt-4"><i class="bi bi-chat-square-text fs-3 d-block mb-2"></i>Ask about the project's data, or describe a workflow to build or change.
		    ${o.readsData ? '' : '<br>This account lets the chat see the project\'s structure only (Assistant settings): no rows, files or integrations.'}</div>`;
	    for (const m of (c ? c.messages : []))
		html += m.role === 'user' ? userHtml(m) : answerHtml(m);
	    if (working())
		html += `<div class="mb-2 small text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Working on it&hellip;</div>`;
	    else if (waiting())
		html += `<div class="mb-2 small text-warning-emphasis"><i class="bi bi-hand-index me-1"></i>Run or skip the change${askedCount() > 1 ? 's' : ''} above to go on.</div>`;
	    list.innerHTML = html;
	    for (const d of list.querySelectorAll('details[data-key]'))
		d.open = state.open.has(d.dataset.key) || !!d.dataset.asked;
	    drawCharts();
	    if (nearBottom || state.scroll) {
		list.scrollTop = list.scrollHeight;
		state.scroll = false;
	    }
	    q('.pc-error').textContent = state.error;
	    q('.pc-send').disabled = state.busy || working() || waiting();
	    q('.pc-send').classList.toggle('d-none', working());
	    q('.pc-stop').classList.toggle('d-none', !working());
	    input.disabled = waiting();
	    renderChips();
	}

	function askedCount() {
	    const last = state.conv.messages[state.conv.messages.length - 1];
	    return last && last.parts ? last.parts.filter((p) => p.type === 'tool' && p.status === 'asked').length : 0;
	}

	function userHtml(m) {
	    const ctx = (m.context || []).map((x) => `<span class="badge text-bg-light border me-1"><i class="bi ${KIND_ICONS[x.kind] || 'bi-at'} me-1"></i>${esc(x.label)}</span>`).join('');
	    const mode = m.mode === 'agent' ? '<span class="badge text-bg-warning me-1" title="Agent mode">Agent</span>' : '';
	    return `<div class="d-flex flex-column align-items-end mb-3">
		${ctx || mode ? `<div class="mb-1">${mode}${ctx}</div>` : ''}
		<div class="wfa-msg wfa-user rounded-3 px-2 py-1 small" style="white-space: pre-wrap">${esc(m.text)}</div>
		<div class="text-muted" style="font-size: .7rem">${esc(m.at)}</div></div>`;
	}

	function answerHtml(m) {
	    let html = '';
	    (m.parts || []).forEach((p, i) => {
		if (p.type === 'text')
		    html += `<div class="wfa-msg wfa-bot rounded-3 px-2 py-1 small mb-1 pc-text">${p.html}</div>`;
		else if (p.type === 'tool')
		    html += toolHtml(m, p, i);
		else if (p.type === 'chart')
		    html += `<div class="card mb-1" style="max-width: 46rem"><div class="card-body p-2"><canvas data-msg="${esc(m.id)}" data-part="${i}" style="max-height: 20rem"></canvas></div></div>`;
		else if (p.type === 'diff')
		    html += diffHtml(p);
	    });
	    if (m.error)
		html += `<div class="wfa-msg rounded-3 px-2 py-1 small text-danger-emphasis bg-danger-subtle d-inline-block mb-1"><i class="bi bi-exclamation-triangle me-1"></i>${esc(m.error)}</div>`;
	    const spent = [];
	    if (m.usage && (m.usage.input || m.usage.output))
		spent.push(`${m.usage.input} + ${m.usage.output} tokens`);
	    if (m.credits)
		spent.push(`${m.credits} credits`);
	    else if (m.cost)
		spent.push(`$${Number(m.cost).toFixed(4)}`);
	    return `<div class="mb-3">${html}<div class="text-muted" style="font-size: .7rem">${esc(m.at)}${spent.length ? ' · ' + esc(spent.join(' · ')) : ''}</div></div>`;
	}

	function toolHtml(m, p, i) {
	    const key = `${m.id}:${i}`;
	    const asked = p.status === 'asked';
	    const decided = state.decisions[p.id];
	    let body = '';
	    if (p.args)
		body += `<div class="text-muted mb-1">Arguments</div><pre class="small bg-body-tertiary p-2 rounded mb-2" style="max-height: 14rem; white-space: pre-wrap">${esc(p.args)}</pre>`;
	    if (p.table && p.table.rows.length) {
		body += `<div class="d-flex align-items-center mb-1"><span class="text-muted flex-fill">${p.table.rows.length}${p.table.total > p.table.rows.length ? ` of ${p.table.total}` : ''} row(s)</span>
		    <button type="button" class="btn btn-sm btn-link pc-csv" data-msg="${esc(m.id)}" data-part="${i}"><i class="bi bi-download me-1"></i>CSV</button>
		    <button type="button" class="btn btn-sm btn-link pc-save-table" data-msg="${esc(m.id)}" data-part="${i}"><i class="bi bi-table me-1"></i>Save as data table</button></div>
		    <div class="table-responsive mb-2" style="max-height: 20rem"><table class="table table-sm table-striped small mb-0"><thead><tr>${p.table.columns.map((c) => `<th>${esc(c)}</th>`).join('')}</tr></thead>
		    <tbody>${p.table.rows.map((r) => `<tr>${r.map((v) => `<td>${esc(v)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
	    } else if (p.result) {
		body += `<div class="text-muted mb-1">Result</div><pre class="small bg-body-tertiary p-2 rounded mb-2" style="max-height: 14rem; white-space: pre-wrap">${esc(p.result)}</pre>`;
	    }
	    if (p.log && p.log.length)
		body += `<div class="text-muted mb-1">Log</div><pre class="small bg-body-tertiary p-2 rounded mb-0" style="max-height: 10rem; white-space: pre-wrap">${esc(p.log.join('\n'))}</pre>`;
	    const buttons = asked && waiting() ? `<div class="d-flex gap-2 px-2 pb-2">
		<button type="button" class="btn btn-sm ${decided === 'run' ? 'btn-primary' : 'btn-outline-primary'} pc-decide" data-id="${esc(p.id)}" data-decision="run"><i class="bi bi-play-fill me-1"></i>Run</button>
		<button type="button" class="btn btn-sm ${decided === 'skip' ? 'btn-dark' : 'btn-outline-dark'} pc-decide" data-id="${esc(p.id)}" data-decision="skip">Skip</button></div>` : '';
	    return `<div class="card mb-1 small ${asked ? 'border-warning' : ''}" style="max-width: 46rem">
		<details data-key="${esc(key)}"${asked ? ' data-asked="1"' : ''}>
		    <summary class="px-2 py-1 d-flex align-items-center gap-2" style="list-style: none; cursor: pointer">
			${STATUS[p.status] || ''}<span class="flex-fill text-truncate">${esc(p.title)}${p.writes ? ' <span class="badge text-bg-warning">changes</span>' : ''}</span>
			<code class="text-muted small">${esc(p.tool)}</code>
		    </summary>
		    <div class="px-2 pb-2">${body || '<span class="text-muted">No details.</span>'}</div>
		</details>${buttons}</div>`;
	}

	function diffHtml(p) {
	    const items = (label, cls, sign, names) => names && names.length ? `<div class="${cls}">${sign} ${esc(label)}: ${names.map(esc).join(', ')}</div>` : '';
	    const changes = items('added', 'text-success', '+', p.added) + items('removed', 'text-danger', '−', p.removed) + items('changed', 'text-primary', '~', p.changed)
		+ (p.connections ? `<div class="text-muted">${p.connections} connection change(s)</div>` : '');
	    return `<div class="card mb-1 small border-primary-subtle" style="max-width: 46rem"><div class="card-body p-2">
		<div class="d-flex align-items-center gap-2 mb-1"><i class="bi bi-diagram-3"></i><strong class="flex-fill">Workflow ${esc(p.name)} ${p.created ? 'created' : 'changed'} (draft)</strong>
		    ${p.reverted ? '<span class="badge text-bg-secondary">reverted</span>' : ''}${p.problems ? `<span class="badge text-bg-danger">${p.problems} problem(s)</span>` : ''}</div>
		${changes || '<div class="text-muted">No step changed.</div>'}
		<div class="d-flex gap-2 mt-2"><a class="btn btn-sm btn-outline-primary" href="${esc(p.url)}"><i class="bi bi-box-arrow-up-right me-1"></i>Open in designer</a>
		    ${p.checkpoint && !p.reverted ? `<button type="button" class="btn btn-sm btn-outline-secondary pc-revert" data-checkpoint="${esc(p.checkpoint)}"><i class="bi bi-arrow-counterclockwise me-1"></i>Revert</button>` : ''}</div>
	    </div></div>`;
	}

	function drawCharts() {
	    if (!window.Chart)
		return;
	    for (const canvas of list.querySelectorAll('canvas[data-msg]')) {
		const p = partOf(canvas.dataset.msg, canvas.dataset.part);
		if (!p)
		    continue;
		const ch = p.chart;
		const axes = ch.type === 'bar' || ch.type === 'line';
		state.charts.push(new Chart(canvas, {
		    type: ch.type,
		    data: { labels: ch.labels, datasets: ch.datasets.map((d) => ({ label: d.label, data: d.data })) },
		    options: {
			responsive: true,
			plugins: { title: { display: !!ch.title, text: ch.title }, legend: { display: ch.datasets.length > 1 || !axes } },
			scales: axes ? { x: { title: { display: !!ch.x_label, text: ch.x_label } }, y: { beginAtZero: true, title: { display: !!ch.y_label, text: ch.y_label } } } : {},
		    },
		}));
	    }
	}

	function partOf(msgId, i) {
	    const m = state.conv && state.conv.messages.find((x) => x.id === msgId);
	    return m && m.parts ? m.parts[Number(i)] : null;
	}

	function renderChips() {
	    chips.innerHTML = state.context.map((x, i) => `<span class="badge text-bg-light border"><i class="bi ${KIND_ICONS[x.kind] || 'bi-at'} me-1"></i>${esc(x.label)}
		<button type="button" class="btn-close ms-1 pc-chip-x" style="font-size: .5rem" data-i="${i}" aria-label="Remove"></button></span>`).join('');
	}

	// ---------------------------------------------------------------------------------
	//the conversation

	async function refresh() {
	    if (!state.conv || !root.isConnected)
		return;
	    try {
		const data = await call(`view?conversation=${encodeURIComponent(state.conv.id)}`, null, 'GET');
		state.conv = data.conversation;
		state.error = '';
		if (!waiting())
		    state.decisions = {};
	    } catch (e) {
		state.error = e.message;
	    }
	    render();
	    schedule();
	}

	function schedule() {
	    clearTimeout(state.timer);
	    if (!state.conv || (!working() && !waiting()) || !root.isConnected)
		return;
	    const live = window.app && app.live && app.live.connected();
	    state.timer = setTimeout(refresh, live ? SAFETY : POLL);
	}

	if (window.app && app.live)
	    app.live.on(root, 'projectchat::changed live::resync', (data, type) => {
		if (state.conv && (type === 'live::resync' || (data && data.conversation === state.conv.id)))
		    refresh();
	    });

	async function act(action, body) {
	    state.busy = true;
	    state.error = '';
	    render();
	    try {
		const data = await call(action, Object.assign({ conversation: state.conv && state.conv.id }, body));
		if (data.conversation)
		    state.conv = data.conversation;
		state.busy = false;
		render();
		schedule();
		return data;
	    } catch (e) {
		state.busy = false;
		state.error = e.message;
		render();
		return null;
	    }
	}

	async function send() {
	    const text = input.value.trim();
	    if (!text || state.busy || working() || waiting())
		return;
	    const isNew = !state.conv;
	    state.scroll = true;
	    const data = await act('send', { message: text, mode: state.mode, context: state.context });
	    if (!data)
		return;
	    input.value = '';
	    state.context = [];
	    render();
	    if (isNew && state.conv) {
		const url = `${o.pageUrl}?conversation=${encodeURIComponent(state.conv.id)}`;
		history.replaceState(history.state, '', url);
		document.getElementById(o.list)?.insertAdjacentHTML('afterbegin',
		    `<a class="list-group-item list-group-item-action small text-truncate active" href="${esc(url)}">${esc(state.conv.title)}<div class="text-muted" style="font-size: .75rem">now</div></a>`);
	    }
	}

	//a decision on a call waiting: sent once every waiting call has one
	function decide(id, decision) {
	    state.decisions[id] = decision;
	    const last = state.conv.messages[state.conv.messages.length - 1];
	    const asked = (last.parts || []).filter((p) => p.type === 'tool' && p.status === 'asked').map((p) => p.id);
	    if (asked.every((x) => state.decisions[x])) {
		const decisions = Object.assign({}, state.decisions);
		state.decisions = {};
		act('decide', { decisions });
	    } else {
		render();
	    }
	}

	function csv(table) {
	    const cell = (v) => /[",\n\r;]/.test(v) ? `"${String(v).replace(/"/g, '""')}"` : String(v);
	    const lines = [ table.columns.map(cell).join(',') ].concat(table.rows.map((r) => r.map(cell).join(',')));
	    const a = document.createElement('a');
	    a.href = URL.createObjectURL(new Blob([ '﻿' + lines.join('\r\n') ], { type: 'text/csv;charset=utf-8' }));
	    a.download = 'result.csv';
	    a.click();
	    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
	}

	// ---------------------------------------------------------------------------------
	//@-mentions

	let mentionTimer = null;
	let mentionAt = -1;
	let mentionItems = [];

	function mentionQuery() {
	    const upto = input.value.slice(0, input.selectionStart);
	    const m = upto.match(/(^|\s)@([^\s@]{0,40})$/);
	    if (!m)
		return null;
	    mentionAt = upto.length - m[2].length - 1;
	    return m[2];
	}

	function hideMentions() {
	    menu.classList.add('d-none');
	    mentionItems = [];
	}

	async function showMentions(qtext) {
	    try {
		const data = await call(`mentions?q=${encodeURIComponent(qtext)}`, null, 'GET');
		mentionItems = data.items || [];
	    } catch (e) {
		mentionItems = [];
	    }
	    if (!mentionItems.length) {
		hideMentions();
		return;
	    }
	    menu.innerHTML = mentionItems.map((x, i) => `<button type="button" class="list-group-item list-group-item-action small py-1 pc-mention${i === 0 ? ' active' : ''}" data-i="${i}">
		<i class="bi ${KIND_ICONS[x.kind] || 'bi-at'} me-1"></i>${esc(x.label)} <span class="text-muted">${esc(x.sub)}</span></button>`).join('');
	    menu.classList.remove('d-none');
	}

	function pickMention(i) {
	    const x = mentionItems[i];
	    if (!x)
		return;
	    if (!state.context.some((c) => c.kind === x.kind && c.id === x.id))
		state.context.push({ kind: x.kind, id: x.id, label: x.label });
	    const end = input.selectionStart;
	    input.value = input.value.slice(0, mentionAt) + input.value.slice(end);
	    input.selectionStart = input.selectionEnd = mentionAt;
	    hideMentions();
	    renderChips();
	    input.focus();
	}

	input.addEventListener('input', () => {
	    clearTimeout(mentionTimer);
	    const qtext = mentionQuery();
	    if (qtext === null) {
		hideMentions();
		return;
	    }
	    mentionTimer = setTimeout(() => showMentions(qtext), MENTION_DELAY);
	});

	input.addEventListener('keydown', (e) => {
	    if (!menu.classList.contains('d-none') && mentionItems.length) {
		const active = menu.querySelector('.active');
		let i = active ? Number(active.dataset.i) : 0;
		if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
		    e.preventDefault();
		    i = (i + (e.key === 'ArrowDown' ? 1 : mentionItems.length - 1)) % mentionItems.length;
		    menu.querySelectorAll('.pc-mention').forEach((b) => b.classList.toggle('active', Number(b.dataset.i) === i));
		    return;
		}
		if (e.key === 'Enter' || e.key === 'Tab') {
		    e.preventDefault();
		    pickMention(i);
		    return;
		}
		if (e.key === 'Escape') {
		    hideMentions();
		    return;
		}
	    }
	    if (e.key === 'Enter' && !e.shiftKey) {
		e.preventDefault();
		send();
	    }
	});

	// ---------------------------------------------------------------------------------
	//the controls

	root.addEventListener('click', async (e) => {
	    const t = e.target.closest('button');
	    if (!t)
		return;
	    if (t.classList.contains('pc-send'))
		send();
	    else if (t.classList.contains('pc-stop'))
		act('stop');
	    else if (t.classList.contains('pc-decide'))
		decide(t.dataset.id, t.dataset.decision);
	    else if (t.classList.contains('pc-mention'))
		pickMention(Number(t.dataset.i));
	    else if (t.classList.contains('pc-chip-x')) {
		state.context.splice(Number(t.dataset.i), 1);
		renderChips();
	    } else if (t.classList.contains('pc-csv')) {
		const p = partOf(t.dataset.msg, t.dataset.part);
		if (p && p.table)
		    csv(p.table);
	    } else if (t.classList.contains('pc-save-table')) {
		const name = prompt('Name of the new data table (letters, digits, underscore):', 'chat_result');
		if (!name)
		    return;
		const data = await act('save_table', { message: t.dataset.msg, part: Number(t.dataset.part), name: name.trim() });
		if (data)
		    app.utils.toast({ type: 'success', title: 'Saved', body: `Data table <a href="${esc(data.url)}">${esc(data.name)}</a>: ${esc(data.rows)} row(s)`, delay: 8000 });
	    } else if (t.classList.contains('pc-revert')) {
		if (confirm('Put the workflow\'s draft back as it was before this change?'))
		    act('revert', { checkpoint: t.dataset.checkpoint });
	    } else if (t.classList.contains('pc-remove')) {
		if (!confirm('Delete this conversation?'))
		    return;
		if (await act('remove'))
		    window.location.href = o.pageUrl;
	    }
	});

	root.addEventListener('toggle', (e) => {
	    const d = e.target;
	    if (d.tagName === 'DETAILS' && d.dataset.key) {
		if (d.open)
		    state.open.add(d.dataset.key);
		else
		    state.open.delete(d.dataset.key);
	    }
	}, true);

	root.addEventListener('change', (e) => {
	    if (e.target.name === `${o.root}-mode`) {
		state.mode = e.target.value;
		localStorage.setItem(storeKey, state.mode);
		render();
	    } else if (e.target.classList.contains('pc-allow')) {
		if (state.conv)
		    act('allow', { allow: e.target.checked });
		else
		    e.target.checked = false;
	    }
	});

	//the picker closed by a click elsewhere (the listener goes with the page)
	const outside = (e) => {
	    if (!root.isConnected)
		document.removeEventListener('click', outside);
	    else if (!root.contains(e.target))
		hideMentions();
	};
	document.addEventListener('click', outside);

	state.scroll = true;
	render();
	schedule();
	input.focus();
    }

    return { start };
})();
