import { useMemo, useRef, useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Banknote, Check, CircleAlert, Clock3, QrCode, RotateCcw, Split } from 'lucide-react';

const methodOptions = [
    { id: 'cash', label: 'Tunai', icon: Banknote, description: 'Catat uang diterima dan kembalian.' },
    { id: 'qris', label: 'QRIS', icon: QrCode, description: 'Status QRIS hanya simulasi lokal.' },
    { id: 'mixed', label: 'Campuran', icon: Split, description: 'Tunai dan QRIS dalam satu contoh.' },
];

const parseRupiah = (raw) => {
    if (!/^(?:0|[1-9][0-9]{0,8})$/.test(raw)) return null;
    const amount = Number(raw) * 100;
    return Number.isSafeInteger(amount) ? amount : null;
};

const formatRupiah = (minor) => new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
}).format(Math.trunc(minor / 100));

const controlClass = 'min-h-11 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-4 py-2.5 text-sm font-semibold text-[var(--cf-text-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:cursor-not-allowed disabled:opacity-60';

export default function PaymentPrototype({ totalMinor = 10_000_000 }) {
    const [method, setMethod] = useState('mixed');
    const [cashReceivedInput, setCashReceivedInput] = useState('40000');
    const [qrisInput, setQrisInput] = useState('60000');
    const [qrisStatus, setQrisStatus] = useState('pending');
    const [cashSimulation, setCashSimulation] = useState(false);
    const [emptyCart, setEmptyCart] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [message, setMessage] = useState('');
    const inFlight = useRef(false);

    const total = emptyCart ? 0 : totalMinor;
    const cashReceived = method === 'qris' ? 0 : parseRupiah(cashReceivedInput);
    const qrisPlanned = method === 'cash' ? 0 : parseRupiah(qrisInput);
    const cashApplied = cashReceived === null ? 0 : Math.min(cashReceived, total);
    const cashChange = cashReceived === null ? 0 : Math.max(0, cashReceived - total);
    const qrisVerified = qrisStatus === 'verified' ? (qrisPlanned ?? 0) : 0;
    const outstanding = Math.max(0, total - cashApplied - qrisVerified);
    const paymentError = useMemo(() => {
        if (emptyCart || total <= 0) return 'Keranjang kosong. Tambahkan item sebelum melanjutkan.';
        if (method !== 'qris' && cashReceived === null) return 'Masukkan uang tunai sebagai bilangan rupiah bulat yang valid.';
        if (method !== 'cash' && qrisPlanned === null) return 'Masukkan alokasi QRIS sebagai bilangan rupiah bulat yang valid.';
        if (method === 'cash' && (cashReceived ?? 0) <= 0) return 'Uang diterima harus lebih dari Rp0.';
        if (method === 'qris' && (qrisPlanned ?? 0) <= 0) return 'Alokasi QRIS harus lebih dari Rp0.';
        if (method === 'mixed' && ((cashReceived ?? 0) <= 0 || (qrisPlanned ?? 0) <= 0)) return 'Alokasi tunai dan QRIS harus lebih dari Rp0.';
        if (cashApplied + (qrisPlanned ?? 0) > total) return 'Jumlah alokasi melebihi total pesanan.';
        return '';
    }, [cashApplied, cashReceived, emptyCart, method, qrisPlanned, total]);

    const chooseMethod = (nextMethod) => {
        if (processing) return;
        setMethod(nextMethod);
        setQrisStatus('pending');
        setCashSimulation(false);
        setMessage('');
        if (nextMethod === 'cash') {
            setCashReceivedInput('120000');
            setQrisInput('0');
        } else if (nextMethod === 'qris') {
            setCashReceivedInput('0');
            setQrisInput('100000');
        } else {
            setCashReceivedInput('40000');
            setQrisInput('60000');
        }
    };

    const simulate = (nextStatus) => {
        if (inFlight.current || processing || paymentError) return;
        inFlight.current = true;
        setProcessing(true);
        setMessage('Menjalankan simulasi lokal; tidak ada permintaan jaringan.');
        window.setTimeout(() => {
            if (nextStatus === 'cash') setCashSimulation(true);
            else setQrisStatus(nextStatus);
            setMessage(nextStatus === 'failed'
                ? 'Simulasi QRIS gagal. Alokasi tunai tetap ada; QRIS belum mengurangi saldo terutang.'
                : nextStatus === 'verified'
                    ? 'Hasil QRIS tersimulasikan sebagai terverifikasi. Ini bukan konfirmasi pembayaran dan tidak memproses pesanan.'
                    : 'Penerimaan tunai hanya tersimulasikan di halaman ini.');
            inFlight.current = false;
            setProcessing(false);
        }, 250);
    };

    const cancel = () => {
        if (processing) return;
        setQrisStatus('pending');
        setCashSimulation(false);
        setMessage('Simulasi direset. Tidak ada data yang disimpan.');
    };

    const cashCounted = cashSimulation ? cashApplied : 0;
    const qrisStatusText = qrisStatus === 'failed' ? 'Simulasi gagal' : qrisStatus === 'verified' ? 'Terverifikasi (simulasi)' : 'Menunggu verifikasi (simulasi)';

    return (
        <>
            <Head title="Prototipe Interaksi Pembayaran POS" />
            <main className="min-h-screen bg-[var(--cf-page-bg)] px-4 py-6 text-[var(--cf-text-primary)] sm:px-6 lg:px-8">
                <div className="mx-auto max-w-5xl">
                    <Link href={route('pos')} className="inline-flex min-h-11 items-center gap-2 rounded-xl px-2 text-sm font-semibold text-[#56311F] hover:bg-white focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]">
                        <ArrowLeft aria-hidden="true" className="h-4 w-4" /> Kembali ke POS
                    </Link>

                    <section className="mt-5 rounded-2xl border-2 border-[#8D4B00] bg-[#FFF8EC] p-4 sm:p-5" role="alert">
                        <div className="flex items-start gap-3">
                            <CircleAlert aria-hidden="true" className="mt-0.5 h-5 w-5 shrink-0 text-[#8D4B00]" />
                            <div>
                                <h1 className="text-base font-extrabold tracking-wide text-[#56311F]">DEVELOPMENT SIMULATION — NOT A REAL PAYMENT</h1>
                                <p className="mt-1 text-sm leading-6 text-[#56311F]">Semua aksi hanya mengubah state halaman ini. Tidak ada order, pembayaran, funding, instruksi, saldo shift, laporan, receipt, atau fulfillment yang dibuat.</p>
                            </div>
                        </div>
                    </section>

                    <div className="mt-6 grid gap-5 lg:grid-cols-[1.25fr_0.75fr]">
                        <section className="rounded-2xl border border-[var(--cf-border)] bg-[var(--cf-surface)] p-4 shadow-sm sm:p-6" aria-labelledby="prototype-payment-title">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <p className="text-sm font-semibold text-[#8D4B00]">POS · Pratinjau interaksi</p>
                                    <h2 id="prototype-payment-title" className="mt-1 text-xl font-bold text-[#56311F]">Pembayaran contoh</h2>
                                </div>
                                <span className="rounded-full bg-[#FFF0DA] px-3 py-1 text-xs font-bold text-[#8D4B00]">Order tidak disimpan</span>
                            </div>

                            <fieldset className="mt-6">
                                <legend className="text-sm font-bold">Pilih metode pembayaran</legend>
                                <div className="mt-3 grid gap-3 sm:grid-cols-3">
                                    {methodOptions.map(({ id, label, description, icon: Icon }) => (
                                        <label key={id} className={`cursor-pointer rounded-xl border p-3 transition focus-within:ring-2 focus-within:ring-[var(--cf-focus-ring)] ${method === id ? 'border-[#8D4B00] bg-[#FFF8EC]' : 'border-[var(--cf-border)]'}`}>
                                            <input className="sr-only" type="radio" name="payment-method" value={id} checked={method === id} onChange={() => chooseMethod(id)} disabled={processing} />
                                            <span className="flex items-center gap-2 font-bold"><Icon aria-hidden="true" className="h-4 w-4 text-[#8D4B00]" />{label}</span>
                                            <span className="mt-1 block text-xs leading-5 text-[var(--cf-text-secondary)]">{description}</span>
                                        </label>
                                    ))}
                                </div>
                            </fieldset>

                            <div className="mt-6 rounded-xl border border-dashed border-[#CDB69E] bg-[#FFFCF7] p-4">
                                <div className="flex items-center justify-between gap-3">
                                    <div>
                                        <p className="text-xs font-semibold uppercase tracking-wide text-[#6F6258]">Keranjang contoh</p>
                                        <p className="mt-1 font-bold">Pesanan fiktif</p>
                                    </div>
                                    <button type="button" className={`${controlClass} text-xs`} onClick={() => { setEmptyCart((value) => !value); setMessage(''); }} disabled={processing}>
                                        {emptyCart ? 'Pulihkan contoh' : 'Simulasikan keranjang kosong'}
                                    </button>
                                </div>
                                <div className="mt-4 flex justify-between border-t border-[#E7DED4] pt-3 text-sm font-extrabold"><span>Total server contoh</span><span>{formatRupiah(total)}</span></div>
                            </div>

                            {method !== 'qris' && (
                                <label className="mt-5 block text-sm font-semibold" htmlFor="prototype-cash-received">
                                    Uang tunai diterima (Rp)
                                    <input id="prototype-cash-received" className={`${controlClass} mt-2 block w-full`} inputMode="numeric" autoComplete="off" value={cashReceivedInput} onChange={(event) => { setCashReceivedInput(event.target.value); setCashSimulation(false); setMessage(''); }} aria-describedby="cash-help" disabled={processing} />
                                    <span id="cash-help" className="mt-1 block text-xs font-normal text-[var(--cf-text-secondary)]">Masukkan rupiah bulat. Uang diterima dan nominal yang dialokasikan ke order ditampilkan terpisah.</span>
                                </label>
                            )}

                            {method !== 'cash' && (
                                <label className="mt-5 block text-sm font-semibold" htmlFor="prototype-qris-allocation">
                                    Alokasi QRIS contoh (Rp)
                                    <input id="prototype-qris-allocation" className={`${controlClass} mt-2 block w-full`} inputMode="numeric" autoComplete="off" value={qrisInput} onChange={(event) => { setQrisInput(event.target.value); setQrisStatus('pending'); setMessage(''); }} aria-describedby="qris-help" disabled={processing} />
                                    <span id="qris-help" className="mt-1 block text-xs font-normal text-[var(--cf-text-secondary)]">Nominal ini hanya alokasi rencana, bukan payment instruction.</span>
                                </label>
                            )}

                            {method !== 'cash' && (
                                <div className="mt-5 flex items-center gap-4 rounded-xl border border-[#E7DED4] p-4">
                                    <div className="grid h-20 w-20 shrink-0 place-items-center border border-dashed border-[#B8A28F] bg-[#F6F1EB] text-center text-[10px] font-bold text-[#6F6258]" aria-label="Placeholder QR tidak dapat dipindai">
                                        <QrCode aria-hidden="true" className="h-8 w-8" /> NON-SCANNABLE
                                    </div>
                                    <div>
                                        <p className="font-bold">Placeholder QRIS</p>
                                        <p className="mt-1 text-sm text-[var(--cf-text-secondary)]">Tidak ada QR merchant atau payload pembayaran di prototipe.</p>
                                    </div>
                                </div>
                            )}

                            {paymentError && <p role="alert" className="mt-5 rounded-xl border border-red-300 bg-red-50 p-3 text-sm font-semibold text-red-800">{paymentError}</p>}
                            {message && <p role="status" aria-live="polite" className="mt-5 rounded-xl border border-[#D9C7B5] bg-[#FAF4ED] p-3 text-sm">{message}</p>}

                            <div className="mt-6 flex flex-wrap gap-3 border-t border-[var(--cf-border)] pt-5">
                                {method !== 'qris' && (
                                    <button type="button" className={controlClass} disabled={Boolean(paymentError) || processing} onClick={() => simulate('cash')}>
                                        {processing ? 'Simulasi berjalan…' : 'Simulasikan penerimaan tunai'}
                                    </button>
                                )}
                                {method !== 'cash' && (
                                    <>
                                        <button type="button" className={controlClass} disabled={Boolean(paymentError) || processing} onClick={() => simulate('failed')}>
                                            {processing ? 'Simulasi berjalan…' : 'Simulasikan QRIS gagal'}
                                        </button>
                                        <button type="button" className={controlClass} disabled={Boolean(paymentError) || processing} onClick={() => simulate('verified')}>
                                            Simulasikan hasil terverifikasi
                                        </button>
                                    </>
                                )}
                                {method === 'mixed' && qrisStatus === 'failed' && (
                                    <button type="button" className={controlClass} disabled={processing} onClick={() => setMessage('Fallback tunai memerlukan penerimaan yang dikonfirmasi pada alur checkout yang disetujui. Prototipe tidak mencatat tambahan tunai atau mengubah saldo terutang.')}>
                                        Tinjau fallback tunai (simulasi)
                                    </button>
                                )}
                                <button type="button" className={`${controlClass} inline-flex items-center gap-2`} onClick={cancel} disabled={processing}>
                                    <RotateCcw aria-hidden="true" className="h-4 w-4" /> Reset simulasi
                                </button>
                            </div>
                        </section>

                        <aside className="h-fit rounded-2xl border border-[var(--cf-border)] bg-[var(--cf-surface)] p-4 shadow-sm sm:p-6" aria-labelledby="prototype-summary-title">
                            <h2 id="prototype-summary-title" className="text-lg font-bold text-[#56311F]">Ringkasan simulasi</h2>
                            <dl className="mt-4 space-y-3 text-sm">
                                <div className="flex justify-between gap-4"><dt>Total order</dt><dd className="font-bold">{formatRupiah(total)}</dd></div>
                                <div className="flex justify-between gap-4"><dt>Metode</dt><dd className="font-bold">{methodOptions.find((option) => option.id === method)?.label}</dd></div>
                                <div className="flex justify-between gap-4"><dt>Uang diterima</dt><dd className="font-bold">{formatRupiah(cashReceived ?? 0)}</dd></div>
                                <div className="flex justify-between gap-4"><dt>Alokasi tunai</dt><dd className="font-bold">{formatRupiah(cashApplied)}</dd></div>
                                <div className="flex justify-between gap-4"><dt>Kembalian</dt><dd className="font-bold">{formatRupiah(cashChange)}</dd></div>
                                <div className="flex justify-between gap-4"><dt>Alokasi QRIS rencana</dt><dd className="font-bold">{formatRupiah(qrisPlanned ?? 0)}</dd></div>
                                <div className="flex justify-between gap-4"><dt>QRIS tersimulasikan terverifikasi</dt><dd className="font-bold">{formatRupiah(qrisVerified)}</dd></div>
                                <div className="flex justify-between gap-4 border-t border-[var(--cf-border)] pt-3 text-base"><dt className="font-extrabold">Sisa terutang</dt><dd className="font-extrabold">{formatRupiah(outstanding)}</dd></div>
                            </dl>
                            {method !== 'cash' && <p className="mt-4 flex items-center gap-2 rounded-xl bg-[#FFF0DA] p-3 text-xs font-semibold text-[#7A3F00]"><Clock3 aria-hidden="true" className="h-4 w-4 shrink-0" />{qrisStatusText}; rencana pending tidak mengurangi saldo terutang.</p>}
                            <p className="mt-3 flex items-center gap-2 rounded-xl bg-[#EEF7F1] p-3 text-xs font-semibold text-[#23543A]"><Check aria-hidden="true" className="h-4 w-4 shrink-0" />Pergerakan laci tunai contoh: {formatRupiah(cashCounted)}. QRIS selalu Rp0 di laci.</p>
                            <p className="mt-3 text-xs leading-5 text-[var(--cf-text-secondary)]">Status, jumlah, dan reset hanya hidup di memori tab. Simulasi terverifikasi tidak membuat order paid, receipt, atau fulfillment.</p>
                        </aside>
                    </div>
                </div>
            </main>
        </>
    );
}
