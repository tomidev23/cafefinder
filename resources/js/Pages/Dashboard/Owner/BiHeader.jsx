import { Download } from 'lucide-react';
import { useFrontendData } from '@/utils/frontendData';

export default function BiHeader({ branch, onBranchChange, onExport }) {
    const { branchOptions = [] } = useFrontendData('ownerDashboard');

    return (
        <section
            id="business-intelligence"
            aria-labelledby="business-intelligence-title"
            className="scroll-mt-24 rounded-2xl border border-[#ECECF3] bg-white p-5 shadow-sm shadow-[#20263A]/3"
        >
            <div className="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1
                        id="business-intelligence-title"
                        className="text-[28px] font-bold leading-[1.15] tracking-[-0.04em] text-[#211D29] sm:text-[30px]"
                    >
                        Ringkasan Gerai
                    </h1>
                    <p className="mt-2 max-w-2xl text-[13px] leading-5 text-[#6F6A78]">
                        Angka dihitung dari transaksi, pembayaran, menu, ulasan,
                        dan meja yang tersimpan di database.
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {branchOptions.length > 1 ? (
                        <label className="sr-only" htmlFor="owner-branch">
                            Gerai
                        </label>
                    ) : null}
                    {branchOptions.length > 1 ? (
                        <select
                            id="owner-branch"
                            value={branch.id}
                            onChange={(event) =>
                                onBranchChange(event.target.value)
                            }
                            className="h-9 max-w-60 rounded-lg border border-[#DDE3F2] bg-[#F2F5FD] px-3 text-[12px] font-medium text-[#46424E] focus:border-[#A88B70] focus:outline-none focus:ring-2 focus:ring-[#8D4B00]/15"
                        >
                            {branchOptions.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    ) : (
                        <span className="rounded-lg border border-[#E1E5F0] bg-[#F7F8FD] px-3 py-2 text-[11px] font-medium text-[#55515E]">
                            {branch.label || 'Profil gerai belum tersedia'}
                        </span>
                    )}
                    <span className="rounded-lg border border-[#E1E5F0] bg-[#F7F8FD] px-3 py-2 text-[11px] font-medium text-[#55515E]">
                        Semua data tersimpan
                    </span>
                    <button
                        type="button"
                        onClick={onExport}
                        className="inline-flex h-9 items-center justify-center gap-2 rounded-lg bg-[#8D4B00] px-4 text-[12px] font-semibold text-white shadow-sm transition hover:bg-[#733D00] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00] focus-visible:ring-offset-2"
                    >
                        <Download aria-hidden="true" className="h-3.5 w-3.5" />
                        Ekspor Laporan
                    </button>
                </div>
            </div>
        </section>
    );
}
