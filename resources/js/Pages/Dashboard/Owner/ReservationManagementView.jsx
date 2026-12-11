import { useCallback, useEffect, useState } from 'react';
import { jsonRequest } from '@/utils/jsonRequest';

export default function ReservationManagementView({ notify }) {
    const [status, setStatus] = useState('pending');
    const [page, setPage] = useState(1);
    const [result, setResult] = useState(null);
    const [loading, setLoading] = useState(true);
    const [workingId, setWorkingId] = useState(null);
    const [error, setError] = useState('');

    const load = useCallback(async () => {
        setLoading(true);
        setError('');
        try {
            setResult(await jsonRequest('cafe.reservations.index', { params: { page, ...(status !== 'all' && { status }) } }));
        } catch (failure) {
            setError(failure.message);
        } finally {
            setLoading(false);
        }
    }, [page, status]);

    useEffect(() => { void load(); }, [load]);

    const changeStatus = async (reservation, nextStatus) => {
        setWorkingId(reservation.id);
        setError('');
        try {
            await jsonRequest('cafe.reservations.update', {
                method: 'PATCH', params: { reservation: reservation.id }, data: { status: nextStatus },
            });
            notify?.(`Reservasi ${reservation.booking_code} ditandai ${nextStatus}.`);
            await load();
        } catch (failure) {
            setError(failure.message);
        } finally {
            setWorkingId(null);
        }
    };

    return (
        <section className="rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="text-lg font-bold text-stone-900">Reservasi gerai</h2>
                    <p className="mt-1 text-xs text-stone-500">Konfirmasi kedatangan berdasarkan reservasi yang tersimpan di server.</p>
                </div>
                <select value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }} className="rounded-xl border-stone-200 text-xs" aria-label="Filter status reservasi">
                    <option value="pending">Menunggu</option>
                    <option value="confirmed">Dikonfirmasi</option>
                    <option value="completed">Selesai</option>
                    <option value="rejected">Ditolak</option>
                    <option value="all">Semua status</option>
                </select>
            </div>
            {error && <p role="alert" className="mt-4 rounded-xl bg-rose-50 p-3 text-xs text-rose-800">{error} <button type="button" onClick={() => void load()} className="ml-2 font-bold underline">Coba lagi</button></p>}
            {loading ? (
                <p role="status" className="py-8 text-center text-sm text-stone-500">Memuat reservasi...</p>
            ) : result?.data?.length ? (
                <div className="mt-5 space-y-3">
                    {result.data.map((reservation) => (
                        <div key={reservation.id} className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-stone-200 bg-[#FAF8F5] p-4">
                            <div>
                                <p className="text-sm font-bold text-stone-900">{reservation.booking_code}</p>
                                <p className="mt-1 text-xs text-stone-600">{reservation.reservation_date} · {reservation.time_slot} · Meja #{reservation.table_id} · {reservation.guests} tamu</p>
                                <p className="mt-1 text-[11px] font-semibold text-amber-900">{reservation.status}</p>
                            </div>
                            <div className="flex gap-2">
                                {reservation.status === 'pending' && ['confirmed', 'rejected'].map((nextStatus) => (
                                    <button key={nextStatus} type="button" disabled={workingId === reservation.id} onClick={() => void changeStatus(reservation, nextStatus)} className="rounded-xl border border-stone-300 px-3 py-2 text-xs font-semibold text-stone-800 disabled:opacity-50">
                                        {nextStatus === 'confirmed' ? 'Konfirmasi' : 'Tolak'}
                                    </button>
                                ))}
                                {reservation.status === 'confirmed' && (
                                    <button type="button" disabled={workingId === reservation.id} onClick={() => void changeStatus(reservation, 'completed')} className="rounded-xl bg-[#56311F] px-3 py-2 text-xs font-bold text-white disabled:opacity-50">Selesaikan</button>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            ) : <p className="mt-5 rounded-xl border border-dashed border-stone-200 p-8 text-center text-sm text-stone-500">Belum ada reservasi untuk filter ini.</p>}
            <div className="mt-5 flex items-center justify-end gap-3 text-xs text-stone-600">
                <button type="button" disabled={page <= 1 || loading} onClick={() => setPage(page - 1)} className="font-semibold disabled:opacity-40">Sebelumnya</button>
                <span>Halaman {result?.current_page ?? page} dari {result?.last_page ?? 1}</span>
                <button type="button" disabled={page >= (result?.last_page ?? 1) || loading} onClick={() => setPage(page + 1)} className="font-semibold disabled:opacity-40">Berikutnya</button>
            </div>
        </section>
    );
}
