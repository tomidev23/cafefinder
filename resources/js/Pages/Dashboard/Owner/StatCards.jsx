import { Banknote, ReceiptText, ShoppingBag, ThumbsUp } from 'lucide-react';
import { formatRupiahValue } from '@/utils/frontendData';

export default function StatCards({ metrics, branch }) {
    return (
        <section
            aria-label="Ringkasan performa gerai"
            className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4"
        >
            <article className="cf-card-surface flex min-h-[178px] flex-col p-4 sm:p-5">
                <div className="flex items-start justify-between gap-2">
                    <h2 className="text-[12.5px] font-medium text-[var(--cf-text-secondary)]">
                        Pendapatan pesanan selesai
                    </h2>
                    <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#FDE7D9] text-[#B96B2C]">
                        <Banknote aria-hidden="true" className="h-4 w-4" />
                    </span>
                </div>
                <p className="mt-3 break-words text-[clamp(1.25rem,2vw,1.5rem)] font-bold leading-[1.22] tracking-[-0.035em] tabular-nums text-[var(--cf-text-primary)]">
                    {metrics.orders > 0 ? formatRupiahValue(metrics.revenue) : '—'}
                </p>
                <p className="mt-auto border-t border-[var(--cf-border)] pt-3 text-[11px] text-[var(--cf-text-secondary)]">
                    {metrics.orders > 0 ? 'Berdasarkan pesanan yang selesai' : 'Belum ada pesanan selesai'}
                </p>
            </article>

            <article className="cf-card-surface flex min-h-[178px] flex-col p-4 sm:p-5">
                <div className="flex items-start justify-between gap-2">
                    <h2 className="text-[12.5px] font-medium text-[var(--cf-text-secondary)]">
                        Pesanan Selesai
                    </h2>
                    <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#F1E7DF] text-[#56311F]">
                        <ReceiptText aria-hidden="true" className="h-4 w-4" />
                    </span>
                </div>
                <p className="mt-3 text-[24px] font-bold leading-[1.25] tracking-[-0.035em] tabular-nums text-[var(--cf-text-primary)]">
                    {metrics.orders}
                </p>
                <p className="mt-auto border-t border-[var(--cf-border)] pt-3 text-[11px] text-[var(--cf-text-secondary)]">
                    Tercatat di database
                </p>
            </article>

            <article className="cf-card-surface flex min-h-[178px] flex-col p-4 sm:p-5">
                <div className="flex items-start justify-between gap-2">
                    <h2 className="text-[12.5px] font-medium text-[var(--cf-text-secondary)]">
                        Rata-rata Nilai Pesanan
                    </h2>
                    <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#F7EDE4] text-[#8D4B00]">
                        <ShoppingBag aria-hidden="true" className="h-4 w-4" />
                    </span>
                </div>
                <p className="mt-3 break-words text-[clamp(1.25rem,2vw,1.5rem)] font-bold leading-[1.25] tracking-[-0.035em] tabular-nums text-[var(--cf-text-primary)]">
                    {metrics.orders > 0 ? formatRupiahValue(metrics.average) : '—'}
                </p>
                <p className="mt-auto border-t border-[var(--cf-border)] pt-3 text-[11px] text-[var(--cf-text-secondary)]">
                    {metrics.orders > 0
                        ? 'Pendapatan dibagi pesanan selesai'
                        : 'Belum ada pesanan selesai'}
                </p>
            </article>

            <article className="cf-card-surface flex min-h-[178px] flex-col p-4 sm:p-5">
                <div className="flex items-start justify-between gap-2">
                    <h2 className="text-[12.5px] font-medium text-[var(--cf-text-secondary)]">
                        Rata-rata Rating
                    </h2>
                    <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#D3F8EA] text-[#118866]">
                        <ThumbsUp aria-hidden="true" className="h-4 w-4" />
                    </span>
                </div>
                <p className="mt-3 text-[24px] font-bold leading-[1.25] tracking-[-0.035em] text-[var(--cf-text-primary)]">
                    {metrics.satisfaction ?? '—'}
                    {metrics.satisfaction !== null && (
                        <span className="ml-1 text-[12px] font-medium text-[var(--cf-text-secondary)]">
                            / 5.0
                        </span>
                    )}
                </p>
                <p className="mt-auto border-t border-[var(--cf-border)] pt-3 text-[11px] text-[var(--cf-text-secondary)]">
                    {metrics.reviewCount > 0
                        ? `${metrics.positive} dari ${metrics.reviewCount} ulasan bernilai 4–5 · ${branch.area}`
                        : 'Belum ada ulasan'}
                </p>
            </article>
        </section>
    );
}
