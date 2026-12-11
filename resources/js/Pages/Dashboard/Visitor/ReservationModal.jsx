import { useEffect, useMemo, useState } from 'react';
import { Calendar, Clock, MapPin, X } from 'lucide-react';
import { jsonRequest } from '@/utils/jsonRequest';

const today = () => new Date().toLocaleDateString('en-CA');

export default function ReservationModal({ isOpen, onClose, cafe, onReservationComplete, isAuthenticated = false }) {
    const [date, setDate] = useState('');
    const [slots, setSlots] = useState([]);
    const [slot, setSlot] = useState('');
    const [tableId, setTableId] = useState('');
    const [guests, setGuests] = useState(2);
    const [notes, setNotes] = useState('');
    const [loading, setLoading] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');
    const [created, setCreated] = useState(null);
    const storageKey = `visitor-reservation:${cafe?.id}`;

    const currentSlot = slots.find((entry) => entry.time === slot);
    const availableTables = currentSlot?.tables ?? [];
    const table = useMemo(() => availableTables.find((entry) => String(entry.id) === String(tableId)), [availableTables, tableId]);

    useEffect(() => {
        if (!isOpen) return;
        setDate('');
        setSlots([]);
        setSlot('');
        setTableId('');
        setGuests(2);
        setNotes('');
        setError('');
        setCreated(null);
        if (!isAuthenticated || !cafe?.id) return;
        try {
            const pending = JSON.parse(window.sessionStorage.getItem(storageKey) ?? 'null');
            if (pending?.reference) {
                setLoading(true);
                jsonRequest('visitor.reservations.recover', {
                    params: { reference: pending.reference, cafe_id: cafe.id },
                }).then(({ reservation }) => {
                    window.sessionStorage.removeItem(storageKey);
                    setCreated(reservation);
                    onReservationComplete?.(reservation);
                }).catch((failure) => {
                    if (failure.status === 404) window.sessionStorage.removeItem(storageKey);
                    else setError(failure.message || 'Status reservasi belum dapat dipastikan. Coba periksa kembali.');
                }).finally(() => setLoading(false));
            }
        } catch {
            window.sessionStorage.removeItem(storageKey);
        }
    }, [isOpen, cafe?.id]);

    useEffect(() => {
        if (!isOpen || !date || !isAuthenticated || !cafe?.id) return;
        const controller = new AbortController();
        setLoading(true);
        setError('');
        jsonRequest('visitor.reservations.slots', {
            params: { cafe: cafe.id, date }, signal: controller.signal,
        }).then(({ slots: available }) => {
            setSlots(available ?? []);
            setSlot('');
            setTableId('');
        }).catch((failure) => {
            if (failure.name !== 'AbortError') setError(failure.message);
        }).finally(() => setLoading(false));
        return () => controller.abort();
    }, [isOpen, date, cafe?.id, isAuthenticated]);

    if (!isOpen) return null;

    const submit = async (event) => {
        event.preventDefault();
        if (!isAuthenticated) {
            setError('Masuk dan verifikasi email terlebih dahulu untuk membuat reservasi.');
            return;
        }
        setSubmitting(true);
        setError('');
        try {
            const pending = JSON.parse(window.sessionStorage.getItem(storageKey) ?? 'null');
            const reference = pending?.reference ?? globalThis.crypto.randomUUID();
            window.sessionStorage.setItem(storageKey, JSON.stringify({ reference }));
            const result = await jsonRequest('visitor.reservations.store', {
                method: 'POST',
                data: {
                    cafe_id: cafe.id,
                    idempotency_key: reference,
                    table_id: Number(tableId),
                    reservation_date: date,
                    time_slot: slot,
                    guests,
                    notes: notes || null,
                },
            });
            window.sessionStorage.removeItem(storageKey);
            setCreated(result.reservation);
            onReservationComplete?.(result.reservation);
        } catch (failure) {
            if (failure.status === 422) window.sessionStorage.removeItem(storageKey);
            setError(failure.message);
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-black/60 p-4" role="presentation">
            <section role="dialog" aria-modal="true" aria-labelledby="visitor-reservation-title" className="my-6 w-full max-w-xl overflow-hidden rounded-3xl border border-stone-200 bg-white shadow-2xl">
                <header className="flex items-center justify-between border-b border-stone-200 bg-[#FAF8F5] px-6 py-4">
                    <div>
                        <p className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-amber-900"><Calendar className="h-4 w-4" />Reservasi meja</p>
                        <h2 id="visitor-reservation-title" className="mt-1 text-xl font-bold text-stone-900">{cafe?.name}</h2>
                        <p className="mt-1 flex items-center gap-1 text-xs text-stone-500"><MapPin className="h-3 w-3" />{cafe?.area}</p>
                    </div>
                    <button type="button" onClick={onClose} aria-label="Tutup dialog reservasi" className="rounded-full p-2 text-stone-500 hover:bg-stone-200"><X className="h-5 w-5" /></button>
                </header>
                {created ? (
                    <div role="status" className="p-6">
                        <div className="rounded-2xl border border-emerald-200 bg-emerald-50 p-5">
                            <h3 className="font-bold text-emerald-900">Permintaan reservasi tersimpan</h3>
                            <p className="mt-2 text-sm text-emerald-900">{created.code} · {created.date} · {created.timeSlot}</p>
                            <p className="mt-1 text-xs text-emerald-800">Status menunggu konfirmasi gerai.</p>
                        </div>
                        <button type="button" onClick={onClose} className="mt-5 rounded-xl bg-[#56311F] px-5 py-3 text-sm font-bold text-white">Selesai</button>
                    </div>
                ) : (
                    <form onSubmit={submit} className="max-h-[75vh] space-y-5 overflow-y-auto p-6">
                        {!isAuthenticated && <p role="alert" className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Masuk dan verifikasi email sebelum membuat reservasi.</p>}
                        <label className="block text-sm font-semibold text-stone-800">Tanggal
                            <input type="date" min={today()} required value={date} onChange={(event) => setDate(event.target.value)} className="mt-2 block w-full rounded-xl border-stone-200" />
                        </label>
                        {date && <fieldset>
                            <legend className="mb-2 text-sm font-semibold text-stone-800">Slot dua jam</legend>
                            {loading ? <p role="status" className="text-sm text-stone-500">Memuat jam dan meja...</p> : slots.length ? (
                                <div className="grid grid-cols-2 gap-2">
                                    {slots.map((entry) => <button type="button" key={entry.time} disabled={entry.tables.length === 0} aria-pressed={slot === entry.time} onClick={() => { setSlot(entry.time); setTableId(''); }} className={`rounded-xl border px-3 py-3 text-sm font-semibold disabled:opacity-40 ${slot === entry.time ? 'border-[#56311F] bg-amber-50 text-[#56311F]' : 'border-stone-200 text-stone-700'}`}><Clock className="mr-1 inline h-4 w-4" />{entry.time}</button>)}
                                </div>
                            ) : <p className="rounded-xl border border-dashed border-stone-200 p-4 text-sm text-stone-500">Tidak ada slot pada tanggal ini. Gerai belum mengatur jam atau semua meja sudah terisi.</p>}
                        </fieldset>}
                        {currentSlot && <label className="block text-sm font-semibold text-stone-800">Meja
                            <select required value={tableId} onChange={(event) => setTableId(event.target.value)} className="mt-2 block w-full rounded-xl border-stone-200">
                                <option value="">Pilih meja</option>
                                {availableTables.filter((entry) => entry.capacity >= guests).map((entry) => <option key={entry.id} value={entry.id}>{entry.name} · {entry.capacity} kursi · {entry.area}</option>)}
                            </select>
                        </label>}
                        <label className="block text-sm font-semibold text-stone-800">Jumlah tamu
                            <input type="number" min="1" max={table?.capacity ?? 100} required value={guests} onChange={(event) => setGuests(Number(event.target.value))} className="mt-2 block w-full rounded-xl border-stone-200" />
                        </label>
                        <label className="block text-sm font-semibold text-stone-800">Catatan (opsional)
                            <textarea maxLength={500} rows={2} value={notes} onChange={(event) => setNotes(event.target.value)} className="mt-2 block w-full rounded-xl border-stone-200" />
                        </label>
                        {error && <p role="alert" className="rounded-xl bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}
                        <p className="rounded-xl bg-[#FAF8F5] p-3 text-xs text-stone-600">Permintaan menunggu konfirmasi gerai. Slot dan kapasitas divalidasi kembali saat dikirim.</p>
                        <button type="submit" disabled={!isAuthenticated || !slot || !tableId || loading || submitting} className="rounded-xl bg-[#56311F] px-5 py-3 text-sm font-bold text-white disabled:opacity-50">{submitting ? 'Mengirim...' : 'Kirim permintaan reservasi'}</button>
                    </form>
                )}
            </section>
        </div>
    );
}
