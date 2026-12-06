/**
 * Immersive Mode — mobile-first dark theme dashboard
 * Requires: home.js (for analyzeBazi, md, renderBaziPillars, WX maps)
 */
const IM = {
    date: today(),
    clockInterval: null, clockFmt24: false,

    async init() {
        this.date = typeof App !== 'undefined' ? App.selectedDate : today();
        this.render();
        await Promise.all([this.loadWeather(), this.loadBaziButtons(), this.loadTasks()]);
        this.startClock();
    },

    render() {
        const app = document.getElementById('imApp');
        console.log('immersive render start, imApp:', app);
        app.innerHTML = `
            <div class="im-container">
                <div class="im-header">
                    <button class="im-back" onclick="window.location=appUrl('/')">🏠 返回</button>
                    <button class="im-back" onclick="IM.openAiChat()">🤖 AI 助手</button>
                    <span class="im-title">🕶️ 沉浸模式</span>
                    <span style="font-size:0.8rem;color:var(--im-text-secondary);" id="imDateShort"></span>
                </div>
                <div class="im-main">
                    <div class="im-left-panel">
                        <div class="im-top-row">
                            <div class="im-weather-block" id="imWeather"></div>
                            <div class="im-bazi-block" id="imBaziBtns"></div>
                        </div>
                    </div>
                    <div class="im-right-panel">
                        <div class="im-content" id="imContent"></div>
                    </div>
                </div>
            </div>`;
        console.log('immersive render done, imWeather:', document.getElementById('imWeather'), 'imBaziBtns:', document.getElementById('imBaziBtns'));
    },

    async loadWeather() {
        const el = document.getElementById('imWeather');
        try {
            const res = await API.weather.get(this.date);
            const w = res.data;
            // Compute pillars for display
            let pillarHtml = '';
            try {
                const d = new Date(this.date + 'T12:00:00');
                const ec = Lunar.fromDate(d).getEightChar();
                const WX_G = {甲:'木',乙:'木',丙:'火',丁:'火',戊:'土',己:'土',庚:'金',辛:'金',壬:'水',癸:'水'};
                const WX_Z = {子:'水',丑:'土',寅:'木',卯:'木',辰:'土',巳:'火',午:'火',未:'土',申:'金',酉:'金',戌:'土',亥:'水'};
                const WC = {木:'#38a169',火:'#e53e3e',土:'#d97706',金:'#ddb100',水:'#3182ce'};
                const gzSpan = (g,z) => `<span style="color:${WC[WX_G[g]]||'#ccc'}">${g}</span><span style="color:${WC[WX_Z[z]]||'#ccc'}">${z}</span>`;
                pillarHtml = `<div class="im-pillars">
                    <div class="im-pillar-row"><span class="im-pillar-label">年柱</span>${gzSpan(ec.getYearGan(),ec.getYearZhi())}</div>
                    <div class="im-pillar-row"><span class="im-pillar-label">月柱</span>${gzSpan(ec.getMonthGan(),ec.getMonthZhi())}</div>
                    <div class="im-pillar-row"><span class="im-pillar-label">日柱</span>${gzSpan(ec.getDayGan(),ec.getDayZhi())}</div>
                </div>`;
            } catch(e) {}
            if (w) {
                el.innerHTML = `
                    <div class="im-w-icon">${w.emoji}</div>
                    <div class="im-w-info">
                        <div class="im-w-city" onclick="window.location=appUrl('/')" style="cursor:pointer">📍 ${escapeHtml(w.city||'')}</div>
                        <div class="im-w-temp">${Math.round(w.temp_max)}°<span style="font-size:0.8rem;font-weight:400;"> / ${Math.round(w.temp_min)}°</span></div>
                        <div class="im-w-desc">${w.desc}</div>
                        <div class="im-w-detail">💧${w.humidity}% 🌬️${Math.round(w.wind)}km/h</div>
                    </div>
                    <div>
                        <div class="im-clock" id="imClock">--:--</div>
                        <div class="im-date" id="imDate">--</div>
                        <button onclick="IM.toggleClock()" style="background:none;border:1px solid var(--im-border);color:var(--im-text-secondary);padding:2px 6px;border-radius:4px;font-size:0.65rem;">12h/24h</button>
                    </div>
                    ${pillarHtml}`;
                this.clockTz = w.timezone || 'Asia/Shanghai';
                this.updateClock();
            } else { el.innerHTML = pillarHtml || '<div class="im-empty">无天气数据</div>'; }
        } catch(e) { el.innerHTML = '<div class="im-empty">天气加载失败</div>'; }
    },

    toggleClock() { this.clockFmt24 = !this.clockFmt24; this.updateClock(); },
    toggleSort() { const cur = localStorage.getItem('taskSort') || 'priority'; localStorage.setItem('taskSort', cur === 'priority' ? 'deadline' : 'priority'); this.loadTasks(); },
    startClock() { if (this.clockInterval) clearInterval(this.clockInterval); this.updateClock(); this.clockInterval = setInterval(() => this.updateClock(), 1000); },
    updateClock() {
        const clk = document.getElementById('imClock'), date = document.getElementById('imDate');
        if (!clk) return;
        const now = new Date();
        const t24 = now.toLocaleTimeString('en-US', { timeZone: this.clockTz, hour12: false, hour:'2-digit', minute:'2-digit', second:'2-digit' });
        const t12 = now.toLocaleTimeString('en-US', { timeZone: this.clockTz, hour12: true, hour:'2-digit', minute:'2-digit', second:'2-digit' });
        clk.innerHTML = this.clockFmt24 ? t24 : t12.replace(/(AM|PM)/, '<span class="clock-ampm">$1</span>');
        if (date) date.textContent = this.date;
    },

    async loadBaziButtons() {
        const el = document.getElementById('imBaziBtns');
        const types = [
            { key: 'dayun', label: '大运', icon: '🔟' },
            { key: 'liunian', label: '流年', icon: '📅' },
            { key: 'liuyue', label: '流月', icon: '🌙' },
            { key: 'liuri', label: '流日', icon: '📆' },
        ];
        // Fetch existing analyses
        let analyses = {};
        try { const res = await API.get('/bazi_analysis?date=' + this.date); (res.data||[]).forEach(a => analyses[a.type]=a); } catch(e) {}

        el.innerHTML = '<div class="im-bazi-row">' + types.map(t => {
            const has = !!analyses[t.key];
            return `<button class="im-bazi-btn${has?' has-analysis':''}" id="imBazi-${t.key}" onclick="IM.openBazi('${t.key}','${t.label}')">
                ${t.icon} ${t.label}
            </button>`;
        }).join('') + '</div>';
    },

    async getPillarInfo() {
        // Compute BaZi pillars for current date, matching renderBaziPillars logic
        const p = await loadBaziProfile();
        if (!p) return null;
        const selDate = new Date(this.date + 'T12:00:00');
        const selEc = Lunar.fromDate(selDate).getEightChar();
        const dayGan = p.bazi_day ? p.bazi_day[0] : '';
        const info = {
            liuri: { gz: selEc.getDayGan()+selEc.getDayZhi(), ss: '' },
            liunian: { gz: selEc.getYearGan()+selEc.getYearZhi(), ss: '' },
            liuyue: { gz: selEc.getMonthGan()+selEc.getMonthZhi(), ss: '' },
            dayun: { gz: '', ss: '' },
        };
        if (p.birth_date && p.gender) {
            const bd = new Date(p.birth_date + 'T12:00:00');
            const bt = p.birth_time !== '' ? (parseInt(p.birth_time)*2+1)%24 : 12;
            bd.setHours(bt,0,0,0);
            const yun = Lunar.fromDate(bd).getEightChar().getYun(p.gender==='女'?0:1);
            const xuAge = selDate.getFullYear() - bd.getFullYear() + 1;
            const daYuns = yun.getDaYun();
            for (let i=0;i<daYuns.length;i++) { if (xuAge>=daYuns[i].getStartAge()&&xuAge<daYuns[i].getEndAge()){ info.dayun.gz = daYuns[i].getGanZhi(); break; } }
        }
        if (dayGan && typeof getShiShenLabel !== 'undefined') {
            for (const k of Object.keys(info)) {
                if (!info[k].gz) continue;
                // gz[0] is a heavenly stem (天干), gz[1] an earthly branch (地支) — they need
                // different lookups; getShiShenLabel only maps stems.
                const ganSS = getShiShenLabel(dayGan, info[k].gz[0]);
                const zhiSS = (typeof getZhiShiShen !== 'undefined') ? getZhiShiShen(dayGan, info[k].gz[1]) : '';
                info[k].ss = [ganSS, zhiSS].filter(Boolean).join(' / ');
            }
        }
        return info;
    },

    async getExistingAnalysis() {
        let analyses = {};
        const info = await this.getPillarInfo();
        const pillarGz = info ? { dayun: info.dayun.gz, liunian: info.liunian.gz, liuyue: info.liuyue.gz, liuri: info.liuri.gz } : {};
        // Match by type AND 干支
        try { const res = await API.get('/bazi_analysis?date=' + this.date); (res.data||[]).forEach(a => { if (!analyses[a.type] && a.gan_zhi === pillarGz[a.type]) analyses[a.type]=a; }); } catch(e) {}
        // Search nearby for non-liuri
        for (const type of ['dayun','liunian','liuyue']) {
            if (analyses[type] || !pillarGz[type]) continue;
            const base = new Date(this.date + 'T12:00:00');
            for (let back = 1; back <= 90; back++) {
                const prev = new Date(base); prev.setDate(base.getDate() - back);
                try { const r = await API.get('/bazi_analysis?date=' + prev.toISOString().split('T')[0]); for (const a of (r.data||[])) { if (a.type === type && a.gan_zhi === pillarGz[type]) { analyses[type] = a; break; } } } catch(e) {}
                if (analyses[type]) break;
            }
        }
        return analyses;
    },

    async openBazi(type, label) {
        const btn = document.getElementById('imBazi-' + type);
        // Check if analysis already exists (same DB as full mode)
        let analyses = await this.getExistingAnalysis();
        if (!analyses[type]) {
            // Auto-generate
            if (btn) { btn.classList.add('loading'); btn.textContent = '⏳'; }
            const info = await this.getPillarInfo();
            const pillar = info ? info[type] : null;
            await analyzeBazi(this.date, type, label, pillar?.gz || '', pillar?.ss || '');
            this.loadBaziButtons();
            analyses = await this.getExistingAnalysis();
        }

        const a = analyses[type];
        if (a && a.analysis) {
            Modal.open({
                title: `${label} — 详细解析`,
                body: `<div class="im-bazi-modal-body">${md(a.analysis)}</div>`,
                footer: `<button class="btn btn-ghost" onclick="Modal.close()">关闭</button>
                    <button class="btn btn-primary" onclick="IM.regenerateBazi('${type}','${label}')">🔄 重新分析</button>`,
            });
        } else {
            Toast.error('暂无分析数据，请稍后重试');
        }
    },

    async regenerateBazi(type, label) {
        Modal.close();
        await analyzeBazi(this.date, type, label, '', '');
        this.loadBaziButtons();
    },

    async loadTasks() {
        const el = document.getElementById('imContent');
        try {
            const [dailyRes, tasksRes, routinesRes, meetingsRes, wlRes] = await Promise.all([
                API.stats.daily(this.date),
                API.get('/tasks?archived=0&stage=in_progress&task_type=general'),
                API.get('/tasks?archived=0&stage=in_progress&task_type=routine'),
                API.get('/tasks?archived=0&stage=in_progress&task_type=meeting'),
                API.worklogs.forDate(this.date),
            ]);
            const daily = dailyRes.data || {};
            const inProgress = tasksRes.data || [];
            const routines = routinesRes.data || [];
            const meetings = meetingsRes.data || [];
            if (typeof RoutineUI !== 'undefined') RoutineUI.syncServerNow(routines);
            const wlTaskIds = new Set((wlRes.data||[]).map(w => w.task_id));
            const wlNotes = {};
            try {
                const notesRes = await API.worklogNotes.listAll();
                (notesRes.data||[]).forEach(n => { if (n.latest_note) wlNotes[n.task_id] = n.latest_note; });
            } catch(e) {}

            const historyTitle = t => escapeHtml(t.name) + ' ' + taskTypeBadge(t) + (Number(t.archived) ? ' <small style="font-weight:400;opacity:0.75">已归档</small>' : '');
            const renderCard = (t, showWorklog, showStage = false) => {
                const note = wlNotes[t.id] || '';
                const tags = (t.tags||[]).map(tg => `<span class="im-tag-dot" style="background:${escapeHtml(tg.color)}" data-tag="${escapeHtml(tg.name)}"></span>`).join('');
                const wlActive = showWorklog && wlTaskIds.has(t.id);
                const wlBtn = showWorklog
                    ? `<button class="im-btn-worklog${wlActive?' active':''}" onclick="IM.toggleWL(${t.id},'${this.date}')">${wlActive?'😊':'+1'}</button>`
                    : '';
                    const wlLogBtn = showWorklog ? `<span class="im-log-btn" onclick="showWorklogHistory(${t.id})">📋 日志</span>` : '';
                const noteHtml = note ? `<div class="im-card-note">📝 ${escapeHtml(note)}</div>` : '';
                const deadlineHtml = typeof getDeadlineBadge !== 'undefined' ? getDeadlineBadge(t.deadline) : '';
                const dur = t.duration || '';
                const durHtml = showWorklog ? `<span class="im-dur-tag" onclick="showDurPicker(${(t.work_log_id||0)},'${escapeHtml(dur)}')">${dur?'⏱️ '+escapeHtml(dur):'⏱️ 耗时'}</span>` : '';
                const routineDue = showWorklog && typeof RoutineUI !== 'undefined' && RoutineUI.isDue(t);
                const routineActions = routineDue ? RoutineUI.renderTitleActions(t) : '';
                const routineMeta = showWorklog && typeof RoutineUI !== 'undefined' ? RoutineUI.renderCardMeta(t) : '';
                return `<div class="im-card${routineDue ? ' im-card-routine-due' : ''}">
                    <div class="im-card-header-row">
                        <div class="im-card-name">${historyTitle(t)}${showStage ? ' ' + taskStageBadge(t) : ''}${t.location?" 📍 "+escapeHtml(t.location):""}${deadlineHtml}</div>
                        ${routineActions}
                    </div>
                    ${routineMeta}
                    <div class="im-card-tags">${tags}</div>
                    ${durHtml}
                    ${wlLogBtn}
                    ${noteHtml}
                    <div class="im-card-actions">
                        ${wlBtn}
                        <button onclick="IM.addPlan(${t.id})">📅</button>
                        <button onclick="IM.addResult(${t.id})">🏆</button>
                        <select class="im-stage-select" onchange="IM.changeStage(${t.id},this.value)"><option value="">⚙</option>${t.stage !== 'in_progress' ? '<option value="in_progress">进行</option>' : ''}<option value="stage_complete">完</option><option value="completed">✓</option><option value="failed">✗</option></select>
                    </div>
                </div>`;
            };

            // Today's mail column (AI-ranked), shown only when mail accounts exist
            let mailHtml = '';
            try {
                const md = (await API.mail.daily(this.date)).data;
                if (md && md.has_accounts) {
                    mailHtml = '<div class="im-col im-mail-col"><div class="im-col-title">📧 今日邮件</div>';
                    if (!md.ai_configured) mailHtml += '<div class="im-empty">请先配置AI</div>';
                    if (!md.items.length) mailHtml += '<div class="im-empty">暂无邮件</div>';
                    md.items.forEach(m => {
                        const a = m.analysis && m.analysis.status === 'ok' ? m.analysis : null;
                        const title = a ? a.brief_title : (m.subject || '(无主题)');
                        const badges = a ? `${MailUI.priBadge(a)} ${MailUI.relBadge(a)}` : '';
                        mailHtml += `<div class="im-card im-mail-card ${m.is_seen ? '' : 'im-unseen'}" onclick="openMailModal(${m.id})">
                            <div class="im-card-name">${badges} ${escapeHtml(title)}</div>
                            <div class="im-mail-sub">${escapeHtml(m.from_name || m.from_email)} · ${MailUI.fmtDate(m.msg_date)}${a && a.summary ? '<br>' + escapeHtml(a.summary) : ''}</div>
                        </div>`;
                    });
                    mailHtml += '</div>';
                }
            } catch (e) { /* mail optional */ }

            let html = mailHtml + '<div class="im-col"><div class="im-col-title">📋 今日工作量</div>';
            const workTasks = daily.work_tasks || [];
            const resultTasks = daily.result_tasks || [];
            const planTasks = daily.plan_tasks || [];
            if (workTasks.length === 0 && resultTasks.length === 0 && planTasks.length === 0) {
                html += '<div class="im-empty">暂无记录</div>';
            } else {
                workTasks.forEach(t => { html += renderCard(t, false); });
                resultTasks.forEach(t => {
                    html += `<div class="im-card"><div class="im-card-name">🏆 ${historyTitle(t)}${t.location?" 📍 "+escapeHtml(t.location):""}</div><div class="im-card-tags">${(t.tags||[]).map(tg=>`<span class="im-tag-dot" style="background:${escapeHtml(tg.color)}" data-tag="${escapeHtml(tg.name)}"></span>`).join('')}</div></div>`;
                });
                planTasks.forEach(t => {
                    const done = PlanUI.isCompleted(t);
                    const pt = t.plan_time || '';
                    const pet = t.plan_end_time || '';
                    const timeLabel = pt ? '⏰ ' + (pt + (pet ? '-' + pet : '')) : '📅 全天';
                    html += `<div class="im-card"><div class="im-card-name">📅 ${historyTitle(t)}${t.location?" 📍 "+escapeHtml(t.location):""}</div><div class="im-card-tags">${(t.tags||[]).map(tg=>`<span class="im-tag-dot" style="background:${escapeHtml(tg.color)}" data-tag="${escapeHtml(tg.name)}"></span>`).join('')}</div><span class="im-dur-tag" onclick="showPlanTimePicker(${t.plan_id},'${escapeHtml(pt)}','${escapeHtml(pet)}')">${timeLabel}</span>${done ? PlanUI.badge() : `<button class="plan-exec-btn" onclick="execPlan(${t.id},'${IM.date}',${t.plan_id})" style="margin-left:4px;" title="标记已完成">✓</button>`}</div>`;
                });
            }
            const sortLabel = (localStorage.getItem('taskSort') || 'priority') === 'deadline' ? '📅截止' : '🔢优先级';
            html += '</div><div class="im-col"><div class="im-col-title">🔄 进行中 <button class="im-add-task-btn" onclick="IM.showAddTask()">＋</button> <button class="btn btn-ghost btn-sm" onclick="IM.toggleSort()" style="font-size:0.65rem;">' + sortLabel + '</button></div>';
            inProgress.sort((a, b) => {
                const sort = localStorage.getItem('taskSort') || 'priority';
                if (sort === 'deadline') {
                    const ds = dl => {
                        if (!dl) return 999; if (dl === '自由') return 900;
                        if (/^\d{4}-\d{2}-\d{2}$/.test(dl)) {
                            const h = (new Date(dl + 'T23:59:59') - new Date()) / 3600000;
                            if (h < 0) return 0; if (h < 24) return 10; if (h < 72) return 300; if (h < 168) return 700; return 800 + Math.abs(h);
                        }
                        if (dl === '尽快') return 200; return 500;
                    };
                    return ds(a.deadline) - ds(b.deadline);
                }
                return (a.priority||999) - (b.priority||999);
            });
            if (inProgress.length === 0) {
                html += '<div class="im-empty">暂无进行中任务</div>';
            } else {
                inProgress.forEach(t => { html += renderCard(t, true); });
            }
            const routineFolded = isTaskSectionCollapsed('im-routine');
            const routineDueCount = typeof RoutineUI !== 'undefined' ? routines.filter(t => RoutineUI.isDue(t)).length : 0;
            const sortedRoutines = routineDueCount > 0
                ? [...routines].sort((a, b) => Number(RoutineUI.isDue(b)) - Number(RoutineUI.isDue(a)))
                : routines;
            const routineBadge = typeof RoutineUI !== 'undefined' ? RoutineUI.renderDueBadge(routineDueCount) : '';
            html += `<div class="task-section im-task-section${routineFolded ? ' collapsed' : ''}" data-task-section="im-routine">
                <button type="button" class="task-section-header" onclick="toggleSection(this)" aria-expanded="${!routineFolded}" aria-controls="task-list-im-routine"><span class="toggle-arrow">▼</span><span class="section-title">🔁 常规性任务${routineBadge}</span><span class="section-count">${routines.length}</span></button>
                <div class="task-list" id="task-list-im-routine">${sortedRoutines.map(t => renderCard(t, true)).join('') || '<div class="im-empty">暂无常规性任务</div>'}</div>
                </div>`;
            const folded = isTaskSectionCollapsed('im-meeting');
            html += `<div class="task-section im-task-section${folded ? ' collapsed' : ''}" data-task-section="im-meeting">
                <button type="button" class="task-section-header" onclick="toggleSection(this)" aria-expanded="${!folded}" aria-controls="task-list-im-meeting"><span class="toggle-arrow">▼</span><span class="section-title">📅 会议</span><span class="section-count">${meetings.length}</span></button>
                <div class="task-list" id="task-list-im-meeting">${meetings.map(t => renderCard(t, true, true)).join('') || '<div class="im-empty">暂无会议</div>'}</div>
                </div></div>`;
            el.innerHTML = html;
        } catch(e) { el.innerHTML = '<div class="im-empty">加载失败</div>'; }
    },

    async toggleWL(taskId, date) {
        try { await API.worklogs.toggle(taskId, date); await this.loadTasks(); if (typeof refreshAll==='function') refreshAll(); } catch(e) { Toast.error('操作失败'); }
    },
    async changeStage(taskId, stage) {
        if (!stage) return;
        const data = { stage };
        if (stage === 'completed' || stage === 'stage_complete') data.deadline = '';
        try { await API.tasks.update(taskId, data); await this.loadTasks(); if (typeof refreshAll==='function') refreshAll(); Toast.success('已更新'); } catch(e) { Toast.error('操作失败'); }
    },
    addPlan(taskId) {
        Modal.open({
            title: '添加计划',
            body: `<div class="form-group"><label>日期</label><input type="date" class="form-input" id="imPlanDate" value="${this.date}"></div>
                <div class="form-row-2"><div><label>开始时间</label><input type="time" class="form-input" id="imPlanTime"></div><div><label>结束时间</label><input type="time" class="form-input" id="imPlanEndTime"></div></div>`,
            footer: '<button class="btn btn-ghost" onclick="Modal.close()">取消</button><button class="btn btn-primary" id="imPlanOk">确认</button>',
        });
        document.getElementById('imPlanOk').addEventListener('click', async () => {
            try { await API.plans.add(taskId, document.getElementById('imPlanDate').value, document.getElementById('imPlanTime').value, document.getElementById('imPlanEndTime').value); Modal.close(); await this.loadTasks(); } catch(e) { Toast.error('失败'); }
        });
    },
    openAiChat() {
        Modal.open({
            title: '🤖 AI 助手',
            body: '<div id="imAiChatContainer" style="height:60vh;display:flex;flex-direction:column;"></div>',
            footer: '',
            onClose: () => { if (typeof AiChat !== 'undefined') AiChat.unmount(); },
        });
        const container = document.getElementById('imAiChatContainer');
        if (container && typeof AiChat !== 'undefined') AiChat.mount(container);
    },

    showAddTask() {
        // Reuse full-mode showAddTaskModal (same form, same DB)
        if (typeof showAddTaskModal === 'function') {
            showAddTaskModal();
        } else {
            Toast.error('加载失败，请刷新页面');
        }
    },

    async addResult(taskId) {
        let resultsList = [];
        try { resultsList = (await API.results.list()).data || []; } catch(e) {}
        const opts = resultsList.map(r => `<option value="${r.id}">${escapeHtml(r.name)}</option>`).join('');
        Modal.open({
            title: '添加成果', body: `<select class="form-select" id="imResultSel"><option value="">--选择--</option>${opts}</select>`,
            footer: '<button class="btn btn-ghost" onclick="Modal.close()">取消</button><button class="btn btn-primary" id="imResultOk">确认</button>',
        });
        document.getElementById('imResultOk').addEventListener('click', async () => {
            const rid = document.getElementById('imResultSel').value;
            if (!rid) { Toast.error('请选择成果'); return; }
            try { await API.resultLogs.add(taskId, parseInt(rid), this.date); Modal.close(); await this.loadTasks(); } catch(e) { Toast.error('失败'); }
        });
    },
};

document.addEventListener('DOMContentLoaded', () => IM.init());
