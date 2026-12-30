<details>
    <summary>Recovery phrase (seed)</summary>
    <div class="card">
        <div style="display:flex; align-items:center; justify-content:space-between;">
            <h2 style="margin:0;">Seed (BIP39)</h2>
            <button class="btn btn-secondary" id="showSeedBtn">Show seed</button>
        </div>
        <textarea id="seedTextarea" rows="3" readonly style="display:none; margin-top:0.5rem"></textarea>
    </div>
</details>

<script>
    // Seed se do stránky načte až na vyžádání
    document.getElementById('showSeedBtn').addEventListener('click', function () {
        var btn = this;
        var textarea = document.getElementById('seedTextarea');
        if (textarea.style.display !== 'none') {
            textarea.value = '';
            textarea.style.display = 'none';
            btn.textContent = 'Show seed';
            return;
        }
        var data = new FormData();
        data.append('action', 'show_seed');
        data.append('csrf_token', <?= json_encode(csrf_token()) ?>);
        fetch('', {method: 'POST', body: data})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                textarea.value = d.mnemonic;
                textarea.style.display = 'block';
                btn.textContent = 'Hide seed';
            })
            .catch(function () { alert('Failed to load the seed.'); });
    });
</script>
