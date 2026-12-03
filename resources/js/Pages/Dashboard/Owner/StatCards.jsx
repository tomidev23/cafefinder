import { Banknote, ReceiptText, ShoppingBag, ThumbsUp } from 'lucide-react';
import { formatRupiahValue } from '@/utils/frontendData';

export default function StatCards({ metrics, branch }) {
    return (
        <section
            aria-label="Ringkasan performa gerai"
            className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4"
        >
            <article className="flex min-h-[178px] flex-col rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/[0.03] sm:p-5">
                <div className="flex items-start justify-between gap-2">
                    <h2 className="text-[12.5px] font-medium text-[#5F5B68]">
                        Total Pendapatan
                    </h2>
                    <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#FDE7D9] text-[#B96B2C]">
                        <Banknote aria-hidden="true" className="h-4 w-4" />
                    </span>
                </div>
                <p className="mt-3 text-[24px] font-bold leading-[1.22] tracking-[-0.035em] text-[#211D29]">
                    {formatRupiahValue(metrics.revenue)}
                </p>
                <p className="mt-auto border-t border-[#F0EFF4] pt-3 text-[11px] text-[#6F6A78]">
                    Dari pesanan selesai
                </p>
            </article>

            <article className="flex min-h-[178px] flex-col rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/[0.03] sm:p-5">
                <div className="flex items-start justify-between gap-2">
                    <h2 className="text-[12.5px] font-medium text-[#5F5B68]">
                        Pesanan Selesai
                    </h2>
                    <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#FFE4E1] text-[#B65B4A]">
                        <ReceiptText aria-hidden="true" className="h-4 w-4" />
                    </span>
                </div>
                <p className="mt-3 text-[24px] font-bold leading-[1.25] tracking-[-0.035em] text-[#211D29]">
                    {metrics.orders}
                </p>
                <p className="mt-auto border-t border-[#F0EFF4] pt-3 text-[11px] text-[#6F6A78]">
                    Tercatat di database
                </p>
            </article>

            <article className="flex min-h-[178px] flex-col rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/[0.03] sm:p-5">
                <div className="flex items-start justify-between gap-2">
                    <h2 className="text-[12.5px] font-medium text-[#5F5B68]">
                        Rata-rata Nilai Pesanan
                    </h2>
                    <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#ECE9FF] text-[#6D5BC7]">
                        <ShoppingBag aria-hidden="true" className="h-4 w-4" />
                    </span>
                </div>
                <p className="mt-3 text-[24px] font-bold leading-[1.25] tracking-[-0.035em] text-[#211D29]">
                    {formatRupiahValue(metrics.average)}
                </p>
                <p className="mt-auto border-t border-[#F0EFF4] pt-3 text-[11px] text-[#6F6A78]">
                    {metrics.orders > 0
                        ? 'Pendapatan dibagi pesanan selesai'
                        : 'Belum ada pesanan selesai'}
                </p>
            </article>

            <article className="flex min-h-[178px] flex-col rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/[0.03] sm:p-5">
                <div className="flex items-start justify-between gap-2">
                    <h2 className="text-[12.5px] font-medium text-[#5F5B68]">
                        Rata-rata Rating
                    </h2>
                    <span className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#D3F8EA] text-[#118866]">
                        <ThumbsUp aria-hidden="true" className="h-4 w-4" />
                    </span>
                </div>
                <p className="mt-3 text-[24px] font-bold leading-[1.25] tracking-[-0.035em] text-[#211D29]">
                    {metrics.satisfaction ?? '—'}
                    {metrics.satisfaction !== null && (
                        <span className="ml-1 text-[12px] font-medium text-[#77727F]">
                            / 5.0
                        </span>
                    )}
                </p>
                <p className="mt-auto border-t border-[#F0EFF4] pt-3 text-[11px] text-[#6F6A78]">
                    {metrics.reviewCount > 0
                        ? `${metrics.positive} dari ${metrics.reviewCount} ulasan bernilai 4–5 · ${branch.area}`
                        : 'Belum ada ulasan'}
                </p>
            </article>
        </section>
    );
}
