import { Bluetooth, Printer, Speaker, Tablet, Wifi } from 'lucide-react';
import OwnerOperationalTabs from '@/Components/Owner/OwnerTabs';
import OwnerPageHeader from '@/Components/Owner/OwnerPageHeader';
import { useFrontendData } from '@/utils/frontendData';

const hardwareIcons = {
    printer: Printer,
    tablet: Tablet,
    speaker: Speaker,
    bluetooth: Bluetooth,
};

function statusTone(status) {
    return ['online', 'connected', 'active', 'ready'].includes(
        String(status ?? '').toLowerCase(),
    )
        ? 'bg-[#D6FBEB] text-[#0D7A5F]'
        : 'bg-[#F2F1F5] text-[#6F6A78]';
}

export default function DevicesView({ onNavigate }) {
    const { hardwareDevices = [] } = useFrontendData('ownerOperations');

    return (
        <div className="space-y-5">
            <OwnerPageHeader
                eyebrow="Operasional Gerai / Perangkat"
                title="Perangkat Terdaftar"
                description="Daftar perangkat dan status terakhir yang tersimpan untuk gerai ini."
            >
                <OwnerOperationalTabs
                    active="devices"
                    onNavigate={onNavigate}
                />
            </OwnerPageHeader>

            {hardwareDevices.length > 0 ? (
                <section
                    aria-label="Perangkat gerai"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3"
                >
                    {hardwareDevices.map((device) => {
                        const Icon =
                            hardwareIcons[
                                String(device.device_type ?? '').toLowerCase()
                            ] ?? Wifi;

                        return (
                            <article
                                key={device.id}
                                className="rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/[0.03]"
                            >
                                <div className="flex items-start justify-between gap-3">
                                    <span className="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-[#F4F3F8] text-[#6F6A78]">
                                        <Icon
                                            aria-hidden="true"
                                            className="h-4 w-4"
                                        />
                                    </span>
                                    <span
                                        className={`rounded-full px-2.5 py-1 text-[10px] font-semibold ${statusTone(device.status)}`}
                                    >
                                        {device.status || 'Status belum dicatat'}
                                    </span>
                                </div>
                                <h2 className="mt-3 text-[13px] font-semibold text-[#231F2B]">
                                    {device.name}
                                </h2>
                                <p className="mt-1 text-[11px] text-[#6F6A78]">
                                    Tipe: {device.device_type || 'Tidak dicatat'}
                                </p>
                                <dl className="mt-3 space-y-1.5 border-t border-[#F0EFF4] pt-3 text-[10.5px]">
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-[#77727F]">Koneksi</dt>
                                        <dd className="text-right font-medium text-[#3F3B47]">
                                            {device.connectivity || 'Tidak dicatat'}
                                        </dd>
                                    </div>
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-[#77727F]">Nomor seri</dt>
                                        <dd className="text-right font-medium text-[#3F3B47]">
                                            {device.serial_number || 'Tidak dicatat'}
                                        </dd>
                                    </div>
                                </dl>
                            </article>
                        );
                    })}
                </section>
            ) : (
                <div className="rounded-2xl border border-dashed border-[#E6E3EA] bg-white px-5 py-12 text-center text-[12px] text-[#77727F]">
                    Belum ada perangkat yang tercatat di database.
                </div>
            )}
        </div>
    );
}
