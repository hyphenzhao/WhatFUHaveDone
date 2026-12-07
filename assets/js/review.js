/**
 * Review dashboard — aligned trend charts, daily drill-down and AI report.
 */
const ReviewDashboard = {
    mode: 'week',
    anchor: '',
    data: null,
    archiveData: null,
    selectedDate: '',
    loadSequence: 0,

    init() {
        const params = new URLSearchParams(window.location.search);
        const requestedMode = params.get('mode');
        if (['week', 'month', 'rolling_7', 'rolling_30'].includes(requestedMode)) this.mode = requestedMode;
        const requestedAnchor = params.get('anchor');
        if (/^\d{4}-\d{2}-\d{2}$/.test(requestedAnchor || '')) this.anchor = requestedAnchor;

        document.querySelectorAll('[data-review-mode]').forEach(button => {
            button.addEventListener('click', () => {
                const mode = button.dataset.reviewMode;
                if (mode === this.mode) return;
                this.mode = mode;
                this.anchor = today();
                this.load();
            });
        });
        document.getElementById('reviewPreviousPeriod')?.addEventListener('click', () => this.movePeriod('previous'));
        document.getElementById('reviewNextPeriod')?.addEventListener('click', () => this.movePeriod('next'));
        document.getElementById('reviewCurrentPeriod')?.addEventListener('click', () => {
            this.anchor = today();
            this.load();
        });
        document.getElementById('reviewGenerateAi')?.addEventListener('click', () => this.generateAi());
        window.addEventListener('resize', debounce(() => this.renderCharts(), 120));
        this.load();
    },

    async load() {
        const sequence = ++this.loadSequence;
        this.setLoading(true);
        try {
            const response = await API.stats.review(this.mode, this.anchor);
            if (sequence !== this.loadSequence) return;
            this.data = response.data;
            this.mode = this.data.period.mode;
            this.anchor = this.data.period.anchor;
            this.selectedDate = this.data.period.data_end;
            this.render();
            this.updateUrl();
            await Promise.all([this.loadCachedAi(sequence), this.loadArchive()]);
        } catch (error) {
            if (sequence !== this.loadSequence) return;
            document.getElementById('reviewDayList').innerHTML = `<div class="review-empty review-error">加载失败：${escapeHtml(error.message)}</div>`;
        } finally {
            if (sequence === this.loadSequence) this.setLoading(false);
        }
    },

    setLoading(loading) {
        document.querySelector('.review-page')?.classList.toggle('is-loading', loading);
    },

    renderPeriodNavigation() {
        const period = this.data.period;
        const labels = {
            week: ['上一周', '下一周', '回到本周'],
            month: ['上一月', '下一月', '回到本月'],
            rolling_7: ['前 7 天', '后 7 天', '回到今天'],
            rolling_30: ['前 30 天', '后 30 天', '回到今天'],
        }[this.mode];
        const previous = document.getElementById('reviewPreviousPeriod');
        const next = document.getElementById('reviewNextPeriod');
        const current = document.getElementById('reviewCurrentPeriod');
        previous.textContent = `← ${labels[0]}`;
        next.textContent = `${labels[1]} →`;
        next.disabled = !period.can_next;
        current.textContent = labels[2];
        current.disabled = period.is_current;
    },

    movePeriod(direction) {
        if (!this.data) return;
        if (direction === 'next' && !this.data.period.can_next) return;
        this.anchor = direction === 'previous'
            ? this.data.period.previous_anchor
            : this.data.period.next_anchor;
        this.load();
    },

    updateUrl() {
        const url = new URL(window.location.href);
        url.searchParams.set('mode', this.mode);
        url.searchParams.set('anchor', this.anchor);
        window.history.replaceState({}, '', `${url.pathname}?${url.searchParams.toString()}`);
    },

    render() {
        const { period, summary } = this.data;
        document.querySelectorAll('[data-review-mode]').forEach(button => {
            button.classList.toggle('active', button.dataset.reviewMode === this.mode);
        });
        document.getElementById('reviewPeriodTitle').textContent = period.label;
        const currentSuffix = period.data_end !== period.end
            ? ` · 截至 ${this.formatShortDate(period.data_end)}，已记录 ${period.observed_days} 天`
            : ` · 共 ${period.days} 天`;
        document.getElementById('reviewPeriodLabel').textContent = `${this.formatShortDate(period.start)} — ${this.formatShortDate(period.end)}${currentSuffix}`;
        this.renderPeriodNavigation();
        document.getElementById('reviewWorkCount').textContent = summary.work_count;
        document.getElementById('reviewResultCount').textContent = summary.result_count;
        document.getElementById('reviewMoodAverage').textContent = summary.mood_average === null ? '—' : `${summary.mood_average} / 5`;
        document.getElementById('reviewPlanRate').textContent = summary.plan_rate === null ? '—' : `${summary.plan_rate}%`;
        document.getElementById('reviewWorkDelta').innerHTML = this.deltaText(summary.work_count, summary.comparison.work_count, summary.comparison.work_change, period.comparison_label);
        document.getElementById('reviewResultDelta').innerHTML = this.deltaText(summary.result_count, summary.comparison.result_count, summary.comparison.result_change, period.comparison_label);
        document.getElementById('reviewMoodDays').textContent = summary.mood_days ? `${summary.mood_days} 天有心情记录` : '本周期没有心情记录';
        document.getElementById('reviewPlanCount').textContent = summary.plan_count ? `${summary.realized_count} / ${summary.plan_count} 项计划有推进` : '本周期没有计划';
        this.renderLegend();
        this.renderCharts();
        this.renderDays();
        if (this.archiveData) this.renderArchive();
    },

    deltaText(current, previous, change, comparisonLabel = '上一周期') {
        if (change === null) return `<span class="review-delta-up">新增 ${current}</span> · ${comparisonLabel}为 0`;
        const diff = current - previous;
        if (diff === 0) return `与${comparisonLabel}持平 · ${previous}`;
        const cls = diff > 0 ? 'review-delta-up' : 'review-delta-down';
        const sign = diff > 0 ? '+' : '';
        return `<span class="${cls}">${sign}${diff}</span> · ${comparisonLabel} ${previous}`;
    },

    renderLegend() {
        const items = (this.data.tag_totals || []).slice(0, 8);
        document.getElementById('reviewTagLegend').innerHTML = items.map(item => `
            <span><i style="--legend-color:${this.safeColor(item.color)}"></i>${escapeHtml(item.name)}</span>
        `).join('');
    },

    renderCharts() {
        if (!this.data) return;
        this.renderWorkChart();
        this.renderMoodChart();
    },

    renderWorkChart() {
        const target = document.getElementById('reviewWorkChart');
        const rows = this.data.daily;
        const width = Math.max(640, target.clientWidth || 800);
        const height = 250;
        const margin = { top: 28, right: 24, bottom: 42, left: 34 };
        const plotW = width - margin.left - margin.right;
        const plotH = height - margin.top - margin.bottom;
        const maxValue = Math.max(1, ...rows.map(day => day.work_count));
        const step = plotW / rows.length;
        const barW = Math.max(5, Math.min(38, step * 0.58));
        const tickStep = rows.length > 14 ? 5 : 1;
        const grid = [];
        for (let value = 0; value <= maxValue; value++) {
            const y = margin.top + plotH - value / maxValue * plotH;
            grid.push(`<line x1="${margin.left}" y1="${y}" x2="${width - margin.right}" y2="${y}" class="review-grid-line"/><text x="${margin.left - 8}" y="${y + 4}" text-anchor="end" class="review-axis-label">${value}</text>`);
        }
        const bars = rows.map((day, index) => {
            const x = margin.left + index * step + (step - barW) / 2;
            let usedHeight = 0;
            const segments = (day.tag_counts || []).map(tag => {
                const segmentHeight = tag.count / maxValue * plotH;
                const y = margin.top + plotH - usedHeight - segmentHeight;
                usedHeight += segmentHeight;
                return `<rect x="${x}" y="${y}" width="${barW}" height="${segmentHeight}" fill="${this.safeColor(tag.color)}"><title>${escapeHtml(tag.name)}：${tag.count} 项</title></rect>`;
            }).join('');
            const resultY = margin.top + plotH - (day.work_count / maxValue * plotH) - 9;
            const resultMark = day.result_count > 0
                ? `<circle cx="${x + barW / 2}" cy="${Math.max(10, resultY)}" r="4.5" class="review-result-mark"><title>${day.result_count} 项成果</title></circle>` : '';
            const label = index % tickStep === 0 || index === rows.length - 1
                ? `<text x="${x + barW / 2}" y="${height - 15}" text-anchor="middle" class="review-axis-label">${this.formatAxisDate(day.date)}</text>` : '';
            const total = day.work_count > 0
                ? `<text x="${x + barW / 2}" y="${Math.max(14, margin.top + plotH - day.work_count / maxValue * plotH - 14)}" text-anchor="middle" class="review-value-label">${day.work_count}</text>` : '';
            return `<g class="review-chart-day" data-date="${day.date}" aria-label="${day.date}，推进 ${day.work_count} 项，成果 ${day.result_count} 项"><title>${day.date}：推进 ${day.work_count} 项，成果 ${day.result_count} 项</title>${segments}${resultMark}${total}${label}</g>`;
        }).join('');
        target.innerHTML = `<svg viewBox="0 0 ${width} ${height}" role="img" aria-labelledby="workChartTitle workChartDesc" preserveAspectRatio="xMidYMid meet"><title id="workChartTitle">每日推进事项柱状图</title><desc id="workChartDesc">展示 ${this.data.period.start} 至 ${this.data.period.data_end} 每天推进事项与成果数量。</desc>${grid.join('')}${bars}</svg>`;
        target.querySelectorAll('.review-chart-day').forEach(group => {
            group.addEventListener('click', () => this.openDay(group.dataset.date));
        });
    },

    renderMoodChart() {
        const target = document.getElementById('reviewMoodChart');
        const rows = this.data.daily;
        const width = Math.max(640, target.clientWidth || 800);
        const height = 220;
        const margin = { top: 20, right: 24, bottom: 42, left: 34 };
        const plotW = width - margin.left - margin.right;
        const plotH = height - margin.top - margin.bottom;
        const step = rows.length > 1 ? plotW / (rows.length - 1) : plotW;
        const tickStep = rows.length > 14 ? 5 : 1;
        const point = (day, index) => ({
            x: margin.left + index * step,
            y: day.mood_score === null ? null : margin.top + plotH - ((day.mood_score - 1) / 4) * plotH,
        });
        let paths = '';
        let segment = [];
        rows.forEach((day, index) => {
            const p = point(day, index);
            if (p.y === null) {
                if (segment.length) paths += `<path d="${this.linePath(segment)}" class="review-mood-line"/>`;
                segment = [];
            } else segment.push(p);
        });
        if (segment.length) paths += `<path d="${this.linePath(segment)}" class="review-mood-line"/>`;
        const guides = [1, 3, 5].map(value => {
            const y = margin.top + plotH - ((value - 1) / 4) * plotH;
            return `<line x1="${margin.left}" y1="${y}" x2="${width - margin.right}" y2="${y}" class="review-grid-line"/><text x="${margin.left - 8}" y="${y + 4}" text-anchor="end" class="review-axis-label">${value}</text>`;
        }).join('');
        const points = rows.map((day, index) => {
            const p = point(day, index);
            const label = index % tickStep === 0 || index === rows.length - 1
                ? `<text x="${p.x}" y="${height - 15}" text-anchor="middle" class="review-axis-label">${this.formatAxisDate(day.date)}</text>` : '';
            if (p.y === null) return label;
            return `${label}<g class="review-mood-point" data-date="${day.date}"><circle cx="${p.x}" cy="${p.y}" r="6"><title>${day.date}：${escapeHtml(day.mood)}，${day.mood_score} 分</title></circle><text x="${p.x}" y="${p.y - 12}" text-anchor="middle" class="review-mood-emoji">${day.mood_emoji}</text></g>`;
        }).join('');
        target.innerHTML = `<svg viewBox="0 0 ${width} ${height}" role="img" aria-labelledby="moodChartTitle moodChartDesc" preserveAspectRatio="xMidYMid meet"><title id="moodChartTitle">每日心情折线图</title><desc id="moodChartDesc">五分表示开心，一分表示难过，未记录日期留空。</desc>${guides}${paths}${points}</svg>`;
        target.querySelectorAll('.review-mood-point').forEach(group => {
            group.addEventListener('click', () => this.openDay(group.dataset.date));
        });
    },

    linePath(points) {
        return points.map((p, index) => `${index === 0 ? 'M' : 'L'} ${p.x.toFixed(2)} ${p.y.toFixed(2)}`).join(' ');
    },

    renderDays() {
        const list = document.getElementById('reviewDayList');
        const rows = [...this.data.daily].reverse();
        list.innerHTML = rows.map(day => {
            const hasContent = day.work_count || day.result_count || day.plan_count || day.mood_score !== null || day.mood_note;
            const workItems = day.tasks.map(task => `
                <li><strong>${escapeHtml(task.name)}</strong>${this.renderTags(task.tags)}${task.notes.map(note => `<p>${escapeHtml(note)}</p>`).join('')}</li>
            `).join('') || '<li class="review-muted">没有推进记录</li>';
            const planItems = day.plans.map(plan => `<li><span class="review-plan-state ${plan.realized ? 'done' : ''}">${plan.realized ? '✓' : '○'}</span>${escapeHtml(plan.task_name)}</li>`).join('') || '<li class="review-muted">没有计划</li>';
            const resultItems = day.results.map(result => `<li><strong>${escapeHtml(result.name)}</strong><span>${escapeHtml(result.task_name)}</span></li>`).join('') || '<li class="review-muted">没有成果记录</li>';
            const mood = day.mood_score !== null ? `${day.mood_emoji} ${escapeHtml(day.mood)} · ${day.mood_score}/5` : '未记录';
            return `<article class="review-day ${hasContent ? '' : 'review-day-empty'}" data-review-date="${day.date}">
                <button type="button" class="review-day-toggle" aria-expanded="false">
                    <span class="review-day-date"><strong>${this.formatDayHeading(day.date)}</strong><small>${this.weekday(day.date)}</small></span>
                    <span class="review-day-metrics"><i>推进 ${day.work_count}</i><i>成果 ${day.result_count}</i><i>计划 ${day.realized_count}/${day.plan_count}</i><i>${mood}</i></span>
                    <span class="review-day-arrow">⌄</span>
                </button>
                <div class="review-day-body" hidden>
                    <div><h4>推进事项</h4><ul>${workItems}</ul></div>
                    <div><h4>计划</h4><ul>${planItems}</ul></div>
                    <div><h4>成果</h4><ul>${resultItems}</ul></div>
                    <div><h4>心情便签</h4><p>${day.mood_note ? escapeHtml(day.mood_note) : '没有便签内容'}</p></div>
                </div>
            </article>`;
        }).join('');
        list.querySelectorAll('.review-day-toggle').forEach(button => {
            button.addEventListener('click', () => this.toggleDay(button));
        });
    },

    toggleDay(button, forceOpen = false) {
        const body = button.nextElementSibling;
        const expanded = forceOpen || button.getAttribute('aria-expanded') !== 'true';
        button.setAttribute('aria-expanded', String(expanded));
        body.hidden = !expanded;
    },

    openDay(date) {
        const article = document.querySelector(`[data-review-date="${CSS.escape(date)}"]`);
        if (!article) return;
        this.toggleDay(article.querySelector('.review-day-toggle'), true);
        article.scrollIntoView({ behavior: 'smooth', block: 'center' });
        article.classList.add('review-day-highlight');
        setTimeout(() => article.classList.remove('review-day-highlight'), 1200);
    },

    async loadArchive(force = false) {
        if (this.archiveData && !force) {
            this.renderArchive();
            return;
        }
        try {
            const response = await API.reviewAnalysis.archive();
            this.archiveData = response.data;
            this.renderArchive();
        } catch (error) {
            ['reviewArchiveWeeks', 'reviewArchiveMonths'].forEach(id => {
                const target = document.getElementById(id);
                if (target) target.innerHTML = '<span class="review-muted">总结档案暂时无法读取</span>';
            });
        }
    },

    renderArchive() {
        if (!this.archiveData) return;
        this.renderArchiveList('reviewArchiveWeeks', this.archiveData.weeks || []);
        this.renderArchiveList('reviewArchiveMonths', this.archiveData.months || []);
    },

    renderArchiveList(targetId, items) {
        const target = document.getElementById(targetId);
        if (!target) return;
        target.innerHTML = items.map(item => {
            const active = this.mode === item.mode && this.data?.period?.start === item.start;
            const status = item.has_report ? '<i class="generated">已生成</i>' : '<i>待生成</i>';
            const range = `${this.formatCompactDate(item.start)}—${this.formatCompactDate(item.end)}`;
            return `<button type="button" class="review-archive-item ${active ? 'active' : ''}" data-mode="${item.mode}" data-anchor="${item.anchor}" data-report="${item.has_report ? '1' : '0'}">
                <span><strong>${escapeHtml(item.label)}</strong><small>${range}</small></span>${status}
            </button>`;
        }).join('') || '<span class="review-muted">暂无周期</span>';
        target.querySelectorAll('.review-archive-item').forEach(button => {
            button.addEventListener('click', async () => {
                this.mode = button.dataset.mode;
                this.anchor = button.dataset.anchor;
                await this.load();
                if (button.dataset.report === '1') {
                    document.querySelector('.review-ai-section')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            });
        });
    },

    async loadCachedAi(sequence = this.loadSequence) {
        const report = document.getElementById('reviewAiReport');
        const meta = document.getElementById('reviewAiMeta');
        report.innerHTML = '<div class="review-empty">正在查找本周期报告...</div>';
        meta.textContent = '';
        const mode = this.mode;
        const anchor = this.anchor;
        try {
            const response = await API.reviewAnalysis.get(mode, anchor);
            if (sequence !== this.loadSequence || mode !== this.mode || anchor !== this.anchor) return;
            if (!response.data) {
                report.innerHTML = `<div class="review-empty">${escapeHtml(this.data.period.label)}尚未生成总结。点击右上角按钮即可生成。</div>`;
                document.getElementById('reviewGenerateAi').textContent = '生成本周期总结';
                return;
            }
            this.renderAiReport(response.data);
        } catch (error) {
            if (sequence !== this.loadSequence) return;
            report.innerHTML = '<div class="review-empty">尚未生成本周期分析。</div>';
        }
    },

    async generateAi() {
        const button = document.getElementById('reviewGenerateAi');
        const report = document.getElementById('reviewAiReport');
        button.disabled = true;
        button.textContent = '正在合盘...';
        report.innerHTML = '<div class="review-ai-loading"><span></span>正在对照真实日志、四柱节奏和曲曲行动框架...</div>';
        const mode = this.mode;
        const anchor = this.anchor;
        try {
            const response = await API.reviewAnalysis.generate(mode, anchor);
            if (mode !== this.mode || anchor !== this.anchor) return;
            this.renderAiReport(response.data);
            await this.loadArchive(true);
        } catch (error) {
            report.innerHTML = `<div class="review-empty review-error">AI 分析失败：${escapeHtml(error.message)}<br><a href="/ai-admin">检查 AI 配置</a></div>`;
        } finally {
            button.disabled = false;
            if (mode === this.mode && anchor === this.anchor) button.textContent = '重新生成本周期总结';
        }
    },

    renderAiReport(data) {
        document.getElementById('reviewAiReport').innerHTML = this.renderMarkdown(data.content || '');
        const mode = data.mode === 'bazi-ququ' ? '四柱 × 曲曲' : 'AI';
        document.getElementById('reviewAiMeta').textContent = `${mode} · ${data.model || 'AI'} · 生成于 ${data.generated_at || ''}`;
        document.getElementById('reviewGenerateAi').textContent = '重新生成本周期总结';
    },

    renderMarkdown(text) {
        const safe = escapeHtml(text || '');
        const lines = safe.split('\n');
        let html = '', inList = false;
        const closeList = () => { if (inList) { html += '</ul>'; inList = false; } };
        lines.forEach(line => {
            if (/^###\s+/.test(line)) { closeList(); html += `<h4>${line.replace(/^###\s+/, '')}</h4>`; return; }
            if (/^##\s+/.test(line)) { closeList(); html += `<h3>${line.replace(/^##\s+/, '')}</h3>`; return; }
            if (/^[-*]\s+/.test(line)) {
                if (!inList) { html += '<ul>'; inList = true; }
                html += `<li>${line.replace(/^[-*]\s+/, '').replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')}</li>`;
                return;
            }
            closeList();
            if (line.trim()) html += `<p>${line.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')}</p>`;
        });
        closeList();
        return html || '<div class="review-empty">AI 没有返回内容。</div>';
    },

    renderTags(tags) {
        if (!tags?.length) return '';
        return `<span class="review-inline-tags">${tags.map(tag => `<i style="--tag-color:${this.safeColor(tag.color)}">${escapeHtml(tag.name)}</i>`).join('')}</span>`;
    },

    safeColor(color) {
        return /^#[0-9a-f]{6}$/i.test(color || '') ? color : '#64748b';
    },

    formatShortDate(date) { const [y, m, d] = date.split('-'); return `${y}.${m}.${d}`; },
    formatCompactDate(date) { const [, m, d] = date.split('-'); return `${Number(m)}.${Number(d)}`; },
    formatAxisDate(date) { const [, m, d] = date.split('-'); return `${Number(m)}/${Number(d)}`; },
    formatDayHeading(date) { const [, m, d] = date.split('-'); return `${Number(m)}月${Number(d)}日`; },
    weekday(date) { return ['周日','周一','周二','周三','周四','周五','周六'][new Date(`${date}T12:00:00`).getDay()]; },
};

document.addEventListener('DOMContentLoaded', () => ReviewDashboard.init());
