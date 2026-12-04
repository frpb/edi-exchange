/**
 * Live-Aktualisierung: Bereiche mit data-live="…" werden im Hintergrund neu geladen.
 *
 * - lädt die aktuelle Seite (inkl. Filter in der URL) per fetch und ersetzt nur die markierten Bereiche
 * - pausiert, wenn der Tab nicht sichtbar ist oder der Benutzer gerade in einem Feld tippt / Text markiert
 * - wird langsamer, wenn der Server Fehler liefert (Backoff bis 2 Minuten)
 * - neue Protokollzeilen werden kurz hervorgehoben
 * - Ein-/Ausschalter unten rechts, Einstellung wird im Browser gespeichert
 */
(function () {
    'use strict';

    var regions = document.querySelectorAll('[data-live]');
    if (!regions.length) { return; }

    var BASE_INTERVAL = 10000;     // 10 Sekunden
    var MAX_INTERVAL = 120000;     // bei Fehlern höchstens alle 2 Minuten
    var STORAGE_KEY = 'edi-live-enabled';

    var interval = BASE_INTERVAL;
    var timer = null;
    var busy = false;
    var lastUpdate = Date.now();
    var enabled = localStorage.getItem(STORAGE_KEY) !== '0';

    // --- Anzeige unten rechts -------------------------------------------------------------
    var badge = document.createElement('button');
    badge.type = 'button';
    badge.className = 'live-badge';
    badge.addEventListener('click', function () {
        enabled = !enabled;
        localStorage.setItem(STORAGE_KEY, enabled ? '1' : '0');
        if (enabled) { refresh(); } else { stop(); }
        render();
    });
    document.body.appendChild(badge);

    function render(state) {
        if (!enabled) {
            badge.innerHTML = '<span class="live-dot off"></span> Live aus';
            badge.title = 'Automatische Aktualisierung einschalten';
            return;
        }
        var secs = Math.round((Date.now() - lastUpdate) / 1000);
        var text = state === 'error' ? 'Verbindung gestört' : (secs < 5 ? 'gerade aktualisiert' : 'vor ' + secs + ' s');
        badge.innerHTML = '<span class="live-dot' + (state === 'error' ? ' error' : '') + '"></span> Live · ' + text;
        badge.title = 'Automatische Aktualisierung ausschalten';
    }

    // --- Laden und Ersetzen ------------------------------------------------------------------
    function userIsBusy() {
        var el = document.activeElement;
        if (el && el.closest('[data-live]') && /^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName)) { return true; }
        var sel = window.getSelection && window.getSelection();
        return !!(sel && !sel.isCollapsed && sel.anchorNode && sel.anchorNode.parentElement && sel.anchorNode.parentElement.closest('[data-live]'));
    }

    function knownLogIds(root) {
        var ids = {};
        root.querySelectorAll('tr[data-log-id]').forEach(function (tr) { ids[tr.dataset.logId] = true; });
        return ids;
    }

    function refresh() {
        stop();
        if (!enabled) { return; }
        if (document.hidden || busy || userIsBusy()) { schedule(); return; }

        busy = true;
        fetch(window.location.href, {
            headers: { 'X-Live-Refresh': '1', 'Accept': 'text/html' },
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'manual'
        }).then(function (res) {
            // Abgemeldet (Session abgelaufen) -> zur Login-Seite
            if (res.type === 'opaqueredirect' || res.status === 401 || res.status === 403) {
                window.location.reload();
                throw new Error('logged out');
            }
            if (!res.ok) { throw new Error('HTTP ' + res.status); }
            return res.text();
        }).then(function (html) {
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var changed = false;
            document.querySelectorAll('[data-live]').forEach(function (el) {
                var fresh = doc.querySelector('[data-live="' + el.dataset.live + '"]');
                if (!fresh || fresh.innerHTML === el.innerHTML) { return; }
                var before = knownLogIds(el);
                el.innerHTML = fresh.innerHTML;
                changed = true;
                el.querySelectorAll('tr[data-log-id]').forEach(function (tr) {
                    if (Object.keys(before).length && !before[tr.dataset.logId]) { tr.classList.add('live-new'); }
                });
            });
            if (changed) { document.dispatchEvent(new CustomEvent('live:updated')); }
            lastUpdate = Date.now();
            interval = BASE_INTERVAL;
            render();
        }).catch(function (err) {
            if (err.message !== 'logged out') {
                interval = Math.min(interval * 2, MAX_INTERVAL);
                render('error');
            }
        }).finally(function () {
            busy = false;
            schedule();
        });
    }

    function schedule() { stop(); if (enabled) { timer = setTimeout(refresh, interval); } }
    function stop() { if (timer) { clearTimeout(timer); timer = null; } }

    // Beim Zurückkehren in den Tab sofort aktualisieren
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && enabled && Date.now() - lastUpdate > BASE_INTERVAL) { refresh(); }
    });

    setInterval(function () { if (enabled && !badge.matches(':hover')) { render(); } }, 1000);
    render();
    schedule();
})();
