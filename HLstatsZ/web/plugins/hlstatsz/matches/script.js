(function () {
    'use strict';

    const text = (key, vars) => (typeof t === 'function' ? t('matches.js.' + key, vars || {}) : key);
    const ajax = { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' };

    /* Times: <time class="match-time" data-ts="…"> holds the time of the web server until this runs */
    function relative(ts) {
        const s = ts - Date.now() / 1000, a = Math.abs(s);
        let n, unit;
        if (a < 60) return text('now');
        if (a < 5400) { n = Math.round(a / 60); unit = 'min'; }
        else if (a < 129600) { n = Math.round(a / 360) / 10; unit = 'h'; }
        else { n = Math.round(a / 86400); unit = 'd'; }
        return text(s >= 0 ? 'in' : 'ago', { '{t}': n + ' ' + text(unit) });
    }
    function times(root) {
        root.querySelectorAll('time.match-time').forEach(el => {
            const ts = Number(el.dataset.ts), d = new Date(ts * 1000);
            if (!ts || isNaN(d)) return;
            const sameYear = d.getFullYear() === new Date().getFullYear();
            const shown = d.toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', year: sameYear ? undefined : 'numeric', hour: '2-digit', minute: '2-digit' });
            el.title = d.toUTCString();
            el.textContent = shown + (el.dataset.relative ? ' (' + relative(ts) + ')' : '');
        });
    }

    /* A date and time field: the visitor's own time, sent as a timestamp in the hidden field it names */
    function local(d) {
        const p = n => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
    }
    function fields(root) {
        root.querySelectorAll('input[type="datetime-local"][data-ts]').forEach(input => {
            const ts = Number(input.dataset.valueTs || 0);
            if (ts > 0 && !input.value) input.value = local(new Date(ts * 1000));
            if (input.dataset.minLead) input.min = local(new Date(Date.now() + Number(input.dataset.minLead) * 60000));
            picker(input);
        });
    }
    /* The browser's own calendar takes the colours of the system, not of the site, and any minute: the field is
       shown as two lists of the site instead, a day and a time every 15 minutes, in the visitor's own time. The field
       stays, hidden, with the value the lists give it (what the rest of the script and the form read). */
    function picker(input) {
        if (input.dataset.picker) return;
        input.dataset.picker = '1';
        const p = n => String(n).padStart(2, '0');
        const day = document.createElement('select'), clock = document.createElement('select');
        day.className = 'match-pick-day';
        clock.className = 'match-pick-time';
        day.setAttribute('aria-label', text('day'));
        clock.setAttribute('aria-label', text('time'));
        const add = (select, value, label) => {
            const o = document.createElement('option');
            o.value = value;
            o.textContent = label;
            select.appendChild(o);
            return o;
        };
        add(day, '', text('pickday'));
        add(clock, '', '--:--');

        const now = new Date(), thisYear = now.getFullYear();
        const days = Math.max(1, Number(input.dataset.days) || 60);
        for (let i = 0; i <= days; i++) {
            const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + i, 12);
            add(day, d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()),
                d.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short', year: d.getFullYear() === thisYear ? undefined : 'numeric' }));
        }
        for (let m = 0; m < 1440; m += 15) {
            const d = new Date(2000, 0, 1, Math.floor(m / 60), m % 60);
            add(clock, p(d.getHours()) + ':' + p(d.getMinutes()), d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }));
        }

        // A value it has already (a draft, a match that has its time): its day and its minute, kept as they are
        const [dayValue, timeValue] = (input.value || '').split('T');
        if (dayValue) {
            if (!Array.from(day.options).some(o => o.value === dayValue)) {
                const d = new Date(dayValue + 'T12:00');
                const o = add(day, dayValue, isNaN(d) ? dayValue : d.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }));
                if (!isNaN(d) && d < now) day.insertBefore(o, day.options[1]);
            }
            day.value = dayValue;
        }
        if (timeValue) {
            const hm = timeValue.slice(0, 5);
            if (!Array.from(clock.options).some(o => o.value === hm)) {
                const [h, m] = hm.split(':').map(Number);
                const o = add(clock, hm, new Date(2000, 0, 1, h, m).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }));
                const after = Array.from(clock.options).find(x => x.value > hm && x !== o);
                if (after) clock.insertBefore(o, after);
            }
            clock.value = hm;
        }

        const set = () => {
            input.value = day.value && clock.value ? day.value + 'T' + clock.value : '';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        };
        day.addEventListener('change', e => { e.stopPropagation(); set(); });
        clock.addEventListener('change', e => { e.stopPropagation(); set(); });

        const box = document.createElement('span');
        box.className = 'match-pick';
        box.append(day, clock);
        input.after(box);
        input.hidden = true;
        // Asked for by the lists themselves (the web server says what is missing)
        if (input.required) {
            input.required = false;
            day.required = clock.required = true;
        }
    }
    /* The hours of the servers (Admin > Plugins > Matches): data-open holds, for the servers that have hours, the times they
       can be reserved from now on, as [from, until]. A server that is not in it can be reserved at any time */
    function openings(form) {
        try { return JSON.parse(form.dataset.open || '{}') || {}; } catch (e) { return {}; }
    }
    function covers(list, start, end) {
        return !list || list.some(w => w[0] <= start && w[1] >= end);
    }
    // The first time from `after` on when the server is open for `secs`: [from, until of that opening], or null
    function nextOpen(list, after, secs) {
        for (const w of list || []) {
            const from = Math.max(w[0], after);
            if (w[1] - from >= secs) return [from, w[1]];
        }
        return null;
    }
    const hm = ts => new Date(ts * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const day = ts => new Date(ts * 1000).toLocaleDateString([], { weekday: 'short' });
    function closedText(name, list, start, secs) {
        const next = nextOpen(list, Math.max(Date.now() / 1000 + 300, start - 12 * 3600), secs);
        const when = ts => new Date(ts * 1000).toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
        return text('closed', { '{server}': name }) + ' '
            + (next ? text('next', { '{from}': when(next[0]), '{until}': hm(next[1]) }) : text('nonext'));
    }
    // The hours of a server in the visitor's own time: the openings of the coming week
    function hoursLines(root) {
        root.querySelectorAll('form[data-open]').forEach(form => {
            const open = openings(form), now = Date.now() / 1000;
            form.querySelectorAll('.match-hours[data-server]').forEach(el => {
                const list = (open[el.dataset.server] || []).filter(w => w[1] > now && w[0] < now + 7 * 86400);
                if (!list.length) return;
                const shown = list.map(w =>
                    day(w[0]) + ' ' + hm(w[0]) + '–' + (w[1] - w[0] > 86400 ? day(w[1]) + ' ' : '') + hm(w[1]));
                // A week from now: the same day of the week comes again, said once
                el.textContent = text('hours', { '{hours}': Array.from(new Set(shown)).join(', ') });
            });
        });
    }

    /* Moving a match: said at once when the server is taken at that time, and until when */
    function slotCheck(form) {
        const msg = form.querySelector('.match-reserve-msg');
        const input = form.querySelector('input[type="datetime-local"]'), server = form.elements.server;
        if (!msg || !input || !server) return;
        let taken = [];
        try { taken = JSON.parse(form.dataset.taken || '[]'); } catch (e) {}
        const d = input.value ? new Date(input.value) : null;
        const start = d && !isNaN(d) ? d.getTime() / 1000 : 0, end = start + Number(form.dataset.minutes || 0) * 60;
        const hit = start ? taken.find(s => String(s[0]) === server.value && s[1] < end && s[2] > start) : null;
        const list = openings(form)[server.value];
        const closed = start > 0 && !covers(list, start, end);
        const clock = ts => new Date(ts * 1000).toLocaleString([], { weekday: 'short', hour: '2-digit', minute: '2-digit' });
        const name = server.options[server.selectedIndex].text;
        msg.textContent = closed ? closedText(name, list, start, end - start) + (form.dataset.anyHours ? ' ' + text('bypass') : '')
            : hit ? text('taken', { '{server}': name, '{from}': clock(hit[1]), '{until}': clock(hit[2]) })
            : (start ? text('free', { '{until}': clock(end) }) : '');
        // Taken is said, not refused: who manages the tournament decides (the daemon plays them one after the
        // other). Outside the hours of the server, the web server refuses it.
        msg.classList.toggle('is-warn', !!hit || closed);
    }
    ['input', 'change'].forEach(type => document.addEventListener(type, e => {
        const form = e.target.closest && e.target.closest('.match-reserve-form');
        if (form) slotCheck(form);
    }));

    /* A question asked before a form is sent (data-confirm): a dialog whose button is the one of the form, in red
       when that one is. The question is its title and what follows it its text; said yes, the form is sent again */
    function ask(form, submitter) {
        const button = submitter || form.querySelector('button[type="submit"]');
        const label = button ? button.textContent.trim() : 'OK', danger = !!button && button.classList.contains('is-danger');
        const message = form.dataset.confirm, mark = message.indexOf('?');
        const split = mark > 0 && mark < message.length - 1;
        const box = document.createElement('dialog');
        box.className = 'match-ask' + (danger ? ' is-danger' : '');
        box.innerHTML = '<div class="match-ask-title" id="match-ask-title">'
            + (danger ? '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17h.01"/></svg>' : '')
            + '<span></span></div><p class="match-ask-text"></p><div class="match-ask-actions">'
            + '<button type="button" class="hlstats-btn" data-ask="no"></button>'
            + '<button type="button" class="hlstats-btn ' + (danger ? 'is-danger is-solid' : 'is-primary') + '" data-ask="yes"></button></div>';
        box.setAttribute('aria-labelledby', 'match-ask-title');
        box.querySelector('.match-ask-title span').textContent = split ? message.slice(0, mark + 1) : label;
        box.querySelector('.match-ask-text').textContent = split ? message.slice(mark + 1).trim() : message;
        const no = box.querySelector('[data-ask="no"]'), yes = box.querySelector('[data-ask="yes"]');
        no.textContent = text('close');
        yes.textContent = label;
        document.body.appendChild(box);
        box.addEventListener('click', e => { if (e.target === box || e.target === no) box.close(); });
        yes.addEventListener('click', () => {
            box.close();
            form.dataset.confirmed = '1';
            if (form.requestSubmit) form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
            else form.submit();
        });
        box.addEventListener('close', () => { box.remove(); if (button) button.focus(); });
        box.showModal();
        // What cannot be undone is not one key away
        (danger ? no : yes).focus();
    }

    document.addEventListener('submit', e => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.closest('.match, .match-dialog')) return;
        if (form.dataset.confirm && !form.dataset.confirmed) {
            if (typeof HTMLDialogElement === 'function') {
                e.preventDefault();
                ask(form, e.submitter);
                return;
            }
            if (!window.confirm(form.dataset.confirm)) {
                e.preventDefault();
                return;
            }
        }
        delete form.dataset.confirmed;
        form.querySelectorAll('input[type="datetime-local"][data-ts]').forEach(input => {
            const hidden = form.querySelector('input[name="' + input.dataset.ts + '"]');
            const d = input.value ? new Date(input.value) : null;
            if (hidden) hidden.value = d && !isNaN(d) ? Math.floor(d.getTime() / 1000) : 0;
        });
    });

    /* A match that is being played, or about to be, is read again every 15 seconds: in the dialog, or on its page */
    let liveTimer = null;
    function live(box) {
        clearTimeout(liveTimer);
        const details = box.querySelector('.match-details[data-match-live]');
        if (!details) return;
        liveTimer = setTimeout(() => {
            if (!details.isConnected || (box.closest('dialog') && !box.closest('dialog').open)) return;
            // Not under somebody's hands: a form being filled in, a menu that is open
            if (document.hidden || box.querySelector('form:focus-within')) return live(box);
            fetch(details.dataset.matchLive, ajax)
                .then(r => r.ok ? r.text() : Promise.reject())
                .then(html => {
                    if (!details.isConnected || html.trim() === '') return;
                    const crumb = details.querySelector(':scope > .match-crumb');
                    const fresh = document.createElement('div');
                    fresh.innerHTML = html;
                    const next = fresh.querySelector('.match-details');
                    if (!next) return;
                    if (crumb) next.prepend(crumb);
                    details.replaceWith(next);
                    times(next);
                    fields(next);
                    live(box);
                })
                .catch(() => live(box));
        }, 15000);
    }

    /* A match, opened from a bracket or a list: its details in a dialog (the link itself opens its page) */
    let dialog = null;
    function open(url) {
        if (!dialog) {
            dialog = document.createElement('dialog');
            // Paused (Admin > Plugins > Matches): read only, as the page it opens from
            dialog.className = 'match-dialog match' + (document.querySelector('.match.is-paused') ? ' is-paused' : '');
            dialog.innerHTML = '<button type="button" class="match-dialog-close" aria-label="' + text('close') + '">&times;</button><div class="match-dialog-body"></div>';
            document.body.appendChild(dialog);
            dialog.querySelector('.match-dialog-close').addEventListener('click', () => dialog.close());
            dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });
        }
        const body = dialog.querySelector('.match-dialog-body');
        body.innerHTML = '<p class="match-empty">' + text('loading') + '</p>';
        if (!dialog.open) dialog.showModal();
        fetch(url, ajax)
            .then(r => r.ok ? r.text() : Promise.reject())
            .then(html => {
                body.innerHTML = html;
                times(body);
                fields(body);
                body.querySelectorAll('.match-reserve-form').forEach(slotCheck);
                hoursLines(body);
                live(body);
            })
            .catch(() => { window.location.href = url; });
    }
    document.addEventListener('click', e => {
        const link = e.target.closest('a[data-match]');
        if (!link || e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || typeof HTMLDialogElement !== 'function') return;
        e.preventDefault();
        open(link.href);
    });
    // The ranking of a tournament: its tabs and its columns are read in place
    document.addEventListener('click', e => {
        const link = e.target.closest('a[data-match-rank]');
        const box = link && link.closest('#match-ranking');
        if (!box || e.button || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        const url = new URL(link.href, window.location.href);
        url.searchParams.set('part', 'ranking');
        url.hash = '';
        fetch(url, ajax)
            .then(r => r.ok ? r.text() : Promise.reject())
            .then(html => {
                if (html.trim() === '') return;
                box.innerHTML = html;
                const shown = new URL(link.href, window.location.href);
                if (window.history && history.replaceState) history.replaceState(null, '', shown.pathname + shown.search + '#match-ranking');
            })
            .catch(() => { window.location.href = link.href; });
    });
    // A choice that is saved as soon as it is made (the server of a match of the bracket)
    document.addEventListener('change', e => {
        if (e.target.matches && e.target.matches('select[data-autosubmit]') && e.target.form) e.target.form.submit();
    });
    // One menu of a team open at a time, closed by a click elsewhere
    document.addEventListener('click', e => {
        document.querySelectorAll('details.match-manage[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; });
    });

    /* The bracket of a running tournament is read again now and then; so is a page that lists live matches */
    document.querySelectorAll('[data-match-refresh]').forEach(box => {
        if (box.dataset.off) return;
        setInterval(() => {
            if (document.hidden) return;
            fetch(box.dataset.matchRefresh, ajax)
                .then(r => r.ok ? r.text() : Promise.reject())
                .then(html => {
                    if (html.trim() === '') return;
                    box.innerHTML = html;
                    times(box);
                })
                .catch(() => {});
        }, Math.max(10, Number(box.dataset.every) || 30) * 1000);
    });
    document.querySelectorAll('[data-match-reload]').forEach(box => {
        setInterval(() => {
            if (!document.hidden && !(dialog && dialog.open)) window.location.reload();
        }, Math.max(15, Number(box.dataset.matchReload) || 45) * 1000);
    });

    /* A box the visitor closed stays closed on the next visit (data-remember: its name) */
    document.querySelectorAll('details[data-remember]').forEach(box => {
        const key = 'hlz-' + box.dataset.remember;
        try { if (localStorage.getItem(key) === 'closed') box.open = false; } catch (e) {}
        box.addEventListener('toggle', () => {
            try { box.open ? localStorage.removeItem(key) : localStorage.setItem(key, 'closed'); } catch (e) {}
        });
    });

    /* The form of a new tournament */
    const form = document.getElementById('match-new');
    if (form && form.elements.maps) {
        const rows = Array.from(form.querySelectorAll('.match-map-row'));
        const more = document.getElementById('match-map-more');
        const maps = form.elements.maps, finals = form.elements.finalMaps;
        const finalField = document.getElementById('match-final-maps'), slots = form.elements.teams;
        let extra = 0;

        // Two teams play one match, the final: the maps of a match are its maps, the field of the final is hidden
        const single = () => !!slots && Number(slots.value) <= 2;
        // As many map fields as the longest match needs, the ones filled in, and the ones asked for
        function showRows() {
            if (finalField) finalField.hidden = single();
            const need = single() ? Number(maps.value) : Math.max(Number(maps.value), Number(finals.value));
            let filled = 0;
            rows.forEach((row, i) => { if (row.querySelector('select').value) filled = i + 1; });
            const count = Math.max(need, filled) + extra;
            rows.forEach((row, i) => {
                row.hidden = i >= count;
                row.querySelector('select').required = i < need;
            });
            more.hidden = count >= rows.length;
        }
        maps.addEventListener('change', showRows);
        finals.addEventListener('change', showRows);
        if (slots) slots.addEventListener('change', showRows);
        more.addEventListener('click', () => { extra++; showRows(); });
        showRows();

        // A ruleset fills in the rules; they can be changed after
        const ruleset = document.getElementById('match-ruleset');
        if (ruleset) {
            ruleset.addEventListener('change', () => {
                let r;
                try { r = JSON.parse(ruleset.value); } catch (e) { return; }
                const set = (name, value) => {
                    const el = form.elements[name];
                    if (el && value !== undefined && (el.tagName !== 'SELECT' || Array.from(el.options).some(o => o.value === String(value)))) el.value = value;
                };
                set('format', r.format);
                set('classRule', r.classRule);
                set('maps', r.maps);
                set('finalMaps', r.maps);
                set('minutes', r.minutesPerMap);
                set('winRule', r.winRule);
                set('ranked', r.ranked);
                set('joinRule', r.joinRule === 'approval' ? 'approval' : 'open');
                set('grace', r.graceMinutes);
                showRows();
            });
        }
    }

    /* The dates of the rounds after the first one (played at the start time): as many as the bracket of that many
       team slots has */
    const dates = document.getElementById('match-rounds');
    if (dates) {
        const teams = document.querySelector('#match-new select[name="teams"]');
        const show = () => {
            let rounds = Number(dates.dataset.rounds) || 0;
            if (teams) rounds = Math.max(1, Math.ceil(Math.log2(Number(teams.value))));
            dates.querySelectorAll('label[data-left]').forEach(label => { label.hidden = Number(label.dataset.left) >= rounds - 1; });
            dates.hidden = rounds < 2;
        };
        if (teams) teams.addEventListener('change', show);
        show();
    }

    /* The start time and the servers of a tournament: said at once when a server is taken for its first round */
    const when = document.getElementById('match-when-msg');
    if (form && when) {
        let taken = [];
        try { taken = JSON.parse(form.dataset.taken || '[]'); } catch (e) {}
        const open = openings(form);
        const input = document.getElementById('match-start'), button = form.querySelector('button[type="submit"]');
        const value = name => Number((form.elements[name] || {}).value) || 0;
        const clock = ts => new Date(ts * 1000).toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
        const plan = () => {
            const boxes = Array.from(form.querySelectorAll('input[name="servers[]"]'));
            const picked = boxes.filter(box => box.checked);
            const d = input.value ? new Date(input.value) : null;
            const start = d && !isNaN(d) ? d.getTime() / 1000 : 0;
            // As the web server counts it (tournamentFirstMinutes()): the matches of the first round, one after
            // the other on the servers picked
            const teams = value('teams');
            let size = 2;
            while (size < teams) size *= 2;
            const maps = value('maps');    // (two teams: their final is played on the maps of a match)
            const slot = maps * (value('minutes') + Number(form.dataset.warmup || 5)) + value('grace');
            const end = start + Math.ceil(Math.max(1, teams - size / 2) / Math.max(1, picked.length)) * slot * 60;
            let hit = null, name = '', closed = null;
            const serverName = box => {
                const label = (box.parentElement.querySelector('span') || box.parentElement).cloneNode(true);
                label.querySelectorAll('.match-hours').forEach(el => el.remove());
                return label.textContent.trim();
            };
            if (start) {
                // Outside the hours the server can be reserved (Admin > Plugins > Matches): the web server refuses it
                closed = picked.find(box => !covers(open[box.value], start, end)) || null;
                picked.some(box => {
                    hit = taken.find(row => String(row[0]) === box.value && row[1] < end && row[2] > start) || null;
                    name = hit ? serverName(box) : '';
                    return !!hit;
                });
            }
            // Who can book outside the hours (Admin > Plugins > Matches) is told, and can go on
            const bypass = !!form.dataset.anyHours;
            const bad = (!!closed && !bypass) || !!hit || !picked.length || (start > 0 && start < Date.now() / 1000);
            when.textContent = !picked.length ? text('noserver')
                : closed ? closedText(serverName(closed), open[closed.value], start, end - start) + (bypass ? ' ' + text('bypass') : '')
                : hit ? text('taken', { '{server}': name, '{from}': clock(hit[1]), '{until}': clock(hit[2]) })
                : !start ? ''
                : start < Date.now() / 1000 ? text('past')
                : text('plan', { '{n}': picked.length, '{until}': clock(end) });
            when.classList.toggle('is-bad', bad);
            when.classList.toggle('is-warn', !bad && !!closed);
            if (button && boxes.length) button.disabled = bad;
        };
        ['input', 'change'].forEach(type => form.addEventListener(type, plan));
        fields(form);
        hoursLines(form.parentElement);
        plan();
    }

    /* Add a player: the players of the game whose name holds what is typed, listed under the field. Picking one
       puts its Steam ID in the field, which is what the form sends. A Steam ID or an address is left as typed */
    let suggestTimer = null, suggestSeq = 0;
    function suggestClose(input) {
        suggestSeq++;
        clearTimeout(suggestTimer);
        const box = input.parentElement.querySelector('.match-suggest');
        if (box) box.remove();
    }
    function suggestShow(input, players, picked) {
        let box = input.parentElement.querySelector('.match-suggest');
        if (!box) {
            box = document.createElement('ul');
            box.className = 'match-suggest';
            input.after(box);
        }
        box.textContent = '';
        if (picked || !players.length) {
            const li = document.createElement('li');
            li.className = 'match-suggest-note' + (picked ? ' is-picked' : '');
            li.textContent = picked || input.dataset.none || '';
            box.appendChild(li);
            return;
        }
        players.forEach(p => {
            const li = document.createElement('li'), button = document.createElement('button');
            const name = document.createElement('span'), more = document.createElement('small');
            button.type = 'button';
            button.className = 'match-suggest-item';
            button.dataset.steam = p.steam;
            button.dataset.name = p.name;
            // Already in the tournament: shown with the team, not to pick
            button.disabled = !!p.team;
            name.textContent = p.name;
            more.textContent = p.team || p.steam;
            button.append(name, more);
            li.appendChild(button);
            box.appendChild(li);
        });
    }
    document.addEventListener('input', e => {
        const input = e.target;
        if (!(input instanceof HTMLInputElement) || !input.dataset.suggest) return;
        suggestClose(input);
        const q = input.value.trim(), seq = suggestSeq;
        if (q.length < 2 || /^(STEAM_|\[?U:|https?:|[01]:\d|\d+$)/i.test(q) || q.includes('steamcommunity.com')) return;
        suggestTimer = setTimeout(() => {
            fetch(input.dataset.suggest + '&q=' + encodeURIComponent(q), ajax)
                .then(r => r.ok ? r.json() : Promise.reject())
                .then(players => {
                    if (seq === suggestSeq && input.isConnected && Array.isArray(players)) suggestShow(input, players);
                })
                .catch(() => {});
        }, 250);
    });
    document.addEventListener('click', e => {
        const item = e.target.closest && e.target.closest('.match-suggest-item');
        if (!item || item.disabled) return;
        const form = item.closest('form'), input = form && form.querySelector('input[data-suggest]');
        if (!input) return;
        suggestClose(input);
        input.value = item.dataset.steam;
        suggestShow(input, [], item.dataset.name);
        const submit = form.querySelector('button[type="submit"]');
        if (submit) submit.focus();
    });
    // The arrows go from the field into the list and through it; Escape closes it
    document.addEventListener('keydown', e => {
        const el = e.target;
        if (!(el instanceof HTMLElement)) return;
        const form = el.closest('form'), input = form && form.querySelector('input[data-suggest]');
        const box = input && input.parentElement.querySelector('.match-suggest');
        if (!box || (el !== input && !el.classList.contains('match-suggest-item'))) return;
        const items = Array.from(box.querySelectorAll('.match-suggest-item:not(:disabled)'));
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            suggestClose(input);
            input.focus();
        } else if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && items.length) {
            e.preventDefault();
            const at = items.indexOf(el), next = e.key === 'ArrowDown' ? at + 1 : at - 1;
            (next < 0 ? input : items[Math.min(next, items.length - 1)]).focus();
        }
    });

    times(document);
    fields(document);
    document.querySelectorAll('.match-reserve-form').forEach(slotCheck);
    const page = document.querySelector('.match > .match-details[data-match-live]');
    if (page) live(page.parentElement);
}());
