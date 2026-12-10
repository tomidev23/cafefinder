import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import {
    CalendarDays,
    Clock3,
    Plus,
    Trash2,
    UserPlus,
    Users,
} from 'lucide-react';
import OwnerButton from '@/Components/Owner/OwnerButton';
import OwnerOperationalTabs from '@/Components/Owner/OwnerTabs';
import OwnerPageHeader from '@/Components/Owner/OwnerPageHeader';
import { useFrontendData } from '@/utils/frontendData';

const dateFormatter = new Intl.DateTimeFormat('id-ID', {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
});

const timeFormatter = new Intl.DateTimeFormat('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
});

function formatDate(value) {
    if (!value) {
        return 'Tanggal tidak tersedia';
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? 'Tanggal tidak tersedia'
        : dateFormatter.format(date);
}

function formatTime(value) {
    if (!value) {
        return 'Waktu tidak tersedia';
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? 'Waktu tidak tersedia'
        : timeFormatter.format(date);
}

function defaultDateTimeInputs() {
    const today = new Date();
    const yyyy = today.getFullYear();
    const mm = String(today.getMonth() + 1).padStart(2, '0');
    const dd = String(today.getDate()).padStart(2, '0');
    const datePrefix = `${yyyy}-${mm}-${dd}`;

    return {
        startsAt: `${datePrefix}T08:00`,
        endsAt: `${datePrefix}T16:00`,
    };
}

export default function ScheduleView({ notify, onNavigate }) {
    const { scheduleShifts = [], rosterStaff = [] } =
        useFrontendData('ownerOperations');
    const defaults = defaultDateTimeInputs();
    const [showCreateForm, setShowCreateForm] = useState(false);
    const [assigningShiftId, setAssigningShiftId] = useState(null);

    const shiftForm = useForm({
        name: '',
        starts_at: defaults.startsAt,
        ends_at: defaults.endsAt,
        status: 'scheduled',
    });

    const assignForm = useForm({
        user_id: rosterStaff[0]?.id ? String(rosterStaff[0].id) : '',
        position: 'Barista / Kasir',
        attendance_status: 'scheduled',
    });

    const assignedStaffCount = new Set(
        scheduleShifts.flatMap((shift) => shift.staff.map((staff) => staff.id)),
    ).size;
    const unassignedShiftCount = scheduleShifts.filter(
        (shift) => shift.staff.length === 0,
    ).length;

    const handleCreateShift = (e) => {
        e.preventDefault();
        shiftForm.post(route('owner.schedules.shifts.store'), {
            preserveScroll: true,
            onSuccess: () => {
                shiftForm.reset('name');
                setShowCreateForm(false);
                notify?.('Shift kerja berhasil ditambahkan.');
            },
        });
    };

    const handleDeleteShift = (shift) => {
        router.delete(route('owner.schedules.shifts.destroy', shift.id), {
            preserveScroll: true,
            onSuccess: () => notify?.(`Shift ${shift.name} dihapus.`),
        });
    };

    const openAssignForm = (shiftId) => {
        setAssigningShiftId((current) =>
            current === shiftId ? null : shiftId,
        );
        if (!assignForm.data.user_id && rosterStaff[0]?.id) {
            assignForm.setData('user_id', String(rosterStaff[0].id));
        }
    };

    const handleAssignStaff = (e, shiftId) => {
        e.preventDefault();
        assignForm.post(route('owner.schedules.assignments.store', shiftId), {
            preserveScroll: true,
            onSuccess: () => {
                setAssigningShiftId(null);
                notify?.('Staf berhasil ditugaskan ke shift.');
            },
        });
    };

    const handleRemoveAssignment = (shiftId, userId) => {
        router.delete(
            route('owner.schedules.assignments.destroy', {
                shiftId,
                userId,
            }),
            {
                preserveScroll: true,
                onSuccess: () => notify?.('Penugasan staf dihapus.'),
            },
        );
    };

    return (
        <div className="space-y-5">
            <OwnerPageHeader
                eyebrow="Operasional Gerai / Jadwal"
                title="Jadwal Shift Minggu Ini"
                description="Kelola jadwal shift dan penugasan staf gerai untuk minggu berjalan."
                actions={
                    <OwnerButton
                        type="button"
                        variant="primary"
                        icon={Plus}
                        onClick={() => setShowCreateForm((prev) => !prev)}
                    >
                        {showCreateForm ? 'Tutup Form' : 'Tambah Shift'}
                    </OwnerButton>
                }
            >
                <OwnerOperationalTabs
                    active="schedule"
                    onNavigate={onNavigate}
                />
            </OwnerPageHeader>

            {showCreateForm && (
                <form
                    onSubmit={handleCreateShift}
                    className="rounded-2xl border border-[#ECECF3] bg-white p-4 sm:p-5 space-y-4"
                >
                    <h2 className="text-[14px] font-semibold text-[#231F2B]">
                        Buat Shift Kerja Baru
                    </h2>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Nama Shift
                            </label>
                            <input
                                type="text"
                                required
                                placeholder="Misal: Shift Pagi"
                                value={shiftForm.data.name}
                                onChange={(e) =>
                                    shiftForm.setData('name', e.target.value)
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            />
                            {shiftForm.errors.name && (
                                <p className="mt-1 text-[10px] text-rose-600">
                                    {shiftForm.errors.name}
                                </p>
                            )}
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Mulai
                            </label>
                            <input
                                type="datetime-local"
                                required
                                value={shiftForm.data.starts_at}
                                onChange={(e) =>
                                    shiftForm.setData(
                                        'starts_at',
                                        e.target.value,
                                    )
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            />
                            {shiftForm.errors.starts_at && (
                                <p className="mt-1 text-[10px] text-rose-600">
                                    {shiftForm.errors.starts_at}
                                </p>
                            )}
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Selesai
                            </label>
                            <input
                                type="datetime-local"
                                required
                                value={shiftForm.data.ends_at}
                                onChange={(e) =>
                                    shiftForm.setData('ends_at', e.target.value)
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            />
                            {shiftForm.errors.ends_at && (
                                <p className="mt-1 text-[10px] text-rose-600">
                                    {shiftForm.errors.ends_at}
                                </p>
                            )}
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-[#55515E] mb-1">
                                Status
                            </label>
                            <select
                                value={shiftForm.data.status}
                                onChange={(e) =>
                                    shiftForm.setData('status', e.target.value)
                                }
                                className="w-full rounded-xl border border-[#E6E3EA] px-3 py-2 text-[12px] text-[#231F2B] focus:border-[#8D4B00] focus:outline-none"
                            >
                                <option value="scheduled">Terjadwal</option>
                                <option value="active">Aktif</option>
                                <option value="completed">Selesai</option>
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
                            disabled={shiftForm.processing}
                        >
                            {shiftForm.processing
                                ? 'Menyimpan...'
                                : 'Simpan Shift'}
                        </OwnerButton>
                    </div>
                </form>
            )}

            <section
                aria-label="Ringkasan jadwal"
                className="grid gap-3 sm:grid-cols-3"
            >
                <article className="rounded-2xl border border-[#ECECF3] bg-white p-4">
                    <p className="text-[11px] text-[#77727F]">Shift terjadwal</p>
                    <p className="mt-1 text-[24px] font-bold text-[#231F2B]">
                        {scheduleShifts.length}
                    </p>
                </article>
                <article className="rounded-2xl border border-[#ECECF3] bg-white p-4">
                    <p className="text-[11px] text-[#77727F]">Staf ditugaskan</p>
                    <p className="mt-1 text-[24px] font-bold text-[#231F2B]">
                        {assignedStaffCount}
                    </p>
                </article>
                <article className="rounded-2xl border border-[#ECECF3] bg-white p-4">
                    <p className="text-[11px] text-[#77727F]">
                        Shift tanpa staf
                    </p>
                    <p className="mt-1 text-[24px] font-bold text-[#231F2B]">
                        {unassignedShiftCount}
                    </p>
                </article>
            </section>

            {scheduleShifts.length > 0 ? (
                <section aria-label="Daftar shift" className="space-y-3">
                    {scheduleShifts.map((shift) => (
                        <article
                            key={shift.id}
                            className="rounded-2xl border border-[#ECECF3] bg-white p-4 sm:p-5"
                        >
                            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div>
                                    <h2 className="text-[14px] font-semibold text-[#231F2B]">
                                        {shift.name}
                                    </h2>
                                    <p className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-[#6F6A78]">
                                        <span className="inline-flex items-center gap-1">
                                            <CalendarDays
                                                aria-hidden="true"
                                                className="h-3.5 w-3.5"
                                            />
                                            {formatDate(shift.startsAt)}
                                        </span>
                                        <span className="inline-flex items-center gap-1">
                                            <Clock3
                                                aria-hidden="true"
                                                className="h-3.5 w-3.5"
                                            />
                                            {formatTime(shift.startsAt)}–
                                            {formatTime(shift.endsAt)}
                                        </span>
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="w-fit rounded-full bg-[#F2F1F5] px-2.5 py-1 text-[10px] font-medium text-[#55515E]">
                                        {shift.status || 'scheduled'}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => openAssignForm(shift.id)}
                                        className="inline-flex items-center gap-1 rounded-lg border border-[#E6E3EA] px-2.5 py-1 text-[11px] font-medium text-[#3F3B47] hover:bg-[#F7F6FA]"
                                    >
                                        <UserPlus className="h-3 w-3" />
                                        Tugaskan Staf
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => handleDeleteShift(shift)}
                                        className="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-2.5 py-1 text-[11px] font-medium text-rose-700 hover:bg-rose-50"
                                    >
                                        <Trash2 className="h-3 w-3" />
                                        Hapus
                                    </button>
                                </div>
                            </div>

                            {assigningShiftId === shift.id && (
                                <form
                                    onSubmit={(e) =>
                                        handleAssignStaff(e, shift.id)
                                    }
                                    className="mt-4 rounded-xl border border-[#ECECF3] bg-[#FAF9FC] p-3 space-y-3"
                                >
                                    {rosterStaff.length > 0 ? (
                                        <div className="grid gap-2 sm:grid-cols-3">
                                            <select
                                                required
                                                value={assignForm.data.user_id}
                                                onChange={(e) =>
                                                    assignForm.setData(
                                                        'user_id',
                                                        e.target.value,
                                                    )
                                                }
                                                className="rounded-lg border border-[#E6E3EA] bg-white px-2.5 py-1.5 text-[12px] text-[#231F2B]"
                                            >
                                                <option value="">
                                                    Pilih staf kasir...
                                                </option>
                                                {rosterStaff.map((member) => (
                                                    <option
                                                        key={member.id}
                                                        value={member.id}
                                                    >
                                                        {member.name} (
                                                        {member.staffCode})
                                                    </option>
                                                ))}
                                            </select>
                                            <input
                                                type="text"
                                                required
                                                placeholder="Posisi (misal: Barista)"
                                                value={assignForm.data.position}
                                                onChange={(e) =>
                                                    assignForm.setData(
                                                        'position',
                                                        e.target.value,
                                                    )
                                                }
                                                className="rounded-lg border border-[#E6E3EA] bg-white px-2.5 py-1.5 text-[12px] text-[#231F2B]"
                                            />
                                            <div className="flex items-center gap-2">
                                                <OwnerButton
                                                    type="submit"
                                                    variant="primary"
                                                    disabled={
                                                        assignForm.processing
                                                    }
                                                >
                                                    Simpan
                                                </OwnerButton>
                                                <OwnerButton
                                                    type="button"
                                                    variant="secondary"
                                                    onClick={() =>
                                                        setAssigningShiftId(
                                                            null,
                                                        )
                                                    }
                                                >
                                                    Batal
                                                </OwnerButton>
                                            </div>
                                        </div>
                                    ) : (
                                        <p className="text-[11px] text-[#6F6A78]">
                                            Belum ada akun kasir terdaftar.
                                            Tambahkan staf melalui menu Kelola
                                            Kasir terlebih dahulu.
                                        </p>
                                    )}
                                </form>
                            )}

                            {shift.staff.length > 0 ? (
                                <ul className="mt-4 divide-y divide-[#F0EFF4] border-t border-[#F0EFF4]">
                                    {shift.staff.map((staff) => (
                                        <li
                                            key={staff.id}
                                            className="flex flex-wrap items-center justify-between gap-2 py-3"
                                        >
                                            <div className="flex min-w-0 items-center gap-2">
                                                <Users
                                                    aria-hidden="true"
                                                    className="h-4 w-4 shrink-0 text-[#8D4B00]"
                                                />
                                                <div className="min-w-0">
                                                    <p className="truncate text-[12px] font-medium text-[#3F3B47]">
                                                        {staff.name}
                                                    </p>
                                                    <p className="text-[10px] text-[#77727F]">
                                                        {staff.position ||
                                                            staff.staffCode ||
                                                            'Posisi tidak dicatat'}
                                                    </p>
                                                </div>
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <p className="text-[10.5px] text-[#6F6A78]">
                                                    {staff.attendanceStatus ||
                                                        'scheduled'}
                                                    {staff.checkIn
                                                        ? ` · Masuk ${formatTime(staff.checkIn)}`
                                                        : ''}
                                                </p>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        handleRemoveAssignment(
                                                            shift.id,
                                                            staff.id,
                                                        )
                                                    }
                                                    className="text-[11px] font-medium text-rose-600 hover:underline"
                                                >
                                                    Lepas
                                                </button>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="mt-4 border-t border-[#F0EFF4] pt-3 text-[11px] text-[#77727F]">
                                    Belum ada staf yang ditugaskan pada shift
                                    ini.
                                </p>
                            )}
                        </article>
                    ))}
                </section>
            ) : (
                <div className="rounded-2xl border border-dashed border-[#E6E3EA] bg-white px-5 py-12 text-center text-[12px] text-[#77727F]">
                    Belum ada jadwal shift untuk minggu ini. Klik &ldquo;Tambah
                    Shift&rdquo; untuk membuat jadwal pertama.
                </div>
            )}
        </div>
    );
}
