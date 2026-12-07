<?php
require_once __DIR__ . '/../includes/schedule.php';
$page_title = '智能日程';
$current_page = 'schedule';
ob_start();
?>
<link rel="stylesheet" href="/assets/css/schedule.css?v=<?= filemtime(__DIR__ . '/../assets/css/schedule.css') ?>">
<div class="schedule-page" id="schedulePage">
    <header class="schedule-header">
        <div>
            <h2>🗓️ 智能日程</h2>
            <p>一处安排会议和待办，同时看清美西与北京时间。</p>
        </div>
        <a class="btn btn-ghost" href="/api/schedule/ics" download>导出全部 .ics</a>
    </header>

    <section class="schedule-panel schedule-compose" aria-labelledby="scheduleQuickHeading">
        <form id="scheduleQuick">
            <label id="scheduleQuickHeading" for="scheduleText">用文字添加日程</label>
            <textarea class="form-textarea" id="scheduleText" rows="3" maxlength="12000" required
                placeholder="周五北京时间10点国内项目组会，1小时，提前15分钟提醒。也可以粘贴中英文邮件或活动通知。"></textarea>
            <div class="schedule-compose-bottom">
                <small>可加地点和会议链接。未注明时区时按美西时间解读。</small>
                <div class="schedule-actions">
                    <button type="button" class="btn btn-ghost" id="scheduleManual">手动新建</button>
                    <button type="submit" class="btn btn-primary" id="scheduleParse">解析并预览</button>
                </div>
            </div>
            <p id="scheduleParseError" class="schedule-error" role="status"></p>
        </form>
    </section>

    <section class="schedule-panel schedule-confirm" id="scheduleConfirm" hidden aria-labelledby="scheduleConfirmHeading">
        <h3 id="scheduleConfirmHeading">确认日程</h3>
        <p class="schedule-muted" id="scheduleConfirmHint">请核对日期和双时区预览，确认后才会保存。</p>
        <ul id="scheduleWarnings" class="schedule-warnings" hidden></ul>
        <form id="scheduleEditor">
            <div class="schedule-form-grid">
                <label class="schedule-span">标题 <input class="form-input" id="scheduleTitle" required maxlength="200"></label>
                <label>类型 <select class="form-select" id="scheduleKind"><option value="meeting">会议</option><option value="todo">待办</option></select></label>
                <label>以哪个时区录入
                    <select class="form-select" id="scheduleZone">
                        <option value="America/Los_Angeles">美国太平洋时间</option>
                        <option value="Asia/Shanghai">北京时间</option>
                    </select>
                </label>
                <label>开始日期 <input class="form-input" type="date" id="scheduleDate" required min="2000-01-01" max="2099-12-31"></label>
                <label>开始时间 <input class="form-input" type="time" id="scheduleTime" required></label>
                <label id="scheduleFoldField" class="schedule-span" hidden>该时间出现两次
                    <select class="form-select" id="scheduleFold"><option value="0">第一次（夏令时）</option><option value="1">第二次（标准时间）</option></select>
                </label>
                <label>时长（分钟） <input class="form-input" type="number" id="scheduleDuration" required min="1" max="1440"></label>
                <label>提前提醒（分钟）
                    <input class="form-input" id="scheduleReminders" placeholder="<?= implode(', ', SCHEDULE_DEFAULT_REMINDERS) ?>"
                        data-defaults="<?= json_encode(SCHEDULE_DEFAULT_REMINDERS) ?>" aria-describedby="scheduleReminderHint">
                    <small id="scheduleReminderHint">用逗号分隔，留空不提醒。通知由同步或导入的日历发送。</small>
                </label>
                <label>重复
                    <select class="form-select" id="scheduleRepeat">
                        <option value="none">不重复</option><option value="daily">每天</option><option value="weekly">每周同一天</option><option value="monthly">每月同一日</option>
                    </select>
                </label>
                <label id="scheduleUntilField" hidden>重复至（含当天） <input class="form-input" type="date" id="scheduleUntil" max="2099-12-31"></label>
                <label class="schedule-span">会议地点
                    <input class="form-input" id="scheduleLocation" placeholder="会议室、街道地址或 https://…" maxlength="2000">
                </label>
                <label class="schedule-span">会议链接（可选）
                    <input class="form-input" type="url" id="scheduleLink" placeholder="如同时有线下地点，可另外填写线上会议链接" maxlength="2000">
                </label>
            </div>
            <div id="schedulePreview" class="schedule-preview" aria-live="polite"></div>
            <p id="scheduleSaveError" class="schedule-error" role="status"></p>
            <div class="schedule-actions schedule-editor-actions">
                <button type="button" class="btn btn-ghost" id="scheduleCancel">取消</button>
                <button type="submit" class="btn btn-primary" id="scheduleSave">确认保存</button>
            </div>
        </form>
    </section>

    <section class="schedule-panel schedule-browser" aria-labelledby="scheduleBrowseHeading">
        <div class="schedule-toolbar">
            <div><h3 id="scheduleBrowseHeading">我的日程</h3><p id="scheduleRange" class="schedule-muted"></p></div>
            <div class="schedule-actions">
                <div class="schedule-tabs" role="group" aria-label="日程视图">
                    <button type="button" data-schedule-view="today" aria-pressed="false">今日</button>
                    <button type="button" data-schedule-view="week" aria-pressed="true">未来 7 天</button>
                    <button type="button" data-schedule-view="month" aria-pressed="false">月历</button>
                </div>
                <label class="schedule-filter">
                    <span class="schedule-sr-only">按类型筛选</span>
                    <select class="form-select" id="scheduleFilter"><option value="all">全部类型</option><option value="meeting">会议</option><option value="todo">待办</option></select>
                </label>
            </div>
        </div>
        <div id="scheduleMonthNav" class="schedule-month-nav" hidden>
            <button type="button" class="btn btn-ghost btn-sm" id="schedulePrev">上月</button>
            <button type="button" class="btn btn-ghost btn-sm" id="scheduleCurrent">本月</button>
            <button type="button" class="btn btn-ghost btn-sm" id="scheduleNext">下月</button>
        </div>
        <div id="scheduleGrid" class="schedule-grid" hidden></div>
        <p id="scheduleListStatus" class="schedule-muted" role="status">正在读取日程…</p>
        <div id="scheduleList"></div>
    </section>

    <section class="schedule-panel schedule-sync" aria-labelledby="scheduleSyncHeading">
        <div class="schedule-toolbar">
            <div>
                <h3 id="scheduleSyncHeading">日历同步与提醒</h3>
                <p id="scheduleSyncStatus" class="schedule-muted" role="status">正在检查 Google Calendar…</p>
            </div>
            <div class="schedule-actions">
                <button class="btn btn-primary" type="button" id="scheduleConnect" hidden>连接 Google Calendar</button>
                <button class="btn btn-ghost" type="button" id="scheduleSyncNow" hidden>同步待处理变更</button>
                <button class="btn btn-ghost" type="button" id="scheduleDisconnect" hidden>断开连接</button>
            </div>
        </div>
        <p class="schedule-muted">WorkLog 不直接发送通知、短信或邮件。会议同步后，由 Google Calendar 在允许通知的设备上弹出提醒，无需打开本网页。<strong>.ics 是一次性导入</strong>，提醒是否保留取决于日历应用，后续改期或删除不会自动更新。</p>
    </section>
</div>
<?php
$page_content = ob_get_clean();
require __DIR__ . '/../components/layout.php';
