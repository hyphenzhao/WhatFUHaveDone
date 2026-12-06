/**
 * Routine tasks UI — recurrence form, due state, red badge, snooze modal & ignore action.
 */
const RoutineUI = {
    WEEKDAYS: [
        { v: 1, label: '周一', short: '一' },
        { v: 2, label: '周二', short: '二' },
        { v: 3, label: '周三', short: '三' },
        { v: 4, label: '周四', short: '四' },
        { v: 5, label: '周五', short: '五' },
        { v: 6, label: '周六', short: '六' },
        { v: 7, label: '周日', short: '日' },
    ],
    _serverOffsetMs: 0,

    _pad(n) { return String(n).padStart(2, '0'); },

    /** Format a Date as YYYY-MM-DD HH:MM:SS in Asia/Shanghai (UTC+8, no DST). */
    nowShanghai(dateObj) {
        const base = dateObj instanceof Date ? dateObj.getTime() : (Date.now() + this._serverOffsetMs);
        const d = new Date(base + 8 * 3600 * 1000);
        return d.getUTCFullYear() + '-' + this._pad(d.getUTCMonth() + 1) + '-' + this._pad(d.getUTCDate()) +
            ' ' + this._pad(d.getUTCHours()) + ':' + this._pad(d.getUTCMinutes()) + ':' + this._pad(d.getUTCSeconds());
    },

    /** Parse YYYY-MM-DD HH:MM(:SS) in Asia/Shanghai into UTC epoch ms. */
    parseShanghaiMs(dtStr) {
        const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/.exec(String(dtStr || '').trim());
        if (!m) return NaN;
        return Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]), Number(m[6] || 0)) - 8 * 3600 * 1000;
    },

    /** Calibrate local clock against server timestamp included on task payloads. */
    syncServerNow(tasksOrTask) {
        const list = Array.isArray(tasksOrTask) ? tasksOrTask : (tasksOrTask ? [tasksOrTask] : []);
        for (let i = 0; i < list.length; i++) {
            const s = list[i] && list[i].routine_server_now;
            if (s) {
                const ms = this.parseShanghaiMs(s);
                if (!isNaN(ms)) {
                    this._serverOffsetMs = ms - Date.now();
                    return;
                }
            }
        }
    },

    isDue(task, nowDate) {
        if (!task || task.task_type !== 'routine') return false;
        if (Number(task.archived)) return false;
        if (task.stage !== 'in_progress') return false;
        if (!task.routine_freq || task.routine_freq === 'none') return false;
        const eff = task.routine_effective_due_at || (() => {
            const next = task.routine_next_due_at || '';
            const snooze = task.routine_snoozed_until || '';
            if (!next) return '';
            return snooze && snooze > next ? snooze : next;
        })();
        if (!eff) return Boolean(task.routine_is_due);
        if (!nowDate && task.routine_is_due === true) return true;
        return eff <= this.nowShanghai(nowDate);
    },

    isSnoozed(task, nowDate) {
        if (!task || task.task_type !== 'routine') return false;
        if (Number(task.archived) || task.stage !== 'in_progress') return false;
        if (!task.routine_freq || task.routine_freq === 'none') return false;
        if (!task.routine_snoozed_until) return false;
        return task.routine_snoozed_until > this.nowShanghai(nowDate);
    },

    formatSchedule(task) {
        if (!task) return '';
        if (task.routine_schedule_label) return task.routine_schedule_label;
        if (task.task_type !== 'routine' || !task.routine_freq || task.routine_freq === 'none') return '';
        const time = String(task.routine_time || '').trim();
        if (!time) return '';
        if (task.routine_freq === 'daily') return '每天 ' + time;
        if (task.routine_freq === 'weekly') {
            const raw = Array.isArray(task.routine_weekdays)
                ? task.routine_weekdays
                : String(task.routine_weekdays || '').split(',').filter(Boolean);
            const nums = [...new Set(raw.map(Number).filter(n => n >= 1 && n <= 7))].sort((a, b) => a - b);
            if (!nums.length) return '';
            const csv = nums.join(',');
            if (csv === '1,2,3,4,5') return '工作日 ' + time;
            if (csv === '6,7') return '周末 ' + time;
            if (csv === '1,2,3,4,5,6,7') return '每天 ' + time;
            const map = { 1: '一', 2: '二', 3: '三', 4: '四', 5: '五', 6: '六', 7: '日' };
            return '每周' + nums.map(n => map[n]).join('、') + ' ' + time;
        }
        if (task.routine_freq === 'monthly') {
            const d = Number(task.routine_month_day);
            if (!d || d < 1 || d > 31) return '';
            return '每月' + d + '日 ' + time;
        }
        return '';
    },

    formatShortDateTime(dtStr, nowDate) {
        const s = String(dtStr || '').trim();
        if (s.length < 16) return s;
        const curYear = this.nowShanghai(nowDate).slice(0, 4);
        return s.slice(0, 4) === curYear ? s.slice(5, 16) : s.slice(0, 16);
    },

    typeHint(taskType) {
        if (taskType === 'meeting') return '会议计划结束后自动完成；未填结束时间则在当天结束后完成。';
        if (taskType === 'routine') return '常规性任务：归入主页「常规性任务」分组；可按每天/每周/每月定时提醒，也可不设周期。';
        return '一般任务：按阶段手动推进。';
    },

    renderDueBadge(count) {
        if (!count || count <= 0) return '';
        return `<span class="routine-due-badge" title="${count} 项常规性任务待处理" aria-label="${count} 项常规性任务待处理">${count}</span>`;
    },

    renderTitleActions(task, nowDate) {
        if (!this.isDue(task, nowDate)) return '';
        const id = Number(task.id);
        return `<span class="routine-due-actions">` +
            `<button type="button" class="btn-routine-action btn-routine-snooze" onclick="event.stopPropagation();RoutineUI.openSnoozeModal(${id})" title="延期本次提醒">延期</button>` +
            `<button type="button" class="btn-routine-action btn-routine-ignore" onclick="event.stopPropagation();RoutineUI.ignore(${id}, this)" title="忽略本次提醒">忽略</button>` +
            `</span>`;
    },

    renderCardMeta(task, nowDate) {
        if (!task || task.task_type !== 'routine' || !task.routine_freq || task.routine_freq === 'none') return '';
        const label = this.formatSchedule(task);
        if (!label) return '';
        if (this.isDue(task, nowDate)) {
            return `<div class="routine-meta routine-meta-due">🔔 ${escapeHtml(label)} · 待处理</div>`;
        }
        if (this.isSnoozed(task, nowDate)) {
            return `<div class="routine-meta routine-meta-snoozed">⏰ ${escapeHtml(label)} · 已延期至 ${escapeHtml(this.formatShortDateTime(task.routine_snoozed_until, nowDate))}</div>`;
        }
        return `<div class="routine-meta">🔁 ${escapeHtml(label)}</div>`;
    },

    renderTypeAndScheduleFields(task) {
        const type = (task && task.task_type) || 'general';
        const freq = (type === 'routine' && task && task.routine_freq) ? task.routine_freq : 'none';
        const time = (type === 'routine' && task && task.routine_time) ? task.routine_time : '09:00';
        const selectedDays = new Set(
            String((type === 'routine' && task && task.routine_weekdays) || '')
                .split(',').map(Number).filter(n => n >= 1 && n <= 7)
        );
        const monthDay = (type === 'routine' && task && task.routine_month_day) ? Number(task.routine_month_day) : 1;
        const monthOpts = Array.from({ length: 31 }, (_, i) => {
            const d = i + 1;
            return `<option value="${d}" ${monthDay === d ? 'selected' : ''}>每月 ${d} 日</option>`;
        }).join('');
        const weekdayBtns = this.WEEKDAYS.map(w =>
            `<button type="button" class="routine-wd-chip${selectedDays.has(w.v) ? ' selected' : ''}" data-wd="${w.v}" aria-pressed="${selectedDays.has(w.v)}">${w.label}</button>`
        ).join('');

        return `
            <div class="form-group">
                <label>任务分类</label>
                <select class="form-select" id="taskType">
                    <option value="general" ${type === 'general' ? 'selected' : ''}>一般任务</option>
                    <option value="routine" ${type === 'routine' ? 'selected' : ''}>常规性任务</option>
                    <option value="meeting" ${type === 'meeting' ? 'selected' : ''}>会议</option>
                </select>
                <small class="task-type-hint" id="taskTypeHint">${escapeHtml(this.typeHint(type))}</small>
            </div>
            <div class="routine-config-box" id="routineConfigBox" style="${type === 'routine' ? '' : 'display:none;'}">
                <div class="form-row-2">
                    <div class="form-group" style="margin-bottom:0;">
                        <label>提醒周期</label>
                        <select class="form-select" id="routineFreq">
                            <option value="none" ${freq === 'none' ? 'selected' : ''}>不设置周期（仅归类）</option>
                            <option value="daily" ${freq === 'daily' ? 'selected' : ''}>每天</option>
                            <option value="weekly" ${freq === 'weekly' ? 'selected' : ''}>每周</option>
                            <option value="monthly" ${freq === 'monthly' ? 'selected' : ''}>每月</option>
                        </select>
                    </div>
                    <div class="form-group" id="routineTimeRow" style="margin-bottom:0;${freq === 'none' ? 'display:none;' : ''}">
                        <label>固定提醒时间</label>
                        <input type="time" class="form-input" id="routineTime" value="${escapeHtml(time)}">
                    </div>
                </div>
                <div class="form-group" id="routineWeekdaysRow" style="margin-top:10px;margin-bottom:0;${freq === 'weekly' ? '' : 'display:none;'}">
                    <label>每周提醒日（可多选）</label>
                    <div class="routine-wd-group" id="routineWeekdaysGroup">${weekdayBtns}</div>
                </div>
                <div class="form-group" id="routineMonthDayRow" style="margin-top:10px;margin-bottom:0;${freq === 'monthly' ? '' : 'display:none;'}">
                    <label>每月提醒日期</label>
                    <select class="form-select" id="routineMonthDay">${monthOpts}</select>
                    <small class="task-type-hint">若当月不足所选天数（如 2 月），自动在当月最后一天提醒。</small>
                </div>
            </div>`;
    },

    bindFormSection(root) {
        const scope = root || document;
        const typeEl = scope.querySelector('#taskType');
        const hintEl = scope.querySelector('#taskTypeHint');
        const boxEl = scope.querySelector('#routineConfigBox');
        const freqEl = scope.querySelector('#routineFreq');
        const timeRow = scope.querySelector('#routineTimeRow');
        const timeEl = scope.querySelector('#routineTime');
        const wdRow = scope.querySelector('#routineWeekdaysRow');
        const wdGroup = scope.querySelector('#routineWeekdaysGroup');
        const mdRow = scope.querySelector('#routineMonthDayRow');
        if (!typeEl || !boxEl || !freqEl) return;

        const syncVisibility = () => {
            const type = typeEl.value;
            if (hintEl) hintEl.textContent = this.typeHint(type);
            boxEl.style.display = type === 'routine' ? '' : 'none';
            const freq = freqEl.value;
            if (timeRow) timeRow.style.display = freq === 'none' ? 'none' : '';
            if (wdRow) wdRow.style.display = freq === 'weekly' ? '' : 'none';
            if (mdRow) mdRow.style.display = freq === 'monthly' ? '' : 'none';
            if (freq !== 'none' && timeEl && !timeEl.value) timeEl.value = '09:00';
            if (freq === 'weekly' && wdGroup && !wdGroup.querySelector('.routine-wd-chip.selected')) {
                const nowD = new Date(Date.now() + this._serverOffsetMs + 8 * 3600 * 1000);
                const isoDow = nowD.getUTCDay() === 0 ? 7 : nowD.getUTCDay();
                const chip = wdGroup.querySelector(`.routine-wd-chip[data-wd="${isoDow}"]`);
                if (chip) { chip.classList.add('selected'); chip.setAttribute('aria-pressed', 'true'); }
            }
        };

        typeEl.addEventListener('change', syncVisibility);
        freqEl.addEventListener('change', syncVisibility);
        if (wdGroup) {
            wdGroup.addEventListener('click', e => {
                const chip = e.target.closest('.routine-wd-chip');
                if (!chip) return;
                const active = chip.classList.toggle('selected');
                chip.setAttribute('aria-pressed', String(active));
            });
        }
        syncVisibility();
    },

    readFormValues(root) {
        const scope = root || document;
        const typeEl = scope.querySelector('#taskType');
        const task_type = typeEl ? typeEl.value : 'general';
        if (task_type !== 'routine') {
            return {
                ok: true,
                data: {
                    task_type,
                    routine_freq: 'none',
                    routine_time: null,
                    routine_weekdays: null,
                    routine_month_day: null,
                },
            };
        }
        const freqEl = scope.querySelector('#routineFreq');
        const routine_freq = freqEl ? freqEl.value : 'none';
        if (routine_freq === 'none') {
            return {
                ok: true,
                data: {
                    task_type: 'routine',
                    routine_freq: 'none',
                    routine_time: null,
                    routine_weekdays: null,
                    routine_month_day: null,
                },
            };
        }
        const timeEl = scope.querySelector('#routineTime');
        const routine_time = timeEl ? String(timeEl.value || '').trim() : '';
        if (!/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(routine_time)) {
            return { ok: false, error: '请选择有效的固定提醒时间' };
        }
        let routine_weekdays = null;
        let routine_month_day = null;
        if (routine_freq === 'weekly') {
            const chips = Array.from(scope.querySelectorAll('#routineWeekdaysGroup .routine-wd-chip.selected'));
            const days = chips.map(c => Number(c.dataset.wd)).filter(n => n >= 1 && n <= 7).sort((a, b) => a - b);
            if (!days.length) return { ok: false, error: '每周提醒请至少选择一个星期' };
            routine_weekdays = days.join(',');
        } else if (routine_freq === 'monthly') {
            const mdEl = scope.querySelector('#routineMonthDay');
            const md = mdEl ? parseInt(mdEl.value, 10) : 0;
            if (!md || md < 1 || md > 31) return { ok: false, error: '每月提醒日期需在 1 到 31 之间' };
            routine_month_day = md;
        }
        return {
            ok: true,
            data: {
                task_type: 'routine',
                routine_freq,
                routine_time,
                routine_weekdays,
                routine_month_day,
            },
        };
    },

    openSnoozeModal(taskId) {
        const id = Number(taskId);
        Modal.open({
            title: '⏰ 延期本次提醒',
            body: `
                <div class="form-group">
                    <label>快捷选择</label>
                    <div class="routine-snooze-presets" id="snoozePresets">
                        <button type="button" class="btn btn-outline btn-sm" data-days="0" data-hours="1">1 小时</button>
                        <button type="button" class="btn btn-outline btn-sm" data-days="0" data-hours="3">3 小时</button>
                        <button type="button" class="btn btn-outline btn-sm" data-days="0" data-hours="6">6 小时</button>
                        <button type="button" class="btn btn-outline btn-sm" data-days="1" data-hours="0">1 天</button>
                        <button type="button" class="btn btn-outline btn-sm" data-days="3" data-hours="0">3 天</button>
                    </div>
                </div>
                <div class="form-row-2">
                    <div class="form-group">
                        <label for="snoozeDays">推后天数（日）</label>
                        <input type="number" class="form-input" id="snoozeDays" min="0" max="365" step="1" value="0">
                    </div>
                    <div class="form-group">
                        <label for="snoozeHours">推后小时</label>
                        <input type="number" class="form-input" id="snoozeHours" min="0" max="8760" step="1" value="1">
                    </div>
                </div>
                <div class="routine-snooze-preview" id="snoozePreview"></div>
            `,
            footer: `<button class="btn btn-ghost" onclick="Modal.close()">取消</button><button class="btn btn-primary" id="confirmRoutineSnooze">确认延期</button>`,
        });

        const daysEl = document.getElementById('snoozeDays');
        const hoursEl = document.getElementById('snoozeHours');
        const previewEl = document.getElementById('snoozePreview');
        const confirmBtn = document.getElementById('confirmRoutineSnooze');

        const updatePreview = () => {
            const d = parseInt(daysEl.value, 10);
            const h = parseInt(hoursEl.value, 10);
            const days = isNaN(d) ? 0 : d;
            const hours = isNaN(h) ? 0 : h;
            const total = days * 24 + hours;
            if (days < 0 || hours < 0 || total < 1) {
                previewEl.textContent = '请至少填写 1 小时（天和小时不可为负）。';
                previewEl.classList.add('is-error');
                return;
            }
            if (total > 365 * 24) {
                previewEl.textContent = '单次延期不能超过 365 天。';
                previewEl.classList.add('is-error');
                return;
            }
            previewEl.classList.remove('is-error');
            const target = new Date(Date.now() + this._serverOffsetMs + total * 3600 * 1000);
            previewEl.textContent = '本次提醒将推后至：' + this.nowShanghai(target).slice(0, 16) + '（不影响后续固定周期）';
        };

        document.getElementById('snoozePresets').addEventListener('click', e => {
            const btn = e.target.closest('button[data-days]');
            if (!btn) return;
            daysEl.value = btn.dataset.days;
            hoursEl.value = btn.dataset.hours;
            updatePreview();
        });
        daysEl.addEventListener('input', updatePreview);
        hoursEl.addEventListener('input', updatePreview);
        updatePreview();

        confirmBtn.addEventListener('click', async () => {
            const days = daysEl.value === '' ? 0 : Number(daysEl.value);
            const hours = hoursEl.value === '' ? 0 : Number(hoursEl.value);
            if (!Number.isInteger(days) || !Number.isInteger(hours) || days < 0 || hours < 0) {
                Toast.error('请输入非负整数的天数和小时数');
                return;
            }
            if (days * 24 + hours < 1) {
                Toast.error('请至少延期 1 小时');
                return;
            }
            if (days * 24 + hours > 365 * 24) {
                Toast.error('单次延期不能超过 365 天');
                return;
            }
            confirmBtn.disabled = true;
            try {
                const res = await API.tasks.snooze(id, days, hours);
                Modal.close();
                await this._refreshViews();
                Toast.success(res.message || '已延期本次提醒');
            } catch (e) {
                confirmBtn.disabled = false;
                Toast.error('延期失败: ' + e.message);
            }
        });
    },

    async ignore(taskId, btn) {
        if (btn) btn.disabled = true;
        try {
            await API.tasks.ignore(Number(taskId));
            await this._refreshViews();
            Toast.success('已忽略本次提醒');
        } catch (e) {
            if (btn) btn.disabled = false;
            Toast.error('操作失败: ' + e.message);
        }
    },

    async _refreshViews() {
        if (typeof IM !== 'undefined' && document.getElementById('imApp')) {
            if (typeof DayCache !== 'undefined') ['tasks:', 'stats:', 'worklogs:', 'notes:'].forEach(p => DayCache.clear(p));
            await IM.loadTasks();
        } else if (typeof refreshAll === 'function') {
            await refreshAll();
        } else if (typeof loadTasks === 'function') {
            await loadTasks();
        }
    },
};
