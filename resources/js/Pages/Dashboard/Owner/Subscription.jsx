import { Head, Link, router } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowDownRight,
    ArrowRight,
    BadgeCheck,
    CalendarClock,
    Check,
    CircleDollarSign,
    CreditCard,
    ExternalLink,
    FileText,
    LoaderCircle,
    RefreshCw,
    ShieldCheck,
    Sparkles,
    Store,
    XCircle,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import OwnerButton from '@/Components/Owner/OwnerButton';
import OwnerModal from '@/Components/Owner/OwnerModal';
import OwnerPageHeader from '@/Components/Owner/OwnerPageHeader';
import OwnerSidebar from '@/Components/Owner/OwnerSidebar';
import OwnerLayout from '@/Layouts/OwnerLayout';
import { jsonRequest } from '@/utils/jsonRequest';

const statusLabels = {
    pending_payment: 'Menunggu pembayaran',
    trialing: 'Masa trial',
    active: 'Aktif',
    past_due: 'Masa tenggang',
    expired: 'Berakhir',
    canceled: 'Dibatalkan',
};

const invoiceStatusLabels = {
    issued: 'Menunggu pembayaran',
    paid: 'Dibayar',
    expired: 'Kedaluwarsa',
    voided: 'Dibatalkan',
    reconciliation_required: 'Perlu rekonsiliasi',
};

const paymentStatusLabels = {
    creating: 'Menyiapkan pembayaran',
    pending: 'Menunggu pembayaran',
    successful: 'Berhasil terverifikasi',
    failed: 'Gagal',
    expired: 'Kedaluwarsa',
    canceled: 'Dibatalkan',
    reconciliation_required: 'Perlu rekonsiliasi',
    refunded: 'Dikembalikan',
    partially_refunded: 'Pengembalian sebagian',
};

const applicationStatusLabels = {
    pending: 'Menunggu penerapan ke subscription',
    applied: 'Sudah diterapkan',
    reconciliation_required: 'Perlu rekonsiliasi',
};

const featureRolloutMessages = {
    entitlements_temporarily_unavailable: 'Manfaat premium belum diluncurkan.',
    feature_temporarily_unavailable: 'Manfaat ini belum diluncurkan.',
    subscription_required: 'Subscription efektif diperlukan.',
    subscription_not_effective: 'Subscription belum efektif.',
    trial_not_effective: 'Manfaat trial belum tersedia.',
    feature_not_included: 'Manfaat ini tidak termasuk paket efektif.',
};

const trialReasonMessages = {
    trial_rollout_disabled: 'Program trial belum dibuka.',
    trial_already_used: 'Gerai ini sudah menggunakan trial sebelumnya.',
    subscription_exists: 'Gerai sudah memiliki subscription.',
    cafe_not_eligible: 'Gerai belum memenuhi persyaratan trial.',
    owner_not_eligible: 'Akun owner belum memenuhi persyaratan trial.',
    owner_inactive: 'Akun owner tidak aktif.',
    owner_unverified: 'Verifikasi email owner diperlukan.',
    cafe_not_approved: 'Gerai harus disetujui terlebih dahulu.',
    subscription_required: 'Gerai belum memenuhi persyaratan trial.',
};

const invoiceAvailabilityMessages = {
    billing_unavailable: 'Billing belum tersedia. Tidak ada tagihan yang dibuat.',
    payment_environment_unavailable: 'Lingkungan pembayaran belum diotorisasi.',
    tax_configuration_required: 'Pembuatan invoice menunggu konfigurasi tarif pajak yang sah.',
    payment_gateway_unavailable: 'Gateway pembayaran belum dikonfigurasi.',
};

const paidApplicationPending = (invoice) => invoice?.latestPayment?.status === 'successful'
    && invoice.latestPayment.applicationStatus !== 'applied';

function formatRupiah(amount) {
    if (!/^[0-9]+$/.test(String(amount ?? ''))) {
        return 'Nominal tidak tersedia';
    }

    return `Rp${new Intl.NumberFormat('id-ID').format(BigInt(amount))}`;
}

function formatDate(value, timezone = 'Asia/Jakarta', withTime = true) {
    if (!value) {
        return '—';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    return new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'medium',
        ...(withTime && { timeStyle: 'short' }),
        timeZone: timezone,
    }).format(date);
}

function idempotencyKey(prefix) {
    const value = window.crypto?.randomUUID?.()
        ?? `${Date.now()}-${Array.from(window.crypto.getRandomValues(new Uint32Array(3))).join('-')}`;

    return `${prefix}-${value}`.slice(0, 100);
}

function safeCheckoutUrl(value) {
    if (!value) {
        return null;
    }

    try {
        const url = new URL(value);
        const allowedHosts = ['app.midtrans.com', 'app.sandbox.midtrans.com'];

        return url.protocol === 'https:' && allowedHosts.includes(url.hostname) ? url.href : null;
    } catch {
        return null;
    }
}

function invoiceMatchesCycle(invoice, planSlug, interval, periodStartsAt) {
    if (!invoice || invoice.plan?.slug !== planSlug || invoice.plan?.interval !== interval || !periodStartsAt || !invoice.periodStartsAt) {
        return false;
    }

    const invoicePeriodStart = new Date(invoice.periodStartsAt).getTime();
    const expectedPeriodStart = new Date(periodStartsAt).getTime();

    return Number.isFinite(invoicePeriodStart)
        && Number.isFinite(expectedPeriodStart)
        && invoicePeriodStart === expectedPeriodStart;
}

function StatusBadge({ status, label }) {
    const tone = {
        active: 'bg-emerald-50 text-emerald-800 ring-emerald-700/15',
        successful: 'bg-emerald-50 text-emerald-800 ring-emerald-700/15',
        paid: 'bg-emerald-50 text-emerald-800 ring-emerald-700/15',
        trialing: 'bg-sky-50 text-sky-800 ring-sky-700/15',
        past_due: 'bg-amber-50 text-amber-900 ring-amber-700/15',
        pending: 'bg-amber-50 text-amber-900 ring-amber-700/15',
        pending_payment: 'bg-amber-50 text-amber-900 ring-amber-700/15',
        issued: 'bg-amber-50 text-amber-900 ring-amber-700/15',
        reconciliation_required: 'bg-orange-50 text-orange-900 ring-orange-700/15',
        expired: 'bg-stone-100 text-stone-700 ring-stone-500/15',
        canceled: 'bg-stone-100 text-stone-700 ring-stone-500/15',
        voided: 'bg-stone-100 text-stone-700 ring-stone-500/15',
        failed: 'bg-rose-50 text-rose-800 ring-rose-700/15',
    }[status] ?? 'bg-stone-100 text-stone-700 ring-stone-500/15';

    return (
        <span className={`inline-flex items-center rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 ring-inset ${tone}`}>
            {label ?? statusLabels[status] ?? status ?? 'Tidak tersedia'}
        </span>
    );
}

function InfoTile({ icon: Icon, label, value, detail }) {
    return (
        <div className="rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/3">
            <div className="flex items-center gap-2 text-[#77727F]">
                <Icon aria-hidden="true" className="h-4 w-4 text-[#8D4B00]" />
                <span className="text-[11px] font-semibold">{label}</span>
            </div>
            <p className="mt-3 text-[16px] font-bold tracking-tight text-[#231F2B]">{value}</p>
            {detail && <p className="mt-1 text-[11px] leading-5 text-[#77727F]">{detail}</p>}
        </div>
    );
}

function Pagination({ pagination, onChange, label }) {
    if (!pagination || pagination.last_page <= 1) {
        return null;
    }

    return (
        <nav className="mt-4 flex items-center justify-between gap-3" aria-label={`Pagination ${label}`}>
            <p className="text-xs text-[#6F6A78]">
                Halaman {pagination.current_page} dari {pagination.last_page}
            </p>
            <div className="flex gap-2">
                <OwnerButton size="sm" disabled={pagination.current_page <= 1} onClick={() => onChange(pagination.current_page - 1)}>
                    Sebelumnya
                </OwnerButton>
                <OwnerButton size="sm" disabled={pagination.current_page >= pagination.last_page} onClick={() => onChange(pagination.current_page + 1)}>
                    Berikutnya
                </OwnerButton>
            </div>
        </nav>
    );
}

function EmptyHistory({ title, description }) {
    return (
        <div className="rounded-xl border border-dashed border-[#D9DCE8] px-5 py-9 text-center">
            <FileText aria-hidden="true" className="mx-auto h-6 w-6 text-[#9A95A2]" />
            <h3 className="mt-3 text-sm font-semibold text-[#34303A]">{title}</h3>
            <p className="mx-auto mt-1 max-w-md text-xs leading-5 text-[#77727F]">{description}</p>
        </div>
    );
}

export default function Subscription({
    cafe = null,
    subscription = null,
    trial = {},
    entitlements = null,
    promotions = {},
    plans = [],
    billing = {},
    latestInvoice = null,
    latestVerifiedPayment = null,
    displayTimezone = 'Asia/Jakarta',
}) {
    const [annual, setAnnual] = useState(false);
    const [paymentMethod, setPaymentMethod] = useState('qris');
    const [invoice, setInvoice] = useState(latestInvoice);
    const [paymentAttempt, setPaymentAttempt] = useState(latestInvoice?.latestPayment ?? null);
    const [invoiceStatusFilter, setInvoiceStatusFilter] = useState('');
    const [paymentStatusFilter, setPaymentStatusFilter] = useState('');
    const [invoiceFrom, setInvoiceFrom] = useState('');
    const [invoiceTo, setInvoiceTo] = useState('');
    const [paymentFrom, setPaymentFrom] = useState('');
    const [paymentTo, setPaymentTo] = useState('');
    const [invoicePage, setInvoicePage] = useState(null);
    const [paymentPage, setPaymentPage] = useState(null);
    const [invoiceLoading, setInvoiceLoading] = useState(true);
    const [paymentLoading, setPaymentLoading] = useState(true);
    const [historyError, setHistoryError] = useState('');
    const [actionBusy, setActionBusy] = useState(false);
    const [invoiceBusy, setInvoiceBusy] = useState(false);
    const [paymentBusy, setPaymentBusy] = useState(false);
    const [manualPayment, setManualPayment] = useState(null);
    const [manualPaymentBusy, setManualPaymentBusy] = useState(false);
    const [manualPaymentError, setManualPaymentError] = useState('');
    const [detailLoadingId, setDetailLoadingId] = useState(null);
    const [notice, setNotice] = useState('');
    const [actionError, setActionError] = useState('');
    const [confirmAction, setConfirmAction] = useState(null);

    useEffect(() => {
        setInvoice(latestInvoice);
        setPaymentAttempt(latestInvoice?.latestPayment ?? null);
    }, [latestInvoice]);

    const loadInvoices = useCallback(async (page = 1, signal) => {
        setInvoiceLoading(true);
        setHistoryError('');
        try {
            const result = await jsonRequest('owner.subscription.invoices.index', {
                params: {
                    page,
                    ...(invoiceStatusFilter && { status: invoiceStatusFilter }),
                    ...(invoiceFrom && { from: invoiceFrom }),
                    ...(invoiceTo && { to: invoiceTo }),
                },
                signal,
            });
            setInvoicePage(result);
        } catch (failure) {
            if (failure.name !== 'AbortError') {
                setHistoryError(failure.message || 'Riwayat invoice belum dapat dimuat.');
            }
        } finally {
            setInvoiceLoading(false);
        }
    }, [invoiceStatusFilter, invoiceFrom, invoiceTo]);

    const loadPayments = useCallback(async (page = 1, signal) => {
        setPaymentLoading(true);
        setHistoryError('');
        try {
            const result = await jsonRequest('owner.subscription.payments.index', {
                params: {
                    page,
                    ...(paymentStatusFilter && { status: paymentStatusFilter }),
                    ...(paymentFrom && { from: paymentFrom }),
                    ...(paymentTo && { to: paymentTo }),
                },
                signal,
            });
            setPaymentPage(result);
        } catch (failure) {
            if (failure.name !== 'AbortError') {
                setHistoryError(failure.message || 'Riwayat pembayaran belum dapat dimuat.');
            }
        } finally {
            setPaymentLoading(false);
        }
    }, [paymentStatusFilter, paymentFrom, paymentTo]);

    useEffect(() => {
        const controller = new AbortController();
        loadInvoices(1, controller.signal);
        return () => controller.abort();
    }, [loadInvoices]);

    useEffect(() => {
        const controller = new AbortController();
        loadPayments(1, controller.signal);
        return () => controller.abort();
    }, [loadPayments]);

    const featureRows = useMemo(() => {
        const rows = new Map();
        plans.forEach((plan) => plan.features?.forEach((feature) => rows.set(feature.code, feature.label)));
        return [...rows.entries()];
    }, [plans]);

    const effectivePlan = subscription?.effectivePlan ?? null;
    const lastPlan = subscription?.lastPlan ?? null;
    const status = subscription?.status ?? null;
    const currentPlanCatalog = plans.find((plan) => plan.slug === (effectivePlan?.slug ?? lastPlan?.slug));
    const renewalPossible = ['active', 'past_due'].includes(status)
        && subscription?.renewalEligible
        && !subscription?.cancellationScheduled;
    const isTrial = status === 'trialing';
    const canScheduleCancellation = status === 'active'
        && !subscription?.cancellationScheduled
        && !subscription?.scheduledDowngrade;
    const activeInvoice = invoice ?? latestInvoice;
    const activePayment = paymentAttempt ?? activeInvoice?.latestPayment ?? null;
    const safeCheckout = safeCheckoutUrl(activePayment?.checkoutUrl);

    const planAction = (plan, interval) => {
        const visibleInvoice = invoice ?? latestInvoice;
        if (!cafe) {
            return { type: 'disabled', reason: 'Gerai belum tersedia.' };
        }

        if (!effectivePlan) {
            if (status === 'trialing') {
                return { type: 'disabled', reason: 'Invoice konversi belum tersedia sebelum trial berakhir.' };
            }
            if (status === 'pending_payment' && visibleInvoice) {
                if (visibleInvoice.plan?.slug === plan.slug
                    && visibleInvoice.plan?.interval === interval
                    && ['issued', 'paid', 'reconciliation_required'].includes(visibleInvoice.status)) {
                    if (visibleInvoice.status === 'issued') {
                        return { type: 'invoice-detail', label: 'Lihat invoice awal', invoiceId: visibleInvoice.id };
                    }

                    return { type: 'disabled', reason: paidApplicationPending(visibleInvoice)
                        ? 'Pembayaran awal sudah terverifikasi dan menunggu penerapan.'
                        : 'Invoice awal sudah diproses; periksa status sebelum membuat permintaan lain.' };
                }

                if (['issued', 'paid', 'reconciliation_required'].includes(visibleInvoice.status)) {
                    return { type: 'disabled', reason: 'Selesaikan atau tunggu invoice awal yang sedang diproses.' };
                }
            }
            return billing.invoiceEnabled
                ? { type: 'invoice', label: 'Buat invoice' }
                : { type: 'disabled', reason: invoiceAvailabilityMessages[billing.reason] ?? 'Billing belum tersedia.' };
        }

        if (!['active', 'past_due'].includes(status)) {
            return { type: 'disabled', reason: 'Perubahan paket belum tersedia untuk status ini.' };
        }

        if (subscription?.cancellationScheduled) {
            return { type: 'disabled', reason: 'Tarik jadwal pembatalan sebelum membuat perubahan paket.' };
        }

        const scheduledPlanChange = subscription?.scheduledDowngrade;
        const matchesScheduledPlanChange = scheduledPlanChange?.plan?.slug === plan.slug
            && scheduledPlanChange?.plan?.interval === interval;

        if (scheduledPlanChange && !matchesScheduledPlanChange) {
            return { type: 'disabled', reason: 'Batalkan perubahan terjadwal sebelum memilih paket atau interval lain.' };
        }

        if (plan.sortOrder < (currentPlanCatalog?.sortOrder ?? plan.sortOrder)
            && interval === effectivePlan.interval
            && !scheduledPlanChange) {
            return { type: 'downgrade', label: 'Jadwalkan downgrade' };
        }

        if (matchesScheduledPlanChange) {
            const cycleInvoiceMatches = invoiceMatchesCycle(
                visibleInvoice,
                plan.slug,
                interval,
                scheduledPlanChange.effectiveAt,
            );

            if (cycleInvoiceMatches && visibleInvoice.status === 'issued') {
                return { type: 'invoice-detail', label: 'Lihat invoice periode berikutnya', invoiceId: visibleInvoice.id };
            }

            if (cycleInvoiceMatches && (visibleInvoice.status === 'paid' || visibleInvoice.status === 'reconciliation_required')) {
                return { type: 'disabled', reason: paidApplicationPending(visibleInvoice)
                    ? 'Pembayaran sudah terverifikasi; paket baru menunggu periode efektif.'
                    : 'Invoice periode berikutnya sudah diproses; jangan membuat pembayaran kedua.' };
            }

            return billing.invoiceEnabled
                ? { type: 'invoice', label: cycleInvoiceMatches ? 'Terbitkan ulang invoice renewal' : 'Terbitkan invoice periode berikutnya' }
                : { type: 'disabled', reason: invoiceAvailabilityMessages[billing.reason] ?? 'Billing belum tersedia.' };
        }

        if (plan.sortOrder > (currentPlanCatalog?.sortOrder ?? plan.sortOrder)) {
            return billing.invoiceEnabled
                ? { type: 'invoice', label: 'Terbitkan invoice paket periode berikutnya' }
                : { type: 'disabled', reason: invoiceAvailabilityMessages[billing.reason] ?? 'Billing belum tersedia.' };
        }

        if (interval !== effectivePlan.interval) {
            return billing.invoiceEnabled
                ? { type: 'invoice', label: 'Terbitkan invoice untuk interval periode berikutnya' }
                : { type: 'disabled', reason: invoiceAvailabilityMessages[billing.reason] ?? 'Billing belum tersedia.' };
        }

        if (plan.sortOrder < (currentPlanCatalog?.sortOrder ?? plan.sortOrder)) {
            return { type: 'downgrade', label: 'Jadwalkan downgrade' };
        }

        if (subscription?.scheduledDowngrade) {
            return { type: 'disabled', reason: 'Batalkan downgrade terjadwal sebelum renewal.' };
        }

        if (!renewalPossible) {
            return { type: 'disabled', reason: 'Renewal belum tersedia untuk status ini.' };
        }

        const renewalInvoiceMatches = invoiceMatchesCycle(
            visibleInvoice,
            plan.slug,
            interval,
            subscription?.currentPeriodEndsAt,
        );

        if (renewalInvoiceMatches && visibleInvoice.status === 'issued') {
            return { type: 'invoice-detail', label: 'Lihat invoice renewal', invoiceId: visibleInvoice.id };
        }

        if (renewalInvoiceMatches && (visibleInvoice.status === 'paid' || visibleInvoice.status === 'reconciliation_required')) {
            return { type: 'disabled', reason: paidApplicationPending(visibleInvoice)
                ? 'Pembayaran renewal sudah terverifikasi dan menunggu penerapan backend.'
                : 'Invoice renewal sudah diproses; jangan membuat pembayaran kedua.' };
        }

        return billing.invoiceEnabled
            ? { type: 'invoice', label: status === 'past_due' ? 'Terbitkan invoice renewal' : 'Terbitkan invoice renewal' }
            : { type: 'disabled', reason: invoiceAvailabilityMessages[billing.reason] ?? 'Billing belum tersedia.' };
    };

    const issueInvoice = async (plan, interval) => {
        setInvoiceBusy(true);
        setManualPayment(null);
        setActionError('');
        setNotice('');
        try {
            const result = await jsonRequest('owner.subscription.invoices.store', {
                method: 'POST',
                data: {
                    plan_slug: plan.slug,
                    billing_interval: interval,
                    idempotency_key: idempotencyKey(`owner-${plan.slug}-${interval}`),
                },
            });
            setInvoice(result.invoice);
            setPaymentAttempt(result.invoice.latestPayment ?? null);
            setNotice(`Invoice ${result.invoice.invoiceNumber} dibuat dari harga katalog. Perubahan paket yang ditagihkan berlaku pada periode invoice setelah pembayaran terverifikasi; periksa snapshot dan masa berlakunya sebelum membayar.`);
            await loadInvoices(1);
            router.reload({ preserveScroll: true });
        } catch (failure) {
            setActionError(failure.message || 'Invoice belum dapat dibuat.');
        } finally {
            setInvoiceBusy(false);
        }
    };

    const startPayment = async () => {
        if (!activeInvoice?.id || !billing.paymentEnabled) {
            return;
        }

        setPaymentBusy(true);
        setActionError('');
        setNotice('');
        try {
            const result = await jsonRequest('owner.subscription.invoices.payments.store', {
                method: 'POST',
                params: { invoice: activeInvoice.id },
                data: {
                    payment_method: paymentMethod,
                    idempotency_key: idempotencyKey(`payment-${activeInvoice.id}`),
                },
            });
            const payment = result.payment;
            const normalized = {
                ...payment,
                method: payment.paymentMethod,
            };
            setPaymentAttempt(normalized);
            setInvoice((current) => current ? { ...current, latestPayment: normalized } : current);
            setNotice(payment.status === 'pending'
                ? 'Instruksi pembayaran berasal dari Midtrans. Status invoice akan berubah setelah verifikasi server.'
                : 'Status pembayaran belum final. Jangan membuat pembayaran lain sebelum status direkonsiliasi.');
            await loadPayments(1);
            router.reload({ preserveScroll: true });
        } catch (failure) {
            setActionError(failure.message || 'Pembayaran belum dapat dimulai. Periksa status invoice sebelum mencoba lagi.');
        } finally {
            setPaymentBusy(false);
        }
    };

    const loadManualPayment = async (invoiceId) => {
        setManualPaymentError('');
        try {
            const result = await jsonRequest('owner.subscription.invoices.manual-payment.show', { params: { invoice: invoiceId } });
            setManualPayment(result);
        } catch (failure) {
            setManualPaymentError(failure.message || 'Instruksi transfer manual belum tersedia.');
        }
    };

    const submitManualPayment = async (event) => {
        event.preventDefault();
        if (!activeInvoice?.id) return;
        const form = event.currentTarget;
        const data = new FormData(form);
        setManualPaymentBusy(true);
        setManualPaymentError('');
        try {
            const csrfCookie = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
            const response = await fetch(route('owner.subscription.invoices.manual-payment.store', { invoice: activeInvoice.id }, false), {
                method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', ...(csrfCookie && { 'X-XSRF-TOKEN': decodeURIComponent(csrfCookie) }) }, body: data,
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(Object.values(result.errors ?? {}).flat()[0] || result.message || 'Pengajuan belum dapat dikirim.');
            await loadManualPayment(activeInvoice.id);
            setNotice('Transfer dikirim dan menunggu verifikasi administrator. Invoice belum dibayar sampai verifikasi berhasil.');
            form.reset();
            await loadInvoices(1);
        } catch (failure) {
            setManualPaymentError(failure.message || 'Pengajuan belum dapat dikirim.');
        } finally {
            setManualPaymentBusy(false);
        }
    };

    const showInvoiceDetails = async (invoiceId) => {
        setDetailLoadingId(invoiceId);
        setManualPayment(null);
        setActionError('');
        try {
            const result = await jsonRequest('owner.subscription.invoices.show', { params: { invoice: invoiceId } });
            setInvoice(result.invoice);
            setPaymentAttempt(result.invoice.latestPayment ?? null);
            document.getElementById('invoice-panel-title')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (failure) {
            setActionError(failure.message || 'Detail invoice belum dapat dimuat.');
        } finally {
            setDetailLoadingId(null);
        }
    };

    const submitConfirmedAction = () => {
        if (!confirmAction) {
            return;
        }

        setActionBusy(true);
        setActionError('');
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setConfirmAction(null);
                setNotice(confirmAction.successMessage);
                router.reload({ preserveScroll: true });
            },
            onError: (errors) => setActionError(Object.values(errors ?? {}).flat()[0] ?? 'Perubahan belum dapat diproses.'),
            onFinish: () => setActionBusy(false),
        };

        if (confirmAction.type === 'cancel') {
            router.patch(route('owner.subscription.cancellation.schedule'), {}, options);
        } else if (confirmAction.type === 'withdraw-cancel') {
            router.delete(route('owner.subscription.cancellation.withdraw'), options);
        } else if (confirmAction.type === 'schedule-downgrade') {
            router.patch(route('owner.subscription.downgrade.schedule'), {
                plan: confirmAction.plan.slug,
                billing_interval: effectivePlan?.interval,
            }, options);
        } else if (confirmAction.type === 'cancel-downgrade') {
            router.delete(route('owner.subscription.downgrade.cancel'), options);
        } else if (confirmAction.type === 'trial') {
            router.post(route('owner.subscription.trial.start'), {}, options);
        }
    };

    const selectPlan = (plan, interval) => {
        const action = planAction(plan, interval);
        if (action.type === 'invoice') {
            issueInvoice(plan, interval);
        } else if (action.type === 'invoice-detail') {
            showInvoiceDetails(action.invoiceId);
        } else if (action.type === 'downgrade') {
            setConfirmAction({
                type: 'schedule-downgrade',
                plan,
                title: 'Jadwalkan perubahan paket?',
                description: `Paket ${plan.name} mulai berlaku pada akhir periode saat ini. Benefit paket sekarang tetap tersedia sampai tanggal efektif. Pilihan promosi juga divalidasi pada tanggal tersebut.`,
                successMessage: 'Perubahan paket dijadwalkan pada akhir periode.',
            });
        }
    };

    const invoiceRows = invoicePage?.data ?? [];
    const paymentRows = paymentPage?.data ?? [];

    return (
        <OwnerLayout>
            <Head title="Subscription & Billing" />
            <div id="subscription-billing" className="grid grid-cols-1 gap-5 lg:grid-cols-[260px_minmax(0,1fr)] lg:gap-7">
                <OwnerSidebar
                    branch={{
                        storeName: cafe?.name ?? 'Belum ada gerai',
                        area: cafe?.area ?? 'Informasi gerai belum tersedia',
                        tablesTotal: cafe?.tablesTotal ?? 0,
                        tablesOccupied: cafe?.tablesOccupied ?? 0,
                    }}
                    activeView="subscription"
                    onNavigate={(view) => window.location.assign(`/dashboard/owner?view=${encodeURIComponent(view)}`)}
                    onOpenOrders={() => window.location.assign('/dashboard/owner?view=bi#orders')}
                />

                <main className="min-w-0 space-y-5">
                    <OwnerPageHeader
                        eyebrow="Langganan gerai"
                        title="Subscription & Billing"
                        description="Kelola paket dan pantau penagihan gerai. Pembayaran gerai dan pendapatan CafeFinder tetap merupakan catatan yang terpisah."
                        badge={<span className="rounded-full bg-[#F2F6FF] px-2.5 py-1 text-[10px] font-semibold text-[#4A4C86]">IDR · {displayTimezone}</span>}
                    />

                    {notice && (
                        <div role="status" className="flex items-start gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm leading-5 text-emerald-900">
                            <Check aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0" />
                            <p>{notice}</p>
                        </div>
                    )}
                    {actionError && (
                        <div role="alert" className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm leading-5 text-rose-900">
                            <AlertCircle aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0" />
                            <p>{actionError}</p>
                        </div>
                    )}

                    {!cafe ? (
                        <section className="rounded-2xl border border-dashed border-[#D9DCE8] bg-white px-5 py-12 text-center shadow-sm shadow-[#20263A]/3">
                            <Store aria-hidden="true" className="mx-auto h-8 w-8 text-[#8D4B00]" />
                            <h2 className="mt-4 text-lg font-bold text-[#231F2B]">Gerai belum tersedia</h2>
                            <p className="mx-auto mt-2 max-w-xl text-sm leading-6 text-[#6F6A78]">
                                Subscription dikelola per gerai. Selesaikan onboarding gerai melalui proses CafeFinder yang berlaku terlebih dahulu. Halaman ini tidak membuat gerai atau subscription secara otomatis.
                            </p>
                        </section>
                    ) : (
                        <>
                            <section className="rounded-2xl border border-[#ECECF3] bg-white p-5 shadow-sm shadow-[#20263A]/3 sm:p-6">
                                <div className="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
                                    <div>
                                        <div className="flex flex-wrap items-center gap-2.5">
                                            <p className="text-[11px] font-semibold uppercase tracking-[0.13em] text-[#77727F]">Gerai</p>
                                            <StatusBadge status={cafe.verificationStatus === 'approved' ? 'active' : 'pending'} label={cafe.verificationStatus === 'approved' ? 'Terverifikasi' : 'Menunggu verifikasi'} />
                                            {cafe.suspended && <StatusBadge status="failed" label="Ditangguhkan" />}
                                            {cafe.archived && <StatusBadge status="expired" label="Diarsipkan" />}
                                        </div>
                                        <h2 className="mt-2 text-xl font-bold tracking-tight text-[#231F2B]">{cafe.name}</h2>
                                        <p className="mt-1 text-sm text-[#6F6A78]">{cafe.area || 'Area belum diatur'}</p>
                                    </div>
                                    <div className="flex items-center gap-2 rounded-xl border border-[#ECECF3] bg-[#FAFAFD] px-3 py-2 text-xs font-medium text-[#514C59]">
                                        <span className={`h-2 w-2 rounded-full ${cafe.isOpen ? 'bg-emerald-500' : 'bg-stone-400'}`} />
                                        Operasional {cafe.isOpen ? 'buka' : 'tutup'}
                                    </div>
                                </div>

                                <div className="mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                    <InfoTile icon={Sparkles} label="Paket efektif" value={effectivePlan?.name ?? (lastPlan?.name ? `Terakhir: ${lastPlan.name}` : 'Belum ada')} detail={effectivePlan ? `${effectivePlan.interval === 'annual' ? 'Tahunan' : 'Bulanan'} · ${formatRupiah(effectivePlan.amount)}` : 'Tidak dianggap sebagai paket Starter berbayar'} />
                                    <InfoTile icon={ShieldCheck} label="Status" value={status ? (statusLabels[status] ?? status) : 'Belum berlangganan'} detail={status === 'expired' || status === 'canceled' ? 'Status subscription tidak menangguhkan operasional gerai.' : 'Status dihitung oleh backend berdasarkan periode efektif.'} />
                                    <InfoTile icon={CalendarClock} label={isTrial ? 'Trial berakhir' : 'Periode saat ini berakhir'} value={formatDate(isTrial ? subscription?.trialEndsAt : subscription?.currentPeriodEndsAt, displayTimezone, false)} detail={isTrial ? `${subscription?.trialRemainingDays ?? 0} hari tersisa · tidak ada kartu kredit` : subscription?.cancellationScheduled ? 'Pembatalan efektif pada tanggal ini' : 'Waktu ditampilkan dalam zona Asia/Jakarta'} />
                                    <InfoTile icon={CreditCard} label="Slot promosi" value={`${promotions.usage ?? 0} / ${promotions.limit ?? 0}`} detail={promotions.reason ? featureRolloutMessages[promotions.reason] ?? 'Penempatan publik mengikuti eligibility gerai dan paket.' : 'Slot adalah eligibility, bukan jaminan tayang.'} />
                                </div>

                                {status === 'past_due' && (
                                    <div role="status" className="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950">
                                        Benefit paket sebelumnya berlaku sampai {formatDate(subscription?.graceEndsAt, displayTimezone)}. Renewal tetap manual; jangan membuat pembayaran kedua bila status pembayaran belum diketahui.
                                    </div>
                                )}
                                {status === 'trialing' && (
                                    <div role="status" className="mt-4 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-950">
                                        Trial Growth dimulai {formatDate(subscription?.trialStartsAt, displayTimezone)} dan berakhir {formatDate(subscription?.trialEndsAt, displayTimezone)}. Trial tidak membuat invoice dan tidak meminta kartu pembayaran.
                                    </div>
                                )}
                                {subscription?.cancellationScheduled && (
                                    <div className="mt-4 flex flex-col gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                        <p className="text-sm leading-5 text-amber-950">Pembatalan dijadwalkan pada {formatDate(subscription.cancellationAt, displayTimezone)}. Benefit aktif dipertahankan sampai waktu efektif; data dan histori gerai tidak dihapus.</p>
                                        <OwnerButton variant="secondary" disabled={actionBusy} onClick={() => setConfirmAction({ type: 'withdraw-cancel', title: 'Tarik pembatalan?', description: 'Subscription tetap berlanjut dan tidak ada pengembalian dana otomatis.', successMessage: 'Jadwal pembatalan ditarik.' })}>Tarik pembatalan</OwnerButton>
                                    </div>
                                )}
                                {subscription?.scheduledDowngrade && (
                                    <div className="mt-4 rounded-xl border border-[#E7E8F0] bg-[#FAFAFD] px-4 py-4">
                                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                            <div>
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <ArrowDownRight aria-hidden="true" className="h-4 w-4 text-[#8D4B00]" />
                                                    <h3 className="text-sm font-bold text-[#34303A]">Perubahan paket terjadwal ke {subscription.scheduledDowngrade.plan.name}</h3>
                                                    <StatusBadge status="pending" label="Efektif pada akhir periode" />
                                                </div>
                                                <p className="mt-2 text-xs leading-5 text-[#6F6A78]">
                                                    {formatDate(subscription.scheduledDowngrade.effectiveAt, displayTimezone)} · Paket dan benefit saat ini tetap berlaku sampai tanggal efektif.
                                                </p>
                                                {subscription.scheduledDowngrade.selectedPromotions?.length > 0 ? (
                                                    <p className="mt-2 text-xs text-[#514C59]">Promosi pilihan: {subscription.scheduledDowngrade.selectedPromotions.map((item) => item.title).filter(Boolean).join(', ')}</p>
                                                ) : (
                                                    <p className="mt-2 text-xs text-[#6F6A78]">Belum ada pilihan promosi tersimpan; sistem akan memakai fallback deterministik saat downgrade efektif.</p>
                                                )}
                                            </div>
                                            <div className="flex flex-wrap gap-2">
                                                <Link href={promotions.managementUrl ?? '/dashboard/owner?view=promotions'} className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-[#E2E5EF] bg-white px-3 text-[11.5px] font-semibold text-[#4A4552] hover:bg-[#F7F8FD] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00]">
                                                    Kelola pilihan promosi <ArrowRight aria-hidden="true" className="h-3.5 w-3.5" />
                                                </Link>
                                                <OwnerButton variant="danger" disabled={actionBusy} onClick={() => setConfirmAction({ type: 'cancel-downgrade', title: 'Batalkan downgrade?', description: 'Paket saat ini tetap berjalan. Pilihan promosi untuk jadwal ini tidak akan diterapkan kembali.', successMessage: 'Jadwal downgrade dibatalkan.' })}>Batalkan jadwal</OwnerButton>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                <div className="mt-5 flex flex-wrap gap-2">
                                    {canScheduleCancellation && (
                                        <OwnerButton variant="danger" disabled={actionBusy} onClick={() => setConfirmAction({ type: 'cancel', title: 'Jadwalkan pembatalan?', description: `Benefit subscription tetap tersedia hingga ${formatDate(subscription?.currentPeriodEndsAt, displayTimezone)}. Pembatalan tidak menghapus gerai, menu, order, pembayaran, reservasi, atau ulasan dan tidak membuat refund otomatis.`, successMessage: 'Pembatalan dijadwalkan pada akhir periode.' })}>
                                            Batalkan pada akhir periode
                                        </OwnerButton>
                                    )}
                                    {status === 'past_due' && (
                                        <a href="#billing-history" className="inline-flex h-9 items-center rounded-lg bg-[#8D4B00] px-3.5 text-xs font-semibold text-white hover:bg-[#733D00]">Lihat invoice renewal</a>
                                    )}
                                    <Link href={promotions.managementUrl ?? '/dashboard/owner?view=promotions'} className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-[#E2E5EF] bg-white px-3.5 text-xs font-semibold text-[#4A4552] hover:bg-[#F7F8FD] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00]">
                                        Kelola promosi gerai <ExternalLink aria-hidden="true" className="h-3.5 w-3.5" />
                                    </Link>
                                </div>
                            </section>

                            {trial.eligible ? (
                                <section className="flex flex-col gap-4 rounded-2xl border border-sky-200 bg-sky-50 p-5 sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <p className="text-[11px] font-bold uppercase tracking-[0.12em] text-sky-800">Trial Growth · {trial.days} hari</p>
                                        <h2 className="mt-1 text-base font-bold text-sky-950">Coba manfaat Growth setelah gerai memenuhi syarat</h2>
                                        <p className="mt-1 text-xs leading-5 text-sky-900">Tidak memerlukan kartu. Trial hanya dapat digunakan satu kali dan tidak dimulai otomatis.</p>
                                    </div>
                                    <OwnerButton variant="primary" disabled={actionBusy} onClick={() => setConfirmAction({ type: 'trial', title: 'Mulai trial Growth?', description: `Trial berjalan selama ${trial.days} hari dan hanya dapat digunakan satu kali untuk gerai ini. Trial berakhir menjadi expired bila tidak dilanjutkan.`, successMessage: 'Trial Growth dimulai.' })}>Mulai trial</OwnerButton>
                                </section>
                            ) : !trial.rolloutEnabled || !trial.growthBenefitsEnabled ? (
                                <section className="flex items-start gap-3 rounded-2xl border border-[#E8E9F1] bg-white px-4 py-4">
                                    <Sparkles aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0 text-[#8D4B00]" />
                                    <div>
                                        <h2 className="text-sm font-semibold text-[#34303A]">Trial Growth belum tersedia</h2>
                                        <p className="mt-1 text-xs leading-5 text-[#6F6A78]">{trialReasonMessages[trial.reason] ?? 'Trial hanya dimulai jika backend menyatakan gerai memenuhi syarat.'} Tidak ada trial yang dimulai saat halaman dibuka.</p>
                                    </div>
                                </section>
                            ) : trial.reason && trial.reason !== 'subscription_exists' && status !== 'trialing' ? (
                                <p className="rounded-xl border border-[#E8E9F1] bg-white px-4 py-3 text-xs leading-5 text-[#6F6A78]">
                                    Trial belum tersedia: {trialReasonMessages[trial.reason] ?? 'Gerai belum memenuhi persyaratan.'}
                                </p>
                            ) : null}

                            <section className="space-y-4">
                                <OwnerPageHeader
                                    eyebrow="Katalog backend"
                                    title="Bandingkan paket"
                                    description="Harga dan benefit dibaca dari katalog aktif. Harga belum termasuk pajak; nominal invoice akhir berasal dari snapshot backend."
                                    actions={(
                                        <div className="inline-flex w-fit rounded-full border border-[#E2E5EF] bg-[#F6F7FB] p-1" role="group" aria-label="Periode paket">
                                            <button type="button" aria-pressed={!annual} onClick={() => setAnnual(false)} className={`rounded-full px-3.5 py-2 text-xs font-semibold ${!annual ? 'bg-white text-[#231F2B] shadow-sm' : 'text-[#6F6A78]'}`}>Bulanan</button>
                                            <button type="button" aria-pressed={annual} onClick={() => setAnnual(true)} className={`rounded-full px-3.5 py-2 text-xs font-semibold ${annual ? 'bg-white text-[#231F2B] shadow-sm' : 'text-[#6F6A78]'}`}>Tahunan</button>
                                        </div>
                                    )}
                                />

                                {!billing.invoiceEnabled && (
                                    <div role="status" className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-950">
                                        <AlertCircle aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0" />
                                        <p>{invoiceAvailabilityMessages[billing.reason] ?? 'Billing saat ini belum tersedia. Katalog dan histori tetap dapat dilihat.'}</p>
                                    </div>
                                )}

                                {plans.length === 0 ? (
                                    <EmptyHistory title="Paket belum tersedia" description="Katalog paket backend saat ini tidak memiliki harga aktif untuk ditawarkan." />
                                ) : (
                                    <div className="grid gap-4 xl:grid-cols-3">
                                        {plans.map((plan) => {
                                            const price = annual ? plan.prices.annual : plan.prices.monthly;
                                            const action = planAction(plan, annual ? 'annual' : 'monthly');
                                            const isCurrent = effectivePlan?.slug === plan.slug && effectivePlan?.interval === price.interval;
                                            const isScheduled = subscription?.scheduledDowngrade?.plan?.slug === plan.slug
                                                && subscription?.scheduledDowngrade?.plan?.interval === price.interval;

                                            return (
                                                <article key={plan.slug} className={`flex min-w-0 flex-col rounded-2xl border bg-white p-5 shadow-sm shadow-[#20263A]/3 ${isCurrent ? 'border-[#B56D2A] ring-2 ring-[#8D4B00]/10' : 'border-[#ECECF3]'}`}>
                                                    <div className="flex items-start justify-between gap-3">
                                                        <div>
                                                            <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[#8D4B00]">{plan.eyebrow}</p>
                                                            <h3 className="mt-1 text-xl font-bold text-[#231F2B]">{plan.name}</h3>
                                                        </div>
                                                        {isCurrent && <StatusBadge status="active" label="Paket efektif" />}
                                                        {!isCurrent && isScheduled && <StatusBadge status="pending" label="Target terjadwal" />}
                                                    </div>
                                                    <p className="mt-3 min-h-10 text-xs leading-5 text-[#6F6A78]">{plan.description}</p>
                                                    <p className="mt-5 text-2xl font-bold tabular-nums text-[#231F2B]">{formatRupiah(price.amount)}<span className="ml-1 text-xs font-medium text-[#77727F]">/ {annual ? 'tahun' : 'bulan'}</span></p>
                                                    {annual && <p className="mt-1 text-[11px] font-semibold text-emerald-700">Hemat {plan.annualDiscountPercent}% · total tagihan tahunan</p>}
                                                    <p className="mt-1 text-[10px] text-[#77727F]">Harga belum termasuk pajak.</p>
                                                    <ul className="mt-5 flex-1 space-y-2.5 border-t border-[#F0EFF4] pt-4">
                                                        {plan.features.map((feature) => (
                                                            <li key={feature.code} className="flex items-start gap-2 text-xs leading-5 text-[#514C59]">
                                                                <BadgeCheck aria-hidden="true" className="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-700" />
                                                                <span>{feature.label}{feature.code === 'active_spotlight_slots' && ` · ${feature.value} slot`}</span>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                    {action.type === 'scheduled' ? (
                                                        <p className="mt-5 rounded-lg bg-amber-50 px-3 py-2 text-center text-[11px] font-semibold text-amber-900">{action.label}</p>
                                                    ) : action.type === 'disabled' ? (
                                                        <button type="button" disabled className="mt-5 min-h-10 rounded-lg border border-[#E8E9F1] bg-[#F7F8FD] px-3 text-[11px] font-semibold text-[#77727F]" aria-label={`${plan.name}: ${action.reason}`}>{action.reason}</button>
                                                    ) : (
                                                        <OwnerButton variant={action.type === 'downgrade' ? 'secondary' : 'primary'} className="mt-5 min-h-10" disabled={invoiceBusy || actionBusy} onClick={() => selectPlan(plan, annual ? 'annual' : 'monthly')}>
                                                            {invoiceBusy ? <LoaderCircle className="h-3.5 w-3.5 animate-spin" /> : null}
                                                            {action.label}
                                                        </OwnerButton>
                                                    )}
                                                </article>
                                            );
                                        })}
                                    </div>
                                )}

                                {featureRows.length > 0 && (
                                    <div className="overflow-x-auto rounded-2xl border border-[#ECECF3] bg-white">
                                        <table className="w-full min-w-[560px] text-left text-xs">
                                            <caption className="px-4 py-3 text-left text-sm font-bold text-[#34303A]">Perbandingan benefit katalog</caption>
                                            <thead className="bg-[#F8F8FB] text-[10px] uppercase tracking-wider text-[#77727F]"><tr><th scope="col" className="px-4 py-3">Benefit</th>{plans.map((plan) => <th scope="col" key={plan.slug} className="px-4 py-3">{plan.name}</th>)}</tr></thead>
                                            <tbody className="divide-y divide-[#F0EFF4]">{featureRows.map(([code, label]) => <tr key={code}><th scope="row" className="px-4 py-3 font-medium text-[#34303A]">{label}</th>{plans.map((plan) => <td key={`${plan.slug}-${code}`} className="px-4 py-3 text-[#514C59]">{plan.features.some((feature) => feature.code === code) ? 'Termasuk' : '—'}</td>)}</tr>)}</tbody>
                                        </table>
                                    </div>
                                )}
                            </section>

                            {subscription?.benefits?.length > 0 && (
                                <section className="rounded-2xl border border-[#ECECF3] bg-white p-5 shadow-sm shadow-[#20263A]/3">
                                    <div className="flex items-start justify-between gap-3">
                                        <div>
                                            <h2 className="text-base font-bold text-[#231F2B]">Benefit paket saat ini</h2>
                                            <p className="mt-1 text-xs text-[#6F6A78]">Status benefit premium mengikuti entitlement backend dan feature rollout.</p>
                                        </div>
                                        <ShieldCheck aria-hidden="true" className="h-5 w-5 text-[#8D4B00]" />
                                    </div>
                                    <ul className="mt-4 grid gap-2 sm:grid-cols-2">
                                        {subscription.benefits.map((benefit) => (
                                            <li key={benefit.code} className="flex items-start gap-2 rounded-lg bg-[#FAFAFD] px-3 py-2.5 text-xs">
                                                {benefit.available ? <Check aria-hidden="true" className="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-700" /> : <XCircle aria-hidden="true" className="mt-0.5 h-3.5 w-3.5 shrink-0 text-amber-700" />}
                                                <span className="min-w-0"><span className="font-semibold text-[#34303A]">{benefit.label}</span><span className="mt-0.5 block text-[#77727F]">{benefit.available ? 'Tersedia' : featureRolloutMessages[benefit.availabilityReason] ?? 'Belum tersedia pada rollout saat ini.'}</span></span>
                                            </li>
                                        ))}
                                    </ul>
                                    <p className="mt-4 text-[11px] leading-5 text-[#77727F]">Verifikasi gerai ditentukan Super Admin dan tidak diperoleh dari pembelian paket. Subscription berakhir tidak menghapus data operasional maupun histori.</p>
                                </section>
                            )}

                            {(invoice || latestInvoice || latestVerifiedPayment) && (
                                <section className="rounded-2xl border border-[#ECECF3] bg-white p-5 shadow-sm shadow-[#20263A]/3" aria-labelledby="invoice-panel-title">
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <div>
                                            <p className="text-[10px] font-bold uppercase tracking-[0.14em] text-[#8D4B00]">Snapshot backend</p>
                                            <h2 id="invoice-panel-title" className="mt-1 text-base font-bold text-[#231F2B]">Invoice terbaru</h2>
                                        </div>
                                        {invoice && (
                                            <div className="flex items-center gap-2">
                                                <StatusBadge status={invoice.status} label={invoiceStatusLabels[invoice.status]} />
                                                <OwnerButton size="sm" onClick={() => window.print()}><FileText className="h-3.5 w-3.5" /> Cetak invoice</OwnerButton>
                                            </div>
                                        )}
                                    </div>

                                    {invoice ? (
                                        <div className="mt-4 grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(260px,0.8fr)]">
                                            <dl className="subscription-printable grid grid-cols-2 gap-x-4 gap-y-3 rounded-xl bg-[#FAFAFD] p-4 text-xs">
                                                <div><dt className="text-[#77727F]">Nomor invoice</dt><dd className="mt-1 break-all font-semibold text-[#34303A]">{invoice.invoiceNumber}</dd></div>
                                                <div><dt className="text-[#77727F]">Paket snapshot</dt><dd className="mt-1 font-semibold text-[#34303A]">{invoice.plan?.name} · {invoice.plan?.interval === 'annual' ? 'Tahunan' : 'Bulanan'}</dd></div>
                                                <div><dt className="text-[#77727F]">Diterbitkan</dt><dd className="mt-1 font-medium text-[#34303A]">{formatDate(invoice.issuedAt, displayTimezone)}</dd></div>
                                                <div><dt className="text-[#77727F]">Batas pembayaran</dt><dd className="mt-1 font-medium text-[#34303A]">{formatDate(invoice.expiresAt, displayTimezone)}</dd></div>
                                                <div><dt className="text-[#77727F]">Subtotal</dt><dd className="mt-1 font-medium tabular-nums text-[#34303A]">{formatRupiah(invoice.subtotal)}</dd></div>
                                                <div><dt className="text-[#77727F]">Pajak snapshot</dt><dd className="mt-1 font-medium tabular-nums text-[#34303A]">{formatRupiah(invoice.tax)}</dd></div>
                                                <div className="col-span-2 border-t border-[#E8E9F1] pt-3"><dt className="text-[#77727F]">Total invoice</dt><dd className="mt-1 text-lg font-bold tabular-nums text-[#231F2B]">{formatRupiah(invoice.total)} <span className="text-xs font-medium">{invoice.currency}</span></dd></div>
                                                <div className="col-span-2"><dt className="text-[#77727F]">Periode yang ditagihkan</dt><dd className="mt-1 font-medium text-[#34303A]">{formatDate(invoice.periodStartsAt, displayTimezone, false)} – {formatDate(invoice.periodEndsAt, displayTimezone, false)}</dd></div>
                                            </dl>

                                            <div className="space-y-3 rounded-xl border border-[#ECECF3] p-4">
                                                <h3 className="flex items-center gap-2 text-sm font-bold text-[#34303A]"><CircleDollarSign aria-hidden="true" className="h-4 w-4 text-[#8D4B00]" /> Pembayaran</h3>
                                                {activePayment ? (
                                                    <div className="space-y-2 text-xs">
                                                        <div className="flex items-center justify-between gap-2"><span className="text-[#77727F]">Status</span><StatusBadge status={activePayment.status} label={paymentStatusLabels[activePayment.status]} /></div>
                                                        <p className="text-[#77727F]">Metode: <span className="font-semibold text-[#34303A]">{activePayment.method === 'qris' || activePayment.paymentMethod === 'qris' ? 'QRIS' : activePayment.method === 'virtual_account' || activePayment.paymentMethod === 'virtual_account' ? 'Virtual Account' : activePayment.method === 'manual_bank_transfer' || activePayment.paymentMethod === 'manual_bank_transfer' ? 'Transfer bank manual' : '—'}</span></p>
                                                        {activePayment.verifiedAt && <p className="text-[#77727F]">Terverifikasi: <span className="font-medium text-[#34303A]">{formatDate(activePayment.verifiedAt, displayTimezone)}</span></p>}
                                                        <p className="leading-5 text-[#6F6A78]">{applicationStatusLabels[activePayment.applicationStatus] ?? 'Status penerapan belum tersedia.'}</p>
                                                        {paidApplicationPending(invoice) && <p role="status" className="rounded-lg bg-amber-50 px-3 py-2 leading-5 text-amber-950">Pembayaran berhasil tercatat, tetapi penerapan periode masih menunggu proses backend. Paket belum diperbarui di browser.</p>}
                                                        {activePayment.status === 'reconciliation_required' || activePayment.applicationStatus === 'reconciliation_required' || invoice.status === 'reconciliation_required' ? <p role="status" className="rounded-lg bg-orange-50 px-3 py-2 leading-5 text-orange-950">Perlu rekonsiliasi. Jangan membuat pembayaran kedua; status akan diperbarui setelah pemeriksaan server.</p> : null}
                                                        {safeCheckout && activePayment.status === 'pending' && <a href={safeCheckout} target="_blank" rel="noopener noreferrer" className="inline-flex min-h-10 w-full items-center justify-center gap-2 rounded-lg bg-[#8D4B00] px-3 text-xs font-semibold text-white hover:bg-[#733D00] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00]">Lanjutkan pembayaran di Midtrans <ExternalLink aria-hidden="true" className="h-3.5 w-3.5" /></a>}
                                                        {activePayment.status === 'pending' && !safeCheckout && <p role="status" className="rounded-lg bg-amber-50 px-3 py-2 leading-5 text-amber-950">Instruksi pembayaran belum tersedia. Periksa kembali status sebelum mencoba lagi.</p>}
                                                        {['failed', 'expired', 'canceled'].includes(activePayment.status) && invoice.status === 'issued' && billing.paymentEnabled && (
                                                            <>
                                                                <fieldset disabled={paymentBusy} className="space-y-2">
                                                                    <legend className="text-[11px] font-medium text-[#6F6A78]">Pilih metode untuk percobaan baru</legend>
                                                                    <label className="flex cursor-pointer items-center gap-2 rounded-lg border border-[#E8E9F1] px-3 py-2.5 text-xs text-[#34303A]"><input type="radio" name="retry-payment-method" value="qris" checked={paymentMethod === 'qris'} onChange={() => setPaymentMethod('qris')} /> QRIS</label>
                                                                    <label className="flex cursor-pointer items-center gap-2 rounded-lg border border-[#E8E9F1] px-3 py-2.5 text-xs text-[#34303A]"><input type="radio" name="retry-payment-method" value="virtual_account" checked={paymentMethod === 'virtual_account'} onChange={() => setPaymentMethod('virtual_account')} /> Virtual Account</label>
                                                                </fieldset>
                                                                <OwnerButton variant="primary" className="w-full" disabled={paymentBusy} onClick={startPayment}>{paymentBusy ? <LoaderCircle className="h-3.5 w-3.5 animate-spin" /> : <RefreshCw className="h-3.5 w-3.5" />} Buat percobaan pembayaran baru</OwnerButton>
                                                            </>
                                                        )}
                                                    </div>
                                                ) : invoice.status === 'issued' ? (
                                                    <>
                                                        <fieldset disabled={!billing.paymentEnabled || paymentBusy || invoiceBusy} className="space-y-2 disabled:opacity-60">
                                                            <legend className="text-[11px] font-medium text-[#6F6A78]">Pilih metode yang tersedia</legend>
                                                            <label className="flex cursor-pointer items-center gap-2 rounded-lg border border-[#E8E9F1] px-3 py-2.5 text-xs text-[#34303A]"><input type="radio" name="payment-method" value="qris" checked={paymentMethod === 'qris'} onChange={() => setPaymentMethod('qris')} /> QRIS</label>
                                                            <label className="flex cursor-pointer items-center gap-2 rounded-lg border border-[#E8E9F1] px-3 py-2.5 text-xs text-[#34303A]"><input type="radio" name="payment-method" value="virtual_account" checked={paymentMethod === 'virtual_account'} onChange={() => setPaymentMethod('virtual_account')} /> Virtual Account</label>
                                                        </fieldset>
                                                        <OwnerButton variant="primary" className="w-full" disabled={!billing.paymentEnabled || paymentBusy || paymentAttempt?.status === 'creating'} onClick={startPayment}>
                                                            {paymentBusy ? <LoaderCircle className="h-3.5 w-3.5 animate-spin" /> : <CreditCard className="h-3.5 w-3.5" />}
                                                            {paymentBusy ? 'Menghubungkan ke Midtrans…' : 'Buat instruksi pembayaran'}
                                                        </OwnerButton>
                                                        {!billing.paymentEnabled && <p className="text-[11px] leading-5 text-[#77727F]">{invoiceAvailabilityMessages[billing.reason] ?? 'Gateway belum tersedia.'}</p>}
                                                    </>
                                                ) : (
                                                    <p className="text-xs leading-5 text-[#6F6A78]">Invoice ini tidak dapat dibayar ulang. Tidak ada status pembayaran yang diubah dari browser.</p>
                                                )}
                                                {billing.manualPaymentEnabled && invoice.status === 'issued' && (
                                                    <div className="space-y-3 border-t border-[#F0EFF4] pt-3">
                                                        {!manualPayment ? <OwnerButton className="w-full" disabled={manualPaymentBusy} onClick={() => loadManualPayment(invoice.id)}>Transfer bank manual</OwnerButton> : (
                                                            <>
                                                                <p className="text-[11px] leading-5 text-[#6F6A78]">Transfer manual diproses terpisah dari penjualan POS. Gunakan jumlah tepat sesuai invoice; status tetap menunggu sampai transaksi bank diverifikasi administrator.</p>
                                                                {(manualPayment.submissions ?? []).map((submission) => <div key={submission.id} className="rounded-lg bg-[#FAFAFD] p-3 text-xs">Status: <strong>{submission.status === 'pending_verification' ? 'Menunggu verifikasi' : submission.status === 'approved' ? 'Disetujui' : 'Ditolak'}</strong><p className="mt-1">Rekening saat pengajuan: {submission.bankName} · {submission.accountNumber} · {submission.accountHolderName}</p><p className="mt-1">{submission.instructions}</p>{submission.verificationReason && <p className="mt-1">Catatan: {submission.verificationReason}</p>}<a className="mt-1 inline-block underline" href={submission.proofUrl} target="_blank" rel="noreferrer">Lihat bukti yang dikirim</a></div>)}
                                                                {manualPayment.accounts.length > 0 && !(manualPayment.submissions ?? []).some((submission) => submission.status === 'pending_verification') && (
                                                                    <form onSubmit={submitManualPayment} className="space-y-2">
                                                                        <label className="block text-xs font-medium">Rekening penerima<select required name="receiving_account_id" className="mt-1 w-full rounded-lg border p-2">{manualPayment.accounts.map((account) => <option key={account.id} value={account.id}>{account.bankName} · {account.accountNumber} · {account.accountHolderName} — {account.instructions}</option>)}</select></label>
                                                                        <input required name="transfer_reference" minLength="4" maxLength="120" placeholder="Referensi transfer" className="w-full rounded-lg border p-2 text-xs" />
                                                                        <input required name="transfer_date" type="date" max={new Date().toISOString().slice(0, 10)} className="w-full rounded-lg border p-2 text-xs" />
                                                                        <label className="block text-xs">Nominal transfer<input required name="transferred_amount" type="number" min="1" defaultValue={invoice.total} className="mt-1 w-full rounded-lg border p-2" /></label>
                                                                        <label className="block text-xs">Bukti transfer (JPG, PNG, WebP, PDF; maks 5 MB)<input required name="proof" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" className="mt-1 block w-full text-xs" /></label>
                                                                        {manualPaymentError && <p role="alert" className="text-xs text-red-700">{manualPaymentError}</p>}
                                                                        <OwnerButton type="submit" variant="primary" className="w-full" disabled={manualPaymentBusy}>{manualPaymentBusy ? 'Mengirim…' : 'Kirim untuk verifikasi'}</OwnerButton>
                                                                    </form>
                                                                )}
                                                                {manualPayment.accounts.length === 0 && <p className="text-xs text-[#77727F]">Belum ada rekening penerima aktif.</p>}
                                                            </>
                                                        )}
                                                        {manualPaymentError && !manualPayment && <p role="alert" className="text-xs text-red-700">{manualPaymentError}</p>}
                                                    </div>
                                                )}
                                                    <p className="border-t border-[#F0EFF4] pt-3 text-[10.5px] leading-5 text-[#77727F]">Status berhasil hanya berasal dari verifikasi server atas Midtrans atau konfirmasi transaksi bank yang diperiksa administrator secara independen. Redirect browser tidak mengaktifkan paket.</p>
                                            </div>
                                        </div>
                                    ) : (
                                        <p className="mt-3 text-sm text-[#6F6A78]">Belum ada invoice untuk gerai ini.</p>
                                    )}
                                </section>
                            )}

                            {latestVerifiedPayment && (
                                <section className="flex flex-col gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 p-4 sm:flex-row sm:items-center sm:justify-between" aria-label="Pembayaran subscription terakhir terverifikasi">
                                    <div className="flex items-start gap-2.5">
                                        <Check aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0 text-emerald-800" />
                                        <div>
                                            <p className="text-xs font-bold text-emerald-950">Pembayaran terakhir terverifikasi</p>
                                            <p className="mt-1 text-[11px] leading-5 text-emerald-900">{latestVerifiedPayment.invoiceNumber} · {formatRupiah(latestVerifiedPayment.amount)} · {formatDate(latestVerifiedPayment.verifiedAt, displayTimezone)}</p>
                                            <p className="mt-1 text-[11px] text-emerald-900">{applicationStatusLabels[latestVerifiedPayment.applicationStatus] ?? 'Status penerapan belum tersedia.'}</p>
                                        </div>
                                    </div>
                                    <StatusBadge status={latestVerifiedPayment.applicationStatus === 'applied' ? 'successful' : 'reconciliation_required'} label={applicationStatusLabels[latestVerifiedPayment.applicationStatus] ?? 'Status penerapan'} />
                                </section>
                            )}

                            <section id="billing-history" className="space-y-4">
                                <OwnerPageHeader eyebrow="Histori finansial CafeFinder" title="Riwayat penagihan" description="Invoice dan percobaan pembayaran subscription ditampilkan dari catatan backend. Nominal berikut bukan transaksi POS atau pendapatan gerai." />

                                {historyError && <div role="alert" className="flex items-center justify-between gap-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-900"><span>{historyError}</span><OwnerButton size="sm" onClick={() => { loadInvoices(1); loadPayments(1); }}><RefreshCw className="h-3.5 w-3.5" /> Coba lagi</OwnerButton></div>}

                                <div className="rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/3 sm:p-5">
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <div><h2 className="text-sm font-bold text-[#231F2B]">Invoice</h2><p className="mt-1 text-[11px] text-[#77727F]">Snapshot harga dan pajak invoice tidak berubah setelah diterbitkan.</p></div>
                                        <div className="flex flex-wrap gap-2">
                                            <label className="sr-only" htmlFor="invoice-status-filter">Filter status invoice</label>
                                            <select id="invoice-status-filter" value={invoiceStatusFilter} onChange={(event) => setInvoiceStatusFilter(event.target.value)} className="h-9 rounded-lg border border-[#E2E5EF] bg-white px-2.5 text-xs text-[#34303A]"><option value="">Semua status</option>{Object.entries(invoiceStatusLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select>
                                            <label className="sr-only" htmlFor="invoice-from">Tanggal awal invoice</label><input id="invoice-from" type="date" value={invoiceFrom} onChange={(event) => setInvoiceFrom(event.target.value)} className="h-9 rounded-lg border border-[#E2E5EF] px-2 text-xs" />
                                            <label className="sr-only" htmlFor="invoice-to">Tanggal akhir invoice</label><input id="invoice-to" type="date" value={invoiceTo} onChange={(event) => setInvoiceTo(event.target.value)} className="h-9 rounded-lg border border-[#E2E5EF] px-2 text-xs" />
                                        </div>
                                    </div>
                                    <div className="mt-4 overflow-x-auto">
                                        {invoiceLoading ? <div role="status" className="flex items-center justify-center gap-2 py-8 text-xs text-[#77727F]"><LoaderCircle className="h-4 w-4 animate-spin" /> Memuat invoice…</div> : invoiceRows.length === 0 ? <EmptyHistory title="Belum ada invoice" description="Invoice yang diterbitkan untuk gerai ini akan muncul di sini." /> : (
                                            <table className="w-full min-w-[720px] text-left text-xs">
                                                <thead className="border-b border-[#ECECF3] text-[10px] uppercase tracking-wider text-[#77727F]"><tr><th scope="col" className="px-3 py-3">Invoice</th><th scope="col" className="px-3 py-3">Paket</th><th scope="col" className="px-3 py-3">Tanggal</th><th scope="col" className="px-3 py-3">Total</th><th scope="col" className="px-3 py-3">Status</th><th scope="col" className="px-3 py-3">Payment</th><th scope="col" className="px-3 py-3">Detail</th></tr></thead>
                                                <tbody className="divide-y divide-[#F0EFF4]">{invoiceRows.map((row) => <tr key={row.id} className="align-top"><td className="px-3 py-3 font-semibold text-[#34303A]">{row.invoiceNumber}<span className="mt-1 block font-normal text-[#77727F]">Jatuh tempo {formatDate(row.expiresAt, displayTimezone, false)}</span></td><td className="px-3 py-3 text-[#514C59]">{row.plan?.name}<span className="mt-1 block text-[#77727F]">{row.plan?.interval === 'annual' ? 'Tahunan' : 'Bulanan'}</span></td><td className="px-3 py-3 text-[#514C59]">{formatDate(row.issuedAt, displayTimezone, false)}</td><td className="px-3 py-3 font-semibold tabular-nums text-[#34303A]">{formatRupiah(row.total)}</td><td className="px-3 py-3"><StatusBadge status={row.status} label={invoiceStatusLabels[row.status]} /></td><td className="px-3 py-3">{row.latestPayment ? <StatusBadge status={row.latestPayment.status} label={paymentStatusLabels[row.latestPayment.status]} /> : <span className="text-[#77727F]">Belum ada</span>}</td><td className="px-3 py-3"><OwnerButton size="sm" disabled={detailLoadingId === row.id} onClick={() => showInvoiceDetails(row.id)}>{detailLoadingId === row.id ? <LoaderCircle className="h-3.5 w-3.5 animate-spin" /> : 'Lihat detail'}</OwnerButton></td></tr>)}</tbody>
                                            </table>
                                        )}
                                    </div>
                                    <Pagination pagination={invoicePage} onChange={(page) => loadInvoices(page)} label="invoice" />
                                </div>

                                <div className="rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/3 sm:p-5">
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <div><h2 className="text-sm font-bold text-[#231F2B]">Percobaan pembayaran</h2><p className="mt-1 text-[11px] text-[#77727F]">Pembayaran terverifikasi, kegagalan, kedaluwarsa, dan kebutuhan rekonsiliasi tetap tercatat.</p></div>
                                        <div className="flex flex-wrap gap-2">
                                            <label className="sr-only" htmlFor="payment-status-filter">Filter status pembayaran</label>
                                            <select id="payment-status-filter" value={paymentStatusFilter} onChange={(event) => setPaymentStatusFilter(event.target.value)} className="h-9 rounded-lg border border-[#E2E5EF] bg-white px-2.5 text-xs text-[#34303A]"><option value="">Semua status</option>{Object.entries(paymentStatusLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select>
                                            <label className="sr-only" htmlFor="payment-from">Tanggal awal pembayaran</label><input id="payment-from" type="date" value={paymentFrom} onChange={(event) => setPaymentFrom(event.target.value)} className="h-9 rounded-lg border border-[#E2E5EF] px-2 text-xs" />
                                            <label className="sr-only" htmlFor="payment-to">Tanggal akhir pembayaran</label><input id="payment-to" type="date" value={paymentTo} onChange={(event) => setPaymentTo(event.target.value)} className="h-9 rounded-lg border border-[#E2E5EF] px-2 text-xs" />
                                        </div>
                                    </div>
                                    <div className="mt-4 overflow-x-auto">
                                        {paymentLoading ? <div role="status" className="flex items-center justify-center gap-2 py-8 text-xs text-[#77727F]"><LoaderCircle className="h-4 w-4 animate-spin" /> Memuat pembayaran…</div> : paymentRows.length === 0 ? <EmptyHistory title="Belum ada pembayaran" description="Payment attempt akan dicatat setelah backend berhasil memulai instruksi pembayaran." /> : (
                                            <table className="w-full min-w-[760px] text-left text-xs">
                                                <thead className="border-b border-[#ECECF3] text-[10px] uppercase tracking-wider text-[#77727F]"><tr><th scope="col" className="px-3 py-3">Referensi</th><th scope="col" className="px-3 py-3">Invoice</th><th scope="col" className="px-3 py-3">Metode</th><th scope="col" className="px-3 py-3">Nominal</th><th scope="col" className="px-3 py-3">Status payment</th><th scope="col" className="px-3 py-3">Status penerapan</th><th scope="col" className="px-3 py-3">Waktu</th></tr></thead>
                                                <tbody className="divide-y divide-[#F0EFF4]">{paymentRows.map((row) => <tr key={row.id}><td className="px-3 py-3 font-semibold text-[#34303A]">{row.reference}</td><td className="px-3 py-3 text-[#514C59]">{row.invoiceNumber}</td><td className="px-3 py-3 text-[#514C59]">{row.method === 'qris' ? 'QRIS' : row.method === 'virtual_account' ? 'Virtual Account' : '—'}</td><td className="px-3 py-3 font-semibold tabular-nums text-[#34303A]">{formatRupiah(row.amount)}</td><td className="px-3 py-3"><StatusBadge status={row.status} label={paymentStatusLabels[row.status]} /></td><td className="px-3 py-3 text-[#514C59]">{applicationStatusLabels[row.applicationStatus] ?? '—'}</td><td className="px-3 py-3 text-[#514C59]">{formatDate(row.verifiedAt ?? row.createdAt, displayTimezone)}</td></tr>)}</tbody>
                                            </table>
                                        )}
                                    </div>
                                    <Pagination pagination={paymentPage} onChange={(page) => loadPayments(page)} label="payment" />
                                </div>
                            </section>

                            <section className="rounded-2xl border border-[#ECECF3] bg-white p-4 text-xs leading-5 text-[#6F6A78] sm:p-5">
                                <h2 className="font-bold text-[#34303A]">Hal yang perlu diketahui</h2>
                                <ul className="mt-2 list-disc space-y-1 pl-5">
                                    <li>Operasional dasar gerai tetap tersedia tanpa paket berbayar; subscription tidak menentukan status verifikasi gerai.</li>
                                    <li>Invoice berisi snapshot harga backend dan bukan faktur pajak resmi.</li>
                                    <li>Upgrade tengah periode, proration, refund otomatis, dan auto-debit belum tersedia.</li>
                                    <li>Data gerai, menu, transaksi, payment, reservasi, ulasan, dan histori promosi tidak dihapus ketika subscription berakhir.</li>
                                    <li>Pembayaran subscription CafeFinder terpisah dari transaksi POS dan visitor order milik gerai.</li>
                                </ul>
                            </section>
                        </>
                    )}
                </main>
            </div>

            <OwnerModal
                show={confirmAction !== null}
                onClose={() => !actionBusy && setConfirmAction(null)}
                title={confirmAction?.title ?? 'Konfirmasi perubahan'}
                description={confirmAction?.description}
            >
                <div className="flex flex-col-reverse gap-2 px-5 py-4 sm:flex-row sm:justify-end">
                    <OwnerButton disabled={actionBusy} onClick={() => setConfirmAction(null)}>Kembali</OwnerButton>
                    <OwnerButton variant={confirmAction?.type === 'cancel' ? 'danger' : 'primary'} disabled={actionBusy} onClick={submitConfirmedAction}>
                        {actionBusy && <LoaderCircle className="h-3.5 w-3.5 animate-spin" />}
                        {actionBusy ? 'Memproses…' : 'Konfirmasi'}
                    </OwnerButton>
                </div>
            </OwnerModal>
            <style>{`@media print { body * { visibility: hidden !important; } .subscription-printable, .subscription-printable * { visibility: visible !important; } .subscription-printable { position: absolute !important; inset: 0 !important; width: 100% !important; padding: 24px !important; background: #fff !important; color: #111 !important; border: 0 !important; } }`}</style>
        </OwnerLayout>
    );
}
