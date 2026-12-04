/**
 * Who's Viewing plugin for GLPI (10, 11, 12)
 *
 * Sends a presence heartbeat while a Ticket / Problem / Change is open and
 * shows the other people viewing it at the top of the page.
 * All dynamic text is inserted with textContent (no HTML injection).
 *
 * @license GPLv3+
 */
(function () {
    'use strict';

    // ---- plugin base URL from this script's own URL (plugins/ or marketplace/, GLPI 10/11+)
    var script = document.currentScript;
    var base = null;
    if (script && script.src) {
        base = script.src.replace(/\/(public\/)?js\/whoisviewing(\.min)?\.js(\?.*)?$/, '');
    }
    if (!base || base === script.src) {
        var root = (window.CFG_GLPI && window.CFG_GLPI.root_doc) ? window.CFG_GLPI.root_doc : '';
        base = root + '/plugins/whoisviewing';
    }
    var ENDPOINT = base + '/ajax/presence.php';

    // ---- only on existing Ticket / Problem / Change forms
    var match = window.location.pathname.match(/\/front\/(ticket|problem|change)\.form\.php$/i);
    if (!match) { return; }
    var itemsId = parseInt(new URLSearchParams(window.location.search).get('id'), 10);
    if (!itemsId || itemsId <= 0) { return; }
    var itemtype = { ticket: 'Ticket', problem: 'Problem', change: 'Change' }[match[1].toLowerCase()];

    var IDLE_AFTER = 5 * 60 * 1000;  // no mouse/keyboard for 5 min => idle
    var MAX_AVATARS = 5;

    var intervals = { active: 10000, hidden: 30000 };
    var lastActivity = Date.now();
    var timer = null;
    var stopped = false;
    var box = null;

    // ---------------------------------------------------------------
    // GLPI 10/11: token sent in the X-Glpi-Csrf-Token header.
    // GLPI 12+: no token at all; the browser's Sec-Fetch-Site/Origin headers
    // are validated by GLPI, so nothing must be added (returns '').
    function csrfToken() {
        if (typeof window.getAjaxCsrfToken === 'function') {
            try { return window.getAjaxCsrfToken(); } catch (e) { /* ignore */ }
        }
        var meta = document.querySelector('meta[property="glpi:csrf_token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    }

    function post(params, keepalive) {
        var body = new URLSearchParams(params);
        body.set('itemtype', itemtype);
        body.set('items_id', String(itemsId));
        var headers = {
            'X-Requested-With': 'XMLHttpRequest',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'Accept': 'application/json'
        };
        var token = csrfToken();
        if (token) { headers['X-Glpi-Csrf-Token'] = token; }
        return fetch(ENDPOINT, {
            method: 'POST',
            credentials: 'same-origin', // same-origin => browser sends Sec-Fetch-Site / Origin (GLPI 12)
            keepalive: !!keepalive,
            headers: headers,
            body: body.toString()
        }).then(function (r) {
            if (!r.ok) { throw new Error('HTTP ' + r.status); }
            return r.json();
        });
    }

    function currentState() {
        if (document.hidden) { return 'idle'; }
        return (Date.now() - lastActivity > IDLE_AFTER) ? 'idle' : 'active';
    }

    // ---------------------------------------------------------------
    // Rendering
    // ---------------------------------------------------------------
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined) { n.textContent = text; }
        return n;
    }

    function duration(sec) {
        sec = Math.max(0, parseInt(sec, 10) || 0);
        if (sec < 60) { return 'less than a minute'; }
        var m = Math.floor(sec / 60);
        if (m < 60) { return m + ' min'; }
        var h = Math.floor(m / 60);
        return h + ' h ' + (m % 60) + ' min';
    }

    function describe(v) {
        return v.name + ' — ' + (v.idle ? 'idle, ' : '') + 'viewing for ' + duration(v.since);
    }

    function summary(viewers) {
        if (viewers.length === 1) { return viewers[0].name + ' is also viewing this'; }
        if (viewers.length === 2) { return viewers[0].name + ' and ' + viewers[1].name + ' are also viewing this'; }
        return viewers[0].name + ' and ' + (viewers.length - 1) + ' others are also viewing this';
    }

    var EYE_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" ' +
        'stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
        '<path d="M10 12a2 2 0 1 0 4 0a2 2 0 0 0 -4 0"/><path d="M21 12c-2.4 4 -5.4 6 -9 6c-3.6 0 -6.6 -2 -9 -6c2.4 -4 5.4 -6 9 -6c3.6 0 6.6 2 9 6"/></svg>';

    function findAnchor() {
        var header = document.querySelector('.navigationheader');
        if (header) { return { node: header, where: 'beforeend' }; }
        var timeline = document.querySelector('.itil-timeline');
        if (timeline) { return { node: timeline, where: 'beforebegin' }; }
        return null;
    }

    function ensureBox() {
        if (box && document.body.contains(box)) { return box; }
        box = el('details', 'whoisviewing');
        box.setAttribute('aria-live', 'polite');
        var anchor = findAnchor();
        if (anchor) {
            anchor.node.insertAdjacentElement(anchor.where, box);
        } else {
            box.classList.add('whoisviewing-floating');
            document.body.appendChild(box);
        }
        return box;
    }

    function render(viewers) {
        var b = ensureBox();
        if (!viewers || viewers.length === 0) {
            b.classList.remove('is-visible');
            b.open = false;
            return;
        }
        var wasOpen = b.open;
        b.textContent = '';

        var sum = el('summary', 'wv-summary');
        sum.setAttribute('aria-label', summary(viewers));
        var icon = el('span', 'wv-icon');
        icon.innerHTML = EYE_SVG; // static markup, no user data
        sum.appendChild(icon);

        var stack = el('span', 'wv-avatars');
        viewers.slice(0, MAX_AVATARS).forEach(function (v) {
            var a = el('span', 'wv-avatar wv-c' + (parseInt(v.color, 10) % 8) + (v.idle ? ' wv-idle' : ''), v.initials);
            a.title = describe(v);
            stack.appendChild(a);
        });
        if (viewers.length > MAX_AVATARS) {
            stack.appendChild(el('span', 'wv-avatar wv-more', '+' + (viewers.length - MAX_AVATARS)));
        }
        sum.appendChild(stack);
        sum.appendChild(el('span', 'wv-text', summary(viewers)));
        b.appendChild(sum);

        var list = el('ul', 'wv-list');
        viewers.forEach(function (v) {
            var li = el('li', v.idle ? 'wv-idle' : '');
            li.appendChild(el('span', 'wv-avatar wv-c' + (parseInt(v.color, 10) % 8) + (v.idle ? ' wv-idle' : ''), v.initials));
            var info = el('span', 'wv-info');
            info.appendChild(el('span', 'wv-name', v.name));
            info.appendChild(el('span', 'wv-meta', (v.idle ? 'Idle · ' : 'Active · ') + 'viewing for ' + duration(v.since)));
            li.appendChild(info);
            list.appendChild(li);
        });
        b.appendChild(list);
        b.open = wasOpen;
        b.classList.add('is-visible');
    }

    // ---------------------------------------------------------------
    // Heartbeat loop
    // ---------------------------------------------------------------
    function beat() {
        if (stopped) { return; }
        clearTimeout(timer);
        post({ action: 'heartbeat', state: currentState() })
            .then(function (data) {
                if (!data.can_see && !data.can_be_shown) { stopped = true; return; }
                if (data.interval_active) { intervals.active = Math.max(3000, parseInt(data.interval_active, 10)); }
                if (data.interval_hidden) { intervals.hidden = Math.max(10000, parseInt(data.interval_hidden, 10)); }
                render(data.can_see ? data.viewers : []);
                schedule();
            })
            .catch(function () {
                intervals.active = Math.min(intervals.active * 2, 60000);
                schedule();
            });
    }

    function schedule() {
        if (stopped) { return; }
        clearTimeout(timer);
        timer = setTimeout(beat, document.hidden ? intervals.hidden : intervals.active);
    }

    var wasIdle = false;
    function activity() {
        lastActivity = Date.now();
        if (wasIdle) { wasIdle = false; beat(); }
    }
    ['mousemove', 'keydown', 'scroll', 'click', 'touchstart'].forEach(function (evt) {
        document.addEventListener(evt, activity, { passive: true, capture: true });
    });
    setInterval(function () { if (currentState() === 'idle') { wasIdle = true; } }, 30000);

    document.addEventListener('visibilitychange', function () { beat(); });
    window.addEventListener('pagehide', function () {
        stopped = true;
        clearTimeout(timer);
        post({ action: 'leave' }, true).catch(function () {});
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', beat);
    } else {
        beat();
    }
})();
