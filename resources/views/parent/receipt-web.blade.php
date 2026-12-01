<!DOCTYPE html>
<html lang="ms">
<head>
    @php
        $title = 'Resit Bayaran | Portal Sumbangan PIBG '.\App\Models\SiteSetting::schoolName().'';
    @endphp
    @include('partials.head')
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #f4f4f5; color: #18181b; }
        .topbar { background: #ffffff; border-bottom: 1px solid #e4e4e7; }
        .topbar-inner { width: min(100%, 980px); margin: 0 auto; padding: 12px 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px; }
        .brand { display: flex; align-items: center; gap: 10px; color: #14532d; text-decoration: none; }
        .brand img { width: 40px; height: 40px; border-radius: 999px; border: 1px solid #d4d4d8; background: #fff; padding: 3px; }
        .brand-title { margin: 0; font-size: 12px; letter-spacing: .12em; text-transform: uppercase; color: #52525b; }
        .brand-sub { margin: 2px 0 0; font-size: 17px; font-weight: 700; color: #14532d; }
        .back-link { border: 1px solid #d4d4d8; border-radius: 10px; padding: 8px 12px; font-size: 13px; font-weight: 600; text-decoration: none; color: #1f2937; background: #fff; }
        .back-link:hover { background: #f9fafb; }
        main { min-height: calc(100vh - 68px); display: flex; align-items: center; justify-content: center; padding: 24px; }
        .card { width: min(100%, 900px); background: #fff; border-radius: 24px; overflow: hidden; box-shadow: 0 20px 60px rgba(24, 24, 27, 0.12); }
        .hero { background: #14532d; color: #fff; padding: 28px 32px; }
        .hero p { margin: 0; }
        .meta { color: rgba(255, 255, 255, 0.7); font-size: 12px; text-transform: uppercase; letter-spacing: 0.18em; }
        .title { margin-top: 8px; font-size: 30px; font-weight: 700; }
        .sub { margin-top: 8px; font-size: 14px; color: rgba(255, 255, 255, 0.8); }
        .grid { display: grid; gap: 24px; padding: 32px; }
        .cols { display: grid; gap: 20px; }
        .label { font-size: 12px; text-transform: uppercase; letter-spacing: 0.14em; color: #71717a; font-weight: 700; }
        .value { margin-top: 8px; font-size: 18px; font-weight: 600; color: #18181b; }
        .muted { margin-top: 4px; font-size: 14px; color: #52525b; }
        .amount { border-radius: 18px; background: #ecfdf5; padding: 20px; }
        .amount .value { font-size: 38px; color: #047857; }
        .breakdown { display: grid; gap: 10px; }
        .breakdown-row { display: flex; align-items: center; justify-content: space-between; gap: 14px; border: 1px solid #e4e4e7; border-radius: 14px; background: #fafafa; padding: 12px 14px; }
        .breakdown-row strong { font-size: 16px; color: #111827; }
        .breakdown-row--accent { border-color: #bbf7d0; background: #f0fdf4; }
        .breakdown-row--accent strong { color: #047857; }
        .actions { margin-top: 16px; display: flex; flex-wrap: wrap; gap: 8px; }
        .wa-btn { display: inline-flex; align-items: center; justify-content: center; border-radius: 10px; padding: 10px 14px; font-size: 13px; font-weight: 700; text-decoration: none; border: 1px solid #22c55e; color: #166534; background: #ecfdf5; cursor: pointer; }
        .wa-btn:hover { background: #dcfce7; }
        .share-status { margin-top: 12px; border-radius: 14px; border: 1px solid #d4d4d8; background: #fafafa; padding: 12px 14px; font-size: 13px; color: #3f3f46; }
        .share-flash { margin-top: 10px; border-radius: 14px; border: 1px solid #bbf7d0; background: #f0fdf4; padding: 12px 14px; font-size: 13px; color: #166534; display: none; }
        .share-flash.error { border-color: #fecdd3; background: #fff1f2; color: #be123c; }
        .modal-backdrop { position: fixed; inset: 0; background: rgba(24, 24, 27, 0.45); display: none; align-items: center; justify-content: center; padding: 18px; z-index: 50; }
        .modal-card { width: min(100%, 460px); background: #fff; border-radius: 22px; border: 1px solid #e4e4e7; box-shadow: 0 30px 70px rgba(24, 24, 27, 0.2); padding: 22px; }
        .modal-actions { margin-top: 18px; display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; }
        .ghost-btn { display: inline-flex; align-items: center; justify-content: center; border-radius: 10px; padding: 10px 14px; font-size: 13px; font-weight: 700; border: 1px solid #d4d4d8; color: #3f3f46; background: #fff; cursor: pointer; }
        .children { display: grid; gap: 12px; }
        .child { border: 1px solid #e4e4e7; border-radius: 18px; background: #fafafa; padding: 14px 16px; }
        .child-name { font-size: 15px; font-weight: 700; color: #18181b; }
        .child-meta { margin-top: 4px; font-size: 12px; color: #71717a; }
        @media (min-width: 768px) { .cols { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    </style>

</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <a href="{{ $portalUrl ?? route('home') }}" class="brand">
                <img src="{{ $schoolLogoUrl ?? \App\Models\SiteSetting::schoolLogoUrl() }}" alt="Logo {{ \App\Models\SiteSetting::schoolName() }}">
                <div>
                    <p class="brand-title">Portal Rasmi</p>
                    <p class="brand-sub">Sumbangan PIBG {{ \App\Models\SiteSetting::schoolName() }}</p>
                </div>
            </a>
            <a href="{{ $backUrl ?? ($portalUrl ?? route('home')) }}" class="back-link">{{ $backLabel ?? 'Back to portal' }}</a>
        </div>
    </header>

    <main>
        <section class="card">
            <div class="hero">
                <p class="meta">Portal Sumbangan PIBG</p>
                <h1 class="title">Resit Bayaran</h1>
                <p class="sub">Rujukan {{ $transaction->receipt_uuid }}</p>
                @if (\App\Models\SiteSetting::contactEmail())
                    <p class="sub">{{ \App\Models\SiteSetting::contactEmail() }}</p>
                @endif
            </div>

            <div class="grid">
                @unless ($isPublicReceipt ?? true)
                    <div class="actions">
                        @if (! empty($teacherNotificationShareUrl))
                            <button type="button" class="wa-btn" data-share-teacher-trigger>Kongsi Resit Kepada Guru Kelas</button>
                        @endif
                    </div>
                    @if (! empty($teacherNotificationSummary))
                        <div class="share-status" data-share-teacher-status>{{ $teacherNotificationSummary['label'] }}</div>
                    @else
                        <div class="share-status" data-share-teacher-status style="display:none;"></div>
                    @endif
                    <div class="share-flash" data-share-teacher-flash></div>
                @endunless
                <div class="cols">
                    <div>
                        <p class="label">Kod keluarga</p>
                        <p class="value">{{ $transaction->familyBilling->family_code }}</p>
                    </div>
                    <div class="amount">
                        <p class="label">Jumlah</p>
                        <p class="value">RM {{ number_format($transaction->amount, 2) }}</p>
                    </div>
                    <div>
                        <p class="label">Order ID</p>
                        <p class="value">{{ $displayOrderId ?? $transaction->external_order_display }}</p>
                    </div>
                    <div>
                        <p class="label">Status</p>
                        <p class="value">{{ $receiptContext['payment_status_label'] ?? ucfirst($transaction->status) }}</p>
                    </div>
                    <div>
                        <p class="label">Maklumat pembayar</p>
                        <p class="muted">{{ $displayPayerEmail ?? ($transaction->payer_email ?: '-') }}</p>
                        <p class="muted">{{ $displayPayerPhone ?? ($transaction->payer_phone ?: '-') }}</p>
                    </div>
                    <div>
                        <p class="label">Invoice dan masa bayar</p>
                        <p class="muted">Invoice: {{ $displayInvoiceNo ?? ($transaction->provider_invoice_no ?: 'Belum dijana') }}</p>
                        <p class="muted">Bayar pada: {{ $transaction->paid_at?->format('d M Y H:i') ?: 'â€“' }}</p>
                    </div>
                </div>

                <div>
                    <p class="label">Pecahan bayaran</p>
                    <div class="breakdown" style="margin-top: 12px;">
                        <div class="breakdown-row">
                            <span>Sumbangan Dibayar</span>
                            <strong>RM {{ number_format((float) ($receiptContext['yuran_paid_this_transaction'] ?? 0), 2) }}</strong>
                        </div>
                        <div class="breakdown-row">
                            <span>Sumbangan Tambahan</span>
                            <strong>RM {{ number_format((float) ($receiptContext['donation_paid_this_transaction'] ?? 0), 2) }}</strong>
                        </div>
                        <div class="breakdown-row breakdown-row--accent">
                            <span>Jumlah Dibayar</span>
                            <strong>RM {{ number_format((float) ($receiptContext['transaction_amount'] ?? $transaction->amount), 2) }}</strong>
                        </div>
                        <div class="breakdown-row">
                            <span>Baki Sumbangan</span>
                            <strong>RM {{ number_format((float) ($receiptContext['remaining_balance'] ?? 0), 2) }}</strong>
                        </div>
                    </div>
                </div>

                @if (! empty($receiptContext['has_installment']))
                    <div class="cols" style="margin-top: 8px;">
                        <div>
                            <p class="label">Ansuran</p>
                            <p class="value">{{ $receiptContext['installment_label'] }}</p>
                            <p class="muted">Bayaran transaksi ini: RM {{ number_format((float) $receiptContext['transaction_amount'], 2) }}</p>
                        </div>
                        <div>
                            <p class="label">Ringkasan Bayaran</p>
                            <p class="muted">Jumlah dibayar: RM {{ number_format((float) ($receiptContext['total_paid_to_date'] ?? 0), 2) }}</p>
                            <p class="muted">Baki bayaran: RM {{ number_format((float) ($receiptContext['remaining_balance'] ?? 0), 2) }}</p>
                        </div>
                    </div>
                @endif

                <div>
                    <p class="label">Senarai anak</p>
                    <div class="children" style="margin-top: 12px;">
                        @foreach($familyChildren as $child)
                            <div class="child">
                                <div class="child-name">{{ $child->display_name ?? $child->full_name }}</div>
                                <div class="child-meta">{{ $child->class_name }}</div>
                                <div class="child-meta">No. Murid: {{ $child->display_student_no ?? $child->student_no }}</div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>
    </main>

    @if (! empty($teacherNotificationShareUrl))
        <div class="modal-backdrop" id="shareTeacherReceiptModal">
            <div class="modal-card">
                <p class="meta" style="color:#71717a;">Pengesahan</p>
                <h3 style="margin:8px 0 0; font-size:22px; color:#18181b;">Kongsi Resit Kepada Guru Kelas</h3>
                <p style="margin:14px 0 0; font-size:14px; color:#52525b; line-height:1.7;">
                    Makluman bayaran akan dihantar kepada guru kelas melalui WhatsApp.
                </p>
                <div class="modal-actions">
                    <button type="button" class="ghost-btn" data-share-teacher-close>Batal</button>
                    <button type="button" class="wa-btn" data-share-teacher-confirm data-url="{{ $teacherNotificationShareUrl }}">Ya, Hantar Kepada Guru</button>
                </div>
            </div>
        </div>
    @endif

    @if (! empty($teacherNotificationShareUrl))
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const modal = document.getElementById('shareTeacherReceiptModal');
                const trigger = document.querySelector('[data-share-teacher-trigger]');
                const closeButtons = document.querySelectorAll('[data-share-teacher-close]');
                const confirmButton = document.querySelector('[data-share-teacher-confirm]');
                const statusBox = document.querySelector('[data-share-teacher-status]');
                const flashBox = document.querySelector('[data-share-teacher-flash]');

                if (!modal || !trigger || !confirmButton) {
                    return;
                }

                const openModal = () => modal.style.display = 'flex';
                const closeModal = () => modal.style.display = 'none';

                trigger.addEventListener('click', openModal);
                closeButtons.forEach((button) => button.addEventListener('click', closeModal));
                modal.addEventListener('click', function (event) {
                    if (event.target === modal) {
                        closeModal();
                    }
                });

                confirmButton.addEventListener('click', async function () {
                    confirmButton.disabled = true;

                    try {
                        const response = await fetch(confirmButton.dataset.url, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                            },
                        });
                        const payload = await response.json();

                        flashBox.textContent = payload.message || 'Status penghantaran sedang dikemas kini.';
                        flashBox.style.display = 'block';
                        flashBox.classList.toggle('error', !payload.ok);

                        if (payload.status_label) {
                            statusBox.textContent = payload.status_label;
                            statusBox.style.display = 'block';
                        }

                        closeModal();
                    } catch (_error) {
                        flashBox.textContent = 'Makluman tidak dapat dihantar buat masa ini. Sila cuba lagi.';
                        flashBox.style.display = 'block';
                        flashBox.classList.add('error');
                    } finally {
                        confirmButton.disabled = false;
                    }
                });
            });
        </script>
    @endif

</body>
</html>
