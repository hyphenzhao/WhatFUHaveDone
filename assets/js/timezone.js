/** One source for the clock, calendar date, and server-side date defaults. */
const WorklogTime = (() => {
    const settings = document.documentElement.dataset;
    const preference = settings.timezonePreference;
    const deviceZone = new Intl.DateTimeFormat().resolvedOptions().timeZone || settings.timezone;
    const resolve = value => value === 'auto' ? deviceZone : value;
    const zone = resolve(preference);
    const cookieName = 'worklog_timezone';

    function save(value) {
        const cookieValue = encodeURIComponent(value === 'auto' ? `auto:${deviceZone}` : value);
        const secure = location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = `${cookieName}=${cookieValue}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`;
        return document.cookie.split(/;\s*/).includes(`${cookieName}=${cookieValue}`);
    }

    // Sync the detected zone before any dashboard requests, without polling.
    if (preference === 'auto') save('auto');

    function dateKey(date = new Date(), timeZone = zone) {
        const parts = new Intl.DateTimeFormat('en-US', {
            timeZone, year: 'numeric', month: '2-digit', day: '2-digit',
        }).formatToParts(date);
        const fields = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
        return `${fields.year}-${fields.month}-${fields.day}`;
    }

    function clock(date = new Date(), use24 = false, timeZone = zone) {
        return date.toLocaleTimeString('en-US', {
            timeZone, hourCycle: use24 ? 'h23' : 'h12', hour: '2-digit', minute: '2-digit',
        });
    }

    // Arithmetic on an already-selected calendar date is independent of zone.
    function shiftDate(key, days) {
        const date = new Date(`${key}T00:00:00Z`);
        date.setUTCDate(date.getUTCDate() + days);
        return date.toISOString().slice(0, 10);
    }

    return { zone, resolve, save, dateKey, clock, shiftDate };
})();
