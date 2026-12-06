<?php
/**
 * Base HTML layout shell
 * Usage: Set $page_title before including, then output $page_content in the main area.
 */
$page_title = $page_title ?? APP_NAME;
$current_page = $current_page ?? 'home';
$asset_ver = ASSET_VER;
$layout_user = current_user();
app_begin_html();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= htmlspecialchars($page_title) ?> — <?= APP_NAME ?></title>
    <?= app_base_script() ?>
    <!-- Root-absolute href/src below are rewritten with the base path when one is active.
         An empty base path leaves this markup unchanged. -->
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= $asset_ver ?>">
    <link rel="stylesheet" href="/assets/css/mail.css?v=<?= $asset_ver ?>">
    <?php if ($current_page === 'home'): ?>
    <link rel="stylesheet" href="/assets/css/work-diary.css?v=<?= $asset_ver ?>">
    <?php endif; ?>
    <!-- Loaded last: contains ONLY max-width media queries (+ one 900–1279 block),
         so it cannot affect the ≥1280px desktop. Delete this line to roll back. -->
    <link rel="stylesheet" href="/assets/css/mobile.css?v=<?= $asset_ver ?>">
    <?php if ($current_page === 'relationships'): ?>
    <link rel="stylesheet" href="/assets/css/relationships.css?v=<?= $asset_ver ?>">
    <?php endif; ?>
</head>
<body data-page="<?= htmlspecialchars($current_page) ?>">
    <div class="app-layout<?= $current_page !== 'home' ? ' no-right-panel' : '' ?>">
        <!-- Left Sidebar Navigation -->
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-header">
                <h1 class="sidebar-logo">📋 <?= APP_NAME ?></h1>
                <button class="sidebar-toggle" id="sidebarToggle" type="button" title="折叠菜单" aria-label="折叠菜单" aria-controls="sidebarNav" aria-expanded="true">◀</button>
            </div>
            <nav class="sidebar-nav" id="sidebarNav" aria-label="主菜单">
                <a href="/" class="sidebar-link <?= $current_page === 'home' ? 'active' : '' ?>" title="主页" aria-label="主页">
                    <span class="nav-icon" aria-hidden="true">🏠</span><span class="nav-label">主页</span>
                </a>
                <a href="/reports" class="sidebar-link <?= $current_page === 'reports' ? 'active' : '' ?>" title="周期报告" aria-label="周期报告">
                    <span class="nav-icon" aria-hidden="true">📊</span><span class="nav-label">周期报告</span>
                </a>
                <a href="/mail" class="sidebar-link <?= $current_page === 'mail' ? 'active' : '' ?>" title="邮箱" aria-label="邮箱">
                    <span class="nav-icon" aria-hidden="true">📧</span><span class="nav-label">邮箱</span>
                </a>
                <div class="nav-group">
                    <div class="nav-group-title">内容管理</div>
                    <a href="/people" class="sidebar-link <?= $current_page === 'people' ? 'active' : '' ?>" title="人物" aria-label="人物">
                        <span class="nav-icon" aria-hidden="true">👤</span><span class="nav-label">人物</span>
                    </a>
                    <a href="/tasks" class="sidebar-link <?= $current_page === 'tasks' ? 'active' : '' ?>" title="任务" aria-label="任务">
                        <span class="nav-icon" aria-hidden="true">📝</span><span class="nav-label">任务</span>
                    </a>
                    <a href="/results" class="sidebar-link <?= $current_page === 'results' ? 'active' : '' ?>" title="成果" aria-label="成果">
                        <span class="nav-icon" aria-hidden="true">🏆</span><span class="nav-label">成果</span>
                    </a>
                    <a href="/tags" class="sidebar-link <?= $current_page === 'tags' ? 'active' : '' ?>" title="标签" aria-label="标签">
                        <span class="nav-icon" aria-hidden="true">🏷️</span><span class="nav-label">标签</span>
                    </a>
                    <a href="/relationships" class="sidebar-link <?= $current_page === 'relationships' ? 'active' : '' ?>" title="人际管理" aria-label="人际管理">
                        <span class="nav-icon" aria-hidden="true">🔗</span><span class="nav-label">人际管理</span>
                    </a>
                </div>
                <div class="nav-group">
                    <div class="nav-group-title">系统管理</div>
                    <a href="/calendar-admin" class="sidebar-link <?= $current_page === 'calendar-admin' ? 'active' : '' ?>" title="日历管理" aria-label="日历管理">
                        <span class="nav-icon" aria-hidden="true">📅</span><span class="nav-label">日历管理</span>
                    </a>
                    <a href="/ai-admin" class="sidebar-link <?= $current_page === 'ai-admin' ? 'active' : '' ?>" title="AI 配置" aria-label="AI 配置">
                        <span class="nav-icon" aria-hidden="true">🤖</span><span class="nav-label">AI 配置</span>
                    </a>
                    <a href="/mail-admin" class="sidebar-link <?= $current_page === 'mail-admin' ? 'active' : '' ?>" title="邮箱管理" aria-label="邮箱管理">
                        <span class="nav-icon" aria-hidden="true">📮</span><span class="nav-label">邮箱管理</span>
                    </a>
                    <a href="/profile" class="sidebar-link <?= $current_page === 'profile' ? 'active' : '' ?>" title="个人侧写" aria-label="个人侧写">
                        <span class="nav-icon" aria-hidden="true">👤</span><span class="nav-label">个人侧写</span>
                    </a>
                    <a href="/external-access" class="sidebar-link <?= $current_page === 'external-access' ? 'active' : '' ?>" title="外部 AI 接入" aria-label="外部 AI 接入">
                        <span class="nav-icon" aria-hidden="true">🔌</span><span class="nav-label">外部 AI 接入</span>
                    </a>
                    <a href="/skills" class="sidebar-link <?= $current_page === 'skills' ? 'active' : '' ?>" title="技能管理" aria-label="技能管理">
                        <span class="nav-icon" aria-hidden="true">🛠️</span><span class="nav-label">技能管理</span>
                    </a>
                    <?php if (is_admin()): ?>
                    <a href="/users" class="sidebar-link <?= $current_page === 'users' ? 'active' : '' ?>" title="用户管理" aria-label="用户管理">
                        <span class="nav-icon" aria-hidden="true">👥</span><span class="nav-label">用户管理</span>
                    </a>
                    <?php endif; ?>
                </div>
            </nav>
            <div class="sidebar-footer">
                <span class="sidebar-user" title="<?= htmlspecialchars($layout_user['username'] ?? '') ?>">
                    <span class="nav-icon">🙋</span>
                    <span class="sidebar-user-name"><?= htmlspecialchars(($layout_user['display_name'] ?? '') !== '' ? $layout_user['display_name'] : ($layout_user['username'] ?? '')) ?></span>
                </span>
                <button class="sidebar-logout" onclick="logout()" title="登出" aria-label="登出">⏻</button>
            </div>
        </aside>

        <!-- Main Content Area -->
        <main class="main-content" id="mainContent">
            <?= $page_content ?? '' ?>
        </main>

        <?php
        /* Right panel. Rendered on EVERY page so the AI assistant is reachable
           everywhere on touch devices (it becomes a bottom sheet below 900px).
           Off home there is no task list — home.js/task-card.js aren't loaded —
           so only the assistant tab is emitted, and .app-layout keeps its
           no-right-panel class so the >=1280px desktop grid is unchanged
           (mobile.css hides the panel outright in that one case). */
        $is_home = ($current_page === 'home');
        ?>
        <?php if ($is_home): ?>
        <div class="panel-resize-handle" id="panelResizeHandle"></div>
        <?php endif; ?>
        <aside class="right-panel" id="rightPanel">
            <div class="right-panel-header">
                <div class="right-panel-tabs">
                    <?php if ($is_home): ?>
                    <button class="rp-tab rp-tab-active" data-tab="tasklist">📋 任务列表</button>
                    <button class="rp-refresh-btn" onclick="loadRightPanel()" title="刷新任务列表和备注">🔄</button>
                    <?php endif; ?>
                    <button class="rp-tab<?= $is_home ? '' : ' rp-tab-active' ?>" data-tab="ai-assistant">🤖 智能助手</button>
                </div>
                <button class="panel-toggle" id="rightPanelToggle">▶</button>
                <button class="m-sheet-close" id="mSheetClose" aria-label="关闭">&times;</button>
            </div>
            <?php if ($is_home): ?>
            <div class="right-panel-body" id="rightPanelBody">
                <div class="task-search task-search-panel" id="rightTaskSearch"></div>
                <div id="rightPanelTaskSections"><!-- Task cards rendered by JS --></div>
            </div>
            <?php endif; ?>
            <div class="right-panel-body<?= $is_home ? ' rp-hidden' : '' ?>" id="rightPanelAi">
                <!-- AI Assistant rendered by JS -->
            </div>
        </aside>
    </div>

    <!-- Mobile chrome (≤899px only; display:none above that, so the desktop is untouched) -->
    <div class="m-scrim" id="mScrim"></div>
    <nav class="mobile-tabbar" id="mobileTabbar">
        <a class="mtab<?= $is_home ? ' active' : '' ?>" href="/"><span>🏠</span>主页</a>
        <button class="mtab" data-sheet="tasklist"<?= $is_home ? '' : ' data-href="/?panel=tasks"' ?>><span>📋</span>任务</button>
        <button class="mtab" data-sheet="ai-assistant"><span>🤖</span>助手</button>
        <a class="mtab<?= $current_page === 'mail' ? ' active' : '' ?>" href="/mail"><span>📧</span>邮箱</a>
        <button class="mtab" id="mNavBtn"><span>☰</span>更多</button>
    </nav>
    <!-- Tier B (900–1279px): edge tab that pulls the right panel out as an overlay -->
    <button class="m-edge-tab" id="mEdgeTab" aria-label="任务与助手">📋</button>

    <!-- Modal overlay -->
    <div class="modal-overlay" id="modalOverlay" style="display:none;">
        <div class="modal-container" id="modalContainer">
            <div class="modal-header">
                <h3 id="modalTitle"></h3>
                <button class="modal-close" id="modalClose">&times;</button>
            </div>
            <div class="modal-body" id="modalBody"></div>
            <div class="modal-footer" id="modalFooter"></div>
        </div>
    </div>

    <!-- Toast notifications -->
    <div class="toast-container" id="toastContainer"></div>

    <!-- Scripts -->
    <script>window.CURRENT_USER = <?= json_encode($layout_user ? [
        'id' => (int)$layout_user['id'],
        'username' => $layout_user['username'],
        'display_name' => $layout_user['display_name'],
        'role' => $layout_user['role'],
    ] : null, JSON_UNESCAPED_UNICODE) ?>;</script>
    <script src="/assets/js/api.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/modal.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/app.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/routine.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/attachments.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/ai-assistant.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/mail-modal.js?v=<?= $asset_ver ?>"></script>
    <?php if (in_array($current_page, ['home', 'tasks'], true)): ?>
    <script src="/assets/js/task-search.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/task-detail.js?v=<?= $asset_ver ?>"></script>
    <?php endif; ?>
    <?php if (in_array($current_page, ['home', 'reports'], true)): ?>
    <script src="/assets/js/plan-status.js?v=<?= $asset_ver ?>"></script>
    <?php endif; ?>
    <?php if ($current_page === 'home'): ?>
    <script src="/assets/js/lunar.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/task-card.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/calendar.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/work-diary.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/home.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'mail'): ?>
    <script src="/assets/js/mail.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'mail-admin'): ?>
    <script src="/assets/js/mail-admin.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'external-access'): ?>
    <script src="/assets/js/external-access.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'ai-admin'): ?>
    <script src="/assets/js/ai-admin.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'people'): ?>
    <script src="/assets/js/people.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'tasks'): ?>
    <script src="/assets/js/tasks.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'results'): ?>
    <script src="/assets/js/results.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'reports'): ?>
    <script src="/assets/js/calendar.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/reports.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'tags'): ?>
    <script src="/assets/js/tags.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'relationships'): ?>
    <script src="/assets/js/graph.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/relationships.js?v=<?= $asset_ver ?>"></script>
    <?php elseif ($current_page === 'users'): ?>
    <script src="/assets/js/users.js?v=<?= $asset_ver ?>"></script>
    <?php endif; ?>
    <!-- Last: owns the panel tabs for every page and the mobile drawers/sheet -->
    <script src="/assets/js/mobile.js?v=<?= $asset_ver ?>"></script>
    <script src="/assets/js/meetings.js?v=<?= $asset_ver ?>"></script>
</body>
</html>
