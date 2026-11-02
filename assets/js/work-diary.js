/** A day's free-form notes. Drafts and fetched days live only in this page's memory. */
const WorkDiary = {
    date: '', root: null, cache: new Map(), requests: new Map(), drafts: new Map(), edits: new Map(),
    adding: new Set(), busyEntries: new Set(), errors: new Map(), deleting: null,

    init() {
        if (this.root) return true;
        this.root = document.getElementById('workDiary');
        if (!this.root) return false;
        this.input = document.getElementById('diaryInput');
        this.list = document.getElementById('diaryEntries');
        document.getElementById('diaryForm').addEventListener('submit', e => { e.preventDefault(); this.add(); });
        this.input.addEventListener('input', () => {
            this.drafts.set(this.date, { text: this.input.value, token: null }); this.renderForm();
        });
        this.input.addEventListener('keydown', e => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && !e.isComposing) { e.preventDefault(); this.add(); }
        });
        document.getElementById('diaryRefresh').addEventListener('click', () => this.load(this.date, true));
        this.list.addEventListener('input', e => {
            if (e.target.matches('textarea[data-diary-edit]')) {
                const edit = this.edits.get(this.date); if (edit) edit.content = e.target.value;
            }
        });
        this.list.addEventListener('click', e => {
            const button = e.target.closest('button[data-diary-action]');
            if (button) this.action(button.dataset.diaryAction, Number(button.dataset.id));
        });
        return true;
    },

    async selectDate(date) {
        if (!this.init()) return;
        if (this.date !== date) {
            this.date = date; this.deleting = null;
            this.input.value = this.drafts.get(date)?.text || '';
        }
        this.render(); await this.load(date);
    },

    async load(date, force = false) {
        const cached = this.cache.get(date);
        if (!force && cached && Date.now() - cached.at < 60000) { if (date === this.date) this.render(); return; }
        if (!force && this.requests.has(date)) return this.requests.get(date).promise;
        const request = {};
        this.requests.set(date, request); this.errors.delete(date);
        if (date === this.date) this.render();
        request.promise = Promise.resolve().then(() => API.diary.list(date)).then(res => {
            if (this.requests.get(date) === request) this.cache.set(date, { items: res.data.items, at: Date.now() });
        }).catch(e => {
            if (this.requests.get(date) === request) this.errors.set(date, '加载失败：' + e.message);
        }).finally(() => {
            if (this.requests.get(date) === request) {
                this.requests.delete(date); if (date === this.date) this.render();
            }
        });
        return request.promise;
    },

    accept(date, entry, removedId = null) {
        // Invalidate an older GET so it cannot overwrite a successfully saved entry.
        this.requests.delete(date); this.errors.delete(date);
        const cached = this.cache.get(date);
        if (!cached) return;
        const items = cached.items.filter(item => item.id !== removedId && item.id !== entry?.id);
        if (entry) items.push(entry);
        items.sort((a, b) => a.id - b.id); this.cache.set(date, {items, at: Date.now()});
    },

    timeLabel(entry) {
        const d = new Date(entry.created_at);
        const day = `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;
        const time = d.toLocaleTimeString('zh-CN', {hour:'2-digit', minute:'2-digit', hour12:false});
        return day === entry.entry_date ? time : `${d.getMonth()+1}月${d.getDate()}日 ${time}${entry.entry_date < day ? ' 补记' : ''}`;
    },

    renderForm() {
        const busy = this.adding.has(this.date), length = Array.from(this.input.value).length;
        this.input.disabled = busy;
        const button = document.getElementById('diaryAdd');
        button.disabled = busy || !this.input.value.trim(); button.textContent = busy ? '保存中…' : '＋ 添加一条';
        document.getElementById('diaryCharCount').textContent = `${length} / 10000`;
    },

    render() {
        if (!this.root) return;
        const date = this.date, cached = this.cache.get(date), loading = this.requests.has(date);
        document.getElementById('diaryDate').textContent = formatDate(date) + (date === today() ? ' · 今天' : '');
        document.getElementById('diaryCount').textContent = cached ? `${cached.items.length} 条` : '';
        document.getElementById('diaryRefresh').disabled = loading;
        document.getElementById('diaryStatus').textContent = this.errors.get(date) || (loading ? '正在读取日记…' : '');
        this.renderForm();
        if (!cached) { this.list.innerHTML = '<li class="diary-empty">' + (loading ? '正在读取这一天的记录…' : '暂时无法读取记录，请点击刷新重试。') + '</li>'; return; }
        if (!cached.items.length) { this.list.innerHTML = '<li class="diary-empty"><span aria-hidden="true">✍️</span><strong>这一天还没有日记</strong><p>记下做过的事、想法或遇到的问题，从下面添加第一条。</p></li>'; return; }
        const edit = this.edits.get(date);
        const focused = this.list.querySelector('textarea:focus');
        const selection = focused ? [focused.selectionStart, focused.selectionEnd] : null;
        this.list.innerHTML = cached.items.map((entry, i) => {
            const busy = this.busyEntries.has(entry.id), editing = edit?.id === entry.id;
            const conflict = editing && edit.version !== entry.version;
            const btn = (action, label, text, extra = '') => `<button type="button" class="btn btn-ghost btn-sm" data-diary-action="${action}" data-id="${entry.id}" aria-label="${label}第 ${i+1} 条日记" ${busy ? 'disabled' : ''} ${extra}>${text}</button>`;
            return `<li class="diary-entry" data-diary-id="${entry.id}"><span class="diary-sequence" aria-hidden="true">${i+1}</span><div class="diary-entry-main">
                <div class="diary-entry-header"><div class="diary-entry-meta"><time datetime="${entry.created_at}">${escapeHtml(this.timeLabel(entry))}</time>${entry.version > 1 ? '<span>已编辑</span>' : ''}</div><div class="diary-entry-actions">${editing ? '' : btn('edit','编辑','编辑',edit ? 'disabled title="请先保存或取消正在编辑的记录"' : '') + btn('delete','删除','删除')}</div></div>
                ${editing ? `<textarea class="form-textarea diary-edit" data-diary-edit="${entry.id}" aria-label="修改第 ${i+1} 条日记内容" maxlength="10000" ${busy ? 'disabled' : ''}>${escapeHtml(edit.content)}</textarea>
                    ${conflict ? '<p class="diary-conflict">该条记录已在其他页面更新，当前输入已保留。请复制需要的文字，再取消编辑查看最新记录。</p>' : ''}
                    <div class="diary-edit-actions">${btn('save','保存','保存修改', conflict ? 'disabled' : '')}${btn('cancel','取消编辑','取消')}</div>` : `<div class="diary-text">${escapeHtml(entry.content)}</div>`}
                ${this.deleting === entry.id ? `<div class="diary-delete-confirm"><span>删除这条日记？</span>${btn('confirm-delete','确认删除','确认删除')}${btn('cancel-delete','取消删除','取消')}</div>` : ''}
            </div></li>`;
        }).join('');
        if (selection) { const field = this.list.querySelector('textarea'); if (field && !field.disabled) { field.focus({preventScroll:true}); field.setSelectionRange(...selection); } }
    },

    async add() {
        const date = this.date;
        if (this.adding.has(date)) return;
        const draft = this.drafts.get(date) || { text: this.input.value, token: null }, content = draft.text.trim();
        if (!content) return;
        if (Array.from(content).length > 10000) { this.errors.set(date, '每条最多 10000 字，请分条记录。'); this.render(); return; }
        draft.token ||= 'diary-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2) + '-' + Math.random().toString(36).slice(2);
        this.drafts.set(date, draft); this.adding.add(date); this.errors.delete(date);
        if (this.date === date) this.render();
        let saved = false;
        try {
            const entry = (await API.diary.add(date, content, draft.token)).data;
            this.accept(date, entry); this.drafts.delete(date);
            if (this.date === date) this.input.value = '';
            saved = true;
            await this.load(date, true);
        } catch (e) { this.errors.set(date, '保存失败，文字已保留：' + e.message); }
        finally {
            this.adding.delete(date);
            if (this.date === date) { this.render(); if (saved) this.input.focus(); }
        }
    },

    async action(action, id) {
        const date = this.date, entry = this.cache.get(date)?.items.find(item => item.id === id);
        if (action === 'cancel-delete') { this.deleting = null; this.render(); return; }
        if (!entry || this.busyEntries.has(id)) return;
        if (action === 'edit') { if (this.edits.has(date)) return; this.edits.set(date, {id, content:entry.content, version:entry.version}); this.deleting = null; this.render(); this.list.querySelector('textarea')?.focus(); return; }
        if (action === 'cancel') { this.edits.delete(date); this.render(); return; }
        if (action === 'delete') { this.deleting = id; this.render(); return; }
        if (!['save','confirm-delete'].includes(action)) return;
        const edit = this.edits.get(date);
        if (action === 'save' && (!edit || edit.id !== id || !edit.content.trim())) return;
        this.busyEntries.add(id); this.errors.delete(date); this.render();
        try {
            if (action === 'save') {
                const updated = (await API.diary.update(id, edit.content.trim(), edit.version)).data;
                this.accept(date, updated); if (this.edits.get(date) === edit) this.edits.delete(date);
            } else {
                await API.diary.remove(id, entry.version); this.accept(date, null, id);
                if (this.deleting === id) this.deleting = null;
            }
            await this.load(date, true);
        } catch (e) {
            await this.load(date, true); this.errors.set(date, '操作未完成：' + e.message);
        } finally { this.busyEntries.delete(id); if (this.date === date) this.render(); }
    }
};
document.addEventListener('DOMContentLoaded', () => WorkDiary.selectDate(App.selectedDate));
