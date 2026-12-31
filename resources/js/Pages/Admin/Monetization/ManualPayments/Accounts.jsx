import { Head, useForm } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';

export default function Accounts({ accounts, enabled }) {
    const form = useForm({ bank_name: '', account_number: '', account_holder_name: '', instructions: '', is_active: true, reason: '' });
    const status = useForm({ is_active: false, reason: '' });
    const submit = (event) => { event.preventDefault(); form.post(route('admin.monetization.manual-payments.accounts.store'), { preserveScroll: true, onSuccess: () => form.reset() }); };

    return <AdminLayout title="Rekening Subscription"><Head title="Rekening penerima subscription" /><main className="mx-auto max-w-5xl space-y-6 p-4 sm:p-8">
        <header><h1 className="text-2xl font-bold text-[var(--cf-text-primary)]">Rekening penerima subscription</h1><p className="mt-2 text-sm text-[var(--cf-text-secondary)]">Instruksi untuk pengajuan baru. Snapshot transfer yang sudah dikirim tidak berubah.</p><p className="mt-2 text-xs">Pembayaran manual: {enabled ? 'diaktifkan oleh konfigurasi' : 'nonaktif (default)'}</p>{!enabled && <p role="status" className="mt-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200">Rekening dapat disiapkan sebelum pembayaran diaktifkan. Pemilik belum dapat mengirim pembayaran, dan antrean verifikasi belum tersedia.</p>}</header>
        <form onSubmit={submit} className="grid gap-3 rounded-2xl border border-[var(--cf-border)] bg-[var(--cf-surface)] p-5 sm:grid-cols-2">
            <h2 className="sm:col-span-2 text-lg font-semibold">Tambah instruksi rekening</h2>
            <input required maxLength="100" placeholder="Nama bank" value={form.data.bank_name} onChange={(e) => form.setData('bank_name', e.target.value)} className="rounded-lg border p-3" />
            <input required maxLength="64" placeholder="Nomor rekening" value={form.data.account_number} onChange={(e) => form.setData('account_number', e.target.value)} className="rounded-lg border p-3" />
            <input required maxLength="120" placeholder="Nama pemilik rekening" value={form.data.account_holder_name} onChange={(e) => form.setData('account_holder_name', e.target.value)} className="rounded-lg border p-3" />
            <input required minLength="10" maxLength="500" placeholder="Alasan perubahan" value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} className="rounded-lg border p-3" />
            <textarea required maxLength="2000" placeholder="Instruksi transfer" value={form.data.instructions} onChange={(e) => form.setData('instructions', e.target.value)} className="rounded-lg border p-3 sm:col-span-2" />
            <label className="flex gap-2 text-sm"><input type="checkbox" checked={form.data.is_active} onChange={(e) => form.setData('is_active', e.target.checked)} />Aktif untuk pengajuan baru</label>
            {Object.values(form.errors).map((error) => <p role="alert" key={error} className="text-sm text-red-700 sm:col-span-2">{error}</p>)}
            <button disabled={form.processing} className="rounded-lg bg-[var(--cf-brand-primary)] px-4 py-3 font-semibold text-white">Simpan instruksi</button>
        </form>
        <section className="space-y-3"><h2 className="text-lg font-semibold">Riwayat rekening</h2>{accounts.map((account) => <article key={account.id} className="rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] p-4"><div className="flex flex-wrap justify-between gap-2"><div><strong>{account.bankName}</strong><p>{account.accountNumber} · {account.accountHolderName}</p><p className="text-sm text-[var(--cf-text-secondary)]">{account.instructions}</p></div><span>{account.isActive ? 'Aktif' : 'Nonaktif'}</span></div><form onSubmit={(e) => { e.preventDefault(); status.patch(route('admin.monetization.manual-payments.accounts.availability', account.id), { preserveScroll: true }); }} className="mt-3 flex flex-wrap gap-2"><input placeholder="Alasan (min. 10 karakter)" required minLength="10" value={status.data.reason} onChange={(e) => { status.setData({ is_active: !account.isActive, reason: e.target.value }); }} aria-invalid={Boolean(status.errors.reason || status.errors.is_active)} className="rounded border p-2" /><button disabled={status.processing} className="rounded border px-3 py-2">{account.isActive ? 'Nonaktifkan' : 'Aktifkan'}</button>{Object.values(status.errors).map((error) => <p role="alert" key={error} className="w-full text-sm text-red-700">{error}</p>)}</form></article>)}</section>
    </main></AdminLayout>;
}
