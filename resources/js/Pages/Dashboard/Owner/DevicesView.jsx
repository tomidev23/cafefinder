import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import {
    Bluetooth,
    Plus,
    Printer,
    Speaker,
    Tablet,
    Trash2,
    Wifi,
} from 'lucide-react';
import OwnerButton from '@/Components/Owner/OwnerButton';
import OwnerOperationalTabs from '@/Components/Owner/OwnerTabs';
import OwnerPageHeader from '@/Components/Owner/OwnerPageHeader';
import { useFrontendData } from '@/utils/frontendData';

const hardwareIcons = {
    printer: Printer,
    tablet: Tablet,
    speaker: Speaker,
    bluetooth: Bluetooth,
};

function isOnlineStatus(status) {
    return ['online', 'connected', 'active', 'ready'].includes(
        String(status ?? '').toLowerCase(),
    );
}

function statusTone(status) {
    return isOnlineStatus(status)
        ? 'bg-[#D6FBEB] text-[#0D7A5F]'
        : 'bg-[#F2F1F5] text-[#6F6A78]';
}

export default function DevicesView({ notify, onNavigate }) {
    const { hardwareDevices = [] } = useFrontendData('ownerOperations');
    const [showCreateForm, setShowCreateForm] = useState(false);
    const [updatingDeviceIds, setUpdatingDeviceIds] = useState(() => new Set());
    const [deletingDeviceIds, setDeletingDeviceIds] = useState(() => new Set());

    const deviceForm = useForm({
        name: '',
        device_type: 'printer',
        connectivity: 'Wi-Fi / LAN',
        serial_number: '',
        status: 'online',
    });

    const handleCreateDevice = (e) => {
        e.preventDefault();
        deviceForm.post(route('owner.devices.store'), {
            preserveScroll: true,
            onSuccess: () => {
                deviceForm.reset('name', 'serial_number');
                setShowCreateForm(false);
                notify?.('Perangkat berhasil ditambahkan.');
            },
        });
    };

    const handleToggleStatus = (device) => {
        if (updatingDeviceIds.has(device.id)) {
            return;
        }

        const nextStatus = isOnlineStatus(device.status) ? 'offline' : 'online';
        setUpdatingDeviceIds((current) => new Set(current).add(device.id));
        router.patch(
            route('owner.devices.status', device.id),
            { status: nextStatus },
            {
                preserveScroll: true,
                onSuccess: () =>
                    notify?.(
                        `Penanda ${device.name} diubah menjadi ${nextStatus === 'online' ? 'aktif' : 'nonaktif'}.`,
                    ),
                onError: () => notify?.('Status perangkat belum tersimpan. Coba lagi.'),
                onFinish: () => setUpdatingDeviceIds((current) => {
                    const next = new Set(current);
                    next.delete(device.id);
                    return next;
                }),
            },
        );
    };

    const handleDeleteDevice = (device) => {
        if (deletingDeviceIds.has(device.id)) {
            return;
        }

        if (!window.confirm(`Hapus catatan perangkat “${device.name}” dari gerai?`)) {
            return;
        }

        setDeletingDeviceIds((current) => new Set(current).add(device.id));
        router.delete(route('owner.devices.destroy', device.id), {
            preserveScroll: true,
            onSuccess: () => notify?.(`Catatan perangkat ${device.name} dihapus.`),
            onError: () => notify?.('Catatan perangkat belum dapat dihapus. Coba lagi.'),
            onFinish: () => setDeletingDeviceIds((current) => {
                const next = new Set(current);
                next.delete(device.id);
                return next;
            }),
        });
    };

    return (
        <div className="space-y-5">
            <OwnerPageHeader
                eyebrow="Operasional Gerai / Perangkat"
                title="Perangkat Terdaftar"
                description="Kelola catatan perangkat kasir, printer struk, dan jenis koneksinya. Status perangkat di sini bukan pemeriksaan koneksi otomatis."
                actions={
                    <OwnerButton
                        type="button"
                        variant="primary"
                        icon={Plus}
                        onClick={() => setShowCreateForm((prev) => !prev)}
                    >
                        {showCreateForm ? 'Tutup Form' : 'Tambah Perangkat'}
                    </OwnerButton>
                }
            >
                <OwnerOperationalTabs
                    active="devices"
                    onNavigate={onNavigate}
                />
            </OwnerPageHeader>

            {showCreateForm && (
                <form
                    onSubmit={handleCreateDevice}
                    className="rounded-2xl border border-[#ECECF3] bg-white p-4 sm:p-5 space-y-4"
                >
                            <h2 className="text-[14px] font-semibold text-[#231F2B]">
                        Daftarkan Perangkat Baru
                    </h2>
                            <p className="text-xs leading-5 text-[#6F6A78]">
                                Status aktif atau nonaktif adalah penanda operasional yang tersimpan, bukan heartbeat perangkat.
                            </p>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                        <div>
                            <label htmlFor="owner-device-name" className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Nama Perangkat
                            </label>
                            <input
                                id="owner-device-name"
                                type="text"
                                required
                                placeholder="Misal: Printer Kasir Utama"
                                value={deviceForm.data.name}
                                onChange={(e) =>
                                    deviceForm.setData('name', e.target.value)
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            />
                            {deviceForm.errors.name && (
                                <p className="mt-1 text-[10px] text-rose-600">
                                    {deviceForm.errors.name}
                                </p>
                            )}
                        </div>
                        <div>
                            <label htmlFor="owner-device-type" className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Tipe
                            </label>
                            <select
                                id="owner-device-type"
                                value={deviceForm.data.device_type}
                                onChange={(e) =>
                                    deviceForm.setData(
                                        'device_type',
                                        e.target.value,
                                    )
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            >
                                <option value="printer">Printer</option>
                                <option value="tablet">Tablet POS</option>
                                <option value="speaker">Speaker</option>
                                <option value="bluetooth">Bluetooth</option>
                                <option value="other">Lainnya</option>
                            </select>
                        </div>
                        <div>
                            <label htmlFor="owner-device-connectivity" className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Koneksi
                            </label>
                            <input
                                id="owner-device-connectivity"
                                type="text"
                                placeholder="Misal: Wi-Fi / USB"
                                value={deviceForm.data.connectivity}
                                onChange={(e) =>
                                    deviceForm.setData(
                                        'connectivity',
                                        e.target.value,
                                    )
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            />
                        </div>
                        <div>
                            <label htmlFor="owner-device-serial" className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Nomor Seri
                            </label>
                            <input
                                id="owner-device-serial"
                                type="text"
                                placeholder="Opsional"
                                value={deviceForm.data.serial_number}
                                onChange={(e) =>
                                    deviceForm.setData(
                                        'serial_number',
                                        e.target.value,
                                    )
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            />
                        </div>
                        <div>
                            <label htmlFor="owner-device-status" className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Status Awal
                            </label>
                            <select
                                id="owner-device-status"
                                value={deviceForm.data.status}
                                onChange={(e) =>
                                    deviceForm.setData('status', e.target.value)
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            >
                                <option value="online">Ditandai aktif</option>
                                <option value="offline">Ditandai nonaktif</option>
                            </select>
                        </div>
                    </div>
                    <div className="flex justify-end gap-2">
                        <OwnerButton
                            type="button"
                            variant="secondary"
                            onClick={() => setShowCreateForm(false)}
                        >
                            Batal
                        </OwnerButton>
                        <OwnerButton
                            type="submit"
                            variant="primary"
                            disabled={deviceForm.processing}
                        >
                            {deviceForm.processing
                                ? 'Menyimpan...'
                                : 'Simpan Perangkat'}
                        </OwnerButton>
                    </div>
                </form>
            )}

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
                                className="cf-card-surface p-4"
                            >
                                <div className="flex items-start justify-between gap-3">
                                    <span className="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-[#F4F3F8] text-[#6F6A78]">
                                        <Icon
                                            aria-hidden="true"
                                            className="h-4 w-4"
                                        />
                                    </span>
                                    <span className={`rounded-full px-2.5 py-1 text-[10px] font-semibold ${statusTone(device.status)}`}>
                                        {isOnlineStatus(device.status) ? 'Ditandai aktif' : 'Ditandai nonaktif'}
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
                                        <dt className="text-[#77727F]">
                                            Koneksi
                                        </dt>
                                        <dd className="text-right font-medium text-[#3F3B47]">
                                            {device.connectivity ||
                                                'Tidak dicatat'}
                                        </dd>
                                    </div>
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-[#77727F]">
                                            Nomor seri
                                        </dt>
                                        <dd className="text-right font-medium text-[#3F3B47]">
                                            {device.serial_number ||
                                                'Tidak dicatat'}
                                        </dd>
                                    </div>
                                </dl>
                                <div className="mt-3 flex items-center justify-between border-t border-[#F0EFF4] pt-3">
                                    <button
                                        type="button"
                                        disabled={updatingDeviceIds.has(device.id)}
                                        onClick={() =>
                                            handleToggleStatus(device)
                                        }
                                        className="text-[11px] font-medium text-[#8D4B00] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:opacity-50"
                                        aria-label={`${updatingDeviceIds.has(device.id) ? 'Memperbarui status' : isOnlineStatus(device.status) ? 'Tandai nonaktif' : 'Tandai aktif'}: ${device.name}`}
                                    >
                                        {updatingDeviceIds.has(device.id)
                                            ? 'Menyimpan…'
                                            : isOnlineStatus(device.status)
                                              ? 'Tandai nonaktif'
                                              : 'Tandai aktif'}
                                    </button>
                                    <button
                                        type="button"
                                        disabled={deletingDeviceIds.has(device.id)}
                                        onClick={() =>
                                            handleDeleteDevice(device)
                                        }
                                        className="inline-flex items-center gap-1 text-[11px] font-medium text-rose-600 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:opacity-50"
                                        aria-label={`${deletingDeviceIds.has(device.id) ? 'Menghapus catatan' : 'Hapus catatan'} perangkat ${device.name}`}
                                    >
                                        <Trash2 className="h-3 w-3" />
                                        {deletingDeviceIds.has(device.id) ? 'Menghapus…' : 'Hapus'}
                                    </button>
                                </div>
                            </article>
                        );
                    })}
                </section>
            ) : (
                <div className="cf-card-surface border-dashed px-5 py-12 text-center text-[12px] text-[var(--cf-text-secondary)]">
                    Belum ada perangkat yang tercatat di database. Klik
                    &ldquo;Tambah Perangkat&rdquo; untuk mendaftarkan hardware
                    gerai.
                </div>
            )}
        </div>
    );
}
