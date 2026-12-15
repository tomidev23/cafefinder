import { useEffect, useRef, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { jsonRequest } from '@/utils/jsonRequest';
import {
    Coffee,
    CheckCircle2,
    Calendar,
    Heart,
    Star,
    Share2,
    Gift,
    ChevronRight,
    ThumbsUp,
    MessageSquare,
    Send,
    ShieldCheck
} from 'lucide-react';

const pageFromUrl = (key) => {
    if (typeof window === 'undefined') return 1;
    const page = Number(new URLSearchParams(window.location.search).get(key));
    return Number.isInteger(page) && page > 0 ? page : 1;
};

const emptyPaginator = { data: [], current_page: 1, last_page: 1, total: 0 };

export default function OrdersView({
    userName,
    stamps,
    visitorStats = { stampsCount: 0, pointsBalance: 0, visitedCafesCount: 0, ordersCount: 0 },
    totalCafesCount = 0,
    openCafesCount = 0,
    wfcCafesCount = 0,
    selectedCafe = null,
    onClearSelectedCafe = null,
    activeFilter,
    setActiveFilter,
    filteredCafes,
    favorites,
    toggleFavorite,
    onOpenOrderModal,
    onOpenReservationModal,
    onOpenVoucherModal,
    onOpenBeansModal,
    onOpenSeatingModal,
    onOpenCuppingModal,
    onCallBarista,
    helpfulCount,
    hasVotedHelpful,
    isVotingHelpful = false,
    onHelpfulClick,
    showComments,
    setShowComments,
    latestVerifiedReview = null,
    reviewCafes = [],
    historyRefreshVersion = 0,
    onLatestOrder,
    isAuthenticated = false,
}) {
    const commentForm = useForm({ content: '' });
    const reviewForm = useForm({
        cafe_id: selectedCafe?.id ? String(selectedCafe.id) : '',
        rating: '',
        content: '',
        order_id: '',
    });
    const [reviewRequestError, setReviewRequestError] = useState('');
    const [reviewSuccessMessage, setReviewSuccessMessage] = useState('');
    const reviewRequestActive = useRef(false);
    const [ordersPage, setOrdersPage] = useState(() => pageFromUrl('orders_page'));
    const [reservationsPage, setReservationsPage] = useState(() => pageFromUrl('reservations_page'));
    const [ordersHistory, setOrdersHistory] = useState(emptyPaginator);
    const [reservationsHistory, setReservationsHistory] = useState(emptyPaginator);
    const [ordersLoading, setOrdersLoading] = useState(false);
    const [reservationsLoading, setReservationsLoading] = useState(false);
    const [historyRetryVersion, setHistoryRetryVersion] = useState(0);
    const [ordersError, setOrdersError] = useState('');
    const [reservationsError, setReservationsError] = useState('');
    const [expandedOrderId, setExpandedOrderId] = useState(null);
    const [expandedReservationId, setExpandedReservationId] = useState(null);
    const [orderDetail, setOrderDetail] = useState(null);
    const [reservationDetail, setReservationDetail] = useState(null);
    const [detailError, setDetailError] = useState('');
    const [reviewCafeLookupOpen, setReviewCafeLookupOpen] = useState(false);
    const [reviewCafeSearch, setReviewCafeSearch] = useState('');
    const [reviewCafeOptions, setReviewCafeOptions] = useState(reviewCafes);
    const [reviewCafePagination, setReviewCafePagination] = useState(emptyPaginator);
    const [reviewCafeLoading, setReviewCafeLoading] = useState(false);
    const [reviewCafeError, setReviewCafeError] = useState('');
    const [eligibleOrders, setEligibleOrders] = useState(emptyPaginator);
    const [eligibleOrdersLoading, setEligibleOrdersLoading] = useState(false);
    const [eligibleOrdersError, setEligibleOrdersError] = useState('');
    const reviewCafeController = useRef(null);
    const eligibleOrdersController = useRef(null);
    const reviewDate = latestVerifiedReview?.publishedAt
        ? new Date(latestVerifiedReview.publishedAt.replace(' ', 'T')).toLocaleDateString('id-ID', {
            day: 'numeric',
            month: 'long',
            year: 'numeric',
        })
        : null;

    useEffect(() => {
        if (selectedCafe?.id) {
            reviewForm.setData('cafe_id', String(selectedCafe.id));
            reviewForm.setData('order_id', '');
        }
    }, [selectedCafe?.id]);

    useEffect(() => {
        const removeExceptionListener = router.on('exception', (event) => {
            if (!reviewRequestActive.current) {
                return;
            }

            event.preventDefault();
            setReviewRequestError('Koneksi terputus. Periksa jaringan Anda lalu coba kirim ulasan kembali.');
        });
        const removeInvalidListener = router.on('invalid', (event) => {
            if (!reviewRequestActive.current) {
                return;
            }

            event.preventDefault();
            setReviewRequestError(event.detail.response.status === 419
                ? 'Sesi Anda berakhir. Silakan masuk kembali lalu coba kirim ulasan.'
                : 'Server tidak dapat memproses ulasan saat ini. Silakan coba beberapa saat lagi.');
        });

        return () => {
            removeExceptionListener();
            removeInvalidListener();
        };
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        setOrdersLoading(true);
        setOrdersError('');
        jsonRequest('visitor.orders.index', { params: { page: ordersPage }, signal: controller.signal })
            .then((result) => {
                if (controller.signal.aborted) return;
                setOrdersHistory(result);
                if (ordersPage === 1) onLatestOrder?.(result.data?.[0] ?? null);
            })
            .catch((error) => {
                if (!controller.signal.aborted) setOrdersError(error.message || 'Riwayat pesanan belum dapat dimuat.');
            })
            .finally(() => {
                if (!controller.signal.aborted) setOrdersLoading(false);
            });

        return () => controller.abort();
    }, [ordersPage, historyRefreshVersion, historyRetryVersion]);

    useEffect(() => {
        const controller = new AbortController();
        setReservationsLoading(true);
        setReservationsError('');
        jsonRequest('visitor.reservations.index', { params: { page: reservationsPage }, signal: controller.signal })
            .then((result) => {
                if (!controller.signal.aborted) setReservationsHistory(result);
            })
            .catch((error) => {
                if (!controller.signal.aborted) setReservationsError(error.message || 'Riwayat reservasi belum dapat dimuat.');
            })
            .finally(() => {
                if (!controller.signal.aborted) setReservationsLoading(false);
            });

        return () => controller.abort();
    }, [reservationsPage, historyRefreshVersion, historyRetryVersion]);

    useEffect(() => {
        const syncPagesFromUrl = () => {
            setOrdersPage(pageFromUrl('orders_page'));
            setReservationsPage(pageFromUrl('reservations_page'));
        };
        window.addEventListener('popstate', syncPagesFromUrl);
        return () => window.removeEventListener('popstate', syncPagesFromUrl);
    }, []);

    useEffect(() => {
        if (!expandedOrderId) return undefined;
        const controller = new AbortController();
        setDetailError('');
        jsonRequest('visitor.orders.show', { params: { order: expandedOrderId }, signal: controller.signal })
            .then((result) => {
                if (!controller.signal.aborted) setOrderDetail(result);
            })
            .catch((error) => {
                if (!controller.signal.aborted) setDetailError(error.message || 'Detail pesanan belum dapat dimuat.');
            });
        return () => controller.abort();
    }, [expandedOrderId]);

    useEffect(() => {
        if (!expandedReservationId) return undefined;
        const controller = new AbortController();
        setDetailError('');
        jsonRequest('visitor.reservations.show', { params: { reservation: expandedReservationId }, signal: controller.signal })
            .then((result) => {
                if (!controller.signal.aborted) setReservationDetail(result.reservation);
            })
            .catch((error) => {
                if (!controller.signal.aborted) setDetailError(error.message || 'Detail reservasi belum dapat dimuat.');
            });
        return () => controller.abort();
    }, [expandedReservationId]);

    useEffect(() => {
        if (!reviewCafeLookupOpen) return undefined;
        const controller = new AbortController();
        reviewCafeController.current?.abort();
        reviewCafeController.current = controller;
        const timeout = window.setTimeout(() => {
            setReviewCafeLoading(true);
            setReviewCafeError('');
            jsonRequest('visitor.reviews.eligible-cafes', {
                params: { page: 1, ...(reviewCafeSearch.trim() && { search: reviewCafeSearch.trim() }) },
                signal: controller.signal,
            }).then((result) => {
                if (controller.signal.aborted) return;
                setReviewCafeOptions(result.data ?? []);
                setReviewCafePagination(result);
            }).catch((error) => {
                if (!controller.signal.aborted) setReviewCafeError(error.message || 'Pilihan kafe belum dapat dimuat.');
            }).finally(() => {
                if (!controller.signal.aborted) setReviewCafeLoading(false);
            });
        }, 250);

        return () => {
            window.clearTimeout(timeout);
            controller.abort();
        };
    }, [reviewCafeLookupOpen, reviewCafeSearch]);

    useEffect(() => {
        const cafeId = reviewForm.data.cafe_id;
        if (!cafeId) {
            setEligibleOrders(emptyPaginator);
            return undefined;
        }

        const controller = new AbortController();
        eligibleOrdersController.current?.abort();
        eligibleOrdersController.current = controller;
        setEligibleOrdersLoading(true);
        setEligibleOrdersError('');
        jsonRequest('visitor.reviews.eligible-orders', {
            params: { cafe_id: cafeId, page: 1 },
            signal: controller.signal,
        }).then((result) => {
            if (!controller.signal.aborted) setEligibleOrders(result);
        }).catch((error) => {
            if (!controller.signal.aborted) setEligibleOrdersError(error.message || 'Pesanan kandidat belum dapat dimuat.');
        }).finally(() => {
            if (!controller.signal.aborted) setEligibleOrdersLoading(false);
        });

        return () => controller.abort();
    }, [reviewForm.data.cafe_id]);

    const updateHistoryPage = (key, page, setter) => {
        const url = new URL(window.location);
        url.searchParams.set(key, String(page));
        url.searchParams.set('tab', 'orders');
        window.history.pushState({}, '', url);
        setter(page);
    };

    const loadReviewCafePage = (page) => {
        const controller = new AbortController();
        reviewCafeController.current?.abort();
        reviewCafeController.current = controller;
        setReviewCafeLoading(true);
        setReviewCafeError('');
        jsonRequest('visitor.reviews.eligible-cafes', {
            params: { page, ...(reviewCafeSearch.trim() && { search: reviewCafeSearch.trim() }) },
            signal: controller.signal,
        }).then((result) => {
            if (!controller.signal.aborted) {
                setReviewCafeOptions(result.data ?? []);
                setReviewCafePagination(result);
            }
        }).catch((error) => {
            if (!controller.signal.aborted) setReviewCafeError(error.message || 'Pilihan kafe belum dapat dimuat.');
        }).finally(() => {
            if (!controller.signal.aborted) setReviewCafeLoading(false);
        });
    };

    const loadEligibleOrderPage = (page) => {
        if (!reviewForm.data.cafe_id) return;
        const controller = new AbortController();
        eligibleOrdersController.current?.abort();
        eligibleOrdersController.current = controller;
        setEligibleOrdersLoading(true);
        setEligibleOrdersError('');
        jsonRequest('visitor.reviews.eligible-orders', {
            params: { cafe_id: reviewForm.data.cafe_id, page },
            signal: controller.signal,
        }).then((result) => {
            if (!controller.signal.aborted) setEligibleOrders(result);
        }).catch((error) => {
            if (!controller.signal.aborted) setEligibleOrdersError(error.message || 'Pesanan kandidat belum dapat dimuat.');
        }).finally(() => {
            if (!controller.signal.aborted) setEligibleOrdersLoading(false);
        });
    };

    const updateReviewField = (field, value) => {
        reviewForm.setData(field, value);
        reviewForm.clearErrors(field);
        setReviewRequestError('');
        setReviewSuccessMessage('');
    };

    const handleReviewSubmit = (event) => {
        event.preventDefault();

        reviewForm.transform(({ order_id, ...data }) => (
            order_id ? { ...data, order_id } : data
        )).post(route('visitor.reviews.store'), {
            preserveScroll: true,
            onStart: () => {
                reviewRequestActive.current = true;
                setReviewRequestError('');
                setReviewSuccessMessage('');
            },
            onSuccess: (page) => {
                const submittedReview = page.props.latestVerifiedReview;
                const isSelectedCafeReview = String(submittedReview?.cafeId) === String(reviewForm.data.cafe_id);

                setReviewSuccessMessage(
                    isSelectedCafeReview && submittedReview.verified
                        ? 'Ulasan berhasil disimpan dan pesanan terverifikasi.'
                        : isSelectedCafeReview
                            ? 'Ulasan berhasil disimpan tanpa verifikasi pesanan.'
                            : 'Ulasan berhasil disimpan.',
                );
                reviewForm.setData('rating', '');
                reviewForm.setData('content', '');
                reviewForm.setData('order_id', '');
            },
            onFinish: () => {
                reviewRequestActive.current = false;
            },
        });
    };

    const handleCommentSubmit = (event) => {
        event.preventDefault();

        if (!latestVerifiedReview?.id) {
            return;
        }

        commentForm.post(route('visitor.reviews.replies.store', latestVerifiedReview.id), {
            preserveScroll: true,
            onSuccess: () => commentForm.reset('content'),
        });
    };

    return (
        <div className="space-y-6">
            
            {/* 1. GREETING BANNER & STATS CARDS */}
            <section className="rounded-3xl border border-[#EFEAE3] bg-white p-6 lg:p-7 shadow-xs">
                <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-6">
                    
                    {/* Left Greeting */}
                    <div className="space-y-2 max-w-xl">
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-3 py-1 text-xs font-bold text-amber-900 border border-amber-200/60">
                            <Coffee className="h-3.5 w-3.5" />
                            Selamat Pagi, Penikmat Seduhan
                        </span>
                        <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-stone-900 leading-tight">
                            Selamat Pagi, {userName.split(' ')[0]}! Siap Menemukan Seduhan Kopi Terbaik Hari Ini?
                        </h1>
                        <p className="text-xs sm:text-sm text-stone-500 leading-relaxed">
                            {selectedCafe
                                ? `Kamu memilih ${selectedCafe.name} dari beranda. Pesan menu dan meja pilihanmu langsung di bawah ini.`
                                : 'Jelajahi kafe yang tersedia dan kirim pesanan tunai di gerai.'}
                        </p>
                    </div>

                    {/* Right 4 Metric Badges */}
                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 shrink-0">
                        <div className="rounded-2xl border border-stone-200/80 bg-[#FAF8F5] p-3.5 flex flex-col justify-between">
                            <span className="self-start px-2 py-0.5 rounded-md bg-amber-100 text-[10px] font-extrabold text-amber-900">
                                VISITOR
                            </span>
                            <div className="mt-3">
                                <span className="text-[10px] text-stone-400 block font-medium">Pangkat Explorer</span>
                                <h4 className="text-xs font-bold text-stone-900 mt-0.5 leading-snug">Akun pengunjung</h4>
                            </div>
                        </div>

                        <div className="rounded-2xl border border-stone-200/80 bg-[#FAF8F5] p-3.5 flex flex-col justify-between">
                            <span className="self-start px-2 py-0.5 rounded-md bg-emerald-100 text-[10px] font-extrabold text-emerald-800">
                                Data tersimpan
                            </span>
                            <div className="mt-3">
                                <span className="text-[10px] text-stone-400 block font-medium">Stempel Kartu</span>
                                <h4 className="text-sm font-extrabold text-stone-900 mt-0.5">{visitorStats?.stampsCount ?? 0} cap</h4>
                            </div>
                        </div>

                        <div className="rounded-2xl border border-stone-200/80 bg-[#FAF8F5] p-3.5 flex flex-col justify-between">
                            <span className="self-start px-2 py-0.5 rounded-md bg-orange-100 text-[10px] font-extrabold text-orange-800">
                                Belum tersedia
                            </span>
                            <div className="mt-3">
                                <span className="text-[10px] text-stone-400 block font-medium">Saldo CafePoints</span>
                                <h4 className="text-sm font-extrabold text-stone-900 mt-0.5">
                                    Tidak ada saldo poin
                                </h4>
                            </div>
                        </div>

                        <div className="rounded-2xl border border-stone-200/80 bg-[#FAF8F5] p-3.5 flex flex-col justify-between">
                            <span className="self-start px-2 py-0.5 rounded-md bg-stone-200 text-[10px] font-extrabold text-stone-700">
                                {visitorStats?.ordersCount ?? 0} Order
                            </span>
                            <div className="mt-3">
                                <span className="text-[10px] text-stone-400 block font-medium">Kafe Dikunjungi</span>
                                <h4 className="text-sm font-extrabold text-stone-900 mt-0.5">{visitorStats?.visitedCafesCount ?? 0} Kafe</h4>
                            </div>
                        </div>
                    </div>

                </div>
            </section>

            {/* SELECTED CAFE FROM LANDING PAGE */}
            {selectedCafe && (
                <section className="rounded-3xl border-2 border-[#56311F]/25 bg-white p-5 sm:p-6 shadow-sm">
                    <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <div className="flex items-center gap-4">
                            <img
                                src={selectedCafe.image}
                                alt={selectedCafe.name}
                                className="h-16 w-16 sm:h-20 sm:w-20 rounded-2xl object-cover border border-[#EFEAE3] shrink-0"
                            />
                            <div className="space-y-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="inline-flex items-center gap-1 rounded-full bg-amber-50 border border-amber-200/80 px-2.5 py-0.5 text-[11px] font-bold text-amber-900">
                                        Kafe Pilihanmu
                                    </span>
                                    <span className="inline-flex items-center gap-1 rounded-full bg-stone-100 px-2.5 py-0.5 text-[11px] font-semibold text-stone-600">
                                        <Star className="h-3 w-3 fill-amber-500 text-amber-500" />
                                        {selectedCafe.rating}
                                    </span>
                                    <span className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-bold ${
                                        selectedCafe.isOpen
                                            ? 'bg-emerald-50 text-emerald-800 border border-emerald-200'
                                            : 'bg-stone-100 text-stone-600'
                                    }`}>
                                        {selectedCafe.statusLabel}
                                    </span>
                                </div>
                                <h2 className="text-lg sm:text-xl font-extrabold text-stone-900">
                                    {selectedCafe.name}
                                </h2>
                                <p className="text-xs text-stone-500">
                                    {selectedCafe.area}{selectedCafe.address ? ` • ${selectedCafe.address}` : ''}
                                </p>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2.5 shrink-0">
                            {selectedCafe.canOrderNow ? (
                                <button
                                    type="button"
                                    onClick={() => onOpenOrderModal(selectedCafe)}
                                    className="inline-flex items-center justify-center gap-2 rounded-xl bg-[#56311F] px-5 py-2.5 text-xs font-bold text-white shadow-sm hover:bg-[#432516] transition active:scale-[0.99]"
                                >
                                    <Coffee className="h-4 w-4" />
                                    Pesan tunai di {selectedCafe.name}
                                </button>
                            ) : selectedCafe.canReserve ? (
                                <button
                                    type="button"
                                    onClick={() => onOpenReservationModal(selectedCafe)}
                                    className="inline-flex items-center justify-center gap-2 rounded-xl bg-[#56311F] px-5 py-2.5 text-xs font-bold text-white shadow-sm hover:bg-[#432516] transition active:scale-[0.99]"
                                >
                                    <Calendar className="h-4 w-4" />
                                    Reservasi di {selectedCafe.name}
                                </button>
                            ) : <span className="rounded-xl border border-stone-200 bg-stone-100 px-4 py-2.5 text-xs text-stone-500">Operasional gerai ditangguhkan</span>}

                            {onClearSelectedCafe && (
                                <button
                                    type="button"
                                    onClick={onClearSelectedCafe}
                                    className="inline-flex items-center justify-center rounded-xl border border-stone-200 bg-white px-4 py-2.5 text-xs font-semibold text-stone-700 hover:bg-stone-50 transition"
                                >
                                    Lihat Semua Kafe
                                </button>
                            )}
                        </div>
                    </div>
                </section>
            )}

            {/* 2. TWO-COLUMN: LIVE ORDER CARD (LEFT) & PASPOR KOPI DIGITAL (RIGHT) */}
            <section className="rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs">
                <h3 className="text-base font-bold text-stone-900">Reservasi saya</h3>
                <p className="mt-1 text-xs text-stone-500">Reservasi menunggu konfirmasi gerai.</p>
                {reservationsLoading ? (
                    <p role="status" className="mt-3 text-xs text-stone-500">Memuat riwayat reservasi…</p>
                ) : reservationsError ? (
                    <div className="mt-3 rounded-xl bg-rose-50 p-3 text-xs text-rose-800" role="alert">
                        <p>{reservationsError}</p>
                            <button type="button" onClick={() => setHistoryRetryVersion((version) => version + 1)} className="mt-2 font-bold underline">Coba lagi</button>
                    </div>
                ) : reservationsHistory.data?.length > 0 ? (
                    <ul className="mt-3 divide-y divide-stone-100">
                        {reservationsHistory.data.map((reservation) => (
                            <li key={reservation.id} className="py-3 text-xs">
                                <div className="flex flex-wrap justify-between gap-2">
                                    <span className="font-semibold text-stone-800">{reservation.cafe_name || ('Cafe #'+reservation.cafe_id)} · {reservation.booking_code}</span>
                                    <span className="text-stone-600">{reservation.reservation_date} {reservation.time_slot} · {reservation.guests} tamu · {reservation.status}</span>
                                    <button type="button" onClick={() => { setExpandedReservationId((id) => id === reservation.id ? null : reservation.id); setReservationDetail(null); }} className="font-semibold text-[#56311F] underline">{expandedReservationId === reservation.id ? 'Tutup detail' : 'Detail'}</button>
                                </div>
                                {expandedReservationId === reservation.id && (
                                    <div className="mt-2 rounded-lg bg-stone-50 p-3 text-stone-600">
                                        {reservationDetail?.id === reservation.id ? 'Meja '+(reservationDetail.table_id ?? 'belum ditentukan')+' · '+(reservationDetail.notes || 'Tidak ada catatan tambahan.') : detailError || 'Memuat detail reservasi…'}
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                ) : <p className="mt-3 rounded-xl border border-dashed border-stone-200 p-5 text-center text-xs text-stone-500">Belum ada reservasi.</p>}
                {!reservationsLoading && !reservationsError && reservationsHistory.last_page > 1 && (
                    <div className="mt-3 flex items-center justify-between text-xs text-stone-600">
                        <button type="button" disabled={reservationsHistory.current_page <= 1} onClick={() => updateHistoryPage('reservations_page', reservationsHistory.current_page - 1, setReservationsPage)} className="rounded-lg border px-3 py-2 disabled:opacity-40">Sebelumnya</button>
                        <span>Halaman {reservationsHistory.current_page} dari {reservationsHistory.last_page}</span>
                        <button type="button" disabled={reservationsHistory.current_page >= reservationsHistory.last_page} onClick={() => updateHistoryPage('reservations_page', reservationsHistory.current_page + 1, setReservationsPage)} className="rounded-lg border px-3 py-2 disabled:opacity-40">Berikutnya</button>
                    </div>
                )}
            </section>

            <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
                
                {/* LEFT COLUMN: SERVER ORDER HISTORY */}
                <div className="lg:col-span-7 rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs space-y-4">
                    <div>
                        <h3 className="text-base font-bold text-stone-900">Pesanan saya</h3>
                        <p className="mt-1 text-xs text-stone-500">Status dan nominal dimuat dari catatan server.</p>
                    </div>
                    {ordersLoading ? (
                        <p role="status" className="rounded-xl bg-stone-50 p-4 text-sm text-stone-600">Memuat riwayat pesanan…</p>
                    ) : ordersError ? (
                        <div role="alert" className="rounded-xl bg-rose-50 p-4 text-sm text-rose-800">
                            <p>{ordersError}</p>
                            <button type="button" onClick={() => setHistoryRetryVersion((version) => version + 1)} className="mt-2 font-bold underline">Coba lagi</button>
                        </div>
                    ) : ordersHistory.data?.length > 0 ? (
                        <ul className="divide-y divide-stone-100">
                            {ordersHistory.data.map((order) => (
                                <li key={order.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                                    <div>
                                        <p className="text-sm font-semibold text-stone-900">{order.cafe_name || ('Cafe #'+order.cafe_id)} · {order.order_code}</p>
                                        <p className="mt-1 text-xs text-stone-500">{order.order_type} · {order.status} · {new Date(order.ordered_at).toLocaleString('id-ID')}</p>
                                        <p className="mt-1 text-[11px] text-amber-900">{order.payment_status === 'paid' ? 'Pembayaran terkonfirmasi' : 'Tunai di gerai · pembayaran belum dikonfirmasi'}</p>
                                        <button type="button" onClick={() => { setExpandedOrderId((id) => id === order.id ? null : order.id); setOrderDetail(null); }} className="mt-2 text-xs font-semibold text-[#56311F] underline">{expandedOrderId === order.id ? 'Tutup detail' : 'Detail pesanan'}</button>
                                        {expandedOrderId === order.id && (
                                            <div className="mt-2 rounded-lg bg-stone-50 p-3 text-xs text-stone-600">
                                                {orderDetail?.order?.id === order.id
                                                    ? <ul>{orderDetail.items.map((item) => <li key={item.menu_item_id}>Menu #{item.menu_item_id} × {item.quantity} · Rp {Number(item.total_price).toLocaleString('id-ID')}</li>)}</ul>
                                                    : detailError || 'Memuat detail pesanan…'}
                                            </div>
                                        )}
                                    </div>
                                    <span className="text-sm font-bold text-[#56311F]">Rp {Number(order.total_amount).toLocaleString('id-ID')}</span>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <div className="rounded-2xl border border-dashed border-stone-200 p-8 text-center">
                            <Coffee className="mx-auto mb-2 h-7 w-7 text-stone-300" />
                            <p className="text-sm font-semibold text-stone-800">Belum ada pesanan</p>
                            <p className="mt-1 text-xs text-stone-500">Pesanan yang tersimpan akan tampil di sini.</p>
                        </div>
                    )}
                    {!ordersLoading && !ordersError && ordersHistory.last_page > 1 && (
                        <div className="flex items-center justify-between text-xs text-stone-600">
                            <button type="button" disabled={ordersHistory.current_page <= 1} onClick={() => updateHistoryPage('orders_page', ordersHistory.current_page - 1, setOrdersPage)} className="rounded-lg border px-3 py-2 disabled:opacity-40">Sebelumnya</button>
                            <span>Halaman {ordersHistory.current_page} dari {ordersHistory.last_page}</span>
                            <button type="button" disabled={ordersHistory.current_page >= ordersHistory.last_page} onClick={() => updateHistoryPage('orders_page', ordersHistory.current_page + 1, setOrdersPage)} className="rounded-lg border px-3 py-2 disabled:opacity-40">Berikutnya</button>
                        </div>
                    )}
                </div>

                {/* RIGHT COLUMN: PASPOR KOPI DIGITAL */}
                <div className="lg:col-span-5 rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs flex flex-col justify-between space-y-4">
                    <div>
                        <div className="flex items-center justify-between">
                            <h3 className="text-base font-bold text-stone-900 flex items-center gap-2">
                                <div className="h-6 w-6 rounded-md bg-[#56311F] text-white flex items-center justify-center">
                                    <Coffee className="h-3.5 w-3.5" />
                                </div>
                                Paspor Kopi Digital
                            </h3>
                            <button
                                type="button"
                                onClick={onOpenVoucherModal}
                                className="text-xs font-bold text-[#56311F] hover:underline flex items-center gap-0.5"
                            >
                                Riwayat Stamp <ChevronRight className="h-3.5 w-3.5" />
                            </button>
                        </div>
                        <p className="text-xs text-stone-500 mt-2 leading-relaxed">
                            Kumpulkan 8 cap di kafe partner untuk menikmati <span className="font-bold text-stone-800">1 Cup Manual Brew Gratis</span> pilihanmu.
                        </p>
                    </div>

                    <div className="grid grid-cols-4 gap-2.5 py-1">
                        {stamps.map((s) => (
                            <div
                                key={s.id}
                                className={`relative p-2.5 rounded-2xl flex flex-col items-center justify-center text-center transition ${
                                    s.isReward
                                        ? 'border-2 border-dashed border-amber-400 bg-amber-50/50 text-[#56311F]'
                                        : s.stamped
                                        ? 'border border-[#EFE9E2] bg-[#FAF8F5] text-stone-800'
                                        : 'border border-stone-200 bg-stone-50 text-stone-400'
                                }`}
                            >
                                {s.stamped ? (
                                    <>
                                        <div className="relative mb-1">
                                            <div className="h-8 w-8 rounded-full bg-[#56311F] text-amber-100 flex items-center justify-center shadow-2xs">
                                                <Coffee className="h-4 w-4" />
                                            </div>
                                            <span className="absolute -top-1 -right-1 h-3.5 w-3.5 rounded-full bg-emerald-600 text-white flex items-center justify-center text-[9px] font-bold">
                                                ✓
                                            </span>
                                        </div>
                                        <span className="text-[10px] font-bold tracking-tight truncate w-full">
                                            {s.name}
                                        </span>
                                    </>
                                ) : cafe.canReserve ? (
                                    <>
                                        <div className="relative mb-1">
                                            <div className="h-8 w-8 rounded-full bg-amber-100/70 text-[#56311F] flex items-center justify-center">
                                                <Gift className="h-4 w-4 text-[#56311F]" />
                                            </div>
                                            <span className="absolute -top-1 -right-1 h-3.5 w-3.5 rounded-full bg-[#56311F] text-white flex items-center justify-center text-[9px] font-bold">
                                                8
                                            </span>
                                        </div>
                                        <span className="text-[10px] font-bold tracking-tight text-[#56311F] truncate w-full">
                                            {s.name}
                                        </span>
                                    </>
                                ) : <span className="flex-1 rounded-xl border border-stone-200 bg-stone-100 py-2.5 text-center text-xs text-stone-500">Operasional ditangguhkan</span>}
                            </div>
                        ))}
                    </div>

                    <div className="pt-2 border-t border-stone-100 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
                        <span className="text-xs text-stone-500 font-medium">
                            Cap dihitung dari catatan gerai. Penukaran reward belum tersedia.
                        </span>
                        <button
                            type="button"
                            onClick={onOpenVoucherModal}
                            className="inline-flex items-center gap-1.5 rounded-xl bg-[#56311F] px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-[#432516] transition active:scale-[0.99]"
                        >
                            <Gift className="h-3.5 w-3.5" />
                            Tukarkan Voucher
                        </button>
                    </div>
                </div>

            </div>

            {/* 3. SECTION: KOLEKSI KEDAI PILIHAN SAYA */}
            <section className="space-y-4">
                <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
                    <div>
                        <h2 className="text-xl font-bold text-stone-900 tracking-tight">
                            Koleksi Kedai Pilihan Saya
                        </h2>
                        <p className="text-xs text-stone-500 mt-0.5">
                            Kafe favorit tersimpan dengan status operasional & ketersediaan fasilitas real-time.
                        </p>
                    </div>

                    <div className="flex items-center gap-2 overflow-x-auto pb-1 scrollbar-none">
                        <button
                            type="button"
                            onClick={() => setActiveFilter('semua')}
                            className={`px-3 py-1.5 rounded-full text-xs font-bold transition whitespace-nowrap ${
                                activeFilter === 'semua'
                                    ? 'bg-[#56311F] text-white shadow-xs'
                                    : 'bg-white border border-stone-200 text-stone-600 hover:bg-stone-50'
                            }`}
                        >
                            Semua ({totalCafesCount})
                        </button>
                        <button
                            type="button"
                            onClick={() => setActiveFilter('buka')}
                            className={`px-3 py-1.5 rounded-full text-xs font-bold transition whitespace-nowrap ${
                                activeFilter === 'buka'
                                    ? 'bg-[#56311F] text-white shadow-xs'
                                    : 'bg-white border border-stone-200 text-stone-600 hover:bg-stone-50'
                            }`}
                        >
                            Buka Sekarang ({openCafesCount})
                        </button>
                        <button
                            type="button"
                            onClick={() => setActiveFilter('wfc')}
                            className={`px-3 py-1.5 rounded-full text-xs font-bold transition whitespace-nowrap ${
                                activeFilter === 'wfc'
                                    ? 'bg-[#56311F] text-white shadow-xs'
                                    : 'bg-white border border-stone-200 text-stone-600 hover:bg-stone-50'
                            }`}
                        >
                            Banyak Colokan / WFC ({wfcCafesCount})
                        </button>
                    </div>
                </div>

                {filteredCafes.length === 0 ? (
                    <div className="rounded-3xl border border-dashed border-[#DFD6CB] bg-white p-10 text-center">
                        <Coffee className="mx-auto mb-3 h-8 w-8 text-stone-300" />
                        <h3 className="text-sm font-bold text-stone-800">Belum ada kafe terdaftar</h3>
                        <p className="mt-1 text-xs text-stone-500">
                            Kafe yang didaftarkan oleh owner kafe akan langsung muncul di sini untuk dipesan.
                        </p>
                    </div>
                ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
                    {filteredCafes.map((cafe) => (
                        <div
                            key={cafe.id}
                            className={`rounded-3xl bg-white overflow-hidden shadow-xs hover:shadow-md transition flex flex-col justify-between ${
                                selectedCafe?.id === cafe.id
                                    ? 'border-2 border-[#56311F] ring-2 ring-[#56311F]/15'
                                    : 'border border-[#EFEAE3]'
                            }`}
                        >
                            <div>
                                <div className="relative h-48 w-full bg-stone-200 overflow-hidden">
                                    <img
                                        src={cafe.image}
                                        alt={cafe.name}
                                        className="h-full w-full object-cover transition duration-300 hover:scale-105"
                                    />
                                    <div className="absolute top-3 left-3">
                                        {cafe.isOpen ? (
                                            <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-emerald-600 text-white text-[11px] font-bold shadow-xs">
                                                <span className="h-1.5 w-1.5 rounded-full bg-white animate-pulse" />
                                                {cafe.statusLabel}
                                            </span>
                                        ) : (
                                            <span className="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-stone-900/80 backdrop-blur-xs text-white text-[11px] font-bold shadow-xs">
                                                {cafe.statusLabel}
                                            </span>
                                        )}
                                    </div>

                                    <button
                                        type="button"
                                        onClick={() => toggleFavorite(cafe.id)}
                                        className="absolute top-3 right-3 h-8 w-8 rounded-full bg-white/90 backdrop-blur-xs flex items-center justify-center text-rose-500 shadow-xs hover:bg-white transition"
                                        title="Favorit"
                                    >
                                        <Heart className={`h-4 w-4 ${favorites[cafe.id] ? 'fill-rose-500 text-rose-500' : 'text-stone-400'}`} />
                                    </button>
                                </div>

                                <div className="p-5 space-y-3">
                                    <span className="text-[11px] font-semibold text-stone-500 block">
                                        {cafe.area}
                                    </span>

                                    <div className="flex items-center justify-between gap-2">
                                        <h3 className="text-base font-bold text-stone-900">{cafe.name}</h3>
                                        <div className="flex items-center gap-1 text-xs font-bold text-amber-900 bg-amber-50 px-2 py-0.5 rounded-md">
                                            <Star className="h-3 w-3 fill-amber-500 text-amber-500" />
                                            <span>{cafe.rating}</span>
                                        </div>
                                    </div>

                                    <p className="text-xs text-stone-500 font-medium">
                                        {cafe.style}
                                    </p>

                                    <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                        {(cafe.tags ?? []).map((tag) => (
                                            <span
                                                key={tag}
                                                className="px-2.5 py-1 rounded-lg border border-stone-200 bg-stone-50 text-[11px] font-medium text-stone-600"
                                            >
                                                {tag}
                                            </span>
                                        ))}
                                        {cafe.seatsAlert && (
                                            <span className="px-2.5 py-1 rounded-lg bg-rose-50 text-rose-700 border border-rose-200 text-[11px] font-bold">
                                                {cafe.seatsAlert}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            </div>

                            <div className="p-5 pt-0 flex items-center gap-2">
                                {cafe.canOrderNow ? (
                                    <button
                                        type="button"
                                        onClick={() => onOpenOrderModal(cafe)}
                                        className="flex-1 inline-flex items-center justify-center gap-2 rounded-xl bg-[#56311F] py-2.5 text-xs font-bold text-white shadow-sm hover:bg-[#432516] transition active:scale-[0.99]"
                                    >
                                        <Coffee className="h-3.5 w-3.5" />
                                        Pesan tunai di gerai
                                    </button>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => onOpenReservationModal(cafe)}
                                        className="flex-1 inline-flex items-center justify-center gap-2 rounded-xl border border-stone-300 bg-white py-2.5 text-xs font-bold text-stone-700 hover:bg-stone-50 hover:border-stone-400 transition"
                                    >
                                        <Calendar className="h-3.5 w-3.5 text-stone-500" />
                                        Reservasi Meja Nanti
                                    </button>
                                )}

                                <button
                                    type="button"
                                    className="h-9 w-9 rounded-xl border border-stone-200 bg-white flex items-center justify-center text-stone-500 hover:bg-stone-50 transition shrink-0"
                                >
                                    <Share2 className="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                    ))}
                </div>
                )}
            </section>
            {/* 5. SECTION: RIWAYAT EKSPLORASI & ULASAN TERBARU ANDA */}
            <section className="space-y-4 pt-2">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h2 className="text-xl font-bold text-stone-900 tracking-tight">
                            Riwayat Eksplorasi & Ulasan Terbaru Anda
                        </h2>
                        <p className="text-xs text-stone-500 mt-0.5">
                            Catatan rasa dan impresi seduhan yang Anda bagikan untuk komunitas pencinta kopi.
                        </p>
                    </div>
                </div>

                <div className="rounded-3xl border border-[#EFEAE3] bg-white p-5 sm:p-6 shadow-xs">
                    <h3 className="text-base font-bold text-stone-900">Tulis ulasan cafe</h3>
                    <p className="mt-1 text-xs text-stone-500">
                        Ulasan dapat dikirim tanpa pesanan. Pesanan selesai hanya menjadi kandidat; backend memeriksa pembayaran sebelum memberi status terverifikasi.
                    </p>

                    {!isAuthenticated ? (
                        <p className="mt-4 text-sm text-stone-600">
                            <Link href={route('login')} className="font-semibold text-[#56311F] underline underline-offset-2">
                                Masuk
                            </Link>
                            {' '}untuk menulis ulasan.
                        </p>
                    ) : (
                        <form onSubmit={handleReviewSubmit} className="mt-4 grid gap-4 sm:grid-cols-2">
                            <div>
                                <label htmlFor="review-cafe" className="mb-1.5 block text-xs font-semibold text-stone-700">
                                    Cafe
                                </label>
                                <input
                                    type="search"
                                    value={reviewCafeSearch}
                                    onFocus={() => setReviewCafeLookupOpen(true)}
                                    onChange={(event) => {
                                        setReviewCafeLookupOpen(true);
                                        setReviewCafeSearch(event.target.value);
                                    }}
                                    placeholder="Cari nama cafe atau area"
                                    aria-label="Cari cafe untuk ulasan"
                                    className="mb-2 w-full rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-sm text-stone-800 focus:border-[#56311F] focus:outline-none focus:ring-1 focus:ring-[#56311F]"
                                />
                                <select
                                    id="review-cafe"
                                    value={reviewForm.data.cafe_id}
                                    onFocus={() => setReviewCafeLookupOpen(true)}
                                    onChange={(event) => {
                                        updateReviewField('cafe_id', event.target.value);
                                        reviewForm.setData('order_id', '');
                                        reviewForm.clearErrors('order_id');
                                    }}
                                    required
                                    aria-invalid={Boolean(reviewForm.errors.cafe_id)}
                                    aria-describedby={reviewForm.errors.cafe_id ? 'review-cafe-error' : undefined}
                                    className="w-full rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-sm text-stone-800 focus:border-[#56311F] focus:outline-none focus:ring-1 focus:ring-[#56311F]"
                                >
                                    <option value="">Pilih cafe</option>
                                    {reviewCafeOptions.map((cafe) => (
                                        <option key={cafe.id} value={cafe.id}>
                                            {cafe.name}{cafe.area ? ` — ${cafe.area}` : ''}
                                        </option>
                                    ))}
                                </select>
                                {reviewCafeLoading && <p role="status" className="mt-1 text-xs text-stone-500">Memuat daftar cafe…</p>}
                                {reviewCafeError && (
                                    <div role="alert" className="mt-1 text-xs text-rose-700">
                                        {reviewCafeError}{' '}
                                        <button type="button" onClick={() => loadReviewCafePage(1)} className="font-bold underline">Coba lagi</button>
                                    </div>
                                )}
                                {!reviewCafeLoading && !reviewCafeError && reviewCafePagination.last_page > 1 && (
                                    <div className="mt-2 flex items-center justify-between text-xs text-stone-600">
                                        <button type="button" disabled={reviewCafePagination.current_page <= 1} onClick={() => loadReviewCafePage(reviewCafePagination.current_page - 1)} className="rounded border px-2 py-1 disabled:opacity-40">Sebelumnya</button>
                                        <span>Halaman {reviewCafePagination.current_page} / {reviewCafePagination.last_page}</span>
                                        <button type="button" disabled={reviewCafePagination.current_page >= reviewCafePagination.last_page} onClick={() => loadReviewCafePage(reviewCafePagination.current_page + 1)} className="rounded border px-2 py-1 disabled:opacity-40">Berikutnya</button>
                                    </div>
                                )}
                                {reviewForm.errors.cafe_id && (
                                    <p id="review-cafe-error" className="mt-1 text-xs text-rose-700">
                                        {reviewForm.errors.cafe_id}
                                    </p>
                                )}
                            </div>

                            <div>
                                <label htmlFor="review-rating" className="mb-1.5 block text-xs font-semibold text-stone-700">
                                    Rating
                                </label>
                                <select
                                    id="review-rating"
                                    value={reviewForm.data.rating}
                                    onChange={(event) => updateReviewField(
                                        'rating',
                                        event.target.value ? Number(event.target.value) : '',
                                    )}
                                    required
                                    aria-invalid={Boolean(reviewForm.errors.rating)}
                                    aria-describedby={reviewForm.errors.rating ? 'review-rating-error' : undefined}
                                    className="w-full rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-sm text-stone-800 focus:border-[#56311F] focus:outline-none focus:ring-1 focus:ring-[#56311F]"
                                >
                                    <option value="">Pilih rating</option>
                                    {[5, 4, 3, 2, 1].map((rating) => (
                                        <option key={rating} value={rating}>{rating} dari 5</option>
                                    ))}
                                </select>
                                {reviewForm.errors.rating && (
                                    <p id="review-rating-error" className="mt-1 text-xs text-rose-700">
                                        {reviewForm.errors.rating}
                                    </p>
                                )}
                            </div>

                            <div className="sm:col-span-2">
                                <label htmlFor="review-content" className="mb-1.5 block text-xs font-semibold text-stone-700">
                                    Komentar
                                </label>
                                <textarea
                                    id="review-content"
                                    value={reviewForm.data.content}
                                    onChange={(event) => updateReviewField('content', event.target.value)}
                                    required
                                    minLength={5}
                                    maxLength={1000}
                                    rows={4}
                                    aria-invalid={Boolean(reviewForm.errors.content)}
                                    aria-describedby={reviewForm.errors.content ? 'review-content-error' : undefined}
                                    className="w-full resize-y rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-sm text-stone-800 placeholder:text-stone-400 focus:border-[#56311F] focus:outline-none focus:ring-1 focus:ring-[#56311F]"
                                    placeholder="Ceritakan pengalaman Anda..."
                                />
                                {reviewForm.errors.content && (
                                    <p id="review-content-error" className="mt-1 text-xs text-rose-700">
                                        {reviewForm.errors.content}
                                    </p>
                                )}
                            </div>

                            <div className="sm:col-span-2">
                                <label htmlFor="review-order" className="mb-1.5 block text-xs font-semibold text-stone-700">
                                    Pesanan selesai (opsional)
                                </label>
                                <select
                                    id="review-order"
                                    value={reviewForm.data.order_id}
                                    onChange={(event) => updateReviewField('order_id', event.target.value)}
                                    disabled={!reviewForm.data.cafe_id || eligibleOrdersLoading || eligibleOrders.data?.length === 0}
                                    aria-invalid={Boolean(reviewForm.errors.order_id)}
                                    aria-describedby={reviewForm.errors.order_id ? 'review-order-error' : 'review-order-help'}
                                    className="w-full rounded-xl border border-stone-200 bg-white px-3 py-2.5 text-sm text-stone-800 focus:border-[#56311F] focus:outline-none focus:ring-1 focus:ring-[#56311F] disabled:cursor-not-allowed disabled:bg-stone-50"
                                >
                                    <option value="">Kirim tanpa pesanan</option>
                                    {eligibleOrders.data?.map((order) => (
                                        <option key={order.id} value={order.id}>
                                            {order.order_code || `Pesanan #${order.id}`}
                                        </option>
                                    ))}
                                </select>
                                <p id="review-order-help" className="mt-1 text-xs text-stone-500">
                                    {eligibleOrders.data?.length > 0
                                        ? 'Pembayaran diverifikasi oleh server. Jika pesanan tidak memenuhi syarat, ulasan tetap tersimpan tanpa status terverifikasi.'
                                        : eligibleOrdersLoading
                                            ? 'Pesanan selesai sedang diperiksa.'
                                            : 'Tidak ada pesanan selesai yang belum digunakan untuk cafe ini. Ulasan tetap dapat dikirim tanpa pesanan.'}
                                </p>
                                {eligibleOrdersLoading && <p role="status" className="mt-1 text-xs text-stone-500">Memeriksa pesanan selesai…</p>}
                                {eligibleOrdersError && (
                                    <div role="alert" className="mt-1 text-xs text-rose-700">
                                        {eligibleOrdersError}{' '}
                                        <button type="button" onClick={() => loadEligibleOrderPage(1)} className="font-bold underline">Coba lagi</button>
                                    </div>
                                )}
                                {!eligibleOrdersLoading && !eligibleOrdersError && eligibleOrders.last_page > 1 && (
                                    <div className="mt-2 flex items-center justify-between text-xs text-stone-600">
                                        <button type="button" disabled={eligibleOrders.current_page <= 1} onClick={() => loadEligibleOrderPage(eligibleOrders.current_page - 1)} className="rounded border px-2 py-1 disabled:opacity-40">Pesanan lebih baru</button>
                                        <span>Halaman {eligibleOrders.current_page} / {eligibleOrders.last_page}</span>
                                        <button type="button" disabled={eligibleOrders.current_page >= eligibleOrders.last_page} onClick={() => loadEligibleOrderPage(eligibleOrders.current_page + 1)} className="rounded border px-2 py-1 disabled:opacity-40">Pesanan lebih lama</button>
                                    </div>
                                )}
                                {reviewForm.errors.order_id && (
                                    <p id="review-order-error" className="mt-1 text-xs text-rose-700">
                                        {reviewForm.errors.order_id}
                                    </p>
                                )}
                            </div>

                            {reviewRequestError && (
                                <p role="alert" className="sm:col-span-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
                                    {reviewRequestError}
                                </p>
                            )}
                            {reviewSuccessMessage && (
                                <p role="status" className="sm:col-span-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">
                                    {reviewSuccessMessage}
                                </p>
                            )}

                            <div className="sm:col-span-2 flex justify-end">
                                <button
                                    type="submit"
                                    disabled={reviewForm.processing || !reviewForm.data.cafe_id || !reviewForm.data.rating || reviewForm.data.content.trim().length < 5}
                                    className="inline-flex items-center justify-center rounded-xl bg-[#56311F] px-5 py-2.5 text-sm font-bold text-white transition hover:bg-[#432516] disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {reviewForm.processing ? 'Mengirim ulasan...' : 'Kirim ulasan'}
                                </button>
                            </div>
                        </form>
                    )}
                </div>

                {!latestVerifiedReview ? (
                    <div className="rounded-3xl border border-dashed border-[#DFD6CB] bg-white p-8 text-center">
                        <Coffee className="mx-auto mb-3 h-8 w-8 text-stone-300" />
                        <h3 className="text-sm font-bold text-stone-800">Belum Ada Riwayat Ulasan</h3>
                        <p className="mt-1 text-xs text-stone-500">
                            Ulasan yang Anda kirim akan muncul di sini.
                        </p>
                    </div>
                ) : (
                    <div className="rounded-3xl border border-[#EFEAE3] bg-white p-5 sm:p-6 shadow-xs flex flex-col md:flex-row gap-5 items-start">
                        <div className="h-44 w-full md:w-56 rounded-2xl overflow-hidden bg-stone-100 shrink-0">
                            <img
                                src={latestVerifiedReview.cafeImage || '/images/cafe-placeholder.svg'}
                                alt={latestVerifiedReview.cafeName}
                                className="h-full w-full object-cover"
                            />
                        </div>

                        <div className="flex-1 space-y-3 min-w-0">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    <h3 className="text-base font-bold text-stone-900">
                                        {latestVerifiedReview.cafeName}
                                        {latestVerifiedReview.cafeArea ? ` — ${latestVerifiedReview.cafeArea}` : ''}
                                    </h3>
                                    {latestVerifiedReview.verified && (
                                        <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-emerald-600 text-white text-[10px] font-bold">
                                            <CheckCircle2 className="h-3 w-3" />
                                            Ulasan Terverifikasi
                                        </span>
                                    )}
                                </div>
                                <div className="flex items-center gap-0.5 text-amber-500 text-sm" aria-label={`Rating ${latestVerifiedReview.rating} dari 5`}>
                                    {'★'.repeat(latestVerifiedReview.rating)}
                                    <span className="font-bold text-xs text-stone-900 ml-1">
                                        {Number(latestVerifiedReview.rating).toFixed(1)}
                                    </span>
                                </div>
                            </div>

                            <p className="text-xs text-stone-400">
                                {reviewDate ? `Ditulis ${reviewDate}` : 'Ulasan terbaru Anda'}
                            </p>

                            <p className="text-xs sm:text-sm text-stone-700 leading-relaxed bg-[#FAF8F5] p-3.5 rounded-2xl border border-stone-200/70">
                                {latestVerifiedReview.content}
                            </p>

                            {latestVerifiedReview.category && (
                                <div className="flex flex-wrap items-center gap-2 pt-1">
                                    <span className="text-xs font-bold text-stone-600">Kategori:</span>
                                    <span className="px-2.5 py-1 rounded-full bg-amber-50 text-amber-800 border border-amber-200 text-xs font-semibold">
                                        {latestVerifiedReview.category}
                                    </span>
                                </div>
                            )}

                            <div className="pt-2 flex items-center gap-4 text-xs text-stone-500">
                                <button
                                    type="button"
                                    onClick={onHelpfulClick}
                                    disabled={isVotingHelpful}
                                    aria-pressed={hasVotedHelpful}
                                    className={`inline-flex items-center gap-1.5 transition disabled:opacity-60 ${
                                        hasVotedHelpful ? 'text-[#56311F] font-bold' : 'hover:text-stone-900'
                                    }`}
                                >
                                    <ThumbsUp className={`h-3.5 w-3.5 ${hasVotedHelpful ? 'fill-[#56311F]' : ''}`} />
                                    <span>{helpfulCount} Membantu</span>
                                </button>

                                <button
                                    type="button"
                                    onClick={() => setShowComments(!showComments)}
                                    aria-expanded={showComments}
                                    className="inline-flex items-center gap-1.5 hover:text-stone-900 transition"
                                >
                                    <MessageSquare className="h-3.5 w-3.5" />
                                    <span>{latestVerifiedReview.commentsCount} Komentar</span>
                                </button>
                            </div>

                            {showComments && (
                                <div className="mt-3 p-3 rounded-xl bg-stone-50 border border-stone-200 space-y-3">
                                    <div className="space-y-2 text-xs">
                                        {latestVerifiedReview.comments.length === 0 ? (
                                            <p className="text-stone-500">Belum ada komentar. Jadilah yang pertama berkomentar.</p>
                                        ) : (
                                            latestVerifiedReview.comments.map((comment) => (
                                                <div key={comment.id} className="flex flex-wrap items-start gap-x-1.5">
                                                    <span className="font-bold text-stone-800">{comment.authorName}:</span>
                                                    <span className="text-stone-600">{comment.content}</span>
                                                </div>
                                            ))
                                        )}
                                    </div>

                                    <form onSubmit={handleCommentSubmit} className="flex flex-col sm:flex-row gap-2">
                                        <div className="flex-1">
                                            <label htmlFor="review-comment" className="sr-only">Tulis komentar</label>
                                            <input
                                                id="review-comment"
                                                type="text"
                                                value={commentForm.data.content}
                                                onChange={(event) => commentForm.setData('content', event.target.value)}
                                                placeholder="Tulis komentar..."
                                                maxLength={500}
                                                className="w-full rounded-lg border border-stone-200 bg-white px-3 py-2 text-xs text-stone-800 placeholder:text-stone-400 focus:border-[#56311F] focus:outline-none focus:ring-1 focus:ring-[#56311F]"
                                            />
                                            {commentForm.errors.content && (
                                                <p className="mt-1 text-xs text-rose-700">{commentForm.errors.content}</p>
                                            )}
                                        </div>
                                        <button
                                            type="submit"
                                            disabled={commentForm.processing || commentForm.data.content.trim().length < 2}
                                            className="inline-flex items-center justify-center gap-1.5 rounded-lg bg-[#56311F] px-3 py-2 text-xs font-bold text-white transition hover:bg-[#432516] disabled:cursor-not-allowed disabled:opacity-50"
                                        >
                                            <Send className="h-3.5 w-3.5" />
                                            Kirim
                                        </button>
                                    </form>
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </section>

        </div>
    );
}

