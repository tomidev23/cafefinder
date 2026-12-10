import { Info } from 'lucide-react';
import { formatRupiah } from '@/utils/frontendData';

function LoyaltyRing({ value }) {
    const radius = 29;
    const circumference = 2 * Math.PI * radius;
    const dash = (value / 100) * circumference;

    return (
        <div className="relative h-21.5 w-21.5 shrink-0">
            <svg
                viewBox="0 0 80 80"
                role="img"
                aria-label={`${value}% repeat customer rate`}
                className="h-full w-full"
            >
                <circle
                    cx="40"
                    cy="40"
                    r={radius}
                    fill="none"
                    stroke="#E3E9F8"
                    strokeWidth="5.5"
                />
                <circle
                    cx="40"
                    cy="40"
                    r={radius}
                    fill="none"
                    stroke="#8D4B00"
                    strokeWidth="5.5"
                    strokeLinecap="round"
                    strokeDasharray={`${dash} ${circumference - dash}`}
                    transform="rotate(-90 40 40)"
                />
            </svg>
            <span className="absolute inset-0 flex items-center justify-center text-[10px] font-semibold text-[#6F3A0E]">
                Loyal
            </span>
        </div>
    );
}

export default function RetentionCard({ branch, revenue }) {
    const hasCustomerData = branch.customerCount > 0;

    return (
        <section
            id="retention-settlements"
            aria-labelledby="retention-title"
            className="flex h-full min-w-0 scroll-mt-24 flex-col rounded-2xl border border-[#ECECF3] bg-white p-5 shadow-sm shadow-[#20263A]/3"
        >
            <div className="flex items-start justify-between gap-3">
                <div>
                    <h2
                        id="retention-title"
                        className="text-[17px] font-semibold tracking-[-0.02em] text-[#211D29]"
                    >
                        Retensi &amp; Penyelesaian
                    </h2>
                    <p className="sr-only">
                        Pembagian pelanggan berulang, pergerakan loyalitas, dan penyelesaian
                        campur untuk {branch.label}.
                    </p>
                </div>
                <span
                    title="Repeat rate counts identified customers with at least two completed orders."
                    className="mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[#6F6A78]"
                >
                    <Info aria-hidden="true" className="h-4 w-4" />
                </span>
            </div>

            <div className="mt-4 rounded-xl bg-[#F2F6FF] p-4">
                <div className="flex items-center justify-between gap-3">
                    <div>
                        <p className="text-[11.5px] font-medium text-[#4E4A57]">
                            Repeat Customer Rate
                        </p>
                        <p className="mt-1 text-[30px] font-bold leading-none tracking-[-0.04em] text-[#6F3A0E]">
                            {hasCustomerData ? `${branch.repeatRate}%` : '—'}
                        </p>
                        <p className="mt-2 text-[10.5px] leading-4 text-[#5F5B68]">
                            {hasCustomerData
                                ? `${branch.repeatCustomers} dari ${branch.customerCount} pelanggan dengan akun`
                                : 'Belum ada data pesanan pelanggan'}
                        </p>
                    </div>

                    {hasCustomerData && (
                        <LoyaltyRing value={branch.repeatRate} />
                    )}
                </div>
            </div>

            <p className="mt-5 text-[10px] font-semibold uppercase tracking-[0.14em] text-[#6F6A78]">
                Settlement Methods
            </p>

            <div className="mt-3 space-y-3">
                {branch.settlements.length > 0 ? branch.settlements.map((method) => (
                    <div key={method.label}>
                        <div className="flex items-center justify-between gap-2">
                            <span className="flex min-w-0 items-center gap-1.5 text-[11px] text-[#55515E]">
                                <span className="h-2 w-2 shrink-0 rounded-full bg-[#8D4B00]" />
                                <span className="truncate">{method.label}</span>
                            </span>
                            <span className="shrink-0 text-[11px] font-bold text-[#3F3B47]">
                                {method.share}%{' '}
                                <span className="font-medium text-[#77727F]">
                                    ({formatRupiah(method.amount)})
                                </span>
                            </span>
                        </div>
                        <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-[#EEF1F9]">
                            <div
                                className="h-full rounded-full bg-[#8D4B00]"
                                style={{ width: `${method.share}%` }}
                            />
                        </div>
                    </div>
                )) : (
                    <p className="rounded-lg bg-[#F7F7FA] px-3 py-2.5 text-[11px] text-[#77727F]">
                        Belum ada pembayaran selesai yang tercatat.
                    </p>
                )}
            </div>

            <p className="mt-auto border-t border-[#F0EFF4] pt-3.5 text-[10.5px] text-[#77727F]">
                Pendapatan dari pesanan selesai: {formatRupiah(revenue)}
            </p>
        </section>
    );
}
