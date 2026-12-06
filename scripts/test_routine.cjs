/** Routine tasks frontend unit & integration tests (Node 12+ compatible, no server writes). */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert').strict;
const root = path.join(__dirname, '..');
const source = name => fs.readFileSync(path.join(root, 'assets/js', name), 'utf8');
const escapeHtml = value => String(value == null ? '' : value).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

let checks = 0;
function check(ok, message) { assert.ok(ok, message); checks++; }

class El {
    constructor(tag) {
        this.tagName = tag || 'DIV';
        this.value = '';
        this.innerHTML = '';
        this.textContent = '';
        this.hidden = false;
        this.disabled = false;
        this.style = {};
        this.dataset = {};
        this.attrs = {};
        this.classes = new Set();
        this.handlers = {};
        this.childrenBySelector = {};
        this.classList = {
            add: c => this.classes.add(c),
            remove: c => this.classes.delete(c),
            contains: c => this.classes.has(c),
            toggle: c => { if (this.classes.has(c)) { this.classes.delete(c); return false; } this.classes.add(c); return true; },
        };
    }
    setAttribute(k, v) { this.attrs[k] = String(v); }
    getAttribute(k) { return this.attrs[k]; }
    addEventListener(event, handler) { this.handlers[event] = handler; }
    emit(event, extra) {
        const fn = this.handlers[event];
        if (!fn) return;
        return fn(Object.assign({ target: this, preventDefault() {}, stopPropagation() {} }, extra || {}));
    }
    querySelector(selector) {
        if (!this.childrenBySelector[selector]) this.childrenBySelector[selector] = new El();
        return this.childrenBySelector[selector];
    }
    querySelectorAll() { return []; }
    focus() { this.focused = true; }
}

function makeEnv() {
    const nodes = new Map();
    const ready = [];
    const toasts = { ok: [], err: [] };
    let modalState = null;
    const document = {
        getElementById(id) { if (!nodes.has(id)) nodes.set(id, new El()); return nodes.get(id); },
        querySelector(sel) {
            if (sel && sel.charAt(0) === '#') return this.getElementById(sel.slice(1));
            return null;
        },
        querySelectorAll() { return []; },
        addEventListener(event, handler) { if (event === 'DOMContentLoaded') ready.push(handler); },
    };
    const Modal = {
        open(cfg) { modalState = cfg; },
        close() { modalState = null; },
        get current() { return modalState; },
    };
    const ctx = vm.createContext({
        document, Modal, Map, Set, Date, Array, Number, Boolean, String, Object, Math, console,
        escapeHtml,
        appUrl: p => p,
        localStorage: { getItem: () => null },
        getDeadlineBadge: () => '',
        taskTypeBadge: t => t.task_type === 'meeting' ? '<span class="task-type-badge">会议</span>' : (t.task_type === 'routine' ? '<span class="task-type-badge task-type-routine">常规</span>' : ''),
        taskStageBadge: t => t.stage,
        timeAgo: () => '',
        Toast: { success: m => toasts.ok.push(m), error: m => toasts.err.push(m) },
        setTimeout: fn => { fn(); return 1; },
        clearTimeout: () => {},
    });
    vm.runInContext(source('routine.js'), ctx);
    return { ctx, document, ready, toasts, Modal, read: expr => vm.runInContext(expr, ctx) };
}

(async () => {
    const env = makeEnv();
    const RoutineUI = env.read('RoutineUI');
    const now = new Date('2026-12-07T01:30:00Z'); // 2026-12-07 09:30:00 Asia/Shanghai
    check(RoutineUI.nowShanghai(now) === '2026-12-07 09:30:00', 'nowShanghai formats UTC+8 accurately');

    const dueDaily = { id: 10, name: '晨间巡检', task_type: 'routine', stage: 'in_progress', archived: 0, routine_freq: 'daily', routine_time: '09:00', routine_next_due_at: '2026-12-07 09:00:00', routine_effective_due_at: '2026-12-07 09:00:00', routine_snoozed_until: null };
    const snoozed = { id: 11, name: '周报汇总', task_type: 'routine', stage: 'in_progress', archived: 0, routine_freq: 'weekly', routine_time: '09:00', routine_weekdays: '1,3,5', routine_next_due_at: '2026-12-07 09:00:00', routine_snoozed_until: '2026-12-07 12:00:00', routine_effective_due_at: '2026-12-07 12:00:00' };
    const expiredSnooze = { id: 12, name: '月度备份', task_type: 'routine', stage: 'in_progress', archived: 0, routine_freq: 'monthly', routine_time: '08:00', routine_month_day: 7, routine_next_due_at: '2026-12-07 08:00:00', routine_snoozed_until: '2026-12-07 09:00:00', routine_effective_due_at: '2026-12-07 09:00:00' };
    const noCycle = { id: 13, name: '随时整理桌面', task_type: 'routine', stage: 'in_progress', archived: 0, routine_freq: 'none' };
    const completedRoutine = { id: 14, name: '已停用常规', task_type: 'routine', stage: 'completed', archived: 0, routine_freq: 'daily', routine_time: '08:00', routine_effective_due_at: '2026-12-07 08:00:00' };

    check(RoutineUI.isDue(dueDaily, now), 'past scheduled time is due');
    check(!RoutineUI.isDue(snoozed, now) && RoutineUI.isSnoozed(snoozed, now), 'active snooze clears due state');
    check(RoutineUI.isDue(expiredSnooze, now) && !RoutineUI.isSnoozed(expiredSnooze, now), 'expired snooze becomes due again');
    check(!RoutineUI.isDue(noCycle, now), 'routine task without cycle is never due');
    check(!RoutineUI.isDue(completedRoutine, now), 'completed routine task is never due');

    check(RoutineUI.formatSchedule(dueDaily) === '每天 09:00', 'daily schedule label');
    check(RoutineUI.formatSchedule(snoozed) === '每周一、三、五 09:00', 'multi-weekday schedule label');
    check(RoutineUI.formatSchedule({ task_type: 'routine', routine_freq: 'weekly', routine_time: '09:30', routine_weekdays: '1,2,3,4,5' }) === '工作日 09:30', 'workdays schedule label');
    check(RoutineUI.formatSchedule(expiredSnooze) === '每月7日 08:00', 'monthly schedule label');
    check(RoutineUI.formatSchedule(noCycle) === '', 'no-cycle schedule label is empty');

    check(RoutineUI.renderDueBadge(2).includes('routine-due-badge') && RoutineUI.renderDueBadge(2).includes('>2<'), 'red badge renders count');
    check(RoutineUI.renderDueBadge(0) === '', 'red badge disappears when count is 0');
    check(RoutineUI.renderTitleActions(dueDaily, now).includes('延期') && RoutineUI.renderTitleActions(dueDaily, now).includes('忽略'), 'due routine renders snooze & ignore buttons');
    check(RoutineUI.renderTitleActions(noCycle, now) === '', 'no-cycle routine renders no due buttons');
    check(RoutineUI.renderTitleActions(snoozed, now) === '', 'snoozed routine hides due buttons');
    check(RoutineUI.renderCardMeta(snoozed, now).includes('已延期至 12-07 12:00'), 'snoozed card shows snoozed-until timestamp');

    // Home panel integration: section ordering, default collapse, red badge, buttons, due-first sorting
    const home = makeEnv();
    vm.runInContext(source('task-search.js'), home.ctx);
    vm.runInContext(source('task-card.js'), home.ctx);
    vm.runInContext(source('home.js'), home.ctx);

    const serverNow = '2026-12-07 09:30:00';
    let snoozeCalls = [], ignoreCalls = [], refreshCalls = 0;
    const sampleTasks = [
        { id: 1, name: '普通项目', task_type: 'general', stage: 'in_progress', archived: 0, priority: 1, tags: [], routine_freq: 'none', routine_server_now: serverNow },
        Object.assign({ priority: 5, tags: [], routine_is_due: false, routine_server_now: serverNow }, noCycle),
        Object.assign({ priority: 2, tags: [], routine_is_due: false, routine_server_now: serverNow }, snoozed),
        Object.assign({ priority: 4, tags: [], routine_is_due: true, routine_server_now: serverNow }, dueDaily),
        Object.assign({ priority: 3, tags: [], routine_is_due: true, routine_server_now: serverNow }, expiredSnooze),
        { id: 20, name: '周会', task_type: 'meeting', stage: 'in_progress', archived: 0, priority: 1, tags: [], routine_freq: 'none', routine_server_now: serverNow },
    ];
    home.ctx.App = { selectedDate: '2026-12-07' };
    home.ctx.API = {
        tasks: {
            list: async (_, stage) => ({ data: stage === 'in_progress' ? sampleTasks : (stage === 'completed' ? [Object.assign({ tags: [] }, completedRoutine)] : []) }),
            snooze: async (id, days, hours) => { snoozeCalls.push({ id, days, hours }); return { message: '已延期至 12-08 11:30' }; },
            ignore: async id => { ignoreCalls.push(id); return { message: '已忽略本次提醒' }; },
        },
        worklogs: {
            forDate: async () => ({ data: [] }),
            toggle: async () => ({ data: { active: true, routine_cleared: true } }),
        },
        worklogNotes: { listAll: async () => ({ data: [] }) },
    };
    home.ctx.refreshAll = async () => { refreshCalls++; };

    await home.read('loadRightPanel()');
    const html = home.document.getElementById('rightPanelTaskSections').innerHTML;
    const posInProg = html.indexOf('data-task-section="in_progress"');
    const posRoutine = html.indexOf('data-task-section="routine"');
    const posMeeting = html.indexOf('data-task-section="meeting"');
    check(posInProg >= 0 && posRoutine > posInProg && posMeeting > posRoutine, 'routine section placed directly under in_progress and above meeting');
    check(/task-section collapsed[^>]*data-task-section="routine"/.test(html), 'routine section is collapsed by default');
    check(html.includes('常规性任务<span class="routine-due-badge" title="2 项常规性任务待处理" aria-label="2 项常规性任务待处理">2</span>'), 'routine header shows red circular badge with count 2');
    check(html.includes('task-card-routine-due') && html.includes('RoutineUI.openSnoozeModal(10)') && html.includes('RoutineUI.ignore(10, this)'), 'due routine card displays snooze and ignore buttons');
    check(!html.includes('RoutineUI.openSnoozeModal(13)') && !html.includes('RoutineUI.openSnoozeModal(11)'), 'no-cycle and snoozed routine cards do not display due buttons');
    check(html.indexOf('data-task-id="12"') < html.indexOf('data-task-id="11"') && html.indexOf('data-task-id="10"') < html.indexOf('data-task-id="13"'), 'due routine tasks are sorted above non-due routine tasks');

    // Snooze modal validation & submission
    home.read('RoutineUI.openSnoozeModal(10)');
    check(home.Modal.current && home.Modal.current.title.includes('延期'), 'snooze modal opens');
    home.document.getElementById('snoozeDays').value = '0';
    home.document.getElementById('snoozeHours').value = '0';
    await home.document.getElementById('confirmRoutineSnooze').emit('click');
    check(snoozeCalls.length === 0 && home.toasts.err.length === 1, '0 days 0 hours rejected');

    home.document.getElementById('snoozeDays').value = '1';
    home.document.getElementById('snoozeHours').value = '2';
    await home.document.getElementById('confirmRoutineSnooze').emit('click');
    check(snoozeCalls.length === 1 && snoozeCalls[0].id === 10 && snoozeCalls[0].days === 1 && snoozeCalls[0].hours === 2, 'snooze submits days and hours');
    check(home.Modal.current === null && refreshCalls === 1, 'snooze closes modal and refreshes views');

    // Ignore action
    await home.read('RoutineUI.ignore(12)');
    check(ignoreCalls.length === 1 && ignoreCalls[0] === 12 && refreshCalls === 2, 'ignore posts and refreshes views');

    // +1 toggle toast mentions routine reminder cleared
    await home.read("TaskCard.toggleWorklog(10, '2026-12-07')");
    check(home.toasts.ok.some(m => m.includes('本次提醒已消除')), '+1 worklog toggle shows routine cleared toast');

    // When no routine task is due, red badge disappears completely
    sampleTasks.forEach(t => { if (t.task_type === 'routine') { t.routine_is_due = false; t.routine_effective_due_at = '2026-12-08 09:00:00'; } });
    home.read("DayCache.clear('tasks:')");
    await home.read('loadRightPanel()');
    const clearedHtml = home.document.getElementById('rightPanelTaskSections').innerHTML;
    check(!clearedHtml.includes('routine-due-badge'), 'red circular badge disappears when 0 routine tasks are due');
    check(!clearedHtml.includes('btn-routine-snooze'), 'due buttons disappear when 0 routine tasks are due');

    // Form reading & validation
    const makeFormScope = ({ type, freq, time, weekdays, monthDay }) => {
        const elems = {
            '#taskType': Object.assign(new El('SELECT'), { value: type }),
            '#routineFreq': Object.assign(new El('SELECT'), { value: freq }),
            '#routineTime': Object.assign(new El('INPUT'), { value: time }),
            '#routineMonthDay': Object.assign(new El('SELECT'), { value: String(monthDay || '') }),
        };
        const chips = (weekdays || []).map(w => { const c = new El('BUTTON'); c.dataset.wd = String(w); return c; });
        return {
            querySelector: sel => elems[sel] || null,
            querySelectorAll: sel => sel.includes('.routine-wd-chip.selected') ? chips : [],
        };
    };
    const rNone = RoutineUI.readFormValues(makeFormScope({ type: 'routine', freq: 'none', time: '09:00' }));
    check(rNone.ok && rNone.data.routine_freq === 'none' && rNone.data.routine_time === null, 'routine with no cycle produces clean nulls');
    const rBadWeek = RoutineUI.readFormValues(makeFormScope({ type: 'routine', freq: 'weekly', time: '09:00', weekdays: [] }));
    check(!rBadWeek.ok && rBadWeek.error.includes('星期'), 'weekly without selected weekdays rejected');
    const rWeek = RoutineUI.readFormValues(makeFormScope({ type: 'routine', freq: 'weekly', time: '14:30', weekdays: [5, 1, 3] }));
    check(rWeek.ok && rWeek.data.routine_weekdays === '1,3,5' && rWeek.data.routine_time === '14:30', 'weekly weekdays sorted into CSV');
    const rMonth = RoutineUI.readFormValues(makeFormScope({ type: 'routine', freq: 'monthly', time: '08:15', monthDay: 31 }));
    check(rMonth.ok && rMonth.data.routine_month_day === 31, 'monthly day 31 accepted');

    console.log(`PASS: ${checks} routine frontend checks`);
})().catch(error => { console.error(error); process.exitCode = 1; });
