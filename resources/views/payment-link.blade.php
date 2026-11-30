<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Paiement — FEDPAWA</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f3f4f6; color: #1f2937; line-height: 1.6; }
        .container { max-width: 480px; margin: 60px auto; padding: 0 20px; }
        .card { background: #fff; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.08); padding: 32px; }
        h1 { font-size: 1.5rem; margin-bottom: 8px; color: #111827; }
        .subtitle { color: #6b7280; font-size: 0.9rem; margin-bottom: 24px; }
        .amount { font-size: 1.25rem; font-weight: 700; color: #15294d; margin-bottom: 20px; }
        .form-group { margin-bottom: 16px; }
        label { display: block; font-size: 0.875rem; font-weight: 600; margin-bottom: 6px; color: #374151; }
        input[type="tel"], input[type="text"] { width: 100%; padding: 12px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 1rem; }
        input[type="tel"]:focus, input[type="text"]:focus { outline: none; border-color: #15294d; }
        .btn { width: 100%; padding: 14px; background: #15294d; color: #fff; border: none; border-radius: 8px; font-size: 1rem; font-weight: 700; cursor: pointer; }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .btn:hover:not(:disabled) { background: #0f1d33; }
        .error { color: #dc2626; font-size: 0.875rem; margin-top: 8px; display: none; }
        .success { color: #059669; font-size: 0.875rem; margin-top: 8px; display: none; }
        .operators { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 20px; }
        .op-btn { padding: 12px; border: 2px solid #d1d5db; border-radius: 8px; background: #fff; cursor: pointer; text-align: center; font-weight: 600; color: #374151; }
        .op-btn.active { border-color: #15294d; background: #eff6ff; color: #15294d; }
        .mt-n2 { margin-top: -8px; }
    </style>
</head>
<body>
    <div class="container">
        <div class="card">
            <h1>Paiement — FEDPAWA</h1>
            <p class="subtitle">Dossier {{ $draft->id }} · {{ $montant }}</p>

            <div class="amount">{{ $montant }}</div>

            <div class="operators">
                <button type="button" id="op-mtn" class="op-btn active" data-op="mtn">MTN MoMo</button>
                <button type="button" id="op-orange" class="op-btn" data-op="orange">Orange Money</button>
            </div>

            <div id="error" class="error"></div>
            <div id="success" class="success"></div>

            <form id="form-pay">
                <div class="form-group">
                    <label for="telephone">Numéro de téléphone</label>
                    <input type="tel" id="telephone" placeholder="+237 6XX XXX XXX" required value="+237 6">
                </div>

                <div class="form-group mt-n2">
                    <button type="submit" id="btn-pay" class="btn">Payer {{ $montant }}</button>
                </div>

                <p style="font-size: 0.8rem; color: #6b7280; margin-top: 12px;">
                    Vous recevrez une demande de retrait sur ce numéro à valider.
                </p>
            </form>
        </div>
    </div>

    <script>
        const token = '{{ $token }}';
        let selectedOp = 'mtn';

        document.querySelectorAll('.op-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('.op-btn').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                selectedOp = btn.dataset.op;
            });
        });

        document.getElementById('form-pay').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = document.getElementById('btn-pay');
            const errorDiv = document.getElementById('error');
            const successDiv = document.getElementById('success');
            const phoneInput = document.getElementById('telephone');

            errorDiv.style.display = 'none';
            successDiv.style.display = 'none';
            btn.disabled = true;
            btn.textContent = 'Paiement en cours…';

            const normalized = phoneInput.value.replace(/\s/g, '');
            if (!/^\+237[0-9]{9}$/.test(normalized)) {
                errorDiv.textContent = 'Veuillez entrer un numéro camerounais valide (ex: +237 6XX XXX XXX).';
                errorDiv.style.display = 'block';
                btn.disabled = false;
                btn.textContent = 'Payer {{ $montant }}';
                return;
            }

            try {
                const res = await fetch('/api/v1/payment/' + token + '/pay', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        phone: normalized,
                        operator: selectedOp,
                    }),
                });

                const data = await res.json();

                if (!res.ok) {
                    errorDiv.textContent = data.error || 'Erreur lors du paiement.';
                    errorDiv.style.display = 'block';
                    btn.disabled = false;
                    btn.textContent = 'Payer {{ $montant }}';
                    return;
                }

                btn.disabled = true;
                btn.textContent = 'Paiement effectué';
                successDiv.textContent = 'Paiement confirmé ! Transaction : ' + (data.transaction_id || '—');
                successDiv.style.display = 'block';

            } catch (err) {
                errorDiv.textContent = 'Erreur de connexion. Réessayez.';
                errorDiv.style.display = 'block';
                btn.disabled = false;
                btn.textContent = 'Payer {{ $montant }}';
            }
        });
    </script>
</body>
</html>
