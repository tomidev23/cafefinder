import { Armchair } from 'lucide-react';

export default function CapacityHeatmapCard({ branch }) {
    const tablesTotal = branch.tablesTotal ?? 0;
    const tablesOccupied = branch.tablesOccupied ?? 0;
    const occupancy = tablesTotal > 0
        ? Math.round((tablesOccupied / tablesTotal) * 100)
        : 0;

    return (
        <section
            id="store-capacity-heatmap"
            aria-labelledby="capacity-heatmap-title"
            className="flex h-full min-w-0 scroll-mt-24 flex-col rounded-2xl border border-[#ECECF3] bg-white p-5 shadow-sm shadow-[#20263A]/[0.03]"
        >
            <div className="flex items-start justify-between gap-3">
                <div>
                    <h2
                        id="capacity-heatmap-title"
                        className="text-[16.5px] font-semibold tracking-[-0.02em] text-[#211D29]"
                    >
                        Ketersediaan Meja
                    </h2>
                    <p className="mt-1 text-[12px] leading-4 text-[#77727F]">
                        Status meja yang tersimpan saat ini
                    </p>
                </div>
                <Armchair
                    aria-hidden="true"
                    className="mt-0.5 h-4 w-4 shrink-0 text-[#6F6A78]"
                />
            </div>

            {tablesTotal > 0 ? (
                <>
                    <div className="mt-6 flex items-end justify-between gap-3">
                        <p className="text-[32px] font-bold leading-none tracking-[-0.04em] text-[#6F3A0E]">
                            {occupancy}%
                        </p>
                        <p className="text-right text-[11px] leading-4 text-[#6F6A78]">
                            {tablesOccupied} dari {tablesTotal} meja
                            <br />
                            berstatus terisi
                        </p>
                    </div>
                    <div
                        role="progressbar"
                        aria-label="Persentase meja berstatus terisi"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={occupancy}
                        className="mt-3 h-2 overflow-hidden rounded-full bg-[#F0EFF4]"
                    >
                        <div
                            className="h-full rounded-full bg-[#8D4B00]"
                            style={{ width: `${occupancy}%` }}
                        />
                    </div>
                    <p className="mt-auto border-t border-[#F0EFF4] pt-4 text-[10.5px] leading-4 text-[#77727F]">
                        Tidak ada riwayat okupansi per jam di database.
                    </p>
                </>
            ) : (
                <p className="mt-6 rounded-xl border border-dashed border-[#E6E3EA] px-4 py-6 text-center text-[12px] text-[#77727F]">
                    Belum ada meja terdaftar untuk gerai ini.
                </p>
            )}
        </section>
    );
}
