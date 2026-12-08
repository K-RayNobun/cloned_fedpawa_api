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
            --color-bg-main: #1e293b;
            --color-bg-alt: #0f172a;
            --color-border: #334155;
            --color-border-strong: #475569;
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
            background: var(--color-surface-dark);
            color: #e2e8f0;
            line-height: 1.6;
            padding: 40px 0 60px;
        }
        .container {
            width: 100%;
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 24px;
        }
        .warning-banner {
            background: rgba(212, 175, 55, 0.08);
            border: 1px solid var(--color-gold);
            color: var(--color-text-muted);
            border-radius: var(--radius);
            padding: 10px 16px;
            margin-bottom: 24px;
            font-size: 0.82rem;
            line-height: 1.5;
            display: flex; align-items: center; gap: 10px;
            font-weight: 500;
        }
        .warning-banner svg {
            width: 18px;
            height: 18px;
            color: var(--color-gold);
            flex-shrink: 0;
        }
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
            font-size: 2.1rem; font-weight: 800; color: #f8fafc;
            letter-spacing: -0.5px; margin-bottom: 8px;
            line-height: 1.15;
        }
        .section-title em { font-style: italic; color: var(--color-gold); font-weight: 700; }
        .section-sub {
            font-size: 0.92rem; color: var(--color-text-muted);
            max-width: 540px; margin: 0 auto;
        }
        .stepper {
            display: flex; align-items: center; justify-content: center;
            gap: 0; margin: 28px 0 32px;
        }
        .step {
            display: flex; align-items: center; gap: 10px;
            font-size: 0.78rem; font-weight: 600; color: var(--color-text-muted);
        }
        .step.active { color: #f8fafc; }
        .step.completed { color: var(--color-success); }
        .step-num {
            width: 28px; height: 28px; border-radius: 50%;
            display: inline-flex; align-items: center; justify-content: center;
            background: #1e293b; border: 1px solid #334155;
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
            background: #334155;
            margin: 0 10px;
        }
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
        .payment-card {
            background: var(--color-bg-main);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-lg);
            padding: 24px;
            box-shadow: var(--shadow-card);
        }
        /* Invoice card — style référence /paiement-conseil-fiscal */
        .invoice-card {
            background: var(--color-bg-main);
            border: 1px solid var(--color-border);
            border-radius: 12px;
            padding: 28px 24px;
            box-shadow: var(--shadow-card);
            height: fit-content;
            margin-bottom: 24px;
        }
        .invoice-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 24px;
            padding-bottom: 16px;
            border-bottom: 2px solid var(--color-primary);
        }
        .invoice-brand {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 1.5rem;
            font-weight: 800;
            color: var(--color-primary);
            letter-spacing: 0.5px;
        }
        .invoice-doc-type {
            font-size: 0.875rem;
            font-weight: 700;
            color: #D4AF37;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .invoice-details { margin-bottom: 24px; }
        .invoice-field {
            display: flex;
            justify-content: space-between;
            font-size: 0.9rem;
            padding: 8px 0;
            border-bottom: 1px solid var(--color-border-strong);
        }
        .invoice-field .label { color: var(--color-text-muted); font-weight: 500; }
        .invoice-field .value { color: var(--color-text-main); font-weight: 600; }
        .invoice-field .badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--color-gold);
            background: rgba(212, 175, 55, 0.1);
            border: 1px solid var(--color-gold);
        }
        .invoice-total {
            margin-top: 24px;
            padding-top: 16px;
            border-top: 2px solid var(--color-primary);
            display: flex;
            justify-content: space-between;
            align-items: baseline;
        }
        .invoice-total .label {
            font-size: 0.9rem;
            color: var(--color-text-muted);
            font-weight: 500;
        }
        .invoice-total .value {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 1.5rem;
            font-weight: 800;
            color: #D4AF37;
        }
        .invoice-footer {
            margin-top: 24px;
            padding-top: 16px;
            border-top: 1px solid var(--color-border-strong);
        }
        .invoice-footer .small {
            font-size: 0.75rem;
            color: var(--color-text-muted);
            line-height: 1.6;
        }
        .form-group { display: flex; flex-direction: column; gap: 7px; margin-bottom: 14px; }
        .form-label {
            font-size: 0.78rem; font-weight: 600; color: var(--color-text-main);
            letter-spacing: 0.2px;
            display: flex; align-items: center; gap: 6px;
        }
        .form-label .req { color: var(--color-gold); }
        .input-wrap { position: relative; display: flex; align-items: center; }
        .paiement-input-ico {
            position: absolute;
            left: 14px;
            color: var(--color-text-muted);
            width: 20px; height: 20px;
        }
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
        .form-control:focus + .paiement-input-ico {
            color: var(--color-gold);
        }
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
        .btn-download-invoice {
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
        .btn-download-invoice:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-card-hover);
        }
        .demande-retrait {
            font-size: 0.78rem; color: var(--color-text-muted);
            margin-top: 14px; text-align: center; line-height: 1.5;
        }
        .demande-retrait strong { color: var(--color-gold); font-weight: 700; }
        .secure-line {
            display: flex; align-items: center; justify-content: center; gap: 6px;
            margin-top: 14px;
            font-size: 0.7rem; color: var(--color-text-muted); font-weight: 500;
        }
        .secure-line svg { width: 12px; height: 12px; color: var(--color-success); }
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
        .alert-error {
            background: rgba(239, 68, 68, 0.1); border: 1px solid var(--color-border-strong); color: var(--color-success);
            padding: 12px 16px; border-radius: var(--radius);
            margin-bottom: 16px; font-size: 0.875rem;
        }
        .alert-success {
            background: rgba(30, 125, 79, 0.1); border: 1px solid var(--color-success); color: var(--color-success);
            padding: 12px 16px; border-radius: var(--radius);
            margin-bottom: 16px; font-size: 0.875rem;
        }
        /* ====== Paiement par virement bancaire — Toggle et étapes ====== */
        .payment-method-toggle {
            display: flex;
            gap: 8px;
            margin-bottom: 20px;
            background: var(--color-bg-alt);
            border: 1px solid var(--color-border);
            border-radius: var(--radius);
            padding: 6px;
        }
        .method-btn {
            flex: 1;
            padding: 12px;
            border: none;
            border-radius: var(--radius);
            background: transparent;
            cursor: pointer;
            font-size: 0.85rem;
            font-weight: 700;
            color: var(--color-text-muted);
            transition: all 0.2s;
            display: flex; align-items: center; justify-content: center; gap: 6px;
        }
        .method-btn.active {
            background: var(--color-primary);
            color: var(--color-on-primary);
            box-shadow: var(--shadow-card);
        }
        .method-btn .method-icon {
            width: 18px; height: 18px;
        }
        .method-btn.active .method-icon {
            filter: brightness(0) invert(1);
        }
        .virement-banner {
            background: rgba(212, 175, 55, 0.08);
            border: 1px solid var(--color-gold);
            border-radius: var(--radius);
            padding: 16px;
            margin-bottom: 24px;
            display: none;
        }
        .virement-banner.visible {
            display: block;
        }
        .invoice-bank {
            background: var(--color-bg-main);
            border: 1px solid var(--color-border);
            border-radius: 12px;
            padding: 24px;
            margin-bottom: 24px;
            box-shadow: var(--shadow-card);
        }
        .invoice-bank h3 {
            font-family: 'Playfair Display', Georgia, serif;
            font-size: 1.25rem;
            color: var(--color-heading);
            margin-bottom: 16px;
        }
        .bank-field {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
            border-bottom: 1px solid var(--color-border-strong);
            font-size: 0.9rem;
        }
        .bank-field .label { color: var(--color-text-muted); font-weight: 500; }
        .bank-field .value { color: var(--color-text-main); font-weight: 600; font-family: 'Playfair Display', Georgia, serif; }
        .proof-upload-card {
            background: var(--color-bg-main);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-lg);
            padding: 24px;
            margin-bottom: 24px;
            box-shadow: var(--shadow-card);
            display: none;
        }
        .proof-upload-card.visible {
            display: block;
        }
        .waiting-screen {
            text-align: center;
            padding: 80px 24px;
            max-width: 520px;
            margin: 0 auto;
            background: var(--color-bg-main);
            border: 1px solid var(--color-border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-card);
            display: none;
        }
        .waiting-screen.visible {
            display: block;
        }
        .waiting-icon {
            width: 64px; height: 64px;
            border-radius: 50%;
            border: 2px solid var(--color-gold);
            display: inline-flex; align-items: center; justify-content: center;
            margin-bottom: 24px;
            color: var(--color-gold);
            font-size: 32px;
        }
        .whatsapp-btn {
            width: 100%;
            padding: 16px;
            border: none;
            border-radius: var(--radius-lg);
            background: #25D366;
            color: #ffffff;
            font-size: 1rem; font-weight: 800;
            cursor: pointer;
            display: inline-flex; align-items: center; justify-content: center; gap: 10px;
            margin-top: 16px;
            transition: all 0.2s;
        }
        .whatsapp-btn:hover {
            background: #128C7E;
            transform: translateY(-2px);
        }
        .status-approved {
            color: var(--color-success);
            font-weight: 800;
        }
        .status-rejected {
            color: var(--color-success);
            font-weight: 800;
        }
        @media (max-width: 880px) {
            .container { padding: 0 16px; }
            .payment-card { padding: 16px; }
            .invoice-card { padding: 16px; }
        }
        @media (max-width: 520px) {
            .section-title { font-size: 1.5rem; }
            .btn-pay, .btn-back, .btn-download-invoice { padding: 12px; font-size: 0.9rem; }
            .method-btn { font-size: 0.75rem; padding: 10px; gap: 4px; }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="warning-banner">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M13 16h-1l-4-4 4-4m3 12l4-4m-4 4L9 6m3 12v-4" />
            </svg>
            Ce lien de paiement est utilisable plusieurs fois jusqu'à son expiration (3 heures).
        </div>

        <div class="section-header">
            <h1 class="section-title">Paiement — Domiciliation <em>FEDPAWA</em></h1>
            <p class="section-sub">Réglez votre abonnement en toute sécurité via virement bancaire ou Mobile Money.</p>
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
                    Votre paiement a été effectué avec succès.
                </p>
                <div class="transaction-id">
                    <span class="label">Transaction</span>
                    <span class="value">{{ $paymentTransactionId }}</span>
                </div>
                <button type="button" class="btn-download-invoice" onclick="window.location.href='{{ config('app.url', 'https://www.fedpawa.com') }}/api/payment/{{ $token }}/download-invoice'">
                    📄 Télécharger la facture
                </button>
                <button type="button" class="btn-pay" style="margin-top: 16px;" onclick="window.location.href='{{ config('app.url', 'https://www.fedpawa.com') }}/souscription/signature-paiement?token={{ $flowToken ?? $token }}'">
                    Procéder à la signature
                </button>
            </div>
        @else
            <!-- Carte facture affichée avant le formulaire, style référence -->
            <div class="invoice-card">
                <div class="invoice-header">
                    <div class="invoice-brand">FEDPAWA</div>
                    <div class="invoice-doc-type">Facture Proforma</div>
                </div>
                <div class="invoice-details">
                    <div class="invoice-field">
                        <span class="label">Numéro</span>
                        <span class="value">FAC-{{ $flowToken ?? $token }}</span>
                    </div>
                    <div class="invoice-field">
                        <span class="label">Service</span>
                        <span class="value">Domiciliation</span>
                    </div>
                    <div class="invoice-field">
                        <span class="label">Montant</span>
                        <span class="value">{{ $montant }}</span>
                    </div>
                    <div class="invoice-field">
                        <span class="label">Statut</span>
                        <span class="badge pending">En attente de paiement</span>
                    </div>
                </div>
                <div class="invoice-total">
                    <span class="label">Total à payer</span>
                    <span class="value">{{ $montant }}</span>
                </div>
                <div class="invoice-footer">
                    <p class="small">FEDPAWA CORPORATE SOLUTIONS SARL — NIU: M09261890362B — RCCM: CM-DLA-01-2026-B13-00767</p>
                </div>
            </div>

            <p class="intro amount-line">
                Paiement de <strong id="montant-affiche">{{ $montant }}</strong> pour votre dossier de domiciliation.
            </p>
            <p class="intro">
                Choisissez votre moyen de paiement et validez.
            </p>

            <!-- Toggle Mobile Money / Virement bancaire -->
            <div class="payment-method-toggle">
                <button type="button" class="method-btn active" id="method-mtn" onclick="selectMethod('mtn')">
                    <svg class="method-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>
                    </svg>
                    Mobile Money
                </button>
                <button type="button" class="method-btn" id="method-virement" onclick="selectMethod('virement')">
                    <svg class="method-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="11" width="18" height="11" rx="2" />
                        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                    </svg>
                    Virement bancaire
                </button>
            </div>

            <div class="payment-card">
                <div id="error" class="alert-error"></div>
                <div id="success" class="alert-success"></div>

                <!-- ÉTAPE MOBILE MONEY -->
                <div id="section-mobile-money">
                    <form id="form-pay">
                        <div class="form-group">
                            <label class="form-label" for="telephone">
                                Numéro de téléphone <span class="req">*</span>
                            </label>
                            <div class="input-wrap">
                                <svg class="paiement-input-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>
                                </svg>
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
                </div>

                <!-- ÉTAPE VIREMENT BANCAIRE -->
                <div id="section-virement" style="display: none;">
                    <!-- ÉTAPE 1 : Infos bancaires -->
                    <div class="invoice-bank">
                        <h3>🏦 Informations bancaires — FEDPAWA</h3>
                        <div class="bank-field">
                            <span class="label">Titulaire du compte</span>
                            <span class="value" id="bank-titulaire">—</span>
                        </div>
                        <div class="bank-field">
                            <span class="label">Numéro de compte / IBAN</span>
                            <span class="value" id="bank-compte">—</span>
                        </div>
                        <div class="bank-field">
                            <span class="label">Code BIC / SWIFT</span>
                            <span class="value" id="bank-bic">—</span>
                        </div>
                        <div class="bank-field">
                            <span class="label">Nom de la banque</span>
                            <span class="value" id="bank-nom">—</span>
                        </div>
                        <div class="bank-field">
                            <span class="label">Devise du compte</span>
                            <span class="value" id="bank-devise">XAF</span>
                        </div>
                        <div class="bank-field">
                            <span class="label">Montant à payer</span>
                            <span class="value" id="bank-montant">{{ $montant }}</span>
                        </div>
                    </div>

                    <p class="intro" style="text-align: center; margin-bottom: 16px;">
                        <strong>Étape 2 :</strong> Effectuez le virement hors application, depuis votre application bancaire.
                    </p>

                    <!-- ÉTAPE 3 : Upload preuve + infos authentification -->
                    <div class="proof-upload-card" id="proof-upload-card">
                        <h4 style="font-family:'Playfair Display',Georgia,serif; font-size:1.1rem; color:var(--color-primary); margin-bottom:16px;">
                            📄 Déclarez votre virement
                        </h4>
                        <form id="form-preuve" style="display:flex; flex-direction:column; gap:14px;">
                            <div class="form-group">
                                <label class="form-label" for="preuve">
                                    Preuve de virement (screenshot ou reçu PDF) <span class="req">*</span>
                                </label>
                                <input type="file" id="preuve" name="preuve" accept="image/*,.pdf" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="titulaire_compte">
                                    Nom complet du titulaire du compte émetteur <span class="req">*</span>
                                </label>
                                <input type="text" id="titulaire_compte" name="titulaire_compte"
                                       placeholder="Nom et prénom du titulaire" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="banque_origine">
                                    Nom de la banque émettrice <span class="req">*</span>
                                </label>
                                <input type="text" id="banque_origine" name="banque_origine"
                                       placeholder="Nom de votre banque" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="derniers_chiffres_compte">
                                    4 derniers chiffres du compte / IBAN émetteur <span class="req">*</span>
                                </label>
                                <input type="text" id="derniers_chiffres_compte" name="derniers_chiffres_compte"
                                       placeholder="XXXX" maxlength="4" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="reference_transaction">
                                    Référence de transaction / Trace ID <span class="req">*</span>
                                </label>
                                <input type="text" id="reference_transaction" name="reference_transaction"
                                       placeholder="Référence du virement" required>
                            </div>
                            <button type="submit" id="btn-upload-preuve" class="btn-pay">
                                Envoyer la preuve de virement
                            </button>
                            <p class="demande-retrait" style="margin-top:12px; font-size:0.75rem;">
                                Votre preuve sera vérifiée par notre équipe. Vous recevrez une confirmation par e-mail.
                            </p>
                        </form>
                    </div>

                    <!-- ÉTAPE 4 : Écran d'attente -->
                    <div class="waiting-screen" id="waiting-screen">
                        <div class="waiting-icon">⏳</div>
                        <h2 style="font-family:'Playfair Display',Georgia,serif; font-size:1.4rem; color:var(--color-primary); margin-bottom:12px;">
                            En attente de confirmation
                        </h2>
                        <p class="success-text" style="margin-bottom:24px;">
                            Votre preuve de virement a été transmise. Nous vérifions les informations et reviendrons vers vous sous peu.
                        </p>
                        <p class="status-approved" id="status-msg" style="margin-bottom:16px;"></p>
                        <a href="https://wa.me/237672039863" class="whatsapp-btn" target="_blank">
                            💬 Contacter le support via WhatsApp
                        </a>
                    </div>
                </div>
            </div>
        @endif
    </div>

    <script>
        // Sélection du moyen de paiement
        let selectedMethod = 'mtn';

        function selectMethod(method) {
            selectedMethod = method;
            document.querySelectorAll('.method-btn').forEach(btn => {
                btn.classList.remove('active');
            });
            document.getElementById('method-' + method).classList.add('active');

            document.getElementById('section-mobile-money').style.display =
                method === 'mtn' ? 'block' : 'none';
            document.getElementById('section-virement').style.display =
                method === 'virement' ? 'block' : 'none';
        }

        // Soumission paiement Mobile Money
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
                const res = await fetch('/payment/' + '{{ $token }}' + '/pay', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        phone: normalized,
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

        // Upload preuve de virement
        document.getElementById('form-preuve').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = document.getElementById('btn-upload-preuve');
            const errorDiv = document.getElementById('error');
            const successDiv = document.getElementById('success');

            errorDiv.style.display = 'none';
            errorDiv.textContent = '';
            successDiv.style.display = 'none';
            btn.disabled = true;
            btn.textContent = 'Envoi en cours…';

            const formData = new FormData(document.getElementById('form-preuve'));

            try {
                const res = await fetch('/payment/' + '{{ $token }}' + '/paiement-virement/preuve', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                    },
                    body: formData,
                });

                const data = await res.json();

                if (!res.ok) {
                    errorDiv.textContent = data.error || 'Erreur lors de l\'envoi de la preuve.';
                    errorDiv.style.display = 'block';
                    btn.disabled = false;
                    btn.textContent = 'Envoyer la preuve de virement';
                    return;
                }

                // Passer à l'étape 4 : écran d'attente
                document.getElementById('proof-upload-card').style.display = 'none';
                document.getElementById('waiting-screen').classList.add('visible');

                btn.disabled = false;
                btn.textContent = 'Envoyer la preuve de virement';

            } catch (err) {
                errorDiv.textContent = 'Erreur de connexion. Réessayez.';
                errorDiv.style.display = 'block';
                btn.disabled = false;
                btn.textContent = 'Envoyer la preuve de virement';
            }
        });

        // Charger les infos bancaires quand on sélectionne le virement
        document.addEventListener('DOMContentLoaded', function() {
            fetch('/payment/' + '{{ $token }}' + '/paiement-virement/init', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({
                    montant: '{{ $montant }}',
                    devise: 'XAF',
                }),
            }).then(res => res.json()).then(data => {
                if (data.infos_bancaires) {
                    document.getElementById('bank-titulaire').textContent = data.infos_bancaires.nom_titulaire;
                    document.getElementById('bank-compte').textContent = data.infos_bancaires.numero_compte;
                    document.getElementById('bank-bic').textContent = data.infos_bancaires.bic_swift;
                    document.getElementById('bank-nom').textContent = data.infos_bancaires.nom_banque;
                    document.getElementById('bank-devise').textContent = data.infos_bancaires.devise;
                    document.getElementById('bank-montant').textContent = data.montant;
                }
            }).catch(err => {
                console.warn('Impossible de charger les infos bancaires:', err);
            });
        });
    </script>
</body>
</html>
