<details id="transactions">
    <summary>Transactions</summary>
    <div class="card">

        <!-- Search -->
        <div style="display:flex; gap:0.5rem; margin-bottom:0.3rem; align-items:center;">
            <input id="txns-search"
                   placeholder="Payment hash, #ID, memo, invoice or user key…"
                   style="margin-bottom:0; flex:1;"
                   autocomplete="off">
            <button class="btn btn-secondary" id="txns-search-btn" style="margin-top:0; white-space:nowrap;">
                Search
            </button>
        </div>
        <p style="font-size:0.72rem; color:#8b949e; margin:0 0 1rem;">
            A payment hash can be pasted in hex (as LND shows it) or base64.
        </p>

        <div id="txns-list">
            <p class="alert-muted" style="font-size:0.85rem">Loading…</p>
        </div>

        <div id="txns-pagination" style="display:flex; gap:0.5rem; align-items:center; margin-top:0.75rem; font-size:0.85rem; color:#8b949e;">
        </div>

    </div>
</details>

<!-- Transaction detail overlay -->
<div id="txn-detail-overlay" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.75); z-index:100; overflow-y:auto; padding:2rem 1rem;">
    <div style="max-width:680px; margin:0 auto;">
        <div class="card" style="margin-bottom:0;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h2 style="margin:0;">Transaction detail</h2>
                <button class="btn btn-secondary" id="txn-detail-close" style="margin-top:0;">✕ Close</button>
            </div>
            <div id="txn-detail-body">
                <p class="alert-muted" style="font-size:0.85rem">Loading…</p>
            </div>
        </div>
    </div>
</div>

<script>
(function () {

var txnsCurrentPage = 1;

// ── Helpers ───────────────────────────────────────────────────────────────────

function esc(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

// Malé částky (provize) se zobrazují v msat, aby nezmizely zaokrouhlením
function amtFmt(msat) {
    msat = Math.abs(Number(msat) || 0);
    if (msat > 0 && msat < 1000) return msat.toLocaleString() + ' msat';
    var sat = msat / 1000;
    return sat.toLocaleString(undefined, {maximumFractionDigits: 3}) + ' sat';
}

function txStyle(t) {
    var status = t.payment_status === null ? null : Number(t.payment_status);
    var isOut  = Number(t.paid_msat) < 0 || String(t.payment_hash || '').charAt(0) === '-';
    var amount = status === 0 ? t.requested_msat : t.paid_msat;
    var s = {
        isOut: isOut,
        clr: isOut ? '#f85149' : '#3fb950',
        prefix: isOut ? '−' : '+',
        amount: amtFmt(amount),
        opacity: '1', lt: '', badge: ''
    };
    if (status === null) {
        s.opacity = '0.8';
        s.lt = 'text-decoration:line-through;';
        s.badge = '<span title="Payment failed">✕</span> ';
    } else if (status === 0 || status === 1) {
        s.opacity = '0.8';
        s.badge = '<span title="' + (status === 0 ? 'Invoice issued, awaiting payment' : 'Payment in flight') + '">⏳</span> ';
    }
    return s;
}

// ── List ──────────────────────────────────────────────────────────────────────

function txnsLoad(page) {
    txnsCurrentPage = page || 1;
    var search = document.getElementById('txns-search').value.trim();
    var listEl = document.getElementById('txns-list');
    document.getElementById('txns-pagination').innerHTML = '';
    listEl.innerHTML = '<p class="alert-muted" style="font-size:0.85rem">Loading…</p>';

    fetch('?txns_page=' + txnsCurrentPage + '&txns_search=' + encodeURIComponent(search))
        .then(function (r) { return r.json(); })
        .then(function (data) {
            renderTxnList(data);
            renderTxnPagination(data);
            // Jediný výsledek hledání podle hashe nebo ID rovnou otevřít
            if (search && data.total === 1 && /^(#\d+|[+-]?[0-9a-fA-F]{64}|[+-]?[A-Za-z0-9+\/_-]{43}=?)$/.test(search)) {
                txnDetailOpen(data.txns[0].idx);
            }
        })
        .catch(function () {
            listEl.innerHTML = '<p class="alert-muted" style="font-size:0.85rem">⚠ Failed to load transactions.</p>';
        });
}
window.txnsLoad = txnsLoad;

function renderTxnList(data) {
    var listEl = document.getElementById('txns-list');
    if (!data.txns || data.txns.length === 0) {
        listEl.innerHTML = '<p class="alert-muted" style="font-size:0.85rem">No transactions found.</p>';
        return;
    }

    var td = 'padding:0.3rem 0.4rem;';
    var html =
        '<p style="font-size:0.8rem; color:#8b949e; margin-bottom:0.75rem">'
      + esc(data.total) + ' ' + (data.total == 1 ? 'transaction' : 'transactions') + '</p>'
      + '<div style="overflow-x:auto;"><table style="width:100%; border-collapse:collapse; font-size:0.78rem; font-family:monospace;">'
      + '<thead><tr style="color:#8b949e; border-bottom:1px solid #30363d;">'
      + '<th style="text-align:left; ' + td + '"></th>'
      + '<th style="text-align:left; ' + td + ' white-space:nowrap;">Date UTC</th>'
      + '<th style="text-align:right; ' + td + '">Amount</th>'
      + '<th style="text-align:right; ' + td + '">Fee</th>'
      + '<th style="text-align:right; ' + td + '" title="Operator commission, part of the fee">Node fee</th>'
      + '<th style="text-align:left; ' + td + '">Memo</th>'
      + '<th style="text-align:left; ' + td + '">User</th>'
      + '</tr></thead><tbody>';

    data.txns.forEach(function (t) {
        var s = txStyle(t);
        var date = (t.settled || t.created || '').substring(0, 16);
        var fee = Number(t.fee_msat) || 0;
        var nodeFee = Number(t.node_fee_msat) || 0;
        var user = t.pub_key ? t.pub_key.substring(0, 10) + '…' : '—';

        html +=
            '<tr class="txn-row" data-idx="' + esc(t.idx) + '" style="border-bottom:1px solid #21262d; opacity:' + s.opacity + '; cursor:pointer;">'
          + '<td style="' + td + s.lt + '">' + s.badge + '</td>'
          + '<td style="' + td + ' color:#8b949e; white-space:nowrap; ' + s.lt + '">' + esc(date) + '</td>'
          + '<td style="' + td + ' text-align:right; white-space:nowrap; color:' + s.clr + '; ' + s.lt + '">' + s.prefix + s.amount + '</td>'
          + '<td style="' + td + ' text-align:right; white-space:nowrap; color:#8b949e; ' + s.lt + '">' + (fee ? amtFmt(fee) : '—') + '</td>'
          + '<td style="' + td + ' text-align:right; white-space:nowrap; color:#f7931a; ' + s.lt + '">' + (nodeFee ? amtFmt(nodeFee) : '') + '</td>'
          + '<td style="' + td + ' color:#8b949e; max-width:140px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; ' + s.lt + '" title="' + esc(t.memo) + '">' + esc(t.memo || '') + '</td>'
          + '<td style="' + td + ' color:#8b949e; ' + s.lt + '" title="' + esc(t.pub_key) + '">' + esc(user) + '</td>'
          + '</tr>';
    });

    listEl.innerHTML = html + '</tbody></table></div>';
}

function renderTxnPagination(data) {
    var pagEl = document.getElementById('txns-pagination');
    if (data.pages <= 1) { pagEl.innerHTML = ''; return; }
    var html = '';
    if (txnsCurrentPage > 1)
        html += '<button class="btn btn-secondary" data-page="' + (txnsCurrentPage - 1) + '" style="margin-top:0; padding:0.3rem 0.75rem;">← Prev</button>';
    html += '<span style="flex:1; text-align:center;">Page ' + txnsCurrentPage + ' / ' + data.pages + '</span>';
    if (txnsCurrentPage < data.pages)
        html += '<button class="btn btn-secondary" data-page="' + (txnsCurrentPage + 1) + '" style="margin-top:0; padding:0.3rem 0.75rem;">Next →</button>';
    pagEl.innerHTML = html;
}

document.getElementById('txns-list').addEventListener('click', function (e) {
    var row = e.target.closest('.txn-row');
    if (row) txnDetailOpen(row.dataset.idx);
});
document.getElementById('txns-pagination').addEventListener('click', function (e) {
    if (e.target.dataset.page) txnsLoad(Number(e.target.dataset.page));
});
document.getElementById('txns-search-btn').addEventListener('click', function () { txnsLoad(1); });
document.getElementById('txns-search').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') txnsLoad(1);
});

// ── Detail ────────────────────────────────────────────────────────────────────

var STATUS = {
    '0': ['⏳ Invoice issued, awaiting payment', '#d29922'],
    '1': ['⏳ Payment in flight', '#d29922'],
    '2': ['✓ Settled', '#3fb950']
};

function row(label, value, hint) {
    return '<span style="color:#8b949e; white-space:nowrap;"' + (hint ? ' title="' + esc(hint) + '"' : '') + '>' + label + '</span>'
         + '<span style="word-break:break-word;">' + value + '</span>';
}

function mono(value) {
    return '<span style="font-family:monospace;">' + value + '</span>';
}

// Dlouhá hodnota s tlačítkem pro zkopírování
function block(label, value) {
    if (!value) return '';
    return '<div style="margin-bottom:0.75rem;">'
         + '<div style="display:flex; justify-content:space-between; align-items:center;">'
         + '<label style="margin:0;">' + label + '</label>'
         + '<button class="btn btn-secondary txn-copy" data-copy="' + esc(value) + '" style="margin:0; padding:0.1rem 0.5rem; font-size:0.72rem;">Copy</button>'
         + '</div>'
         + '<code style="display:block; font-size:0.72rem; word-break:break-all; max-height:6rem; overflow-y:auto; margin-top:0.25rem;">' + esc(value) + '</code>'
         + '</div>';
}

function section(title) {
    return '<h3 style="font-size:0.72rem; text-transform:uppercase; letter-spacing:0.08em; color:#8b949e; margin:1rem 0 0.5rem; padding-bottom:0.25rem; border-bottom:1px solid #21262d;">' + title + '</h3>';
}

function grid(rows) {
    return '<div style="display:grid; grid-template-columns:auto 1fr; gap:0.3rem 1rem; font-size:0.82rem; align-items:start;">' + rows + '</div>';
}

function renderDetail(t) {
    var s = txStyle(t);
    var status = t.payment_status === null ? null : String(t.payment_status);
    var statusHtml = status === null
        ? '<span style="color:#f85149;">✕ Failed</span>'
        : '<span style="color:' + STATUS[status][1] + ';">' + STATUS[status][0] + '</span>';

    var html =
        '<div style="display:flex; align-items:baseline; flex-wrap:wrap; gap:0.5rem 1rem; margin-bottom:0.5rem;">'
      + '<span style="font-size:1.4rem; font-family:monospace; color:' + s.clr + '; ' + s.lt + '">' + s.prefix + s.amount + '</span>'
      + '<span style="font-size:0.85rem;">' + statusHtml + '</span>'
      + '<span style="font-size:0.8rem; color:#8b949e;">' + (s.isOut ? 'Outgoing payment' : 'Incoming payment') + ' · #' + esc(t.idx) + '</span>'
      + '</div>';

    // Částky a poplatky
    html += section('Amounts');
    var rows = row('Requested', mono(amtFmt(t.requested_msat)), 'Amount in the invoice (0 = invoice without amount)')
             + row('Paid', mono(s.prefix + amtFmt(t.paid_msat)));
    if (s.isOut) {
        var nodeFee = Number(t.node_fee_msat) || 0;
        var effPpm = Math.abs(t.paid_msat) > 0 ? Math.round(nodeFee * 1e6 / Math.abs(t.paid_msat)) : 0;
        rows += row('Fee total', mono(amtFmt(t.fee_msat)), 'Charged to the user: routing + node fee')
              + row('↳ Routing', mono(amtFmt(t.routing_fee_msat)), 'Paid to the Lightning network')
              + row('↳ Node fee', '<span style="font-family:monospace; color:#f7931a;">' + amtFmt(nodeFee) + '</span>'
                    + (nodeFee ? ' <span style="color:#8b949e;">(' + effPpm + ' ppm)</span>' : ''), 'Operator commission')
              + row('Max fee', mono(amtFmt(t.max_fee_msat)), 'Limit signed by the client');
        if (status === '1') {
            rows += row('', '<span style="color:#d29922; font-size:0.75rem;">The maximum fee is reserved until the result is known.</span>');
        }
    }
    html += grid(rows);

    // Časy
    html += section('Time (UTC)');
    rows = row('Created', mono(esc(t.created || '—')))
         + row('Settled', mono(esc(t.settled || '—')));
    if (t.settled_lnd) rows += row('Settled in LND', mono(esc(t.settled_lnd)));
    if (t.expiry_sec) rows += row('Expiry', mono(esc(t.expiry_sec) + ' s'));
    html += grid(rows);

    // Uživatel
    html += section('User');
    rows = row('User', t.user_idx ? mono('#' + esc(t.user_idx)) + ' · ' + esc(t.group_name || ('level ' + t.level)) : '—')
         + row('Current terms', t.terms_fee_ppm !== null && t.terms_fee_ppm !== undefined ? mono(esc(t.terms_fee_ppm) + ' ppm') : '—',
               'Node fee in the terms the user has signed now; the payment may be older')
         + row('Memo', esc(t.memo || '—'));
    if (t.ext_info) rows += row('Extra info', mono(esc(t.ext_info)));
    rows += row('Ledger idx', mono('trn ' + esc(t.trn_idx || '—') + ' · settle ' + esc(t.settle_idx || '—')));
    html += grid(rows);
    html += '<div style="margin-top:0.75rem;"></div>' + block('User public key', t.pub_key);

    // Lightning
    html += section('Lightning');
    html += block('Payment hash (hex, as in LND)', t.payment_hash_hex)
          + block('Payment hash (stored)', t.payment_hash)
          + block('Invoice', t.invoice)
          + block('Preimage', t.payment_preimage);

    // Podpisy
    if (t.sign_client || t.sign_node) {
        html += section('Signatures');
        html += block('Client signature', t.sign_client) + block('Node signature', t.sign_node);
        html += '<p style="font-size:0.72rem; color:#8b949e; margin:0;">The node signs the total fee; the node fee is not part of any signature.</p>';
    }

    document.getElementById('txn-detail-body').innerHTML = html;
}

function txnDetailOpen(idx) {
    var body = document.getElementById('txn-detail-body');
    document.getElementById('txn-detail-overlay').style.display = 'block';
    body.innerHTML = '<p class="alert-muted" style="font-size:0.85rem">Loading…</p>';
    fetch('?txn_detail=' + encodeURIComponent(idx))
        .then(function (r) { return r.json(); })
        .then(function (t) {
            if (t.error) { body.innerHTML = '<p class="alert-muted">⚠ ' + esc(t.error) + '</p>'; return; }
            renderDetail(t);
        })
        .catch(function () { body.innerHTML = '<p class="alert-muted">⚠ Failed to load the transaction.</p>'; });
}
window.txnDetailOpen = txnDetailOpen;

function txnDetailClose() {
    document.getElementById('txn-detail-overlay').style.display = 'none';
}

document.getElementById('txn-detail-body').addEventListener('click', function (e) {
    var btn = e.target.closest('.txn-copy');
    if (!btn) return;
    navigator.clipboard.writeText(btn.dataset.copy).then(function () {
        btn.textContent = 'Copied';
        setTimeout(function () { btn.textContent = 'Copy'; }, 1200);
    }, function () {
        btn.textContent = 'Copy failed';     // HTTP bez localhost schránku nepovolí
    });
});
document.getElementById('txn-detail-close').addEventListener('click', txnDetailClose);
document.getElementById('txn-detail-overlay').addEventListener('click', function (e) {
    if (e.target === this) txnDetailClose();
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') txnDetailClose();
});

// ── Lazy-load when <details#transactions> first opens ─────────────────────────

document.querySelector('details#transactions').addEventListener('toggle', function (e) {
    if (e.target.open && !e.target.dataset.loaded) {
        e.target.dataset.loaded = true;
        txnsLoad(1);
    }
});

})();
</script>
