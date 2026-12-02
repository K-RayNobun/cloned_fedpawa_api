<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Paiement — FEDPAWA</title>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@500;700;800&family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --color-surface-dark: #0a1424;
            --color-text-main: #111827;
            --color-text-muted: #6b7280;
            --color-heading: #111827;
            --color-gold: #d4af37;
            --color-primary: #15294d;
            --color-primary-hover: #0f1d33;
            --color-on-primary: #ffffff;
            --color-success: #059669;
            --color-bg-main: #ffffff;
            --color-bg-alt: #f3f4f6;
            --color-border: #d1d5db;
            --color-border-strong: #e5e7eb;
            --radius: 8px;
            --radius-lg: 12px;
            --shadow-card: 0 4px 20px rgba(0,0,0,0.08);
            --shadow-card-hover: 0 8px 30px rgba(0,0,0,0.12);
            --shadow-btn: 0 4px 12px rgba(21,41,77,0.25);
            --shadow-btn-hover: 0 8px 24px rgba(21,41,77,0.35);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: #f3f4f6;
            color: var(--color-text-main);
            line-height: 1.6;
            padding: 40px 0 60px;
        }
        .container {
            width: 100%;
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 24px;
        }
        /* Bannière d'avertissement */
        .warning-banner {
            background: rgba(212, 175, 55, 0.1);
            border: 1px solid var(--color-border-strong);
            color: var(--color-text-muted);
            border-radius: var(--radius);
            padding: 12px 18px;
            margin-bottom: 28px;
            font-size: 0.82rem;
            line-height: 1.5;
            display: flex; align-items: center; gap: 12px;
            font-weight: 500;
        }
        /* En-tête */
        .section-header { text-align: center; margin-bottom: 28px; }
        .section-eyebrow {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 6px 14px;
            background: rgba(212,175,55,0.1);
            border: 1px solid var(--color-border-strong);
            border-radius: 999px;
            font-size: 0.68rem; font-weight: 700;
            letter-spacing: 1.5px; text-transform: uppercase;
            color: var(--color-gold);
            margin-bottom: 14px;
        }
        .section-title {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 2.1rem; font-weight: 800; color: var(--color-heading);
            letter-spacing: -0.5px; margin-bottom: 8px;
            line-height: 1.15;
        }
        .section-title em { font-style: italic; color: var(--color-gold); font-weight: 700; }
        .section-sub {
            font-size: 0.92rem; color: var(--color-text-muted);
            max-width: 540px; margin: 0 auto;
        }
        /* Stepper à 2 étapes */
        .stepper {
            display: flex; align-items: center; justify-content: center;
            gap: 0; margin: 28px 0 32px;
        }
        .step {
            display: flex; align-items: center; gap: 10px;
            font-size: 0.78rem; font-weight: 600; color: var(--color-text-muted);
        }
        .step.active { color: var(--color-text-main); }
        .step.completed { color: var(--color-success); }
        .step-num {
            width: 28px; height: 28px; border-radius: 50%;
            display: inline-flex; align-items: center; justify-content: center;
            background: var(--color-bg-main); border: 1px solid var(--color-border);
            font-size: 0.78rem; font-weight: 700; color: var(--color-text-muted);
        }
        .step.active .step-num {
            background: var(--color-primary);
            color: var(--color-on-primary); border-color: var(--color-primary);
        }
        .step.completed .step-num {
            background: var(--color-success);
            color: var(--color-on-primary); border-color: var(--color-success);
        }
        .step-divider {
            width: 40px; height: 1px;
            background: var(--color-border);
            margin: 0 10px;
        }
        /* Instruction courte */
        .intro {
            font-size: 0.88rem; color: var(--color-text-muted);
            margin-bottom: 12px; text-align: center; line-height: 1.6;
        }
        .intro strong { color: var(--color-gold); font-weight: 700; }
        .intro.amount-line {
            font-size: 1rem; margin-bottom: 28px;
            text-align: center;
        }
        .intro.amount-line strong {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 1.15rem;
        }
        /* Carte facture (étape 1) */
        .invoice-card {
            background: var(--color-bg-main);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-lg);
            padding: 24px;
            box-shadow: var(--shadow-card);
        }
        /* Carte paiement (étape 2) */
        .payment-card {
            background: var(--color-bg-main);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-lg);
            padding: 24px;
            box-shadow: var(--shadow-card);
        }
        /* Sélecteur opérateur */
        .operators {
            display: grid; grid-template-columns: 1fr 1fr; gap: 10px;
            margin-bottom: 20px;
        }
        .op-btn {
            position: relative;
            padding: 13px 12px;
            border: 1.5px solid var(--color-border);
            border-radius: var(--radius);
            background: var(--color-bg-alt);
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }
        .op-btn:hover {
            transform: translateY(-2px);
            border-color: var(--color-primary);
            background: rgba(21,41,77,0.05);
        }
        .op-btn .op-name { font-weight: 700; color: var(--color-text-main); font-size: 0.86rem; line-height: 1; }
        .op-btn.active {
            border-color: var(--color-primary);
            background: rgba(212,175,55,0.1);
            box-shadow: inset 0 1px 0 rgba(212,175,55,0.15);
        }
        .op-btn.active .op-name { color: var(--color-gold); }
        /* Formulaire */
        .form-group { display: flex; flex-direction: column; gap: 7px; margin-bottom: 14px; }
        .form-label {
            font-size: 0.78rem; font-weight: 600; color: var(--color-text-main);
            letter-spacing: 0.2px;
            display: flex; align-items: center; gap: 6px;
        }
        .form-label .req { color: var(--color-gold); }
        .input-wrap { position: relative; display: flex; align-items: center; }
        .form-control {
            width: 100%;
            padding: 14px 16px 14px 46px;
            font-size: 1.15rem; font-weight: 700;
            border: 1px solid var(--color-border-strong);
            border-radius: var(--radius);
            background: var(--color-bg-main);
            color: var(--color-text-main);
            transition: all 0.2s;
            letter-spacing: 0.4px;
            font-family: 'Inter', sans-serif;
        }
        .form-control::placeholder { color: var(--color-text-muted); font-weight: 600; }
        .form-control:hover { border-color: var(--color-primary); }
        .form-control:focus {
            outline: none;
            border-color: var(--color-gold);
            background: var(--color-bg-main);
            box-shadow: 0 0 0 4px rgba(212,175,55,0.12);
        }
        /* Ligne montant */
        .amount-row {
            display: flex; justify-content: space-between; align-items: center;
            padding: 13px 16px;
            background: var(--color-bg-alt);
            border: 1px solid var(--color-border);
            border-radius: var(--radius);
            margin-bottom: 18px;
        }
        .amount-row-label {
            font-size: 0.78rem; color: var(--color-text-muted); font-weight: 600;
            text-transform: uppercase; letter-spacing: 0.6px;
        }
        .amount-row-value {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 1.15rem; font-weight: 800; color: var(--color-gold);
            letter-spacing: 0.5px;
        }
        /* Bouton valider */
        .btn-pay {
            width: 100%;
            padding: 16px;
            font-size: 1rem; font-weight: 800;
            border: none;
            border-radius: var(--radius-lg);
            cursor: pointer;
            transition: all 0.2s;
            background: linear-gradient(135deg, var(--color-primary) 0%, var(--color-primary-hover) 100%);
            color: var(--color-on-primary);
            box-shadow: var(--shadow-btn);
            display: inline-flex; align-items: center; justify-content: center; gap: 10px;
            letter-spacing: 0.3px;
        }
        .btn-pay:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: var(--shadow-btn-hover);
        }
        .btn-pay:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }
        /* Bouton retour */
        .btn-back {
            width: 100%;
            padding: 16px;
            font-size: 1rem; font-weight: 800;
            border: none;
            border-radius: var(--radius-lg);
            cursor: pointer;
            transition: all 0.2s;
            background: var(--color-bg-alt);
            color: var(--color-text-main);
            box-shadow: var(--shadow-card);
            display: inline-flex; align-items: center; justify-content: center; gap: 10px;
            letter-spacing: 0.3px;
        }
        .btn-back:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-card-hover);
        }
        /* Texte demande de retrait */
        .demande-retrait {
            font-size: 0.78rem; color: var(--color-text-muted);
            margin-top: 14px; text-align: center; line-height: 1.5;
        }
        .demande-retrait strong { color: var(--color-gold); font-weight: 700; }
        /* Ligne sécurisée */
        .secure-line {
            display: flex; align-items: center; justify-content: center; gap: 6px;
            margin-top: 14px;
            font-size: 0.7rem; color: var(--color-text-muted); font-weight: 500;
        }
        /* Succès */
        .success-card {
            text-align: center; padding: 80px 24px; max-width: 520px; margin: 0 auto;
        }
        .success-icon {
            display: inline-flex; align-items: center; justify-content: center;
            width: 64px; height: 64px;
            background: rgba(30,125,79,0.1);
            border: 1px solid var(--color-success);
            border-radius: 50%; color: var(--color-success); margin-bottom: 24px;
        }
        .success-icon svg { width: 32px; height: 32px; }
        .success-title {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 1.7rem; font-weight: 800; color: var(--color-gold); margin-bottom: 12px;
        }
        .success-text { font-size: 0.92rem; color: var(--color-text-muted); margin-bottom: 24px; line-height: 1.6; }
        .transaction-id {
            display: inline-flex; align-items: center; gap: 10px;
            font-size: 0.82rem; color: var(--color-text-muted); margin-bottom: 24px;
            background: rgba(255,255,255,0.03); padding: 10px 16px; border-radius: var(--radius);
            border: 1px dashed var(--color-border);
        }
        .transaction-id .label { font-weight: 700; color: var(--color-text-muted); text-transform: uppercase; font-size: 0.64rem; letter-spacing: 0.5px; }
        .transaction-id .value { color: var(--color-gold); font-family: 'Playfair Display', Georgia, serif; font-weight: 800; letter-spacing: 1px; }
        .btn-reset {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 13px 26px; font-size: 0.9rem; font-weight: 700;
            color: var(--color-gold);
            background: linear-gradient(135deg, var(--color-primary) 0%, var(--color-primary-hover) 100%);
            border: none; border-radius: var(--radius); cursor: pointer; text-decoration: none;
            transition: all 0.2s;
        }
        .btn-reset:hover { transform: translateY(-2px); filter: brightness(1.1); }
        /* Messages d'erreur/succès */
        .alert-error {
            background: #fef2f2; border: 1px solid #fecaca; color: #dc2626;
            padding: 12px 16px; border-radius: var(--radius);
            margin-bottom: 16px; font-size: 0.875rem;
        }
        .alert-success {
            background: #f0fdf4; border: 1px solid #bbf7d0; color: var(--color-success);
            padding: 12px 16px; border-radius: var(--radius);
            margin-bottom: 16px; font-size: 0.875rem;
        }
        /* Responsive */
        @media (max-width: 880px) {
            .section-title { font-size: 1.7rem; }
        }
        @media (max-width: 520px) {
            .operators { grid-template-columns: 1fr; }
            .section-title { font-size: 1.5rem; }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="warning-banner">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M13 16h-1l-4-4 4-4m3 12l4-4m-4 4L9 6m3 12v-4" />
            </svg>
            Ce lien de paiement est utilisable plusieurs fois jusqu'à son expiration (24 heures).
        </div>

        <div class="section-header">
            <div class="section-eyebrow">Espace Client · Paiement</div>
            <h1 class="section-title">Paiement — Domiciliation <em>FEDPAWA</em></h1>
            <p class="section-sub">Réglez votre abonnement en toute sécurité via Mobile Money.</p>
        </div>

        <div class="stepper">
            <div class="step {{ $paymentConfirmed ? 'completed' : 'active' }}">
                <span class="step-num">1</span>
                <span>Aperçu du contrat</span>
            </div>
            <div class="step-divider"></div>
            <div class="step {{ $paymentConfirmed ? 'completed' : '' }} {{ $paymentStepState === 'sent' || $paymentConfirmed ? 'active' : '' }}">
                <span class="step-num">2</span>
                <span>Paiement</span>
            </div>
        </div>

        @if($paymentConfirmed)
            <div class="success-card" id="succes-container">
                <div class="success-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                        <polyline points="20 6 9 17 4 12" />
                    </svg>
                </div>
                <h2 class="success-title">Paiement confirmé</h2>
                <p class="success-text">
                    Votre paiement Mobile Money a été effectué avec succès.
                </p>
                <div class="transaction-id">
                    <span class="label">Transaction</span>
                    <span class="value">{{ $paymentTransactionId }}</span>
                </div>
                <a href="{{ config('app.url', 'https://www.fedpawa.com') }}/souscription/signature-paiement?token={{ $token }}" class="btn-reset">
                    Passer à la signature électronique
                </a>
            </div>
        @else
            <p class="intro amount-line">
                Paiement de <strong id="montant-affiche">{{ $montant }}</strong> pour votre dossier de domiciliation.
            </p>
            <p class="intro">
                Sélectionnez votre opérateur, entrez votre numéro et validez.
            </p>

            <div class="payment-card">
                <div class="operators">
                    <button type="button" class="op-btn active" data-op="mtn">
                        <span class="op-name">MTN MoMo</span>
                    </button>
                    <button type="button" class="op-btn" data-op="orange">
                        <span class="op-name">Orange Money</span>
                    </button>
                </div>

                <div id="error" class="alert-error"></div>
                <div id="success" class="alert-success"></div>

                <form id="form-pay">
                    <div class="form-group">
                        <label class="form-label" for="telephone">
                            Numéro de téléphone <span class="req">*</span>
                        </label>
                        <div class="input-wrap">
                            <input type="tel" id="telephone" class="form-control"
                                   placeholder="+237 6XX XXX XXX" required value="+237 6">
                        </div>
                    </div>

                    <div class="amount-row">
                        <span class="amount-row-label">Montant</span>
                        <span class="amount-row-value" id="montant-input">{{ $montant }}</span>
                    </div>

                    <button type="submit" id="btn-pay" class="btn-pay">
                        Payer {{ $montant }}
                    </button>

                    <p class="demande-retrait">
                        Vous recevrez une <strong>demande de retrait</strong> sur ce numéro à valider.
                    </p>

                    <div class="secure-line">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="11" width="18" height="11" rx="2" />
                            <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                        </svg>
                        Paiement chiffré · SSL/TLS
                    </div>
                </form>

                <div style="margin-top: 24; text-align: right;">
                    <button type="button" class="btn-back" onclick="window.history.back()">
                        ◀ Retour à l'aperçu
                    </button>
                </div>
            </div>
        @endif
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
            errorDiv.textContent = '';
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

                setTimeout(() => {
                    window.location.href = '{{ config('app.url', 'https://www.fedpawa.com') }}/payment/' + '{{ $token }}' + '?paid=1';
                }, 1500);

            } catch (err) {
                errorDiv.textContent = 'Erreur de connexion. Réessayez.';
                errorDiv.style.display = 'block';
                btn.disabled = false;
                btn.textContent = 'Payer {{ $montant }}';
            }
        });

        // Détecter le paramètre ?paid=1 pour afficher l'état confirmé
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('paid') === '1') {
            document.querySelector('.payment-card').style.display = 'none';
            document.querySelector('.success-card').style.display = 'block';
            document.querySelector('.step:nth-child(3)').classList.add('completed');
            document.querySelector('.step:nth-child(3)').classList.add('active');
        }
    </script>
</body>
</html>
