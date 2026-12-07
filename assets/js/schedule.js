/** Smart Schedule UI, separate from the original date-only task planner. */
(() => {
    const $ = id => document.getElementById('schedule' + id);
    const PT = 'America/Los_Angeles';
    const CN = 'Asia/Shanghai';
    const state = { view: 'week', anchor: '', selected: '', data: null, editor: null, request: 0, preview: 0 };
    const repeatLabels = { daily: '每天', weekly: '每周', monthly: '每月' };
    const dateKey = (date, zone = PT) => WorklogTime.dateKey(date, zone);
    const shift = WorklogTime.shiftDate;
    const today = () => dateKey(new Date());
    const newId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
    const query = (path, values) => path + '?' + new URLSearchParams(values);
    const pacificLabel = new Intl.DateTimeFormat('en-US', { timeZone: PT, timeZoneName: 'short' });
    const pacificOffset = date => pacificLabel.formatToParts(date).find(part => part.type === 'timeZoneName')?.value || '';

    function rangeText(start, end, zone) {
        const a = new Date(start), b = new Date(end);
        const first = dateKey(a, zone), last = dateKey(b, zone);
        const startClock = WorklogTime.clock(a, true, zone);
        const endClock = WorklogTime.clock(b, true, zone);
        const startOffset = zone === PT ? pacificOffset(a) : '';
        const endOffset = zone === PT ? pacificOffset(b) : '';
        return first + ' ' + startClock + (startOffset !== endOffset ? ' ' + startOffset : '')
            + ' – ' + (first === last ? '' : last + ' ') + endClock + (endOffset ? ' ' + endOffset : '');
    }

    function timing(instance) {
        return '<p><strong>美西</strong> ' + rangeText(instance.start, instance.end, PT) + '</p>'
            + '<p><strong>北京</strong> ' + rangeText(instance.start, instance.end, CN) + '</p>';
    }

    function editorValues() {
        return {
            title: $('Title').value.trim(),
            kind: $('Kind').value,
            timezone: $('Zone').value,
            starts_local: $('Date').value && $('Time').value ? $('Date').value + 'T' + $('Time').value : '',
            fold: Number($('Fold').value),
            duration_minutes: $('Duration').value,
            reminders: $('Reminders').value.trim() ? $('Reminders').value.trim().split(/\s*[,，、]\s*|\s+/) : [],
            repeat_rule: $('Repeat').value,
            repeat_until: $('Until').value,
            meeting_url: $('Link').value.trim(),
            location: $('Location').value.trim(),
        };
    }

    function setRepeatField() {
        const repeat = $('Repeat').value !== 'none';
        $('UntilField').hidden = !repeat;
        $('Until').required = repeat;
        $('Until').min = $('Date').value;
        if (repeat && !$('Until').value && $('Date').value) $('Until').value = shift($('Date').value, 365);
        $('Fold').options[1].disabled = repeat;
        if (repeat) $('Fold').value = '0';
    }

    async function preview() {
        const sequence = ++state.preview;
        const editor = state.editor;
        if (!editor) return;
        const data = editorValues();
        if (!data.starts_local || !data.duration_minutes) {
            $('Preview').textContent = '填写日期、时间和时长后预览。';
            return;
        }
        $('Preview').textContent = '正在换算两地时间…';
        try {
            const { data: options } = await API.post('/schedule/preview', data);
            if (sequence !== state.preview || editor !== state.editor) return;
            $('FoldField').hidden = options.length < 2;
            if (options.length < 2) $('Fold').value = '0';
            const resolved = options[Number($('Fold').value)] || options[0];
            editor.preview = resolved;
            $('Preview').innerHTML = timing(resolved);
        } catch (error) {
            if (sequence !== state.preview || editor !== state.editor) return;
            editor.preview = null;
            $('Fold').value = '0';
            $('FoldField').hidden = true;
            $('Preview').textContent = error.message;
        }
    }

    function showEditor(draft = {}) {
        state.editor = { id: draft.id || newId(), revision: draft.revision, preview: null };
        $('ConfirmHeading').textContent = draft.revision ? '编辑日程' : '确认日程';
        $('ConfirmHint').textContent = draft.revision && draft.repeat_rule !== 'none'
            ? '编辑会更新整组重复日程。' : '请核对日期和双时区预览，确认后才会保存。';
        $('Warnings').replaceChildren();
        for (const message of draft.warnings || []) {
            const item = document.createElement('li');
            item.textContent = message;
            $('Warnings').append(item);
        }
        $('Warnings').hidden = !draft.warnings?.length;
        const [date, clock] = (draft.starts_local || '').split('T');
        $('Title').value = draft.title || '';
        $('Kind').value = draft.kind || 'meeting';
        $('Zone').value = draft.timezone || PT;
        $('Date').value = date || '';
        $('Time').value = clock || '';
        $('Fold').value = String(draft.fold || 0);
        $('FoldField').hidden = true;
        $('Duration').value = draft.duration_minutes ?? 60;
        $('Reminders').value = (draft.reminders ?? JSON.parse($('Reminders').dataset.defaults)).join(', ');
        $('Repeat').value = draft.repeat_rule || 'none';
        $('Until').value = draft.repeat_until || '';
        $('Link').value = draft.meeting_url || '';
        $('Location').value = draft.location || '';
        $('SaveError').textContent = '';
        $('Save').textContent = draft.revision ? '保存修改' : '确认保存';
        setRepeatField();
        $('Confirm').hidden = false;
        $('Title').focus({ preventScroll: true });
        $('Confirm').scrollIntoView({ block: 'nearest' });
        preview();
    }

    function closeEditor() {
        state.editor = null;
        $('Confirm').hidden = true;
    }

    async function parse(event) {
        event.preventDefault();
        $('ParseError').textContent = '';
        $('Parse').disabled = $('Manual').disabled = true;
        try {
            const { data } = await API.post('/schedule/parse', { text: $('Text').value.trim() });
            showEditor(data);
        } catch (error) {
            $('ParseError').textContent = error.message;
        } finally {
            $('Parse').disabled = $('Manual').disabled = false;
        }
    }

    async function save(event) {
        event.preventDefault();
        const editor = state.editor;
        if (!editor || $('Save').disabled) return;
        $('SaveError').textContent = '';
        $('Save').disabled = $('Cancel').disabled = true;
        const input = { ...editorValues(), id: editor.id, revision: editor.revision };
        try {
            const result = editor.revision ? await API.put('/schedule/' + editor.id, input) : await API.post('/schedule', input);
            Toast.success(editor.revision ? '日程已更新' : '日程已保存');
            if (!editor.revision) {
                $('Text').value = '';
                const date = dateKey(new Date(result.data.start));
                if (state.view === 'month' || !state.data || date < state.data.from || date >= state.data.to) {
                    setView('month');
                    state.anchor = state.selected = date;
                }
            }
            closeEditor();
            $('Manual').focus({ preventScroll: true });
            await Promise.all([load(), loadSync()]);
        } catch (error) {
            $('SaveError').textContent = error.message;
        } finally {
            $('Save').disabled = $('Cancel').disabled = false;
        }
    }

    async function remove(event, button) {
        const question = event.repeat_rule === 'none' ? '删除这个日程？' : '删除这一整组重复日程？';
        if (!window.confirm(question)) return;
        button.disabled = true;
        try {
            await API.delete('/schedule/' + event.id, { revision: event.revision });
            if (state.editor?.id === event.id) closeEditor();
            Toast.success('日程已删除');
            await Promise.all([load(), loadSync()]);
        } catch (error) {
            Toast.error(error.message);
            button.disabled = false;
        }
    }

    function row(instance) {
        const event = state.data.events[instance.id];
        const todo = event.kind === 'todo';
        const hints = [];
        if (event.repeat_rule !== 'none') hints.push(repeatLabels[event.repeat_rule] + ' · 截至 ' + event.repeat_until);
        if (event.reminders.length) hints.push('提前 ' + event.reminders.join('、') + ' 分钟提醒');
        const article = document.createElement('article');
        article.className = 'schedule-row';
        article.innerHTML = '<div class="schedule-row-info"><div class="schedule-row-title"><span class="schedule-badge'
            + (todo ? ' is-todo">待办' : '">会议') + '</span><strong>' + escapeHtml(event.title) + '</strong></div>'
            + '<div class="schedule-timing">' + timing(instance) + '</div>'
            + (hints.length ? '<p class="schedule-muted">' + escapeHtml(hints.join(' · ')) + '</p>' : '')
            + '</div><div class="schedule-actions"></div>';
        const actions = article.lastElementChild;
        if (event.location) {
            const location = document.createElement('p');
            location.className = 'schedule-muted schedule-event-location';
            location.append('地点：');
            if (/^https?:\/\//i.test(event.location)) {
                const link = document.createElement('a');
                link.href = event.location;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.textContent = event.location;
                location.append(link);
            } else {
                location.append(event.location);
            }
            article.firstElementChild.append(location);
        }
        if (event.meeting_url) {
            const link = document.createElement('a');
            link.className = 'btn btn-primary btn-sm';
            link.href = event.meeting_url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = '打开会议链接';
            actions.append(link);
        }
        const ics = document.createElement('a');
        ics.className = 'btn btn-ghost btn-sm';
        ics.href = query('/api/schedule/ics', {id: event.id});
        ics.download = '';
        ics.textContent = '.ics';
        ics.setAttribute('aria-label', '导出这项日程为 .ics');
        actions.append(ics);
        const button = (label, fn) => {
            const el = document.createElement('button');
            el.type = 'button';
            el.className = 'btn btn-ghost btn-sm';
            el.textContent = label;
            el.addEventListener('click', () => fn(el));
            actions.append(el);
        };
        button('编辑', () => showEditor(event));
        button('删除', el => remove(event, el));
        return article;
    }

    function render() {
        if (!state.data) return;
        const { from, to, events, occurrences } = state.data;
        $('MonthNav').hidden = $('Grid').hidden = state.view !== 'month';
        $('Range').textContent = '按美西日期 · ' + (state.view === 'month' ? from.slice(0, 7) : state.view === 'today' ? from : from + ' 至 ' + shift(to, -1));
        const filter = $('Filter').value;
        const filtered = occurrences.filter(item => filter === 'all' || events[item.id].kind === filter);
        const days = new Map();
        for (const item of filtered) {
            const first = dateKey(new Date(item.start));
            const last = dateKey(new Date(Date.parse(item.end) - 1));
            // In month view show an overnight meeting on both days; in list view show it once.
            for (let key = first < from ? from : first; key <= last && key < to; key = shift(key, 1)) {
                if (!days.has(key)) days.set(key, []);
                days.get(key).push(item);
                if (state.view !== 'month') break;
            }
        }
        if (state.view === 'month') renderGrid(days, from, to);
        const groups = state.view === 'month' ? [[state.selected, days.get(state.selected) || []]] : [...days.entries()];
        $('List').replaceChildren();
        $('ListStatus').textContent = '';
        if (!groups.length) $('ListStatus').textContent = '这个时段暂无日程。';
        for (const [key, items] of groups) {
            const title = document.createElement('h4');
            title.className = 'schedule-group-title';
            title.textContent = key + (key === state.data.today ? ' · 今天' : '');
            $('List').append(title);
            if (!items.length) {
                const empty = document.createElement('p');
                empty.className = 'schedule-muted';
                empty.textContent = '这一天暂无日程。';
                $('List').append(empty);
            } else {
                $('List').append(...items.map(row));
            }
        }
    }

    function renderGrid(days, from, to) {
        if (state.selected < from || state.selected >= to) state.selected = state.data.today >= from && state.data.today < to ? state.data.today : from;
        const grid = $('Grid');
        grid.innerHTML = ['一', '二', '三', '四', '五', '六', '日'].map(day => '<div class="schedule-grid-label">周' + day + '</div>').join('');
        const padding = (new Date(from + 'T00:00:00Z').getUTCDay() + 6) % 7;
        for (let i = 0; i < padding; i++) grid.append(document.createElement('div'));
        for (let date = from; date < to; date = shift(date, 1)) {
            const items = days.get(date) || [];
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'schedule-day';
            button.dataset.day = date;
            button.setAttribute('aria-pressed', String(date === state.selected));
            button.setAttribute('aria-label', date + '，' + items.length + ' 项日程');
            if (date === state.data.today) button.setAttribute('aria-current', 'date');
            button.innerHTML = '<strong>' + Number(date.slice(-2)) + '</strong>'
                + (items.length ? '<span class="schedule-day-count">' + items.length + ' 项</span><span class="schedule-day-dot"></span>' : '')
                + items.slice(0, 2).map(item => '<span class="schedule-day-label">' + escapeHtml(state.data.events[item.id].title) + '</span>').join('');
            button.addEventListener('click', () => {
                state.selected = date;
                render();
                grid.querySelector('[data-day="' + date + '"]')?.focus({ preventScroll: true });
            });
            grid.append(button);
        }
    }

    async function load() {
        const sequence = ++state.request;
        const anchor = state.view === 'month' && state.anchor ? state.anchor : today();
        $('ListStatus').textContent = '正在读取日程…';
        try {
            const { data } = await API.get(query('/schedule', { view: state.view, anchor }));
            if (sequence !== state.request) return;
            state.data = data;
            render();
        } catch (error) {
            if (sequence !== state.request) return;
            state.data = null;
            $('Grid').hidden = $('MonthNav').hidden = true;
            $('List').replaceChildren();
            $('ListStatus').textContent = '读取失败：' + error.message;
        }
    }

    async function loadSync() {
        try {
            const { data } = await API.get('/schedule_calendar');
            $('Connect').hidden = !data.configured;
            $('Connect').textContent = data.connected ? '重新授权' : '连接 Google Calendar';
            $('Disconnect').hidden = !data.connected;
            $('SyncNow').hidden = !data.connected;
            $('SyncStatus').textContent = data.connected
                ? '已连接 Google Calendar。' + (data.pending ? ' 有 ' + data.pending + ' 项会议变更待同步。' : ' 会议已同步。')
                : data.configured ? '可连接 Google Calendar；仅将会议同步至独立的 WorkLog 日历。'
                    : 'Google Calendar 尚未配置；当前只保存提醒设置，可导出 .ics。';
        } catch {
            $('SyncStatus').textContent = '暂时无法读取同步状态；仍可导出 .ics。';
        }
    }

    function setView(view) {
        state.view = view;
        document.querySelectorAll('[data-schedule-view]').forEach(button =>
            button.setAttribute('aria-pressed', String(button.dataset.scheduleView === view)));
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('Quick').addEventListener('submit', parse);
        $('Manual').addEventListener('click', () => showEditor({ starts_local: (state.view === 'month' && state.selected ? state.selected : today()) + 'T09:00' }));
        $('Editor').addEventListener('submit', save);
        $('Cancel').addEventListener('click', () => { closeEditor(); $('Manual').focus(); });
        const debouncedPreview = debounce(preview, 220);
        for (const name of ['Date', 'Time', 'Zone', 'Duration', 'Fold', 'Repeat']) {
            $(name).addEventListener('input', () => {
                if (['Date', 'Time', 'Zone'].includes(name)) $('Fold').value = '0';
                if (name === 'Date' || name === 'Repeat') setRepeatField();
                ++state.preview;
                if (state.editor) state.editor.preview = null;
                debouncedPreview();
            });
        }
        document.querySelectorAll('[data-schedule-view]').forEach(button => button.addEventListener('click', () => {
            setView(button.dataset.scheduleView);
            load();
        }));
        for (const [name, offset] of [['Prev', -1], ['Next', 1], ['Current', 0]]) {
            $(name).addEventListener('click', () => {
                const date = new Date((state.anchor || state.data?.from || today()).slice(0, 7) + '-01T00:00:00Z');
                date.setUTCMonth(date.getUTCMonth() + offset);
                const next = offset ? date.toISOString().slice(0, 10) : today();
                if (!/^20\d\d-/.test(next)) return;
                state.anchor = state.selected = next;
                load();
            });
        }
        $('Filter').addEventListener('change', render);
        $('Connect').addEventListener('click', async () => {
            $('Connect').disabled = true;
            try {
                const { data } = await API.post('/schedule_calendar/connect', {});
                window.location.assign(data.url);
            } catch (error) { Toast.error(error.message); $('Connect').disabled = false; }
        });
        $('SyncNow').addEventListener('click', async () => {
            $('SyncNow').disabled = true;
            try {
                const { data } = await API.post('/schedule_calendar/sync', {});
                if (data.failed) Toast.error('部分会议未同步，可稍后重试或检查连接。');
                else Toast.success(data.synced ? '已同步 ' + data.synced + ' 项会议变更' : '暂无待同步变更');
            } catch (error) { Toast.error(error.message); }
            finally { $('SyncNow').disabled = false; loadSync(); }
        });
        $('Disconnect').addEventListener('click', async () => {
            if (!window.confirm('断开后 Google 日历中的会议会保留，WorkLog 不再更新它们。确定断开？')) return;
            try { await API.post('/schedule_calendar/disconnect', {}); Toast.success('已断开 Google Calendar'); }
            catch (error) { Toast.error(error.message); }
            finally { loadSync(); }
        });
        const params = new URLSearchParams(location.search);
        const oauth = params.get('calendar');
        if (oauth) {
            if (oauth === 'connected') Toast.success('Google Calendar 已连接，可以同步会议。');
            else Toast.error('连接未完成。请检查 OAuth 配置或重新授权。');
            history.replaceState(null, '', '/schedule');
        }
        const date = params.get('date');
        if (/^20\d{2}-\d{2}-\d{2}$/.test(date || '')) {
            setView('month');
            state.anchor = state.selected = date;
        }
        const id = params.get('event');
        if (/^[a-f0-9]{32}$/.test(id || '')) {
            API.get('/schedule/' + id).then(({ data }) => {
                if (!state.editor) showEditor(data);
            }).catch(error => { Toast.error(error.message); });
        }
        load();
        loadSync();
    });
})();
