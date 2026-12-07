/**
 * Calendar date picker component
 */
const Calendar = {
    currentYear: Number(App.selectedDate.slice(0, 4)),
    currentMonth: Number(App.selectedDate.slice(5, 7)), // 1-12
    calendarData: {}, // date -> [events]
    calendarMeta: {}, // date -> { lunar_month, lunar_day, solar_term, holiday_name, is_holiday, is_workday }
    scheduleDays: new Map(),
    _scheduleLoad: null,
    _monthRequest: 0,
    _eventsBound: false,

    async init() {
        await this.loadMonth();
        this.render();
        if (!this._eventsBound) {
            this.bindEvents();
            this._eventsBound = true;
        }
    },

    async loadMonth(refreshSchedule = false) {
        const sequence = ++this._monthRequest;
        const monthStr = `${this.currentYear}-${String(this.currentMonth).padStart(2, '0')}`;
        const [calendar, meta, schedule] = await Promise.allSettled([
            API.stats.calendar(monthStr),
            API.calendarMeta.month(monthStr),
            this.loadSchedule(monthStr, refreshSchedule),
        ]);
        if (sequence !== this._monthRequest) return false;
        this.calendarData = calendar.value?.data?.days || {};
        this.calendarMeta = meta.value?.data?.days || {};
        this.scheduleDays = this.groupSchedule(schedule.value?.data);
        const status = document.getElementById('calendarScheduleStatus');
        if (status) status.textContent = schedule.status === 'rejected' ? '暂时无法加载智能日程；任务记录仍可查看。' : '';
        App.currentMonth = monthStr;
        return true;
    },

    loadSchedule(month, force) {
        if (!/^20\d{2}-/.test(month)) return null;
        if (!force && this._scheduleLoad?.month === month) return this._scheduleLoad.promise;
        const request = { month };
        request.promise = API.get('/schedule/calendar?' + new URLSearchParams({ month })).catch(error => {
            if (this._scheduleLoad === request) this._scheduleLoad = null;
            throw error;
        });
        this._scheduleLoad = request;
        return request.promise;
    },

    groupSchedule(data) {
        const days = new Map();
        if (!data) return days;
        const zone = data.timezone;
        for (const occurrence of data.occurrences) {
            const event = data.events[occurrence.id];
            if (!event) continue;
            const start = new Date(occurrence.start);
            const end = new Date(occurrence.end);
            const first = WorklogTime.dateKey(start, zone);
            const last = WorklogTime.dateKey(new Date(end.getTime() - 1), zone);
            const endKey = WorklogTime.dateKey(end, zone);
            const date = WorklogTime.dateKey(start, 'America/Los_Angeles');
            const href = '/schedule?' + new URLSearchParams({ date, event: occurrence.id });
            for (let day = first < data.from ? data.from : first; day <= last && day < data.to; day = WorklogTime.shiftDate(day, 1)) {
                const from = day === first ? WorklogTime.clock(start, true, zone) : '00:00';
                const to = endKey === day ? WorklogTime.clock(end, true, zone) : '24:00';
                if (!days.has(day)) days.set(day, []);
                days.get(day).push({ href, title: event.title, todo: event.kind === 'todo', from, to, continued: day !== first });
            }
        }
        return days;
    },

    render() {
        const container = document.getElementById('calendarContainer');
        if (!container) return;

        const year = this.currentYear;
        const month = this.currentMonth;
        const monthKey = `${year}-${String(month).padStart(2, '0')}`;
        const first = monthKey + '-01';
        const start = WorklogTime.shiftDate(first, -new Date(first + 'T00:00:00Z').getUTCDay());
        const todayStr = today();

        // Month label
        document.getElementById('calMonthLabel').textContent =
            `${year}年 ${month}月`;

        // Day headers
        const dayHeaders = ['日', '一', '二', '三', '四', '五', '六'];
        let html = dayHeaders.map((hdr, i) => `<div class="calendar-day-header${i === 0 || i === 6 ? ' weekend-header' : ''}">${hdr}</div>`).join('');

        for (let i = 0; i < 42; i++) {
            const dateStr = WorklogTime.shiftDate(start, i);
            html += this._renderDay(Number(dateStr.slice(-2)), dateStr, !dateStr.startsWith(monthKey), i % 7);
        }

        document.getElementById('calendarGrid').innerHTML = html;

        // Bind click events
        document.querySelectorAll('.calendar-day.current-month').forEach(el => {
            el.addEventListener('click', event => {
                if (event.target.closest('.calendar-schedule')) return;
                const dateStr = el.dataset.date;
                document.querySelectorAll('.calendar-day').forEach(d => d.classList.remove('selected'));
                el.classList.add('selected');
                App.setDate(dateStr);
                if (typeof loadDailyStatus === 'function') loadDailyStatus(dateStr);
                if (typeof loadRightPanel === 'function') loadRightPanel();
            });
        });

        // Highlight today
        const todayEl = document.querySelector(`.calendar-day[data-date="${todayStr}"]`);
        if (todayEl) todayEl.classList.add('today');

        // Highlight selected date
        const selectedEl = document.querySelector(`.calendar-day[data-date="${App.selectedDate}"]`);
        if (selectedEl) selectedEl.classList.add('selected');
    },

    _renderSchedule(date) {
        const blocks = this.scheduleDays.get(date);
        if (!blocks?.length) return '';
        const renderBlock = block => {
            const caption = block.from + '–' + block.to + ' ' + (block.continued ? '续 · ' : '') + block.title;
            const title = escapeHtml(caption).replace(/"/g, '&quot;');
            return `<a class="calendar-time-block${block.todo ? ' is-todo' : ''}" href="${block.href}" title="${title}" aria-label="${title}">
                <span class="calendar-block-time">${block.from}<span class="calendar-block-end">–${block.to}</span></span>
                <span class="calendar-block-title">${block.continued ? '续 · ' : ''}${escapeHtml(block.title)}</span>
            </a>`;
        };
        const more = blocks.length > 3
            ? `<details><summary>另有 ${blocks.length - 3} 项</summary>${blocks.slice(3).map(renderBlock).join('')}</details>` : '';
        return `<div class="calendar-schedule">${blocks.slice(0, 3).map(renderBlock).join('')}${more}</div>`;
    },

    _renderDay(dayNum, dateStr, isOtherMonth, dow) {
        const otherClass = isOtherMonth ? ' other-month' : ' current-month';
        const weekendClass = (dow === 0 || dow === 6) ? ' weekend' : '';
        const sundayClass = (dow === 0) ? ' sunday' : '';
        const events = this.calendarData[dateStr] || [];
        const meta = this.calendarMeta[dateStr] || {};

        // Deduplicate by task id
        const seen = new Set();
        const uniqueEvents = events.filter(e => {
            const key = `${e.id}-${e.event_type}`;
            if (seen.has(key)) return false;
            seen.add(key);
            return true;
        });

        let dotsHtml = '';
        uniqueEvents.forEach(e => {
            const color = e.tag?.color || '#94a3b8';
            const title = `${escapeHtml(e.name)} (${e.event_type === 'work' ? '工作量' : e.event_type === 'result' ? '成果' : '计划'})`;
            dotsHtml += `<span class="calendar-dot" style="background:${color}" title="${title}" data-task-id="${e.id}"></span>`;
        });

        // Check if there are work logs for this date
        const hasWork = uniqueEvents.some(e => e.event_type === 'work');
        const hasResult = uniqueEvents.some(e => e.event_type === 'result');
        let bgStyle = '';
        if (hasWork && hasResult) bgStyle = 'background:linear-gradient(135deg, rgba(59,130,246,0.08), rgba(245,158,11,0.08));';

        // Lunar date
        let lunarHtml = '';
        if (meta.lunar_day) {
            const lunarText = meta.lunar_day === '初一' ? (meta.lunar_month || '') + '月' : meta.lunar_day;
            lunarHtml = `<span class="lunar-date">${escapeHtml(lunarText)}</span>`;
        }

        // Solar term badge
        let termHtml = '';
        if (meta.solar_term) {
            termHtml = `<div class="solar-term">${escapeHtml(meta.solar_term)}</div>`;
        }

        // Holiday / festival badge
        let holidayHtml = '';
        if (meta.is_holiday || meta.holiday_name) {
            const label = meta.is_holiday ? '【假期】' : '';
            const name = meta.holiday_name || '';
            holidayHtml = `<div class="holiday-badge">${label}${escapeHtml(name)}</div>`;
        }

        // Adjusted workday badge
        let workdayHtml = '';
        if (meta.is_workday) {
            workdayHtml = '<div class="workday-badge">【班】</div>';
        }

        return `
            <div class="calendar-day${otherClass}${weekendClass}${sundayClass}" data-date="${dateStr}" style="${bgStyle}">
                <div class="day-row">
                    <span class="day-number">${dayNum}</span>
                    ${lunarHtml}
                </div>
                ${termHtml}
                ${holidayHtml}
                ${workdayHtml}
                <div class="calendar-dots">${dotsHtml}</div>
                ${this._renderSchedule(dateStr)}
            </div>
        `;
    },

    bindEvents() {
        document.getElementById('calPrev').addEventListener('click', async () => {
            this.currentMonth--;
            if (this.currentMonth < 1) {
                this.currentMonth = 12;
                this.currentYear--;
            }
            if (await this.loadMonth()) this.render();
        });

        document.getElementById('calNext').addEventListener('click', async () => {
            this.currentMonth++;
            if (this.currentMonth > 12) {
                this.currentMonth = 1;
                this.currentYear++;
            }
            if (await this.loadMonth()) this.render();
        });

        document.getElementById('calToday').addEventListener('click', async () => {
            const date = today();
            this.currentYear = Number(date.slice(0, 4));
            this.currentMonth = Number(date.slice(5, 7));
            App.setDate(date);
            if (!await this.loadMonth()) return;
            this.render();
            if (typeof loadDailyStatus === 'function') loadDailyStatus(date);
            if (typeof loadRightPanel === 'function') loadRightPanel();
        });
        window.addEventListener('pageshow', async event => {
            if (event.persisted && await this.loadMonth(true)) this.render();
        });
    },
};
