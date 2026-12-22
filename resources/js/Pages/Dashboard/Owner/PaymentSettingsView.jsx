import { useEffect, useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, Clock3, ImagePlus, QrCode, ShieldAlert, X } from 'lucide-react';
import OwnerButton from '@/Components/Owner/OwnerButton';
import OwnerPageHeader from '@/Components/Owner/OwnerPageHeader';

const statusLabels = {
    candidate: 'Menunggu aktivasi konfigurasi',
    current: 'Konfigurasi saat ini',
    replaced: 'Diganti',
    revoked: 'Dicabut',
};

function formatDate(value) {
    if (!value) return 'Belum ada';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? 'Belum ada' : date.toLocaleString('id-ID');
}

export default function PaymentSettingsView({ settings, cafeName, flashStatus }) {
    const current = settings?.current ?? null;
    const history = settings?.history ?? [];
    const [newMerchantIdentity, setNewMerchantIdentity] = useState(!current);
    const [confirmRevokeId, setConfirmRevokeId] = useState(null);
    const [processingId, setProcessingId] = useState(null);
    const [previewUrl, setPreviewUrl] = useState(null);
    const cancelRef = useRef(null);
    const dialogRef = useRef(null);
    const previousFocusRef = useRef(null);
    const form = useForm({
        image: null,
        merchantProfileId: current?.profileId ?? '',
        providerLabel: '',
        registeredMerchantName: '',
        outletLabel: '',
        merchantIdentifier: '',
        ownerDeclaration: false,
    });

    useEffect(() => {
        if (!form.data.image) {
            setPreviewUrl(null);
            return undefined;
        }

        const objectUrl = URL.createObjectURL(form.data.image);
        setPreviewUrl(objectUrl);
        return () => URL.revokeObjectURL(objectUrl);
    }, [form.data.image]);

    useEffect(() => {
        if (!confirmRevokeId) return undefined;
        previousFocusRef.current = document.activeElement;
        cancelRef.current?.focus();
        const onKeyDown = (event) => {
            if (event.key === 'Escape') setConfirmRevokeId(null);
            if (event.key === 'Tab') {
                const controls = dialogRef.current?.querySelectorAll('button:not([disabled])') ?? [];
                const first = controls[0];
                const last = controls[controls.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last?.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first?.focus();
                }
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => {
            window.removeEventListener('keydown', onKeyDown);
            previousFocusRef.current?.focus?.();
        };
    }, [confirmRevokeId]);

    const submit = (event) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            merchantProfileId: newMerchantIdentity ? null : (current?.profileId ?? null),
        }));
        form.post(route('owner.payment-settings.qris.store'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => form.reset('image', 'ownerDeclaration'),
            onFinish: () => form.transform((data) => data),
        });
    };

    const activate = (instrumentId) => {
        setProcessingId(instrumentId);
        router.post(route('owner.payment-settings.qris.activate', { instrument: instrumentId }), {}, {
            preserveScroll: true,
            onFinish: () => setProcessingId(null),
        });
    };

    const revoke = (instrumentId) => {
        setProcessingId(instrumentId);
        router.delete(route('owner.payment-settings.qris.revoke', { instrument: instrumentId }), {
            preserveScroll: true,
            onFinish: () => {
                setProcessingId(null);
                setConfirmRevokeId(null);
            },
        });
    };

    return (
        <div className="space-y-4">
            <OwnerPageHeader
                eyebrow="Pembayaran gerai"
                title="Pengaturan Pembayaran"
                badge={<span className="rounded-full bg-amber-50 px-2.5 py-1 text-[10px] font-semibold text-amber-800 ring-1 ring-inset ring-amber-200">Konfigurasi saja</span>}
                description={`Atur QRIS merchant untuk ${cafeName || 'gerai Anda'}. Menyimpan konfigurasi tidak mengaktifkan pembayaran QRIS.`}
            />

            {flashStatus && <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">{flashStatus}</p>}

            <section className="cf-card-surface p-4 sm:p-5" aria-labelledby="payment-status-title">
                <h2 id="payment-status-title" className="text-sm font-semibold text-[var(--cf-text-primary)]">Status fitur</h2>
                <div className="mt-3 grid gap-3 sm:grid-cols-2">
                    <div className="flex gap-3 rounded-xl border border-[var(--cf-border)] p-3">
                        <CheckCircle2 aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0 text-emerald-700" />
                        <div><p className="text-xs font-semibold text-[var(--cf-text-primary)]">Pembayaran tunai tersedia</p><p className="mt-1 text-xs leading-5 text-[var(--cf-text-secondary)]">Alur POS tunai tetap berjalan seperti biasa.</p></div>
                    </div>
                    <div className="flex gap-3 rounded-xl border border-amber-200 bg-amber-50/60 p-3">
                        <Clock3 aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0 text-amber-800" />
                        <div><p className="text-xs font-semibold text-[var(--cf-text-primary)]">Pembayaran QRIS belum tersedia</p><p className="mt-1 text-xs leading-5 text-[var(--cf-text-secondary)]">Tidak ada instruksi pembayaran atau verifikasi otomatis yang dapat dibuat dari halaman ini.</p></div>
                    </div>
                </div>
                <p className="mt-3 text-xs text-[var(--cf-text-secondary)]">Paket saat ini: <strong>{settings?.subscription?.plan || 'Belum aktif'}</strong>. Growth dan Pro ditujukan untuk fitur QRIS mendatang; akses paket tidak mengaktifkan pemrosesan pembayaran.</p>
                {settings?.subscription?.trialRequiresVerifiedMerchant && !settings?.futurePlanEligible && <p className="mt-2 text-xs font-medium text-amber-800">Trial Growth memerlukan verifikasi kepemilikan merchant independen. Status saat ini belum terverifikasi.</p>}
            </section>

            <section className="cf-card-surface p-4 sm:p-5" aria-labelledby="qris-configuration-title">
                <div className="flex items-start gap-3">
                    <span className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#F7EDE4] text-[#8D4B00]"><QrCode aria-hidden="true" className="h-5 w-5" /></span>
                    <div><h2 id="qris-configuration-title" className="text-sm font-semibold text-[var(--cf-text-primary)]">QRIS merchant Anda</h2><p className="mt-1 text-xs leading-5 text-[var(--cf-text-secondary)]">Unggah berkas QRIS resmi yang sudah dimiliki gerai. CafeFinder tidak membuat, mengubah, atau memverifikasi pembayaran QRIS.</p></div>
                </div>

                <div className="mt-4 grid gap-2 sm:grid-cols-2 xl:grid-cols-5">
                    <p className="rounded-lg bg-[var(--cf-surface-muted)] px-3 py-2 text-xs"><strong className="block">Validasi gambar</strong><span className="text-[var(--cf-text-secondary)]">{current ? 'Lulus raster' : 'Belum ada gambar'}</span></p>
                    <p className="rounded-lg bg-[var(--cf-surface-muted)] px-3 py-2 text-xs"><strong className="block">Kepemilikan</strong><span className="text-[var(--cf-text-secondary)]">{current?.ownershipStatus === 'verified' ? 'Terverifikasi' : 'Belum diverifikasi independen'}</span></p>
                    <p className="rounded-lg bg-[var(--cf-surface-muted)] px-3 py-2 text-xs"><strong className="block">Pembacaan QR</strong><span className="text-[var(--cf-text-secondary)]">{current?.qrDecodingStatus === 'decoded' ? `Satu simbol berhasil dibaca${current.qrDecoderVersion ? ` · ZXing ${current.qrDecoderVersion}` : ''}` : (settings?.qrDecoderConfigured ? 'Belum didekode' : 'Decoder tidak aktif')}</span></p>
                    <p className="rounded-lg bg-[var(--cf-surface-muted)] px-3 py-2 text-xs"><strong className="block">Struktur QRIS</strong><span className="text-[var(--cf-text-secondary)]">{current?.structuralValidationStatus === 'valid' ? 'Tervalidasi' : 'Menunggu spesifikasi resmi'}</span></p>
                    <p className="rounded-lg bg-[var(--cf-surface-muted)] px-3 py-2 text-xs"><strong className="block">Izin provider</strong><span className="text-[var(--cf-text-secondary)]">{current?.providerAuthorizationStatus === 'authorized' ? 'Dikonfirmasi' : 'Belum dibuktikan'}</span></p>
                </div>

                {current && (
                    <div className="mt-4 rounded-xl border border-[var(--cf-border)] p-3 sm:p-4">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                            <img src={current.previewUrl} alt={`Pratinjau privat QRIS ${current.registeredMerchantName || 'merchant'}`} className="h-40 w-40 rounded-lg border border-[var(--cf-border)] bg-white object-contain p-2" />
                            <div className="min-w-0 flex-1 text-xs leading-5 text-[var(--cf-text-secondary)]">
                                <p className="font-semibold text-[var(--cf-text-primary)]">{current.registeredMerchantName}</p>
                                <p>{current.providerLabel}{current.outletLabel ? ` · ${current.outletLabel}` : ''}</p>
                                {current.merchantIdentifier && <p>ID merchant: {current.merchantIdentifier}</p>}
                                <p className="mt-1">Versi {current.version} · dikonfigurasi {formatDate(current.activatedAt)}</p>
                                <p className="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-amber-900">Gambar ini hanya terlihat oleh pemilik gerai. Pengunjung dan kasir tidak dapat membukanya.</p>
                                <OwnerButton className="mt-3" variant="danger" size="sm" onClick={() => setConfirmRevokeId(current.id)} disabled={processingId === current.id}>Cabut konfigurasi</OwnerButton>
                            </div>
                        </div>
                    </div>
                )}

                <form onSubmit={submit} className="mt-5 space-y-4 border-t border-[var(--cf-border)] pt-4">
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <h3 className="text-xs font-semibold text-[var(--cf-text-primary)]">{current ? 'Unggah pengganti' : 'Tambahkan konfigurasi merchant'}</h3>
                        {current && <label className="inline-flex items-center gap-2 text-xs text-[var(--cf-text-secondary)]"><input type="checkbox" checked={newMerchantIdentity} onChange={(event) => setNewMerchantIdentity(event.target.checked)} className="rounded border-[var(--cf-border)] text-[var(--cf-brand-secondary)] focus:ring-[var(--cf-focus-ring)]" /> QRIS untuk identitas merchant baru</label>}
                    </div>
                    {current && !newMerchantIdentity && <p className="text-xs text-[var(--cf-text-secondary)]">Pengganti akan tetap memakai identitas merchant <strong>{current.registeredMerchantName}</strong>. Untuk mengganti tujuan merchant, buat identitas baru agar riwayat lama tidak berubah.</p>}

                    {(!current || newMerchantIdentity) && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <label className="text-xs font-medium text-[var(--cf-text-primary)]">Penyedia / acquirer yang tercantum<input value={form.data.providerLabel} onChange={(event) => form.setData('providerLabel', event.target.value)} required maxLength={100} autoComplete="organization" className="mt-1.5 h-10 w-full rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm focus:border-[var(--cf-focus-ring)] focus:outline-none focus:ring-2 focus:ring-[var(--cf-focus-ring)]" /></label>
                            <label className="text-xs font-medium text-[var(--cf-text-primary)]">Nama merchant terdaftar<input value={form.data.registeredMerchantName} onChange={(event) => form.setData('registeredMerchantName', event.target.value)} required maxLength={160} autoComplete="organization" className="mt-1.5 h-10 w-full rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm focus:border-[var(--cf-focus-ring)] focus:outline-none focus:ring-2 focus:ring-[var(--cf-focus-ring)]" /></label>
                            <label className="text-xs font-medium text-[var(--cf-text-primary)]">Nama outlet (opsional)<input value={form.data.outletLabel} onChange={(event) => form.setData('outletLabel', event.target.value)} maxLength={120} className="mt-1.5 h-10 w-full rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm focus:border-[var(--cf-focus-ring)] focus:outline-none focus:ring-2 focus:ring-[var(--cf-focus-ring)]" /></label>
                            <label className="text-xs font-medium text-[var(--cf-text-primary)]">ID merchant / NMID (opsional)<input value={form.data.merchantIdentifier} onChange={(event) => form.setData('merchantIdentifier', event.target.value)} maxLength={120} className="mt-1.5 h-10 w-full rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm focus:border-[var(--cf-focus-ring)] focus:outline-none focus:ring-2 focus:ring-[var(--cf-focus-ring)]" /></label>
                        </div>
                    )}

                    <div>
                        <label htmlFor="merchant-qris-image" className="block text-xs font-medium text-[var(--cf-text-primary)]">Berkas QRIS (PNG, JPEG, atau WebP; maksimal 2 MiB)</label>
                        <div className="mt-1.5 flex flex-col gap-3 rounded-xl border border-dashed border-[var(--cf-border)] p-3 sm:flex-row sm:items-center">
                        <input id="merchant-qris-image" type="file" accept="image/png,image/jpeg,image/webp" disabled={form.processing} onChange={(event) => form.setData('image', event.target.files?.[0] ?? null)} className="min-w-0 flex-1 text-xs file:mr-3 file:rounded-lg file:border-0 file:bg-[#F7EDE4] file:px-3 file:py-2 file:text-xs file:font-semibold file:text-[#6B3517] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:opacity-60" aria-describedby="merchant-qris-upload-help" />
                            {previewUrl && <img src={previewUrl} alt="Pratinjau lokal berkas yang akan diunggah" className="h-24 w-24 rounded-lg border border-[var(--cf-border)] bg-white object-contain p-1" />}
                            {!previewUrl && <ImagePlus aria-hidden="true" className="h-6 w-6 text-[var(--cf-text-secondary)]" />}
                        </div>
                        <p id="merchant-qris-upload-help" className="mt-1.5 text-[11px] leading-5 text-[var(--cf-text-secondary)]">Berkas disimpan tanpa pemotongan, pengubahan ukuran, atau konversi. Animasi, SVG, dan format lain ditolak.</p>
                        {form.errors.image && <p role="alert" className="mt-1 text-xs font-medium text-red-700">{form.errors.image}</p>}
                    </div>

                    <label className="flex items-start gap-2.5 text-xs leading-5 text-[var(--cf-text-secondary)]"><input type="checkbox" checked={form.data.ownerDeclaration} onChange={(event) => form.setData('ownerDeclaration', event.target.checked)} required className="mt-1 rounded border-[var(--cf-border)] text-[var(--cf-brand-secondary)] focus:ring-[var(--cf-focus-ring)]" /><span>Saya menyatakan QRIS ini saya unggah untuk identitas merchant yang dicantumkan. Pernyataan ini bukan verifikasi independen dari CafeFinder atau provider.</span></label>
                    {form.errors.ownerDeclaration && <p role="alert" className="text-xs font-medium text-red-700">{form.errors.ownerDeclaration}</p>}
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <p className="max-w-xl text-[11px] leading-5 text-[var(--cf-text-secondary)]">Setelah disimpan, kandidat dapat dijadikan konfigurasi saat ini. Aktivasi tetap tidak mengaktifkan pembayaran QRIS.</p>
                        <OwnerButton type="submit" variant="primary" disabled={form.processing || !form.data.image || !form.data.ownerDeclaration}>{form.processing ? 'Mengunggah…' : 'Simpan kandidat privat'}</OwnerButton>
                    </div>
                    <p className="text-[11px] text-[var(--cf-text-secondary)]">Untuk keamanan perubahan tujuan merchant, sistem dapat meminta konfirmasi ulang kata sandi.</p>
                    {Object.entries(form.errors).filter(([field]) => !['image', 'ownerDeclaration'].includes(field)).map(([field, message]) => <p key={field} role="alert" className="text-xs font-medium text-red-700">{message}</p>)}
                </form>
            </section>

            <section className="cf-card-surface p-4 sm:p-5" aria-labelledby="qris-history-title">
                <h2 id="qris-history-title" className="text-sm font-semibold text-[var(--cf-text-primary)]">Riwayat konfigurasi</h2>
                {history.length === 0 ? <p className="mt-2 text-xs text-[var(--cf-text-secondary)]">Belum ada QRIS yang dikonfigurasi.</p> : <ul className="mt-3 divide-y divide-[var(--cf-border)]">{history.map((instrument) => <li key={instrument.id} className="flex flex-col gap-3 py-3 sm:flex-row sm:items-center"><img src={instrument.previewUrl} alt={`Pratinjau privat ${instrument.registeredMerchantName || 'QRIS'}`} className="h-16 w-16 rounded-lg border border-[var(--cf-border)] bg-white object-contain p-1" /><div className="min-w-0 flex-1"><p className="text-xs font-semibold text-[var(--cf-text-primary)]">{instrument.registeredMerchantName} · versi {instrument.version}</p><p className="mt-1 text-[11px] text-[var(--cf-text-secondary)]">{instrument.providerLabel} · {statusLabels[instrument.status] || instrument.status} · {formatDate(instrument.createdAt)}</p><p className="mt-1 text-[11px] text-[var(--cf-text-secondary)]">QR dibaca: {instrument.qrDecodingStatus === 'decoded' ? 'ya' : 'belum'} · Struktur QRIS: {instrument.structuralValidationStatus} · Kepemilikan: {instrument.ownershipStatus} · Izin provider: {instrument.providerAuthorizationStatus}</p></div>{instrument.status === 'candidate' && <OwnerButton size="sm" variant="soft" disabled={processingId === instrument.id} onClick={() => activate(instrument.id)}>{processingId === instrument.id ? 'Menyimpan…' : 'Jadikan konfigurasi saat ini'}</OwnerButton>}</li>)}</ul>}
            </section>

            <div className="flex gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-3 text-xs leading-5 text-amber-950"><ShieldAlert aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0" /><p>Pratinjau ini tidak dipublikasikan. Tidak ada payment-ready badge, pembuatan QR nominal, masa berlaku pembayaran, refund, atau verifikasi otomatis.</p></div>

            {confirmRevokeId && <div className="fixed inset-0 z-100 flex items-center justify-center bg-stone-950/50 p-4" role="presentation"><div ref={dialogRef} role="alertdialog" aria-modal="true" aria-labelledby="revoke-dialog-title" aria-describedby="revoke-dialog-description" className="w-full max-w-md rounded-2xl bg-[var(--cf-surface)] p-5 shadow-2xl"><div className="flex items-start gap-3"><span className="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-red-50 text-red-700"><AlertTriangle aria-hidden="true" className="h-5 w-5" /></span><div className="min-w-0 flex-1"><h2 id="revoke-dialog-title" className="text-sm font-semibold text-[var(--cf-text-primary)]">Cabut konfigurasi QRIS?</h2><p id="revoke-dialog-description" className="mt-2 text-xs leading-5 text-[var(--cf-text-secondary)]">Riwayat dan berkas tetap disimpan. Pencabutan ini tidak membatalkan QRIS atau transaksi pada provider merchant.</p></div><button type="button" onClick={() => setConfirmRevokeId(null)} aria-label="Tutup konfirmasi" className="rounded p-1 text-[var(--cf-text-secondary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"><X aria-hidden="true" className="h-4 w-4" /></button></div><div className="mt-5 flex justify-end gap-2"><button ref={cancelRef} type="button" className="inline-flex h-8 items-center rounded-lg border border-[var(--cf-border)] px-3 text-xs font-semibold text-[var(--cf-text-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]" onClick={() => setConfirmRevokeId(null)}>Batal</button><OwnerButton size="sm" variant="danger" disabled={processingId === confirmRevokeId} onClick={() => revoke(confirmRevokeId)}>{processingId === confirmRevokeId ? 'Mencabut…' : 'Cabut konfigurasi'}</OwnerButton></div></div></div>}
        </div>
    );
}
