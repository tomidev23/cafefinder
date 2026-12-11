import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Check, ChevronDown, LoaderCircle, X } from 'lucide-react';

const reasons = [
    ['policy_violation', 'Pelanggaran kebijakan'],
    ['security_review', 'Tinjauan keamanan'],
    ['account_request', 'Permintaan akun'],
    ['operational_review', 'Tinjauan operasional'],
    ['verification_complete', 'Verifikasi selesai'],
    ['risk_review', 'Tinjauan risiko'],
    ['other', 'Lainnya'],
];

export default function AdminActionMenu({ actions, label = 'Tindakan' }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const [selectedAction, setSelectedAction] = useState(null);
    const form = useForm({ reason_code: '' });

    function confirmAction(event) {
        event.preventDefault();
        if (!selectedAction) return;

        form.patch(selectedAction.href, {
            preserveScroll: true,
            onSuccess: () => {
                setSelectedAction(null);
                setMenuOpen(false);
                form.reset();
            },
        });
    }

    function selectAction(action) {
        setSelectedAction(action);
        setMenuOpen(false);
        form.reset();
    }

    return <div className="relative inline-flex" onKeyDown={(event) => { if (event.key === 'Escape') { setMenuOpen(false); setSelectedAction(null); } }}>
        <button type="button" aria-haspopup="menu" aria-expanded={menuOpen} onClick={() => setMenuOpen((open) => !open)} className="inline-flex min-h-9 items-center gap-2 rounded-lg border border-stone-200 bg-white px-3 text-xs font-semibold text-stone-700 shadow-sm hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:border-stone-700 dark:bg-stone-900 dark:text-stone-200 dark:hover:bg-stone-800">
            {label}<ChevronDown aria-hidden="true" className="h-3.5 w-3.5" />
        </button>
        {menuOpen && <div role="menu" aria-label="Tindakan administratif" className="absolute right-0 top-full z-30 mt-1 min-w-48 rounded-xl border border-stone-200 bg-white p-1.5 shadow-xl dark:border-stone-700 dark:bg-stone-900">
            {actions.map((action) => <button key={action.href} type="button" role="menuitem" onClick={() => selectAction(action)} className={`block w-full rounded-lg px-3 py-2.5 text-left text-xs font-semibold hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:hover:bg-stone-800 ${action.danger ? 'text-rose-700 dark:text-rose-300' : 'text-stone-700 dark:text-stone-200'}`}>{action.label}</button>)}
        </div>}
        {selectedAction && <div className="fixed inset-0 z-[100] flex items-center justify-center bg-stone-950/55 p-4" onMouseDown={(event) => { if (event.target === event.currentTarget && !form.processing) setSelectedAction(null); }}>
            <section role="dialog" aria-modal="true" aria-labelledby="admin-action-title" aria-describedby="admin-action-description" className="w-full max-w-lg rounded-2xl border border-stone-200 bg-white p-5 shadow-2xl dark:border-stone-700 dark:bg-stone-900 sm:p-6">
                <div className="flex items-start justify-between gap-4"><div><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">Konfirmasi administratif</p><h2 id="admin-action-title" className="mt-1 text-lg font-bold">{selectedAction.label}</h2></div><button type="button" onClick={() => setSelectedAction(null)} disabled={form.processing} aria-label="Tutup dialog" className="rounded-lg p-2 text-stone-500 hover:bg-stone-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 disabled:opacity-50 dark:hover:bg-stone-800"><X aria-hidden="true" className="h-4 w-4" /></button></div>
                <p id="admin-action-description" className="mt-3 text-sm leading-6 text-stone-600 dark:text-stone-300">{selectedAction.description}</p>
                {selectedAction.blockers && <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2.5 text-xs leading-5 text-amber-950 dark:bg-amber-950/40 dark:text-amber-200">{selectedAction.blockers}</p>}
                <form onSubmit={confirmAction} className="mt-5 space-y-4">
                    <label className="block text-xs font-semibold text-stone-700 dark:text-stone-200">Alasan administratif
                        <select required value={form.data.reason_code} onChange={(event) => form.setData('reason_code', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-sm dark:border-stone-700 dark:bg-stone-950">
                            <option value="">Pilih alasan</option>{reasons.map(([value, name]) => <option value={value} key={value}>{name}</option>)}
                        </select>
                    </label>
                    {form.errors.reason_code && <p role="alert" className="text-xs text-rose-700 dark:text-rose-300">{form.errors.reason_code}</p>}
                    {form.errors.action && <p role="alert" className="text-xs text-rose-700 dark:text-rose-300">{form.errors.action}</p>}
                    {form.errors.error && <p role="alert" className="text-xs text-rose-700 dark:text-rose-300">{form.errors.error}</p>}
                    <div className="flex flex-col-reverse gap-2 border-t border-stone-100 pt-4 sm:flex-row sm:justify-end dark:border-stone-800">
                        <button type="button" onClick={() => setSelectedAction(null)} disabled={form.processing} className="min-h-10 rounded-lg border border-stone-200 px-4 text-xs font-semibold text-stone-700 hover:bg-stone-50 disabled:opacity-50 dark:border-stone-700 dark:text-stone-200 dark:hover:bg-stone-800">Batal</button>
                        <button type="submit" disabled={form.processing || !form.data.reason_code} className={`inline-flex min-h-10 items-center justify-center gap-2 rounded-lg px-4 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-60 ${selectedAction.danger ? 'bg-rose-700 hover:bg-rose-800' : 'bg-[#56311F] hover:bg-[#432516]'}`}>
                            {form.processing ? <LoaderCircle aria-hidden="true" className="h-4 w-4 animate-spin" /> : <Check aria-hidden="true" className="h-4 w-4" />}{form.processing ? 'Memproses…' : 'Konfirmasi'}
                        </button>
                    </div>
                </form>
            </section>
        </div>}
    </div>;
}
