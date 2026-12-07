<?php
$page_title = '时区设置';
$current_page = 'settings';
$quickZones = [
    'America/Los_Angeles' => '美国太平洋时间（洛杉矶 / 西雅图）',
    'America/Denver' => '美国山地时间（丹佛）',
    'America/Phoenix' => '亚利桑那州（凤凰城，不使用夏令时）',
    'America/Chicago' => '美国中部时间（芝加哥 / 达拉斯）',
    'America/New_York' => '美国东部时间（纽约 / 波士顿）',
    'America/Anchorage' => '阿拉斯加时间（安克雷奇）',
    'Pacific/Honolulu' => '夏威夷时间（檀香山）',
    'Asia/Shanghai' => '中国时间（北京 / 上海）',
    'UTC' => '协调世界时（UTC）',
];
$preference = $worklogTimezone['preference'];
$otherZones = array_diff(DateTimeZone::listIdentifiers(), array_keys($quickZones));
if ($preference !== 'auto' && !isset($quickZones[$preference]) && !in_array($preference, $otherZones, true)) {
    $otherZones[] = $preference;
}
ob_start();
?>
<div class="page-header"><h2>🕒 时区设置</h2></div>
<form id="timezoneForm" class="timezone-panel">
    <p>时区决定首页和沉浸模式的时钟，也决定日历、心情记录和周报、月报里的「今天」。切换不会移动或改写已有记录。</p>
    <div class="form-group">
        <label for="timezoneSelect">时区</label>
        <select class="form-select" id="timezoneSelect" aria-describedby="timezoneHint">
            <option value="auto"<?= $preference === 'auto' ? ' selected' : '' ?>>跟随此设备（推荐）</option>
            <optgroup label="常用时区">
                <?php foreach ($quickZones as $zone => $label): ?>
                    <option value="<?= htmlspecialchars($zone) ?>"<?= $preference === $zone ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                <?php endforeach; ?>
            </optgroup>
            <optgroup label="其他地区">
                <?php foreach ($otherZones as $zone): ?>
                    <option value="<?= htmlspecialchars($zone) ?>"<?= $preference === $zone ? ' selected' : '' ?>><?= htmlspecialchars($zone) ?></option>
                <?php endforeach; ?>
            </optgroup>
        </select>
        <small id="timezoneHint">设置保存在此浏览器；适用地区会自动切换夏令时。</small>
    </div>
    <p>当地时间预览：<strong id="timezonePreview" aria-live="polite">—</strong></p>
    <div class="timezone-actions">
        <button type="submit" class="btn btn-primary">保存时区</button>
        <a href="/" class="btn btn-ghost">返回主页</a>
        <span id="timezoneStatus" role="status"><?= ($_GET['saved'] ?? null) === '1' ? '时区已保存' : '' ?></span>
    </div>
    <p>天气城市单独设置：点击首页天气卡片上的城市名即可更换。</p>
</form>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const select = document.getElementById('timezoneSelect');
    const preview = document.getElementById('timezonePreview');
    const status = document.getElementById('timezoneStatus');
    const saveButton = document.querySelector('#timezoneForm button[type="submit"]');
    const original = select.value;
    const updatePreview = () => {
        const zone = WorklogTime.resolve(select.value);
        const now = new Date();
        try {
            preview.textContent = `${WorklogTime.dateKey(now, zone)} ${WorklogTime.clock(now, true, zone)} · ${zone}`;
            saveButton.disabled = false;
        } catch (error) {
            preview.textContent = '此浏览器不支持该时区';
            saveButton.disabled = true;
        }
    };
    updatePreview();
    select.addEventListener('change', () => { updatePreview(); status.textContent = ''; });
    document.getElementById('timezoneForm').addEventListener('submit', event => {
        event.preventDefault();
        if (!WorklogTime.save(select.value)) {
            status.textContent = '无法保存，请允许此站点使用 Cookie。';
        } else if (select.value !== original) {
            window.location.replace('/settings?saved=1');
        } else {
            status.textContent = '时区已保存';
        }
    });
});
</script>
<?php
$page_content = ob_get_clean();
require __DIR__ . '/../components/layout.php';
