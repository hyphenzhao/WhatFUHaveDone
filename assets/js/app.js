/**
 * Main application — shared state and initialization
 */
const App = {
    selectedDate: today(), // YYYY-MM-DD
    currentMonth: '',

    init() {
        Modal.init();
        Toast.init();

        // Sidebar toggle
        const sidebarToggle = document.getElementById('sidebarToggle');
        if (sidebarToggle) {
            sidebarToggle.addEventListener('click', () => {
                document.querySelector('.app-layout').classList.toggle('sidebar-collapsed');
                localStorage.setItem('sidebarCollapsed',
                    document.querySelector('.app-layout').classList.contains('sidebar-collapsed'));
            });
            // Restore state
            if (localStorage.getItem('sidebarCollapsed') === 'true') {
                document.querySelector('.app-layout').classList.add('sidebar-collapsed');
            }
        }

        // Right panel toggle (home page)
        const rightPanelToggle = document.getElementById('rightPanelToggle');
        if (rightPanelToggle) {
            rightPanelToggle.addEventListener('click', () => {
                document.querySelector('.app-layout').classList.toggle('right-collapsed');
                localStorage.setItem('rightCollapsed',
                    document.querySelector('.app-layout').classList.contains('right-collapsed'));
            });
            if (localStorage.getItem('rightCollapsed') === 'true') {
                document.querySelector('.app-layout').classList.add('right-collapsed');
            }
        }

        // Panel resize handle
        const handle = document.getElementById('panelResizeHandle');
        if (handle) {
            let savedWidth = localStorage.getItem('rightPanelWidth');
            if (savedWidth) {
                document.documentElement.style.setProperty('--right-panel-width', savedWidth + 'px');
            }
            let dragging = false, startX, startWidth;
            handle.addEventListener('mousedown', (e) => {
                dragging = true; startX = e.clientX;
                startWidth = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--right-panel-width'));
                document.body.style.cursor = 'col-resize'; document.body.style.userSelect = 'none';
            });
            document.addEventListener('mousemove', (e) => {
                if (!dragging) return;
                const diff = startX - e.clientX;
                const newWidth = Math.max(280, Math.min(800, startWidth + diff));
                document.documentElement.style.setProperty('--right-panel-width', newWidth + 'px');
            });
            document.addEventListener('mouseup', () => {
                if (dragging) {
                    dragging = false;
                    document.body.style.cursor = ''; document.body.style.userSelect = '';
                    const w = getComputedStyle(document.documentElement).getPropertyValue('--right-panel-width');
                    localStorage.setItem('rightPanelWidth', parseInt(w));
                }
            });
        }

        this.loadSidebarReview();
    },

    async loadSidebarReview() {
        const root = document.getElementById('sidebarReview');
        if (!root || typeof API === 'undefined') return;
        try {
            const response = await API.stats.review('week');
            const summary = response.data?.summary || {};
            document.getElementById('sidebarReviewWork').textContent = summary.work_count ?? '—';
            document.getElementById('sidebarReviewMood').textContent = summary.mood_average === null || summary.mood_average === undefined
                ? '—' : summary.mood_average;
            document.getElementById('sidebarReviewStreak').textContent = summary.streak === undefined ? '—' : `${summary.streak}天`;
            const change = summary.comparison?.work_change;
            const range = document.getElementById('sidebarReviewRange');
            if (change === null) range.textContent = '本周新增';
            else if (typeof change === 'number' && change !== 0) range.textContent = `${change > 0 ? '↑' : '↓'}${Math.abs(change)}%`;
            else range.textContent = '自然周';
        } catch (error) {
            root.classList.add('sidebar-review-unavailable');
        }
    },

    setDate(dateStr) {
        this.selectedDate = dateStr;
        document.dispatchEvent(new CustomEvent('app:datechange', { detail: { date: dateStr } }));
    },
};

function today() {
    return WorklogTime.dateKey();
}

function formatDate(dateStr) {
    if (!dateStr) return '';
    const [y, m, d] = dateStr.split('-');
    return `${y}年${parseInt(m)}月${parseInt(d)}日`;
}

function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

// Star display helper
function renderStars(count) {
    let html = '';
    for (let i = 0; i < 5; i++) {
        html += `<span class="${i < count ? 'star filled' : 'star'}">★</span>`;
    }
    return html;
}

// Debounce helper
function debounce(fn, delay = 300) {
    let timer;
    return function (...args) {
        clearTimeout(timer);
        timer = setTimeout(() => fn.apply(this, args), delay);
    };
}

// Table sorting helper
function makeSortable(tableId, renderFn) {
    const table = document.getElementById(tableId);
    if (!table) return;
    let sortCol = null, sortAsc = true;

    table.querySelectorAll('th[data-sort]').forEach(th => {
        th.style.cursor = 'pointer';
        th.style.userSelect = 'none';
        th.addEventListener('click', () => {
            const col = th.dataset.sort;
            if (sortCol === col) {
                sortAsc = !sortAsc;
            } else {
                sortCol = col;
                sortAsc = true;
            }
            // Update arrows
            table.querySelectorAll('th[data-sort]').forEach(h => {
                const arrow = h.querySelector('.sort-arrow');
                if (arrow) arrow.remove();
            });
            th.insertAdjacentHTML('beforeend', `<span class="sort-arrow"> ${sortAsc ? '▲' : '▼'}</span>`);
            renderFn(sortCol, sortAsc);
        });
    });
}

function sortData(data, col, asc) {
    return [...data].sort((a, b) => {
        let va = a[col], vb = b[col];
        if (va == null) va = '';
        if (vb == null) vb = '';
        if (typeof va === 'string') va = va.toLowerCase();
        if (typeof vb === 'string') vb = vb.toLowerCase();
        if (va < vb) return asc ? -1 : 1;
        if (va > vb) return asc ? 1 : -1;
        return 0;
    });
}

// Initialize on DOM ready
document.addEventListener('DOMContentLoaded', () => App.init());
