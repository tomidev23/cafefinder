import AdminLayout from '@/Layouts/AdminLayout';
import { idr, PageHeading, TableFrame, TableHead, Cell, StatusBadge } from '@/Components/Admin/MonetizationUI';
import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';

function PlanEditor({ plan }) {
    const [editing, setEditing] = useState(false);
    const [data, setData] = useState({ name: plan.name, eyebrow: plan.eyebrow ?? '', description: plan.description ?? '', sort_order: plan.sortOrder, status: plan.status, reason: '' });
    const submit = (event) => { event.preventDefault(); if (!window.confirm('Simpan perubahan informasi dan ketersediaan paket?')) return; router.patch(route('admin.monetization.plans.update', plan.id), data, { onSuccess: () => setEditing(false) }); };
    if (!editing) return <button type="button" onClick={() => setEditing(true)} className="mt-4 rounded-lg border px-3 py-2 text-xs font-semibold">Edit paket</button>;
    return <form onSubmit={submit} className="mt-4 space-y-2">
        {['name','eyebrow','description','sort_order'].map((key) => <label key={key} className="block text-xs">{key}<input className="mt-1 w-full rounded border p-2 text-sm dark:bg-stone-950" value={data[key]} onChange={(e) => setData({ ...data, [key]: key === 'sort_order' ? e.target.value : e.target.value })} /></label>)}
        <label className="block text-xs">Ketersediaan<select className="mt-1 block rounded border p-2 dark:bg-stone-950" value={data.status} onChange={(e) => setData({ ...data, status: e.target.value })}><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select></label>
        <label className="block text-xs">Alasan wajib<input required minLength="10" className="mt-1 w-full rounded border p-2 dark:bg-stone-950" value={data.reason} onChange={(e) => setData({ ...data, reason: e.target.value })} /></label>
        <button className="rounded bg-amber-700 px-3 py-2 text-xs text-white">Simpan</button> <button type="button" onClick={() => setEditing(false)} className="px-2 text-xs">Batal</button>
    </form>;
}
function PriceForm({ plan }) {
    const [open, setOpen] = useState(false); const [interval, setInterval] = useState('monthly'); const [amount, setAmount] = useState(''); const [effectiveAt, setEffectiveAt] = useState(''); const [reason, setReason] = useState('');
    const submit = (event) => { event.preventDefault(); if (!window.confirm(`Buat versi ${interval} baru sebesar ${idr(amount)}? Subscriber yang ada tidak dipindahkan; invoice terbit tidak berubah.`)) return; router.post(route('admin.monetization.plans.prices.store', plan.id), { interval, amount, effective_at: effectiveAt || null, reason }, { onSuccess: () => { setOpen(false); setAmount(''); setReason(''); setEffectiveAt(''); } }); };
    return <div className="mt-3">{!open ? <button onClick={() => setOpen(true)} className="rounded-lg border px-3 py-2 text-xs font-semibold">Buat versi harga</button> : <form onSubmit={submit} className="space-y-2 rounded-xl border p-3">
      <p className="text-xs">Subscriber lama tetap memakai harga kontraknya. Invoice terbit tidak diubah. Versi ini hanya menentukan harga katalog baru mulai tanggal efektif.</p>
      <select value={interval} onChange={(e)=>setInterval(e.target.value)} className="rounded border p-2 text-sm dark:bg-stone-950"><option value="monthly">Bulanan</option><option value="annual">Tahunan</option></select>
      <input required type="number" min="1" step="1" value={amount} onChange={(e)=>setAmount(e.target.value)} placeholder="Harga IDR" className="ml-2 w-32 rounded border p-2 text-sm dark:bg-stone-950" />
      <label className="block text-xs">Efektif sekarang (kosong) atau dijadwalkan<input type="datetime-local" value={effectiveAt} onChange={(e)=>setEffectiveAt(e.target.value)} className="mt-1 block rounded border p-2 text-sm dark:bg-stone-950" /></label>
      <input required minLength="10" value={reason} onChange={(e)=>setReason(e.target.value)} placeholder="Alasan perubahan" className="w-full rounded border p-2 text-sm dark:bg-stone-950" />
      <button className="rounded bg-amber-700 px-3 py-2 text-xs text-white">Konfirmasi versi</button><button type="button" onClick={()=>setOpen(false)} className="ml-2 text-xs">Batal</button>
    </form>}</div>;
}
export default function Index({ plans, currency, priceMeaning }) {
 const { errors = {} } = usePage().props;
 const priceCount = plans.reduce((count, plan) => count + plan.prices.length, 0);
 return <AdminLayout title="Paket dan harga"><div className="space-y-5"><PageHeading eyebrow="Katalog Super Admin" title="Paket dan harga" description={`${priceMeaning} Mata uang: ${currency}. Subscriber dan invoice historis tidak berubah.`} count={priceCount} />
 {Object.keys(errors).length > 0 && <div role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">Periksa kembali input: {Object.keys(errors).join(', ')}</div>}
 <div className="grid gap-4 xl:grid-cols-3">{plans.map((plan)=><article key={plan.id} className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900"><div className="flex justify-between"><div><p className="text-[10px] font-bold uppercase tracking-wider text-amber-900">{plan.eyebrow}</p><h2 className="text-lg font-extrabold">{plan.name}</h2></div><StatusBadge value={plan.status}/></div><p className="mt-2 text-xs text-stone-500">{plan.description}</p><div className="mt-4 grid grid-cols-2 gap-3"><p className="rounded bg-stone-50 p-3 text-sm dark:bg-stone-950">Bulanan<br/><b>{plan.currentMonthly ? idr(plan.currentMonthly.amount) : 'Tidak tersedia'}</b></p><p className="rounded bg-stone-50 p-3 text-sm dark:bg-stone-950">Tahunan<br/><b>{plan.currentAnnual ? idr(plan.currentAnnual.amount) : 'Tidak tersedia'}</b></p></div><PlanEditor plan={plan}/><PriceForm plan={plan}/><h3 className="mt-5 text-xs font-bold">Entitlement (read-only)</h3><ul className="mt-2 space-y-1 text-xs">{plan.features.map(f=><li key={f.code}>{f.label}: {String(f.value)} · {f.implemented?'tersedia':'rollout nonaktif'}</li>)}</ul></article>)}</div>
 <TableFrame empty={!priceCount} emptyTitle="Belum ada harga" emptyDetail="Tidak ada versi harga tersimpan."><table className="w-full min-w-[760px] text-left"><thead><tr><TableHead>Paket</TableHead><TableHead>Versi</TableHead><TableHead>Interval</TableHead><TableHead>Harga</TableHead><TableHead>Efektif</TableHead><TableHead>Subscriber</TableHead><TableHead>Status</TableHead></tr></thead><tbody>{plans.flatMap(plan=>plan.prices.map(price=><tr key={price.id} className="border-t"><Cell>{plan.name}</Cell><Cell>v{price.version}</Cell><Cell>{price.interval}</Cell><Cell>{idr(price.amount)} {price.currency}</Cell><Cell>{price.effectiveFrom?.slice(0,16)} — {price.effectiveUntil?.slice(0,16)??'∞'}</Cell><Cell>{price.effectiveSubscriptions}</Cell><Cell>{price.isCurrent?'current':Date.parse(price.effectiveFrom) > Date.now()?'scheduled':'historical'}</Cell></tr>))}</tbody></table></TableFrame></div></AdminLayout>;
}
