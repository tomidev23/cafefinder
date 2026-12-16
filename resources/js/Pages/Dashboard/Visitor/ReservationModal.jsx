import { useEffect, useMemo, useRef, useState } from 'react';
import { Calendar, Clock, MapPin } from 'lucide-react';
import { jsonRequest } from '@/utils/jsonRequest';
import VisitorDialog from './VisitorDialog';

const today = () => {
    const date = new Date();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${date.getFullYear()}-${month}-${day}`;
};

export default function ReservationModal({ isOpen, onClose, cafe, onReservationComplete, isAuthenticated = false }) {
    const [date, setDate] = useState('');
    const [slots, setSlots] = useState([]);
    const [slot, setSlot] = useState('');
    const [tableId, setTableId] = useState('');
    const [guests, setGuests] = useState(2);
    const [notes, setNotes] = useState('');
    const [loading, setLoading] = useState(false);
    const [recovering, setRecovering] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');
    const [created, setCreated] = useState(null);
    const submissionActive = useRef(false);
    const storageKey = `visitor-reservation:${cafe?.id}`;

    const currentSlot = slots.find((entry) => entry.time === slot);
    const availableTables = currentSlot?.tables ?? [];
    const table = useMemo(() => availableTables.find((entry) => String(entry.id) === String(tableId)), [availableTables, tableId]);

    useEffect(() => {
        if (!isOpen) return undefined;
        const controller = new AbortController();
        setLoading(false);
        setRecovering(false);
        setDate('');
        setSlots([]);
        setSlot('');
        setTableId('');
        setGuests(2);
        setNotes('');
        setError('');
        setCreated(null);
        if (!isAuthenticated || !cafe?.id) {
            return () => controller.abort();
        }
        try {
            const pending = JSON.parse(window.sessionStorage.getItem(storageKey) ?? 'null');
            if (pending?.reference) {
                setLoading(true);
                setRecovering(true);
                jsonRequest('visitor.reservations.recover', {
                    params: { reference: pending.reference, cafe_id: cafe.id },
                    signal: controller.signal,
                }).then(({ reservation }) => {
                    if (controller.signal.aborted) return;
                    window.sessionStorage.removeItem(storageKey);
                    setCreated(reservation);
                    onReservationComplete?.(reservation);
                }).catch((failure) => {
                    if (controller.signal.aborted) return;
                    if (failure.status === 404) window.sessionStorage.removeItem(storageKey);
                    else setError(failure.message || 'Status reservasi belum dapat dipastikan. Coba periksa kembali.');
                }).finally(() => {
                    if (!controller.signal.aborted) {
                        setLoading(false);
                        setRecovering(false);
                    }
                });
            }
        } catch {
            window.sessionStorage.removeItem(storageKey);
        }

        return () => controller.abort();
    }, [isOpen, cafe?.id]);

    useEffect(() => {
        if (!isOpen || !date || !isAuthenticated || !cafe?.id) {
            if (isOpen && !date) {
                setLoading(false);
                setSlots([]);
                setSlot('');
                setTableId('');
            }
            return undefined;
        }
        const controller = new AbortController();
        setLoading(true);
        setError('');
        setSlots([]);
        setSlot('');
        setTableId('');
        jsonRequest('visitor.reservations.slots', {
            params: { cafe: cafe.id, date }, signal: controller.signal,
        }).then(({ slots: available }) => {
            if (controller.signal.aborted) return;
            setSlots(available ?? []);
        }).catch((failure) => {
            if (!controller.signal.aborted && failure.name !== 'AbortError') setError(failure.message || 'Jadwal belum dapat dimuat.');
        }).finally(() => {
            if (!controller.signal.aborted) setLoading(false);
        });
        return () => controller.abort();
    }, [isOpen, date, cafe?.id, isAuthenticated]);

    if (!isOpen) return null;

    const submit = async (event) => {
        event.preventDefault();
        if (submissionActive.current || submitting) return;
        if (!isAuthenticated) {
            setError('Masuk dan verifikasi email terlebih dahulu untuk membuat reservasi.');
            return;
        }
        submissionActive.current = true;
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
            submissionActive.current = false;
            setSubmitting(false);
        }
    };

    return (
        <VisitorDialog
            isOpen={isOpen}
            onClose={onClose}
            title={cafe?.name || 'Reservasi kafe'}
            eyebrow="Reservasi meja"
            subtitle={cafe?.area || ''}
            maxWidth="xl"
            closeDisabled={submitting || recovering}
            closeLabel="Tutup dialog reservasi"
        >
                {created ? (
                    <div role="status" aria-live="polite" className="overflow-y-auto p-4 sm:p-6">
                        <div className="rounded-2xl border border-emerald-200 bg-emerald-50 p-5">
                            <h3 className="font-bold text-emerald-900">Permintaan reservasi tersimpan</h3>
                            <p className="mt-2 text-sm text-emerald-900">{created.code} · {created.date} · {created.timeSlot}</p>
                            <p className="mt-1 text-xs text-emerald-800">Status menunggu konfirmasi gerai.</p>
                        </div>
                        <button type="button" onClick={onClose} className="mt-5 rounded-xl bg-[#56311F] px-5 py-3 text-sm font-bold text-white">Selesai</button>
                    </div>
                ) : (
                    <form onSubmit={submit} className="min-h-0 space-y-5 overflow-y-auto p-4 sm:p-6">
                        {recovering && <p role="status" aria-live="polite" className="rounded-xl bg-stone-50 p-3 text-sm text-stone-600">Memeriksa status permintaan reservasi sebelumnya…</p>}
                        {!isAuthenticated && <p role="alert" className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Masuk dan verifikasi email sebelum membuat reservasi.</p>}
                        <label htmlFor="visitor-reservation-date" className="block text-sm font-semibold text-stone-800">Tanggal
                            <input id="visitor-reservation-date" type="date" min={today()} required disabled={recovering || submitting} value={date} onChange={(event) => setDate(event.target.value)} className="mt-2 block min-h-11 w-full rounded-xl border-stone-200" />
                        </label>
                        {date && <fieldset>
                            <legend className="mb-2 text-sm font-semibold text-stone-800">Slot dua jam</legend>
                            {loading ? <p role="status" aria-live="polite" className="text-sm text-stone-500">Memuat jam dan meja...</p> : error ? <p role="alert" className="text-sm text-rose-800">{error}</p> : slots.length ? (
                                <div className="grid grid-cols-2 gap-2">
                                    {slots.map((entry) => <button type="button" key={entry.time} disabled={entry.tables.length === 0} aria-pressed={slot === entry.time} onClick={() => { setSlot(entry.time); setTableId(''); }} className={`min-h-11 rounded-xl border px-3 py-3 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 disabled:opacity-40 ${slot === entry.time ? 'border-[#56311F] bg-amber-50 text-[#56311F]' : 'border-stone-200 text-stone-700'}`}><Clock aria-hidden="true" className="mr-1 inline h-4 w-4" />{entry.time}</button>)}
                                </div>
                            ) : <p className="rounded-xl border border-dashed border-stone-200 p-4 text-sm text-stone-500">Tidak ada slot pada tanggal ini. Gerai belum mengatur jam atau semua meja sudah terisi.</p>}
                        </fieldset>}
                        {currentSlot && <label htmlFor="visitor-reservation-table" className="block text-sm font-semibold text-stone-800">Meja
                            <select id="visitor-reservation-table" required value={tableId} onChange={(event) => setTableId(event.target.value)} className="mt-2 block min-h-11 w-full rounded-xl border-stone-200">
                                <option value="">Pilih meja</option>
                                {availableTables.filter((entry) => entry.capacity >= guests).map((entry) => <option key={entry.id} value={entry.id}>{entry.name} · {entry.capacity} kursi · {entry.area}</option>)}
                            </select>
                        </label>}
                        <label htmlFor="visitor-reservation-guests" className="block text-sm font-semibold text-stone-800">Jumlah tamu
                            <input id="visitor-reservation-guests" type="number" min="1" max={table?.capacity ?? 100} required value={guests} onChange={(event) => setGuests(Number(event.target.value))} className="mt-2 block min-h-11 w-full rounded-xl border-stone-200" />
                        </label>
                        <label htmlFor="visitor-reservation-notes" className="block text-sm font-semibold text-stone-800">Catatan (opsional)
                            <textarea id="visitor-reservation-notes" maxLength={500} rows={2} value={notes} onChange={(event) => setNotes(event.target.value)} className="mt-2 block w-full rounded-xl border-stone-200" />
                        </label>
                        {error && <p role="alert" className="rounded-xl bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}
                        <p className="rounded-xl bg-[#FAF8F5] p-3 text-xs text-stone-600">Permintaan menunggu konfirmasi gerai. Slot dan kapasitas divalidasi kembali saat dikirim.</p>
                        <button type="submit" disabled={!isAuthenticated || !slot || !tableId || loading || submitting} className="min-h-11 rounded-xl bg-[#56311F] px-5 py-3 text-sm font-bold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 disabled:opacity-50">{submitting ? 'Mengirim...' : 'Kirim permintaan reservasi'}</button>
                    </form>
                )}
        </VisitorDialog>
    );
}
