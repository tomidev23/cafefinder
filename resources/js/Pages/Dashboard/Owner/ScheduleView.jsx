import { CalendarDays, Clock3, Users } from 'lucide-react';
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

export default function ScheduleView({ onNavigate }) {
    const { scheduleShifts = [] } = useFrontendData('ownerOperations');
    const assignedStaffCount = new Set(
        scheduleShifts.flatMap((shift) => shift.staff.map((staff) => staff.id)),
    ).size;
    const unassignedShiftCount = scheduleShifts.filter(
        (shift) => shift.staff.length === 0,
    ).length;

    return (
        <div className="space-y-5">
            <OwnerPageHeader
                eyebrow="Operasional Gerai / Jadwal"
                title="Jadwal Shift Minggu Ini"
                description="Jadwal dan penugasan staf yang tersimpan untuk minggu berjalan."
            >
                <OwnerOperationalTabs
                    active="schedule"
                    onNavigate={onNavigate}
                />
            </OwnerPageHeader>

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
                    <p className="text-[11px] text-[#77727F]">Shift tanpa staf</p>
                    <p className="mt-1 text-[24px] font-bold text-[#231F2B]">
                        {unassignedShiftCount}
                    </p>
                </article>
            </section>

            {scheduleShifts.length > 0 ? (
                <section
                    aria-label="Daftar shift"
                    className="space-y-3"
                >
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
                                            <CalendarDays aria-hidden="true" className="h-3.5 w-3.5" />
                                            {formatDate(shift.startsAt)}
                                        </span>
                                        <span className="inline-flex items-center gap-1">
                                            <Clock3 aria-hidden="true" className="h-3.5 w-3.5" />
                                            {formatTime(shift.startsAt)}–{formatTime(shift.endsAt)}
                                        </span>
                                    </p>
                                </div>
                                <span className="w-fit rounded-full bg-[#F2F1F5] px-2.5 py-1 text-[10px] font-medium text-[#55515E]">
                                    {shift.status || 'Status belum dicatat'}
                                </span>
                            </div>

                            {shift.staff.length > 0 ? (
                                <ul className="mt-4 divide-y divide-[#F0EFF4] border-t border-[#F0EFF4]">
                                    {shift.staff.map((staff) => (
                                        <li
                                            key={staff.id}
                                            className="flex flex-wrap items-center justify-between gap-2 py-3"
                                        >
                                            <div className="flex min-w-0 items-center gap-2">
                                                <Users aria-hidden="true" className="h-4 w-4 shrink-0 text-[#8D4B00]" />
                                                <div className="min-w-0">
                                                    <p className="truncate text-[12px] font-medium text-[#3F3B47]">
                                                        {staff.name}
                                                    </p>
                                                    <p className="text-[10px] text-[#77727F]">
                                                        {staff.position || staff.staffCode || 'Posisi tidak dicatat'}
                                                    </p>
                                                </div>
                                            </div>
                                            <p className="text-[10.5px] text-[#6F6A78]">
                                                {staff.attendanceStatus || 'Kehadiran belum dicatat'}
                                                {staff.checkIn
                                                    ? ` · Masuk ${formatTime(staff.checkIn)}`
                                                    : ''}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="mt-4 border-t border-[#F0EFF4] pt-3 text-[11px] text-[#77727F]">
                                    Belum ada staf yang ditugaskan pada shift ini.
                                </p>
                            )}
                        </article>
                    ))}
                </section>
            ) : (
                <div className="rounded-2xl border border-dashed border-[#E6E3EA] bg-white px-5 py-12 text-center text-[12px] text-[#77727F]">
                    Belum ada jadwal shift untuk minggu ini.
                </div>
            )}
        </div>
    );
}
