/* Toner Monitor - pop-up ao entrar no GLPI. Autor: Diego Barros */
(function () {
    'use strict';
    if (window.__tonermonitorLoaded) return;
    window.__tonermonitorLoaded = true;

    var root = (window.CFG_GLPI && CFG_GLPI.root_doc) ? CFG_GLPI.root_doc : '';
    var SEV = {
        5: ['Desastre', '#b91c1c'], 4: ['Alta', '#dc2626'], 3: ['Média', '#ea580c'],
        2: ['Atenção', '#ca8a04'], 1: ['Info', '#2563eb'], 0: ['—', '#6b7280']
    };

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function show(list, key) {
        var rows = list.map(function (p) {
            var s = SEV[p.severity] || SEV[0];
            return '<tr><td><span style="display:inline-block;padding:2px 8px;border-radius:10px;color:#fff;font-size:12px;background:' + s[1] + '">' + esc(s[0]) + '</span></td>' +
                '<td>' + esc(p.name) + '</td><td style="white-space:nowrap">' + esc(p.since) + '</td></tr>';
        }).join('');

        var wrap = document.createElement('div');
        wrap.id = 'tonermonitor-popup';
        wrap.setAttribute('role', 'dialog');
        wrap.setAttribute('aria-modal', 'true');
        wrap.setAttribute('aria-labelledby', 'tonermonitor-title');
        wrap.style.cssText = 'position:fixed;inset:0;z-index:10000;background:rgba(15,23,42,.55);display:flex;align-items:center;justify-content:center;padding:16px';
        wrap.innerHTML =
            '<div style="background:var(--tblr-bg-surface,#fff);color:var(--tblr-body-color,#111);max-width:720px;width:100%;border-radius:10px;box-shadow:0 20px 50px rgba(0,0,0,.35);overflow:hidden">' +
            '<div style="background:#dc2626;color:#fff;padding:14px 18px;display:flex;align-items:center;gap:10px">' +
            '<i class="ti ti-printer" style="font-size:22px"></i>' +
            '<strong id="tonermonitor-title" style="font-size:16px">Toner acabando: ' + list.length + (list.length === 1 ? ' alerta' : ' alertas') + '</strong></div>' +
            '<div style="padding:14px 18px;max-height:55vh;overflow:auto">' +
            '<p style="margin:0 0 10px">Estas impressoras precisam de troca de suprimento. O chamado já foi aberto no Freshdesk pelo e-mail do suporte.</p>' +
            '<table class="table table-sm" style="margin:0"><thead><tr><th>Gravidade</th><th>Alerta</th><th>Desde</th></tr></thead><tbody>' + rows + '</tbody></table></div>' +
            '<div style="padding:12px 18px;display:flex;justify-content:flex-end;gap:8px;border-top:1px solid rgba(0,0,0,.08)">' +
            '<button type="button" class="btn btn-primary" id="tonermonitor-ok">Ciente</button></div></div>';

        function close() {
            try { localStorage.setItem('tonermonitor_seen', key); } catch (e) {}
            wrap.remove();
            document.removeEventListener('keydown', onKey);
        }
        function onKey(e) { if (e.key === 'Escape') close(); }

        document.body.appendChild(wrap);
        document.getElementById('tonermonitor-ok').addEventListener('click', close);
        document.addEventListener('keydown', onKey);
        document.getElementById('tonermonitor-ok').focus();
    }

    function run() {
        fetch(root + '/plugins/tonermonitor/ajax/problems.php', { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || !d.ok || !d.problems || !d.problems.length) return;
                var seen = null;
                try { seen = localStorage.getItem('tonermonitor_seen'); } catch (e) {}
                if (seen === d.session_key) return; // já mostrado neste login
                show(d.problems, d.session_key);
            })
            .catch(function () { /* silencioso */ });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run);
    else run();
})();
