<?php
/**
 * Home Page — Main Dashboard
 */
$page_title = '主页';
$current_page = 'home';
$page_content = <<<HTML
<!-- Daily Status: 黄历 + task list -->
<div class="daily-status">
    <div class="daily-status-header">
        <h2>📋 当日状态</h2>
        <span class="date-display" id="dailyDateDisplay"></span>
        <a href="/immersive" class="btn btn-ghost btn-sm" style="margin-left:12px;" title="移动端友好的暗色模式">🕶️ 沉浸模式</a>
    </div>
    <div class="daily-body">
        <div class="daily-left-col" id="dailyLeftCol">
            <div class="daily-weather" id="dailyWeather">
                <div class="no-daily-data">加载中...</div>
            </div>
            <div class="daily-almanac" id="dailyAlmanac">
                <div class="no-daily-data">加载中...</div>
            </div>
            <div class="daily-liuri" id="dailyLiuri"></div>
        </div>
        <div class="daily-right-col">
            <div class="daily-mail" id="dailyMail">
                <div class="daily-mail-header">
                    <h3>📧 今日邮件</h3>
                    <span class="daily-mail-meta" id="dailyMailMeta"></span>
                    <span style="flex:1"></span>
                    <button class="btn btn-ghost btn-sm" id="dailyMailAnalyze" onclick="analyzeDailyMail()" title="用 AI 分析今天尚未分析的邮件" style="display:none;">🤖 分析未分析</button>
                    <a href="/mail" class="btn btn-ghost btn-sm">打开邮箱</a>
                </div>
                <div class="daily-mail-list" id="dailyMailList"><div class="no-daily-data">加载中...</div></div>
            </div>
            <div class="daily-cards" id="dailyStatusCards">
                <div class="no-daily-data">加载中...</div>
            </div>
        </div>
    </div>
</div>

<!-- Calendar -->
<div class="calendar-container" id="calendarContainer">
    <div class="calendar-header">
        <h3>📅 日历</h3>
        <div class="calendar-nav">
            <button id="calPrev">◀</button>
            <span class="cal-month-label" id="calMonthLabel"></span>
            <button id="calNext">▶</button>
            <button id="calToday" style="margin-left:8px;">今天</button>
        </div>
    </div>
    <div class="calendar-grid" id="calendarGrid"></div>
</div>

<!-- Work diary follows the selected calendar day -->
<section class="work-diary" id="workDiary" aria-labelledby="diaryTitle">
    <div class="diary-header">
        <div class="diary-heading"><h3 id="diaryTitle">📖 工作日记</h3><span class="diary-count" id="diaryCount"></span></div>
        <div class="diary-heading"><span class="diary-date" id="diaryDate"></span><button type="button" class="btn btn-ghost btn-sm" id="diaryRefresh" aria-label="刷新工作日记">刷新</button></div>
    </div>
    <p class="diary-subtitle">随手记录这一天的事情、想法和进展。点击上方日历，可查看或补记其他日期。</p>
    <p class="diary-status" id="diaryStatus" role="status" aria-live="polite"></p>
    <ol class="diary-entries" id="diaryEntries"><li class="diary-empty">正在读取日记…</li></ol>
    <form class="diary-form" id="diaryForm">
        <label for="diaryInput">记下一件事</label>
        <textarea class="form-textarea diary-input" id="diaryInput" rows="3" maxlength="10000" placeholder="今天做了什么？有什么想法或需要记住的事…" aria-describedby="diaryFormHelp" autocomplete="off"></textarea>
        <div class="diary-form-footer"><span class="diary-form-help" id="diaryFormHelp">每次添加保存为独立一条。Enter 换行，Ctrl / ⌘ + Enter 保存。</span><span class="diary-char-count" id="diaryCharCount">0 / 10000</span><button type="submit" class="btn btn-primary" id="diaryAdd" disabled>＋ 添加一条</button></div>
    </form>
</section>

<!-- BaZi Time Pillars -->
<div class="bazi-pillars-section" id="baziPillarsSection">
    <div class="bazi-pillars-header" onclick="document.getElementById('baziPillarsBody').classList.toggle('collapsed'); this.querySelector('.toggle-arrow').classList.toggle('rotated')">
        <span class="toggle-arrow">▼</span>
        <h3>🔮 八字大运流年</h3>
        <span id="baziPillarsDate" style="font-size:0.85rem;color:var(--color-text-secondary);margin-left:12px;"></span>
    </div>
    <div class="bazi-pillars-body" id="baziPillarsBody">
        <div class="bazi-pillars-grid" id="baziPillarsGrid">
            <div class="no-daily-data">请先在个人侧写中设置生辰八字</div>
        </div>
    </div>
</div>

<!-- Leaderboards -->
<div class="leaderboards">
    <div class="leaderboard-panel" id="workloadLeaderboard">
        <div class="leaderboard-header">
            <h3>💪 工作量排行</h3>
            <div class="period-selector" data-board="workload">
                <button class="period-btn active" data-period="all">全部</button>
                <button class="period-btn" data-period="year">年度</button>
                <button class="period-btn" data-period="month">月度</button>
                <button class="period-btn" data-period="week">周度</button>
            </div>
        </div>
        <div class="no-daily-data">加载中...</div>
    </div>
    <div class="leaderboard-panel" id="resultsLeaderboard">
        <div class="leaderboard-header">
            <h3>🏆 成果排行</h3>
            <div class="period-selector" data-board="results">
                <button class="period-btn active" data-period="all">全部</button>
                <button class="period-btn" data-period="year">年度</button>
                <button class="period-btn" data-period="month">月度</button>
                <button class="period-btn" data-period="week">周度</button>
            </div>
        </div>
        <div class="no-daily-data">加载中...</div>
    </div>
</div>
HTML;

require __DIR__ . '/../components/layout.php';
