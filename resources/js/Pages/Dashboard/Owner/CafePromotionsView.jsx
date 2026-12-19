import { useCallback, useEffect, useState } from 'react';
import { AlertCircle, CalendarClock, LoaderCircle, Megaphone, Plus, RefreshCw } from 'lucide-react';
import { jsonRequest } from '@/utils/jsonRequest';
import PromotionMediaEditor from './PromotionMediaEditor';

const emptyForm = {
    title: '',
    description: '',
    destination_menu_item_id: '',
    starts_at: '',
    ends_at: '',
};

const statusLabels = {
    draft: 'Draft',
    scheduled: 'Terjadwal',
    active: 'Aktif',
    paused: 'Dijeda',
    ended: 'Berakhir',
    canceled: 'Dibatalkan',
};

const slotReasonLabels = {
    entitlements_temporarily_unavailable: 'Fitur paket sedang dinonaktifkan sementara.',
    promotional_rollout_disabled: 'Penempatan promosi belum diluncurkan.',
    subscription_required: 'Paket Growth atau Pro yang efektif diperlukan untuk aktivasi.',
    subscription_not_effective: 'Paket promosi tidak sedang berlaku.',
    trial_not_effective: 'Manfaat promosi trial belum tersedia atau masa trial berakhir.',
    feature_not_included: 'Paket gerai tidak mencakup slot promosi.',
    cafe_archived: 'Gerai yang diarsipkan tidak dapat memperoleh penempatan publik.',
    cafe_suspended: 'Gerai yang ditangguhkan tidak dapat memperoleh penempatan publik.',
    cafe_not_approved: 'Gerai harus disetujui sebelum promosi ditampilkan.',
    cafe_closed: 'Gerai harus buka agar promosi dapat ditampilkan.',
    owner_inactive: 'Akun owner tidak aktif.',
    owner_unverified: 'Email owner harus terverifikasi.',
};

function localDateTime(value) {
    if (!value) return 'Belum ditentukan';

    return new Date(value).toLocaleString('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Asia/Jakarta',
    });
}

function localInputDateTime(value) {
    if (!value) return '';

    return new Intl.DateTimeFormat('sv-SE', {
        timeZone: 'Asia/Jakarta',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(new Date(value)).replace(' ', 'T');
}

function jakartaDateTimeToIso(value) {
    return value ? new Date(`${value}:00+07:00`).toISOString() : null;
}

export default function CafePromotionsView({ notify = () => {} }) {
    const [payload, setPayload] = useState(null);
    const [page, setPage] = useState(1);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [form, setForm] = useState(emptyForm);
    const [editingId, setEditingId] = useState(null);
    const [downgradeSelection, setDowngradeSelection] = useState(null);
    const [selectedPromotionIds, setSelectedPromotionIds] = useState([]);
    const [selectionLoading, setSelectionLoading] = useState(true);
    const [selectionSaving, setSelectionSaving] = useState(false);
    const [selectionError, setSelectionError] = useState('');

    const load = useCallback(async (requestedPage = page) => {
        setLoading(true);
        setError('');
        try {
            const [result, selectionResult] = await Promise.all([
                jsonRequest('owner.promotions.index', { params: { page: requestedPage } }),
                jsonRequest('owner.subscription.downgrade.promotions.show'),
            ]);
            setPayload(result.data);
            setDowngradeSelection(selectionResult.data);
            const eligibleIds = new Set((selectionResult.data.candidates || []).map((promotion) => promotion.id));
            setSelectedPromotionIds((selectionResult.data.selectedPromotionIds || []).filter((id) => eligibleIds.has(id)));
            setSelectionError('');
        } catch (failure) {
            setError(failure.message || 'Promosi belum dapat dimuat.');
        } finally {
            setLoading(false);
            setSelectionLoading(false);
        }
    }, [page]);

    useEffect(() => {
        load(page);
    }, [load, page]);

    const submit = async (event) => {
        event.preventDefault();
        setSaving(true);
        setError('');
        try {
            await jsonRequest(editingId ? 'owner.promotions.update' : 'owner.promotions.store', {
                method: editingId ? 'PATCH' : 'POST',
                ...(editingId && { params: { promotion: editingId } }),
                data: {
                    ...form,
                    destination_menu_item_id: form.destination_menu_item_id || null,
                    starts_at: jakartaDateTimeToIso(form.starts_at),
                    ends_at: jakartaDateTimeToIso(form.ends_at),
                },
            });
            setForm(emptyForm);
            setEditingId(null);
            notify(editingId ? 'Draft promosi diperbarui.' : 'Draft promosi tersimpan.');
            setPage(1);
            await load(1);
        } catch (failure) {
            setError(failure.message || 'Draft belum dapat disimpan.');
        } finally {
            setSaving(false);
        }
    };

    const editDraft = (promotion) => {
        setEditingId(promotion.id);
        setForm({
            title: promotion.title,
            description: promotion.description || '',
            destination_menu_item_id: promotion.destinationMenuItemId || '',
            starts_at: localInputDateTime(promotion.startsAt),
            ends_at: localInputDateTime(promotion.endsAt),
        });
        document.getElementById('owner-promotion-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const act = async (promotion, action, label) => {
        const confirmed = window.confirm(
            `${label} promosi “${promotion.title}”? Perubahan ini dicatat dan tidak menghapus histori.`,
        );
        if (!confirmed) return;

        setSaving(true);
        setError('');
        try {
            await jsonRequest(`owner.promotions.${action}`, {
                method: 'POST',
                params: { promotion: promotion.id },
            });
            notify(`Status promosi diperbarui: ${label.toLowerCase()}.`);
            await load(page);
        } catch (failure) {
            setError(failure.message || 'Status promosi belum dapat diperbarui.');
        } finally {
            setSaving(false);
        }
    };

    const saveDowngradeSelection = async (clear = false) => {
        if (!downgradeSelection?.scheduleKey) return;
        const action = clear ? 'menghapus' : 'menyimpan';
        if (!window.confirm(`Konfirmasi ${action} pilihan promosi untuk downgrade? Promosi periode berjalan tidak berubah. Pilihan akan divalidasi kembali saat tanggal efektif.`)) return;

        setSelectionSaving(true);
        setSelectionError('');
        try {
            const result = await jsonRequest(
                clear ? 'owner.subscription.downgrade.promotions.destroy' : 'owner.subscription.downgrade.promotions.update',
                {
                    method: clear ? 'DELETE' : 'PUT',
                    data: {
                        schedule_key: downgradeSelection.scheduleKey,
                        ...(clear ? {} : { promotion_ids: selectedPromotionIds }),
                    },
                },
            );
            setDowngradeSelection(result.data);
            setSelectedPromotionIds(result.data.selectedPromotionIds || []);
            notify(clear ? 'Pilihan promosi dihapus.' : 'Pilihan promosi disimpan untuk downgrade.');
        } catch (failure) {
            setSelectionError(failure.message || 'Pilihan promosi belum dapat disimpan.');
            if (failure.status === 409) {
                await load(page);
            }
        } finally {
            setSelectionSaving(false);
        }
    };

    const slot = payload?.slots;
    const promotions = payload?.data || [];
    const slotMessage = !slot
        ? 'Memuat kuota promosi…'
        : !slot.eligible
            ? slotReasonLabels[slot.reason] || 'Aktivasi promosi belum tersedia.'
            : slot.available < 1
                ? 'Semua slot paket saat ini digunakan.'
                : `${slot.available} slot tersedia`;

    return (
        <section className="space-y-6" aria-labelledby="owner-promotions-heading">
            <header className="flex flex-wrap items-start justify-between gap-4 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm dark:border-stone-800 dark:bg-stone-900">
                <div>
                    <p className="flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.14em] text-amber-800 dark:text-amber-300">
                        <Megaphone className="h-4 w-4" aria-hidden="true" /> Visibilitas gerai
                    </p>
                    <h1 id="owner-promotions-heading" className="mt-2 text-xl font-bold text-stone-900 dark:text-stone-100">
                        Promosi
                    </h1>
                    <p className="mt-1 max-w-2xl text-sm leading-6 text-stone-600 dark:text-stone-300">
                        Promosi menampilkan gerai atau menu. Promosi tidak mengubah harga dan tidak menjamin tayangan.
                    </p>
                </div>
                <div className="min-w-52 rounded-xl bg-stone-50 px-4 py-3 dark:bg-stone-950">
                    <p className="text-xs text-stone-500 dark:text-stone-400">Slot aktif</p>
                    <p className="mt-1 text-lg font-bold text-stone-900 dark:text-white">
                        {slot ? `${slot.used} / ${slot.limit}` : '—'}
                    </p>
                    <p className="mt-1 text-xs text-stone-500 dark:text-stone-400">
                        {slotMessage}
                    </p>
                </div>
            </header>

            {error && (
                <div role="alert" className="flex gap-3 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
                    <AlertCircle aria-hidden="true" className="h-5 w-5 shrink-0" />
                    <span>{error}</span>
                    <button type="button" onClick={() => load(page)} className="ml-auto inline-flex shrink-0 items-center gap-1 font-semibold underline">
                        <RefreshCw className="h-3.5 w-3.5" aria-hidden="true" /> Coba lagi
                    </button>
                </div>
            )}

            <section className="space-y-4 rounded-2xl border border-amber-200 bg-amber-50/70 p-5 shadow-sm dark:border-amber-900/70 dark:bg-amber-950/20" aria-labelledby="downgrade-promotion-selection-heading">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 id="downgrade-promotion-selection-heading" className="font-semibold text-stone-900 dark:text-white">Promosi yang dipertahankan saat downgrade</h2>
                        <p className="mt-1 max-w-3xl text-sm leading-6 text-stone-600 dark:text-stone-300">
                            Pilihan ini tidak mengubah promosi pada periode berjalan. Kami akan memeriksa ulang status dan kuota saat downgrade berlaku; promosi yang sudah tidak memenuhi syarat tidak akan diaktifkan kembali.
                        </p>
                    </div>
                    <button type="button" disabled={selectionLoading || selectionSaving} onClick={() => load(page)} className="rounded-lg border border-amber-300 px-3 py-2 text-xs font-semibold text-amber-950 disabled:opacity-50 dark:border-amber-800 dark:text-amber-200">
                        {selectionLoading ? 'Memuat…' : 'Muat ulang'}
                    </button>
                </div>

                {selectionError && <p role="alert" className="rounded-lg border border-rose-200 bg-white px-3 py-2 text-sm text-rose-800 dark:border-rose-900 dark:bg-stone-900 dark:text-rose-200">{selectionError}</p>}

                {selectionLoading ? (
                    <p role="status" className="text-sm text-stone-600 dark:text-stone-300">Memuat jadwal downgrade…</p>
                ) : !downgradeSelection?.scheduleKey ? (
                    <p className="rounded-lg bg-white/80 p-4 text-sm text-stone-600 dark:bg-stone-900/70 dark:text-stone-300">{downgradeSelection?.message || 'Belum ada downgrade terjadwal.'}</p>
                ) : (
                    <div className="space-y-4">
                        <div className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                            <div className="rounded-lg bg-white/80 p-3 dark:bg-stone-900/70"><span className="block text-xs text-stone-500">Paket saat ini</span><strong className="mt-1 block capitalize text-stone-900 dark:text-white">{downgradeSelection.currentPlan || '—'} · {downgradeSelection.currentSlotLimit} slot</strong></div>
                            <div className="rounded-lg bg-white/80 p-3 dark:bg-stone-900/70"><span className="block text-xs text-stone-500">Paket tujuan</span><strong className="mt-1 block capitalize text-stone-900 dark:text-white">{downgradeSelection.targetPlan || '—'} · {downgradeSelection.targetSlotLimit} slot</strong></div>
                            <div className="rounded-lg bg-white/80 p-3 dark:bg-stone-900/70"><span className="block text-xs text-stone-500">Efektif</span><strong className="mt-1 block text-stone-900 dark:text-white">{localDateTime(downgradeSelection.effectiveAt)}</strong></div>
                            <div className="rounded-lg bg-white/80 p-3 dark:bg-stone-900/70"><span className="block text-xs text-stone-500">Slot terpakai saat ini</span><strong className="mt-1 block text-stone-900 dark:text-white">{downgradeSelection.activePromotionCount} / {downgradeSelection.currentSlotLimit}</strong></div>
                        </div>
                        {downgradeSelection.editable ? (
                            <>
                                <p className="text-xs text-stone-600 dark:text-stone-300">Pilih hingga {downgradeSelection.targetSlotLimit} promosi aktif. Jika tidak memilih, sistem mempertahankan promosi aktif paling awal, lalu memakai ID terkecil sebagai pemecah seri.</p>
                                {downgradeSelection.selectedPromotions?.some((promotion) => !promotion.eligible) && (
                                    <div role="status" className="rounded-lg border border-amber-300 bg-white/80 p-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-stone-900/70 dark:text-amber-100">
                                        <p className="font-semibold">Pilihan tersimpan yang perlu ditinjau</p>
                                        <ul className="mt-1 list-inside list-disc">
                                            {downgradeSelection.selectedPromotions.filter((promotion) => !promotion.eligible).map((promotion) => (
                                                <li key={promotion.id}>{promotion.title} — {statusLabels[promotion.status] || 'Tidak memenuhi syarat'}; pilihan ini akan dibersihkan saat Anda menyimpan perubahan.</li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                                {downgradeSelection.candidates?.length ? (
                                    <fieldset disabled={selectionSaving} className="space-y-2">
                                        <legend className="mb-2 text-sm font-medium text-stone-800 dark:text-stone-100">Promosi aktif yang dapat dipilih</legend>
                                        {downgradeSelection.candidates.map((promotion) => {
                                            const checked = selectedPromotionIds.includes(promotion.id);
                                            const atLimit = selectedPromotionIds.length >= downgradeSelection.targetSlotLimit;
                                            return (
                                                <label key={promotion.id} className="flex items-center gap-3 rounded-lg border border-stone-200 bg-white p-3 text-sm dark:border-stone-800 dark:bg-stone-900">
                                                    <input type="checkbox" checked={checked} disabled={!checked && atLimit} onChange={(event) => setSelectedPromotionIds((current) => event.target.checked ? [...current, promotion.id] : current.filter((id) => id !== promotion.id))} className="rounded border-stone-300 text-amber-800 focus:ring-amber-700" />
                                                    <span className="min-w-0 flex-1"><strong className="block text-stone-900 dark:text-white">{promotion.title}</strong><span className="text-xs text-stone-500">Aktif sejak {localDateTime(promotion.activatedAt)} · berakhir {localDateTime(promotion.endsAt)}</span></span>
                                                </label>
                                            );
                                        })}
                                    </fieldset>
                                ) : (
                                    <p className="rounded-lg bg-white/80 p-4 text-sm text-stone-600 dark:bg-stone-900/70 dark:text-stone-300">Tidak ada promosi aktif yang dapat dipilih. Sistem akan memakai fallback jika masih ada promosi yang memenuhi syarat saat downgrade.</p>
                                )}
                                <div className="flex flex-wrap gap-2">
                                    <button type="button" disabled={selectionSaving || selectedPromotionIds.length > downgradeSelection.targetSlotLimit} onClick={() => saveDowngradeSelection(false)} className="rounded-lg bg-amber-800 px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{selectionSaving ? 'Menyimpan…' : 'Simpan pilihan'}</button>
                                    {downgradeSelection.selectedPromotionIds?.length > 0 && <button type="button" disabled={selectionSaving} onClick={() => saveDowngradeSelection(true)} className="rounded-lg border border-stone-300 px-4 py-2.5 text-sm font-semibold text-stone-700 disabled:opacity-50 dark:border-stone-700 dark:text-stone-200">Hapus pilihan</button>}
                                </div>
                            </>
                        ) : (
                            <p className="rounded-lg bg-white/80 p-4 text-sm text-stone-600 dark:bg-stone-900/70 dark:text-stone-300">{downgradeSelection.message}</p>
                        )}
                    </div>
                )}
            </section>

            <form id="owner-promotion-form" onSubmit={submit} className="grid gap-4 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm dark:border-stone-800 dark:bg-stone-900 md:grid-cols-2">
                <div className="md:col-span-2">
                    <h2 className="font-semibold text-stone-900 dark:text-white">
                        {editingId ? 'Ubah draft promosi' : 'Buat draft promosi'}
                    </h2>
                    <p className="mt-1 text-xs text-stone-500 dark:text-stone-400">
                        Simpan draft terlebih dahulu untuk menambahkan satu gambar utama opsional. Gambar tidak mengubah jadwal atau mengaktifkan promosi.
                    </p>
                </div>
                <label className="text-sm font-medium text-stone-700 dark:text-stone-200">
                    Judul
                    <input required maxLength={160} value={form.title} onChange={(event) => setForm({ ...form, title: event.target.value })} className="mt-1.5 block w-full rounded-lg border-stone-300 text-sm dark:border-stone-700 dark:bg-stone-950" />
                </label>
                <label className="text-sm font-medium text-stone-700 dark:text-stone-200">
                    Tujuan menu (opsional)
                    <select value={form.destination_menu_item_id} onChange={(event) => setForm({ ...form, destination_menu_item_id: event.target.value })} className="mt-1.5 block w-full rounded-lg border-stone-300 text-sm dark:border-stone-700 dark:bg-stone-950">
                        <option value="">Halaman gerai</option>
                        {(payload?.menuItems || []).map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                    </select>
                </label>
                <label className="text-sm font-medium text-stone-700 dark:text-stone-200 md:col-span-2">
                    Deskripsi
                    <textarea maxLength={2000} rows={3} value={form.description} onChange={(event) => setForm({ ...form, description: event.target.value })} className="mt-1.5 block w-full rounded-lg border-stone-300 text-sm dark:border-stone-700 dark:bg-stone-950" />
                </label>
                <label className="text-sm font-medium text-stone-700 dark:text-stone-200">
                    Mulai (Asia/Jakarta)
                    <input type="datetime-local" value={form.starts_at} onChange={(event) => setForm({ ...form, starts_at: event.target.value })} className="mt-1.5 block w-full rounded-lg border-stone-300 text-sm dark:border-stone-700 dark:bg-stone-950" />
                </label>
                <label className="text-sm font-medium text-stone-700 dark:text-stone-200">
                    Berakhir (Asia/Jakarta)
                    <input type="datetime-local" value={form.ends_at} onChange={(event) => setForm({ ...form, ends_at: event.target.value })} className="mt-1.5 block w-full rounded-lg border-stone-300 text-sm dark:border-stone-700 dark:bg-stone-950" />
                </label>
                <div className="flex flex-wrap gap-2 md:col-span-2">
                    <button type="submit" disabled={saving} className="inline-flex items-center gap-2 rounded-lg bg-amber-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-amber-900 disabled:cursor-not-allowed disabled:opacity-60">
                        <Plus aria-hidden="true" className="h-4 w-4" />
                        {saving ? 'Menyimpan…' : editingId ? 'Simpan perubahan' : 'Simpan draft'}
                    </button>
                    {editingId && (
                        <button type="button" onClick={() => { setEditingId(null); setForm(emptyForm); }} className="rounded-lg border border-stone-300 px-4 py-2.5 text-sm font-semibold text-stone-700 dark:border-stone-700 dark:text-stone-200">
                            Batal mengubah
                        </button>
                    )}
                </div>
            </form>

            <div className="overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-sm dark:border-stone-800 dark:bg-stone-900">
                <div className="flex items-center justify-between border-b border-stone-100 px-5 py-4 dark:border-stone-800">
                    <div>
                        <h2 className="font-semibold text-stone-900 dark:text-white">Histori promosi</h2>
                        <p className="mt-1 text-xs text-stone-500 dark:text-stone-400">Promosi lama tetap tersedia setelah perubahan paket.</p>
                    </div>
                    <button type="button" disabled={loading} onClick={() => load(page)} aria-label="Muat ulang promosi" className="rounded-lg p-2 text-stone-600 hover:bg-stone-100 disabled:opacity-50 dark:text-stone-300 dark:hover:bg-stone-800">
                        <RefreshCw className="h-4 w-4" aria-hidden="true" />
                    </button>
                </div>

                {loading ? (
                    <div role="status" className="flex items-center justify-center gap-2 p-12 text-sm text-stone-500">
                        <LoaderCircle className="h-4 w-4 animate-spin" aria-hidden="true" /> Memuat promosi…
                    </div>
                ) : error && !payload ? (
                    <div className="p-12 text-center text-sm text-stone-600 dark:text-stone-300">
                        Promosi belum dapat dimuat. Gunakan tombol coba lagi setelah koneksi pulih.
                    </div>
                ) : promotions.length === 0 ? (
                    <div className="p-12 text-center">
                        <Megaphone className="mx-auto h-8 w-8 text-stone-300" aria-hidden="true" />
                        <p className="mt-3 font-medium text-stone-800 dark:text-white">Belum ada promosi</p>
                        <p className="mt-1 text-sm text-stone-500">Draft pertama Anda akan muncul di sini.</p>
                    </div>
                ) : (
                    <ul className="divide-y divide-stone-100 dark:divide-stone-800">
                        {promotions.map((promotion) => (
                            <li key={promotion.id} className="flex flex-col gap-4 p-5 lg:flex-row lg:items-start lg:justify-between">
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="font-semibold text-stone-900 dark:text-white">{promotion.title}</h3>
                                        <span className="rounded-full bg-stone-100 px-2.5 py-1 text-xs font-medium text-stone-700 dark:bg-stone-800 dark:text-stone-200">
                                            {statusLabels[promotion.status] || promotion.status}
                                        </span>
                                    </div>
                                    <p className="mt-1 line-clamp-2 text-sm text-stone-600 dark:text-stone-300">
                                        {promotion.description || 'Tanpa deskripsi.'}
                                    </p>
                                    {promotion.status === 'draft' ? (
                                        <PromotionMediaEditor
                                            promotion={promotion}
                                            onUpdated={() => load(page)}
                                            notify={notify}
                                        />
                                    ) : promotion.imageUrl ? (
                                        <figure className="mt-4 max-w-xs">
                                            <img
                                                src={promotion.imageUrl}
                                                srcSet={promotion.imageSrcSet || undefined}
                                                sizes="(max-width: 639px) 100vw, 24rem"
                                                alt={`Gambar tersimpan untuk promosi ${promotion.title}`}
                                                width={promotion.imageWidth || 320}
                                                height={promotion.imageHeight || 200}
                                                loading="lazy"
                                                className="aspect-[16/10] w-full rounded-lg border border-stone-200 bg-stone-50 object-cover dark:border-stone-700 dark:bg-stone-950"
                                            />
                                            <figcaption className="mt-1 text-xs text-stone-500">Pratinjau owner; penayangan publik belum tersedia.</figcaption>
                                        </figure>
                                    ) : null}
                                    {promotion.destinationMenuItemName && (
                                        <p className="mt-1 text-xs font-medium text-amber-800 dark:text-amber-300">
                                            Tujuan menu: {promotion.destinationMenuItemName}
                                        </p>
                                    )}
                                    <p className="mt-2 inline-flex items-center gap-1.5 text-xs text-stone-500">
                                        <CalendarClock aria-hidden="true" className="h-3.5 w-3.5" />
                                        {localDateTime(promotion.startsAt)} – {localDateTime(promotion.endsAt)}
                                    </p>
                                    {promotion.pauseReason && (
                                        <p className="mt-1 text-xs text-amber-800 dark:text-amber-300">
                                            Alasan jeda: {promotion.pauseReason.replaceAll('_', ' ')}
                                        </p>
                                    )}
                                    {promotion.statusHistory?.length > 0 && (
                                        <details className="mt-3 text-xs text-stone-600 dark:text-stone-300">
                                            <summary className="w-fit cursor-pointer font-semibold underline underline-offset-2">Riwayat status</summary>
                                            <ul className="mt-2 space-y-1.5 border-l border-stone-200 pl-3 dark:border-stone-700">
                                                {promotion.statusHistory.map((entry) => (
                                                    <li key={`${entry.action}-${entry.at}`}>
                                                        <span className="font-medium">{entry.statusBefore || '—'} → {entry.statusAfter || '—'}</span>
                                                        {' · '}{entry.reason?.replaceAll('_', ' ') || entry.action.replaceAll('.', ' ')}
                                                        {' · '}{localDateTime(entry.at)}
                                                    </li>
                                                ))}
                                            </ul>
                                        </details>
                                    )}
                                </div>

                                <div className="flex flex-wrap gap-2 lg:max-w-80 lg:justify-end">
                                    {promotion.status === 'draft' && (
                                        <>
                                            <button type="button" disabled={saving} onClick={() => editDraft(promotion)} className="rounded-lg border border-stone-300 px-3 py-2 text-xs font-semibold text-stone-700 dark:border-stone-700 dark:text-stone-200">Ubah draft</button>
                                            <button type="button" disabled={saving || !slot?.eligible || slot.available < 1} onClick={() => act(promotion, 'activate', 'Aktifkan')} className="rounded-lg bg-amber-800 px-3 py-2 text-xs font-semibold text-white disabled:opacity-50">Aktifkan sekarang</button>
                                            {promotion.startsAt && <button type="button" disabled={saving || !slot?.eligible} onClick={() => act(promotion, 'schedule', 'Jadwalkan')} className="rounded-lg border border-stone-300 px-3 py-2 text-xs font-semibold text-stone-700 disabled:opacity-50 dark:border-stone-700 dark:text-stone-200">Jadwalkan</button>}
                                        </>
                                    )}
                                    {['active', 'scheduled'].includes(promotion.status) && (
                                        <button type="button" disabled={saving} onClick={() => act(promotion, 'pause', 'Jeda')} className="rounded-lg border border-stone-300 px-3 py-2 text-xs font-semibold text-stone-700 disabled:opacity-50 dark:border-stone-700 dark:text-stone-200">Jeda</button>
                                    )}
                                    {promotion.status === 'paused' && (
                                        <button type="button" disabled={saving || !slot?.eligible || slot.available < 1} onClick={() => act(promotion, 'resume', 'Lanjutkan')} className="rounded-lg bg-amber-800 px-3 py-2 text-xs font-semibold text-white disabled:opacity-50">Lanjutkan manual</button>
                                    )}
                                    {!['ended', 'canceled'].includes(promotion.status) && (
                                        <button type="button" disabled={saving} onClick={() => act(promotion, 'cancel', 'Batalkan')} className="rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-800 disabled:opacity-50 dark:border-rose-900 dark:text-rose-300">Batalkan</button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}

                {payload?.pagination?.lastPage > 1 && (
                    <div className="flex items-center justify-between gap-3 border-t border-stone-100 px-5 py-4 text-sm dark:border-stone-800">
                        <span className="text-stone-500">Halaman {payload.pagination.currentPage} dari {payload.pagination.lastPage} · {payload.pagination.total} promosi</span>
                        <div className="flex gap-2">
                            <button type="button" disabled={page <= 1 || loading} onClick={() => setPage((current) => current - 1)} className="rounded-lg border px-3 py-1.5 disabled:opacity-40">Sebelumnya</button>
                            <button type="button" disabled={page >= payload.pagination.lastPage || loading} onClick={() => setPage((current) => current + 1)} className="rounded-lg border px-3 py-1.5 disabled:opacity-40">Berikutnya</button>
                        </div>
                    </div>
                )}
            </div>
        </section>
    );
}
