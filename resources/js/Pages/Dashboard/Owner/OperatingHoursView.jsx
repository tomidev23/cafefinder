import { useForm } from '@inertiajs/react';

const days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

function DayHoursRow({ weekday, hours, notify }) {
    const form = useForm({
        closed: !hours,
        opens_at: hours?.opensAt ?? '10:00',
        closes_at: hours?.closesAt ?? '18:00',
    });

    const submit = (event) => {
        event.preventDefault();
        form.put(route('owner.operating-hours.update', weekday), {
            preserveScroll: true,
            onSuccess: () => notify?.(`Jam ${days[weekday]} berhasil disimpan.`),
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-3 border-b border-stone-100 py-3 last:border-b-0 sm:grid-cols-[100px_1fr_1fr_auto] sm:items-center">
            <span className="text-sm font-semibold text-stone-900">{days[weekday]}</span>
            <label className="flex items-center gap-2 text-xs text-stone-700">
                <input type="checkbox" checked={form.data.closed} onChange={(event) => form.setData('closed', event.target.checked)} />
                Tutup
            </label>
            <div className="flex items-center gap-2">
                <label className="text-xs text-stone-600">
                    Buka
                    <input type="time" disabled={form.data.closed} value={form.data.opens_at} onChange={(event) => form.setData('opens_at', event.target.value)} className="ml-2 rounded-lg border-stone-200 text-xs" />
                </label>
                <label className="text-xs text-stone-600">
                    Tutup
                    <input type="time" disabled={form.data.closed} value={form.data.closes_at} onChange={(event) => form.setData('closes_at', event.target.value)} className="ml-2 rounded-lg border-stone-200 text-xs" />
                </label>
            </div>
            <button type="submit" disabled={form.processing} className="rounded-xl bg-[#56311F] px-4 py-2 text-xs font-bold text-white disabled:opacity-50">
                {form.processing ? 'Menyimpan...' : 'Simpan'}
            </button>
            {(form.errors.opens_at || form.errors.closes_at) && (
                <p role="alert" className="text-xs text-rose-700 sm:col-span-4">{form.errors.opens_at || form.errors.closes_at}</p>
            )}
        </form>
    );
}

export default function OperatingHoursView({ operatingHours = [], notify }) {
    return (
        <section className="rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs">
            <h3 className="text-base font-bold text-stone-900">Jam operasional reservasi</h3>
            <p className="mt-1 text-xs text-stone-500">Reservasi memakai slot dua jam dalam jam yang tersimpan. Hari tanpa jam tidak menerima reservasi.</p>
            <div className="mt-4">
                {days.map((_, weekday) => (
                    <DayHoursRow key={`${weekday}-${operatingHours.find((entry) => entry.weekday === weekday)?.opensAt ?? 'closed'}`} weekday={weekday} hours={operatingHours.find((entry) => entry.weekday === weekday)} notify={notify} />
                ))}
            </div>
        </section>
    );
}
