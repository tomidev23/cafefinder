import { useEffect, useRef, useState } from 'react';
import { CheckCircle2, Coffee, Minus, Plus } from 'lucide-react';
import { jsonRequest } from '@/utils/jsonRequest';
import VisitorDialog from './VisitorDialog';

const money = (value) => new Intl.NumberFormat('id-ID', {
    style: 'currency', currency: 'IDR', maximumFractionDigits: 0,
}).format(Number(value) || 0);

export default function OrderModal({ isOpen, onClose, cafe, onOrderComplete, isAuthenticated = false, selectedMenuItemId = null }) {
    const [catalog, setCatalog] = useState({ cafeId: null, menuItems: [], tables: [], loading: false });
    const [catalogAttempt, setCatalogAttempt] = useState(0);
    const items = catalog.cafeId === cafe?.id ? catalog.menuItems : [];
    const tables = catalog.cafeId === cafe?.id ? catalog.tables : [];
    const [tableId, setTableId] = useState('');
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [savedOrder, setSavedOrder] = useState(null);
    const submissionActive = useRef(false);

    const storageKey = `visitor-order:${cafe?.id}`;

    useEffect(() => {
        if (!isOpen) return undefined;
        const controller = new AbortController();
        setBusy(false);
        setTableId('');
        setNote('');
        setError('');
        setSavedOrder(null);
        if (!isAuthenticated || !cafe?.id) return;
        try {
            const pending = JSON.parse(window.sessionStorage.getItem(storageKey) ?? 'null');
            if (pending?.reference) {
                setBusy(true);
                jsonRequest('visitor.orders.recover', { params: { reference: pending.reference, cafe_id: cafe.id }, signal: controller.signal })
                    .then(({ order }) => {
                        if (controller.signal.aborted) return;
                        window.sessionStorage.removeItem(storageKey);
                        setSavedOrder(order);
                        onOrderComplete?.(order);
                    })
                    .catch((failure) => {
                        if (controller.signal.aborted) return;
                        if (failure.status === 404) window.sessionStorage.removeItem(storageKey);
                        else setError(failure.message || 'Status pesanan belum dapat dipastikan. Muat ulang untuk memeriksa kembali.');
                    })
                    .finally(() => {
                        if (!controller.signal.aborted) setBusy(false);
                    });
            }
        } catch {
            window.sessionStorage.removeItem(storageKey);
        }

        return () => controller.abort();
    }, [isOpen, cafe?.id]);

    useEffect(() => {
        if (!isOpen || !isAuthenticated || !cafe?.id) {
            setCatalog({ cafeId: null, menuItems: [], tables: [], loading: false });
            return undefined;
        }

        const controller = new AbortController();
        setCatalog({ cafeId: cafe.id, menuItems: [], tables: [], loading: true });
        setError('');

        jsonRequest('visitor.cafes.order-catalog', {
            params: { cafe: cafe.id },
            signal: controller.signal,
        }).then((result) => {
            if (controller.signal.aborted) return;
            const menuItems = Array.isArray(result.menuItems) ? result.menuItems.map((item) => ({
                ...item,
                qty: selectedMenuItemId && String(item.id) === String(selectedMenuItemId) ? 1 : 0,
            })) : [];
            setCatalog({
                cafeId: cafe.id,
                menuItems,
                tables: Array.isArray(result.tables) ? result.tables : [],
                loading: false,
            });
        }).catch((failure) => {
            if (controller.signal.aborted) return;
            setCatalog({ cafeId: cafe.id, menuItems: [], tables: [], loading: false });
            setError(failure.message || 'Menu gerai belum dapat dimuat. Coba lagi.');
        });

        return () => controller.abort();
    }, [isOpen, isAuthenticated, cafe?.id, selectedMenuItemId, catalogAttempt]);

    if (!isOpen) return null;

    const selected = items.filter((item) => item.qty > 0);
    const subtotal = selected.reduce((sum, item) => sum + Number(item.price) * item.qty, 0);
    const update = (id, delta) => setCatalog((current) => ({
        ...current,
        menuItems: current.menuItems.map((item) => (
        String(item.id) === String(id)
            ? { ...item, qty: Math.min(99, Math.max(0, item.qty + delta)) }
            : item
        )),
    }));

    const submit = async () => {
        if (submissionActive.current || busy) return;
        if (!isAuthenticated) {
            setError('Masuk dan verifikasi email terlebih dahulu untuk memesan.');
            return;
        }
        if (selected.length === 0) {
            setError('Pilih setidaknya satu menu.');
            return;
        }
        submissionActive.current = true;
        setBusy(true);
        setError('');
        try {
            const pending = JSON.parse(window.sessionStorage.getItem(storageKey) ?? 'null');
            const reference = pending?.reference ?? globalThis.crypto.randomUUID();
            window.sessionStorage.setItem(storageKey, JSON.stringify({ reference }));
            const result = await jsonRequest('visitor.orders.store', {
                method: 'POST',
                data: {
                    cafe_id: cafe.id,
                    idempotency_key: reference,
                    payment_method: 'cash_on_site',
                    order_type: tableId ? 'dine-in' : 'take-away',
                    ...(tableId && { table_id: Number(tableId) }),
                    note: note || null,
                    items: selected.map((item) => ({ menu_item_id: Number(item.id), quantity: item.qty })),
                },
            });
            window.sessionStorage.removeItem(storageKey);
            setSavedOrder(result.order);
            onOrderComplete?.(result.order);
        } catch (failure) {
            if (failure.status === 422) window.sessionStorage.removeItem(storageKey);
            setError(failure.message || 'Pesanan belum terkonfirmasi. Periksa histori sebelum mencoba kembali.');
        } finally {
            submissionActive.current = false;
            setBusy(false);
        }
    };

    return (
        <VisitorDialog
            isOpen={isOpen}
            onClose={onClose}
            title={cafe?.name || 'Pesanan kafe'}
            eyebrow="Pesanan ke gerai"
            maxWidth="2xl"
            closeDisabled={busy}
            closeLabel="Tutup dialog pesanan"
        >
                <div className="min-h-0 space-y-5 overflow-y-auto p-4 sm:p-6">
                    {savedOrder ? (
                        <div role="status" className="rounded-2xl border border-emerald-200 bg-emerald-50 p-5">
                            <div className="flex items-center gap-2 font-bold text-emerald-900"><CheckCircle2 className="h-5 w-5" />Pesanan tercatat, menunggu konfirmasi gerai</div>
                            <p className="mt-2 text-sm text-emerald-900">{savedOrder.order_code ?? savedOrder.code} · status {savedOrder.status}</p>
                            <p className="mt-1 text-sm text-emerald-900">Total {money(savedOrder.totalMinor ? savedOrder.totalMinor / 100 : savedOrder.total_amount)} · bayar tunai di gerai setelah pesanan diterima.</p>
                            <p className="mt-1 text-xs text-emerald-800">Pembayaran belum dikonfirmasi. QRIS dan kartu belum tersedia.</p>
                        </div>
                    ) : (
                        <>
                            {!isAuthenticated && <p role="alert" className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Masuk dan verifikasi email sebelum mengirim pesanan.</p>}
                            {catalog.loading && <p role="status" aria-live="polite" className="rounded-xl bg-stone-50 p-3 text-sm text-stone-600">Memuat menu dan meja gerai…</p>}
                            {!catalog.loading && error && catalog.cafeId === cafe?.id && (
                                <button type="button" onClick={() => setCatalogAttempt((attempt) => attempt + 1)} className="rounded-lg border border-stone-300 px-3 py-2 text-xs font-semibold text-stone-700 hover:bg-stone-50">Coba muat menu lagi</button>
                            )}
                            {tables.length > 0 && (
                                <label className="block text-sm font-semibold text-stone-800">Meja (opsional)
                                    <select value={tableId} onChange={(event) => setTableId(event.target.value)} className="mt-2 block w-full rounded-xl border-stone-200 text-sm">
                                        <option value="">Bawa pulang</option>
                                        {tables.filter((table) => table.isAvailable).map((table) => <option key={table.tableId ?? table.id} value={table.tableId ?? table.id}>{table.name} · {table.seats}</option>)}
                                    </select>
                                </label>
                            )}
                            <div className="space-y-3">
                                {catalog.loading ? null : items.length ? items.map((item) => (
                                    <article key={item.id} className="flex items-center justify-between gap-3 rounded-2xl border border-stone-200 p-3 sm:gap-4 sm:p-4">
                                        <div className="flex min-w-0 items-center gap-3">
                                            <div className="h-14 w-14 shrink-0 overflow-hidden rounded-lg bg-stone-100 sm:h-16 sm:w-16">
                                                {item.image ? (
                                                    <>
                                                        <img
                                                            src={item.image}
                                                            srcSet={item.imageSrcSet || undefined}
                                                            sizes="64px"
                                                            alt={`Foto menu ${item.name}`}
                                                            width="64"
                                                            height="64"
                                                            loading="lazy"
                                                            onError={(event) => {
                                                                event.currentTarget.removeAttribute('srcset');
                                                                event.currentTarget.hidden = true;
                                                                event.currentTarget.nextElementSibling?.removeAttribute('hidden');
                                                            }}
                                                            className="h-full w-full object-cover"
                                                        />
                                                        <div hidden className="flex h-full w-full items-center justify-center text-stone-400">
                                                            <Coffee aria-hidden="true" className="h-6 w-6" />
                                                        </div>
                                                    </>
                                                ) : <Coffee aria-hidden="true" className="m-auto h-6 w-6 translate-y-4 text-stone-400" />}
                                            </div>
                                            <div className="min-w-0"><h3 className="truncate text-sm font-semibold text-stone-900">{item.name}</h3><p className="mt-1 text-xs text-stone-500">{money(item.price)}</p></div>
                                        </div>
                                        <div className="flex items-center gap-3">
                                            <button type="button" aria-label={`Kurangi ${item.name}`} onClick={() => update(item.id, -1)} disabled={item.qty === 0} className="rounded-lg border p-2 disabled:opacity-40"><Minus className="h-4 w-4" /></button>
                                            <span aria-live="polite" className="w-5 text-center text-sm font-bold">{item.qty}</span>
                                            <button type="button" aria-label={`Tambah ${item.name}`} onClick={() => update(item.id, 1)} className="rounded-lg border p-2"><Plus className="h-4 w-4" /></button>
                                        </div>
                                    </article>
                                )) : !error && catalog.cafeId === cafe?.id ? <div className="rounded-2xl border border-dashed p-8 text-center text-sm text-stone-500"><Coffee className="mx-auto mb-2 h-6 w-6" />Menu belum tersedia.</div> : null}
                            </div>
                            <label className="block text-sm font-semibold text-stone-800">Catatan untuk gerai (opsional)
                                <textarea maxLength={500} value={note} onChange={(event) => setNote(event.target.value)} className="mt-2 block w-full rounded-xl border-stone-200 text-sm" rows={2} />
                            </label>
                            <div className="rounded-2xl bg-[#FAF8F5] p-4 text-sm">
                                <div className="flex justify-between"><span>Subtotal perkiraan</span><span>{money(subtotal)}</span></div>
                                <p className="mt-2 text-xs text-stone-500">Harga dan pajak dihitung ulang oleh server. Total final tampil setelah pesanan tersimpan.</p>
                                <p className="mt-2 text-xs font-semibold text-amber-900">Pembayaran tunai dilakukan di gerai setelah pesanan dikonfirmasi.</p>
                            </div>
                        </>
                    )}
                    {error && <p role="alert" className="rounded-xl bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}
                </div>

                <footer className="flex shrink-0 items-center justify-between gap-3 border-t border-stone-200 px-4 py-4 sm:px-6">
                    {!savedOrder && <span className="text-sm font-bold text-stone-800">{money(subtotal)}</span>}
                    <button type="button" disabled={busy || catalog.loading || Boolean(savedOrder) || selected.length === 0} onClick={() => void submit()} className="ml-auto min-h-11 rounded-xl bg-[#56311F] px-5 py-3 text-sm font-bold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 disabled:opacity-50">
                        {busy ? 'Memproses...' : savedOrder ? 'Pesanan tersimpan' : 'Kirim pesanan'}
                    </button>
                </footer>
        </VisitorDialog>
    );
}
