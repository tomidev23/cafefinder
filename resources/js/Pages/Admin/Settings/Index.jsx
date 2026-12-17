import { Info, LockKeyhole } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { PageHeading } from '@/Components/Admin/MonitoringUI';

export default function SettingsIndex({ groups, readOnly }) {
    return <AdminLayout title="Konfigurasi platform">
        <div className="space-y-6">
            <PageHeading eyebrow="Konfigurasi platform" title="Konfigurasi platform" description="Ringkasan konfigurasi non-sensitif yang aktif di backend. Perubahan konfigurasi tetap dilakukan melalui deployment yang terotorisasi." />
            <p role="note" className="flex items-start gap-2 rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 text-xs leading-5 text-blue-950 dark:border-blue-900 dark:bg-blue-950/30 dark:text-blue-200"><LockKeyhole aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0" />Halaman ini bersifat baca-saja. Secret, credential, isi .env, dan editor konfigurasi tidak tersedia.</p>
            {groups.map((group) => <section key={group.title} className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900"><div className="border-b border-stone-100 px-5 py-4 dark:border-stone-800"><h2 className="text-sm font-bold">{group.title}</h2></div><dl className="divide-y divide-stone-100 dark:divide-stone-800">{group.settings.map((setting) => <div key={setting.label} className="grid gap-1 px-5 py-4 sm:grid-cols-[minmax(180px,0.8fr)_1.2fr] sm:gap-6"><dt className="text-xs font-semibold text-stone-600 dark:text-stone-300">{setting.label}</dt><dd><p className="text-sm font-bold">{setting.value}</p><p className="mt-1 flex items-start gap-1.5 text-[11px] leading-5 text-stone-500"><Info aria-hidden="true" className="mt-0.5 h-3.5 w-3.5 shrink-0" />{setting.description}</p></dd></div>)}</dl></section>)}
            {readOnly && <p className="text-[11px] text-stone-500">Tidak ada tindakan simpan yang tersedia karena backend belum menyediakan pengelolaan konfigurasi dinamis.</p>}
        </div>
    </AdminLayout>;
}
