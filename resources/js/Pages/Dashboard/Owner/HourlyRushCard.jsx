import { Clock3 } from 'lucide-react';
import { useFrontendData } from '@/utils/frontendData';

export default function HourlyRushCard({
    branch,
}) {
    const { hourLabels } = useFrontendData('ownerDashboard');

    const orders = branch.chart.orders ?? [];
    const revenue = branch.chart.revenue ?? [];
    const maxValue = Math.max(...orders, 1);
    const hasOrders = orders.some((count) => count > 0);

    return (
        <section
            id="hourly-rush"
            aria-labelledby="hourly-rush-title"
            className="scroll-mt-24 rounded-2xl border border-[#ECECF3] bg-white p-5 shadow-sm shadow-[#20263A]/[0.03]"
        >
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2
                        id="hourly-rush-title"
                        className="text-[17px] font-semibold tracking-[-0.02em] text-[#211D29]"
                    >
                        Pesanan Selesai per Jam
                    </h2>
                    <p className="mt-1 max-w-[430px] text-[12px] leading-4 text-[#77727F]">
                        Jumlah pesanan selesai dan pendapatannya berdasarkan jam transaksi.
                    </p>
                </div>

                <div className="flex shrink-0 items-center gap-4 pt-0.5">
                    <span className="flex items-center gap-1.5">
                        <span className="h-2.5 w-2.5 rounded-full bg-[#F3C9B8]" />
                        <span className="text-[10px] font-medium leading-3 text-[#55515E]">
                            Pesanan selesai
                        </span>
                    </span>
                </div>
            </div>

            <div className="mt-4 flex flex-wrap gap-2">
                <span className="inline-flex items-center gap-1.5 rounded-md bg-[#FDF1E7] px-2.5 py-1.5 text-[10px] font-medium leading-4 text-[#7A4A22]">
                    <Clock3 aria-hidden="true" className="h-3 w-3" />
                    Data pesanan selesai dari database
                </span>
            </div>

            <div className="relative mt-5 pt-6">
                <div className="relative h-[210px] sm:h-[232px]">
                    {hasOrders ? (
                        <div
                            role="img"
                            aria-label="Grafik jumlah pesanan selesai per jam."
                            className="absolute inset-0 flex items-end justify-between gap-1 border-b border-[#F1F0F5]"
                        >
                            {hourLabels.map((label, index) => (
                                <span
                                    key={label}
                                    title={`${label} · ${orders[index] ?? 0} pesanan · Rp ${(revenue[index] ?? 0).toLocaleString('id-ID')}`}
                                    className="w-[10px] flex-1 rounded-t-[3px] bg-[#8D4B00] transition-colors hover:bg-[#743D00] sm:w-[11px]"
                                    style={{
                                        height: `${Math.max(4, ((orders[index] ?? 0) / maxValue) * 100)}%`,
                                    }}
                                />
                            ))}
                        </div>
                    ) : (
                        <div className="absolute inset-0 flex items-center justify-center rounded-xl border border-dashed border-[#E6E3EA] text-[12px] text-[#77727F]">
                            Belum ada pesanan selesai pada jam operasional.
                        </div>
                    )}
                </div>

                <div className="mt-2 grid grid-cols-12">
                    {hourLabels.map((label) => (
                        <span
                            key={label}
                            className="text-center text-[10px] font-medium text-[#77727F]"
                        >
                            {label}
                        </span>
                    ))}
                </div>

                <div className="sr-only overflow-hidden">
                    <table>
                        <caption>
                            Jumlah pesanan selesai per jam untuk{' '}
                            {branch.label}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">Time</th>
                                <th scope="col">Pesanan selesai</th>
                                <th scope="col">Pendapatan</th>
                            </tr>
                        </thead>
                        <tbody>
                            {hourLabels.map((label, index) => (
                                <tr key={label}>
                                    <th scope="row">{label}</th>
                                    <td>{orders[index] ?? 0}</td>
                                    <td>{revenue[index] ?? 0}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

        </section>
    );
}
