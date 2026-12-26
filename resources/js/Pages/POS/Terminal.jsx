import { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Head, Link, router } from '@inertiajs/react';
import {
    Banknote,
    Bike,
    CheckCircle2,
    Clock3,
    Coffee,
    ListRestart,
    LogOut,
    MapPin,
    Minus,
    Pause,
    Plus,
    Printer,
    ReceiptText,
    RotateCcw,
    Search,
    ShieldCheck,
    SlidersHorizontal,
    Split,
    StickyNote,
    Tag,
    UserRound,
    Utensils,
    Wallet,
    X,
} from 'lucide-react';
import OwnerModal from '@/Components/Owner/OwnerModal';

const amountInput = (minor) => {
    const absolute = Math.abs(minor);
    const whole = Math.trunc(absolute / 100);
    const cents = absolute % 100;
    return (minor < 0 ? '-' : '') + (cents === 0 ? String(whole) : whole + '.' + String(cents).padStart(2, '0'));
};

const formatPosAmount = (minor) => new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    minimumFractionDigits: minor % 100 === 0 ? 0 : 2,
    maximumFractionDigits: 2,
}).format(amountInput(minor));

const cashMinorUnits = (value) => {
    if (!/^(?:0|[1-9][0-9]{0,9})(?:[.][0-9]{1,2})?$/.test(value)) return null;

    const [whole, cents = ''] = value.split('.');
    return Number(whole) * 100 + Number(cents.padEnd(2, '0'));
};

const initialsFor = (name = '') =>
    name
        .split(' ')
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join('')
        .toUpperCase();

const badgeTones = {
    amber: 'bg-[#FFF0DA] text-[#8D5A00]',
    brown: 'bg-[#FFE7D7] text-[#8D4B00]',
    green: 'bg-[#D6FBEB] text-[#0D7A5F]',
    rose: 'bg-[#FDE8EC] text-[#B4234A]',
    stone: 'bg-[#F2F1F5] text-[#55515E]',
};

const orderTypes = [
    { id: 'dine-in', label: 'Makan di tempat', note: 'Di gerai', icon: Utensils },
    { id: 'take-away', label: 'Bawa pulang', note: 'Take away', icon: Wallet },
    { id: 'delivery', label: 'Diantar', note: 'Pengiriman', icon: Bike },
];

const paymentLabel = { cash: 'Tunai', qris: 'QRIS', card: 'Kartu' };
const paymentStatusLabel = { paid: 'Lunas', pending: 'Menunggu', failed: 'Gagal', refunded: 'Dikembalikan', cancelled: 'Dibatalkan' };

async function posRequest(name, { params, data, signal } = {}) {
    const csrfCookie = document.cookie.split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
    const response = await fetch(route(name, params, false), {
        method: data ? 'POST' : 'GET',
        cache: 'no-store',
        signal: signal ?? AbortSignal.timeout(15000),
        headers: {
            Accept: 'application/json',
            ...(data && { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(csrfCookie ?? '') }),
        },
        ...(data && { body: JSON.stringify(data) }),
    });
    const result = await response.json();

    if (!response.ok) {
        const error = new Error(result.errors ? Object.values(result.errors).flat()[0] : result.message);
        error.status = response.status;
        error.errors = result.errors;
        throw error;
    }

    return result;
}

function readCheckoutReference(key) {
    if (!key) return null;
    try {
        const value = JSON.parse(window.sessionStorage.getItem(key));
        return typeof value?.reference === 'string' ? value : null;
    } catch {
        return null;
    }
}

const controlClass = 'min-h-11 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-4 py-2.5 text-sm font-semibold text-[var(--cf-text-primary)] transition hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:cursor-not-allowed disabled:opacity-50';
const actionClass = 'inline-flex min-h-11 items-center justify-center rounded-xl bg-[var(--cf-brand-secondary)] px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-[var(--cf-brand-secondary-hover)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:cursor-not-allowed disabled:opacity-50';

function PosPageControls({ page, loading, onPage }) {
    if (!page || page.last_page <= 1) return null;
    return (
        <nav aria-label="Halaman hasil" className="flex items-center justify-between gap-3 px-5 py-3 text-sm">
            <button type="button" className={controlClass} disabled={loading || page.current_page <= 1} onClick={() => onPage(page.current_page - 1)}>Sebelumnya</button>
            <span>{page.current_page} / {page.last_page}</span>
            <button type="button" className={controlClass} disabled={loading || page.current_page >= page.last_page} onClick={() => onPage(page.current_page + 1)}>Berikutnya</button>
        </nav>
    );
}

function ReceiptDocument({ receipt }) {
    return (
        <div className="mx-auto max-w-75 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] p-4 font-mono text-xs leading-5 text-[var(--cf-text-primary)] shadow-sm">
            <div className="text-center">
                <p className="text-base font-bold tracking-[0.08em]">{receipt.store.name.toUpperCase()}</p>
                <p>{receipt.store.branch}</p>
                <p>{receipt.orderId} · {receipt.table}</p>
                <p>{receipt.paidAt} · {receipt.cashier.name ?? 'Kasir tidak tersedia'}</p>
            </div>
            <div className="my-3 border-t border-dashed border-[#D8D4DE]" />
            {receipt.items.map((item, index) => (
                <div key={item.id + ':' + index} className="flex justify-between gap-3">
                    <span>{item.quantity}× {item.name}</span>
                    <span>{formatPosAmount(item.lineTotalMinor)}</span>
                </div>
            ))}
            <div className="my-3 border-t border-dashed border-[#D8D4DE]" />
            <div className="flex justify-between"><span>Subtotal</span><span>{formatPosAmount(receipt.totals.subtotalMinor)}</span></div>
            {receipt.totals.discountMinor > 0 && <div className="flex justify-between"><span>Diskon</span><span>{formatPosAmount(receipt.totals.discountMinor)}</span></div>}
            <div className="flex justify-between"><span>Pajak</span><span>{formatPosAmount(receipt.totals.taxMinor)}</span></div>
            <div className="mt-2 flex justify-between text-sm font-bold">
                <span>TOTAL</span><span>{formatPosAmount(receipt.totals.totalMinor)}</span>
            </div>
            {receipt.cashReceivedMinor !== null && <>
                <div className="flex justify-between"><span>Uang diterima</span><span>{formatPosAmount(receipt.cashReceivedMinor)}</span></div>
                <div className="flex justify-between"><span>Kembalian</span><span>{formatPosAmount(receipt.cashChangeMinor)}</span></div>
            </>}
            <p className="mt-1 text-xs font-semibold text-[#0D7A5F]">{paymentLabel[receipt.paymentMethod] ?? receipt.paymentMethod} · {paymentStatusLabel[receipt.paymentStatus]}</p>
        </div>
    );
}

export default function PosTerminal({ store, cashier, preview = false, checkoutRecoveryScope, posData = {} }) {
    const {
        canCheckout = false,
        checkoutTaxBasisPoints = null,
        canPrintReceipt = false,
        initialPosCart = [],
        posCategories: rawPosCategories = [],
        posProducts = [],
        posTables: rawPosTables = [],
        paymentMethods: rawPaymentMethods = [],
    } = posData;
    const supportsCash = Array.isArray(rawPaymentMethods)
        && rawPaymentMethods.some((method) => (typeof method === 'string' ? method : method.id) === 'cash');
    const paymentMethods = supportsCash
        ? [{ id: 'cash', label: paymentLabel.cash, icon: Banknote }]
        : [];
    const posCategories = Array.isArray(rawPosCategories)
        ? rawPosCategories
        : Object.entries(rawPosCategories ?? {}).map(([id, label]) => ({
              id,
              label,
          }));
    const categoryLabels = useMemo(
        () => new Map(posCategories.map((item) => [String(item.id), item.label])),
        [posCategories],
    );
    const posTables = rawPosTables.map((item) => ({
        id: String(item.id),
        label: 'Meja #' + item.table_number + (item.zone_name ? ' (' + item.zone_name + ')' : ''),
    }));

    const activeStore = store;
    const activeCashier = cashier;
    const hasTenantContext =
        typeof activeStore?.code === 'string' &&
        activeStore.code.trim() !== '' &&
        typeof activeCashier?.name === 'string' &&
        activeCashier.name.trim() !== '';

    const [cart, setCart] = useState(initialPosCart);
    const [heldOrders, setHeldOrders] = useState(null);
    const [heldOrderId, setHeldOrderId] = useState(null);
    const [history, setHistory] = useState(null);
    const [filters, setFilters] = useState({ date: '', method: '', status: '' });
    const [shift, setShift] = useState(null);
    const [lastClosedShift, setLastClosedShift] = useState(null);
    const [shiftLoading, setShiftLoading] = useState(canCheckout);
    const [cashCount, setCashCount] = useState('');
    const [operation, setOperation] = useState({ name: '', error: '' });
    const operationInFlight = useRef(false);
    const recoveryKey = checkoutRecoveryScope ? 'cafefinder.pos.checkout.' + checkoutRecoveryScope : null;
    const [pending, setPending] = useState(() => readCheckoutReference(recoveryKey));
    const [recoveryMessage, setRecoveryMessage] = useState('');
    const [recovering, setRecovering] = useState(false);
    const recoveryInFlight = useRef(false);
    const [orderType, setOrderType] = useState('dine-in');
    const [table, setTable] = useState('');
    const customer = 'Walk-in';
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('all');
    const [sortOrder, setSortOrder] = useState('default');
    const [onlyBestSeller, setOnlyBestSeller] = useState(false);
    const [showFilters, setShowFilters] = useState(false);
    const [orderNote, setOrderNote] = useState('');
    const [noteDraft, setNoteDraft] = useState('');
    const [cashPaid, setCashPaid] = useState('');
    const [splitCount, setSplitCount] = useState(2);
    const [lastReceipt, setLastReceipt] = useState(null);
    const [checkoutProcessing, setCheckoutProcessing] = useState(false);
    const [checkoutError, setCheckoutError] = useState('');
    const checkoutAttempt = useRef(null);
    const checkoutInFlight = useRef(false);
    const [toast, setToast] = useState(null);
    const [now, setNow] = useState(new Date());
    const cartRemoveButtons = useRef(new Map());
    const [modals, setModals] = useState({
        promo: false,
        note: false,
        split: false,
        held: false,
        history: false,
        checkout: false,
        receipt: false,
        close: false,
    });
    const searchInput = useRef(null);
    const toastTimer = useRef(null);

    useEffect(() => {
        const clock = window.setInterval(() => setNow(new Date()), 30000);

        return () => window.clearInterval(clock);
    }, []);

    useEffect(
        () => () => {
            if (toastTimer.current) {
                window.clearTimeout(toastTimer.current);
            }
        },
        [],
    );

    const anyModalOpen = Object.values(modals).some(Boolean);

    useEffect(() => {
        const onShortcut = (event) => {
            if (anyModalOpen) {
                return;
            }

            if (event.key === 'F1') {
                event.preventDefault();
                searchInput.current?.focus();
            }

            if (event.key === 'F4') {
                event.preventDefault();
                holdOrder();
            }

            if (event.key === 'F10') {
                event.preventDefault();
                openCheckout();
            }
        };

        window.addEventListener('keydown', onShortcut);

        return () => window.removeEventListener('keydown', onShortcut);
    });

    const notify = (message) => {
        setToast(message);

        if (toastTimer.current) {
            window.clearTimeout(toastTimer.current);
        }

        toastTimer.current = window.setTimeout(() => setToast(null), 3200);
    };

    const setModal = (name, open) =>
        setModals((current) => ({ ...current, [name]: open }));

    const filteredProducts = useMemo(() => {
        const normalized = query.trim().toLowerCase();

        return posProducts
            .filter((product) => {
                if (category !== 'all' && product.category !== category) {
                    return false;
                }

                if (onlyBestSeller && product.badge !== 'Best Seller') {
                    return false;
                }

                return (
                    !normalized ||
                    [product.name, product.description, product.badge]
                        .join(' ')
                        .toLowerCase()
                        .includes(normalized)
                );
            })
            .sort((first, second) => {
                if (sortOrder === 'price-low') return first.priceMinor - second.priceMinor;
                if (sortOrder === 'price-high') return second.priceMinor - first.priceMinor;
                if (sortOrder === 'name') return first.name.localeCompare(second.name);
                return 0;
            });
    }, [category, onlyBestSeller, query, sortOrder]);

    const totals = useMemo(() => {
        const subtotal = cart.reduce(
            (sum, item) => sum + item.unitPriceMinor * item.quantity,
            0,
        );
        const itemCount = cart.reduce((sum, item) => sum + item.quantity, 0);
        const tax = Number(
            (BigInt(subtotal) * BigInt(checkoutTaxBasisPoints ?? 0) + 5000n) / 10000n,
        );

        return { subtotal, itemCount, tax, total: subtotal + tax };
    }, [cart, checkoutTaxBasisPoints]);

    const cashPaidMinor = cashMinorUnits(cashPaid);
    const cashChange = Math.max(0, (cashPaidMinor ?? 0) - totals.total);
    const cashSuggestions = useMemo(
        () =>
            [...new Set([totals.total, Math.ceil(totals.total / 5000000) * 5000000, 15000000, 20000000])]
                .filter((value) => value >= totals.total && value <= 999999999999)
                .sort((first, second) => first - second)
                .slice(0, 3),
        [totals.total],
    );

    const addProduct = (product) => {
        if (heldOrderId || checkoutAttempt.current || operationInFlight.current) return;
        setCart((current) => {
            const existing = current.find((item) => item.id === product.id);

            if (existing) {
                return current.map((item) =>
                    item.id === product.id
                        ? { ...item, quantity: item.quantity + 1 }
                        : item,
                );
            }

            return [
                ...current,
                {
                    id: product.id,
                    name: product.name,
                    options: 'Default',
                    unitPriceMinor: product.priceMinor,
                    quantity: 1,
                },
            ];
        });
    };

    const changeQuantity = (id, delta) => {
        if (heldOrderId || checkoutAttempt.current || operationInFlight.current) return;
        setCart((current) =>
            current.map((item) =>
                item.id === id
                    ? { ...item, quantity: Math.max(1, item.quantity + delta) }
                    : item,
            ),
        );
    };

    const removeLine = (id) => {
        if (heldOrderId || checkoutAttempt.current || operationInFlight.current) return;
        const removedIndex = cart.findIndex((item) => item.id === id);
        const nextFocusId = cart[removedIndex + 1]?.id ?? cart[removedIndex - 1]?.id;
        setCart((current) => current.filter((item) => item.id !== id));
        requestAnimationFrame(() => {
            const nextRemoveButton = cartRemoveButtons.current.get(nextFocusId);
            (nextRemoveButton ?? searchInput.current)?.focus();
        });
    };

    const resetOrder = () => {
        if (pending || operationInFlight.current) return;
        setCart([]);
        setHeldOrderId(null);
        setOrderNote('');
        setCashPaid('');
        notify('Pesanan baru dimulai.');
    };

    const orderDetails = () => ({
        order_type: orderType,
        table_id: orderType === 'dine-in' && table !== '' ? Number(table) : null,
        note: orderNote || null,
        items: cart.map((item) => ({ menu_item_id: item.id, quantity: item.quantity })),
    });

    const runOperation = async (name, work) => {
        if (operationInFlight.current) return;
        operationInFlight.current = true;
        setOperation({ name, error: '' });
        try {
            await work();
            setOperation({ name: '', error: '' });
        } catch (error) {
            setOperation({
                name: '',
                error: error.status >= 400 && error.status < 500 && error.message
                    ? error.message : 'Operasi belum terkonfirmasi. Periksa koneksi dan coba lagi.',
            });
        } finally {
            operationInFlight.current = false;
        }
    };

    const loadHeld = (page = 1) => runOperation('held', async () => {
        setHeldOrders(await posRequest('pos.held.index', { params: { page } }));
    });

    const holdOrder = () => {
        if (!canCheckout || heldOrderId || pending || !cart.length) return;

        runOperation('hold', async () => {
            const order = await posRequest('pos.held.store', { data: orderDetails() });
            setCart([]);
            setOrderNote('');
            setCashPaid('');
            setHeldOrders(null);
            notify(`Pesanan ${order.orderCode} ditahan.`);
        });
    };

    const applyHeld = (held) => {
        const catalog = new Map(posProducts.map((item) => [item.id, item]));
        setCart(held.items.map((item) => ({
            ...item, options: 'Default', unitPriceMinor: catalog.get(item.id)?.priceMinor ?? item.unitPriceMinor,
        })));
        setHeldOrderId(held.id);
        setOrderType(held.orderType);
        setTable(held.tableId === null ? '' : String(held.tableId));
        setOrderNote(held.note ?? '');
        setCashPaid('');
    };

    const restoreHeld = (id) => {
        if ((pending && pending.heldOrderId !== id) || (cart.length && heldOrderId !== id)) {
            notify('Selesaikan pesanan di keranjang terlebih dahulu.');
            return;
        }

        runOperation('restore', async () => {
            const held = await posRequest('pos.held.show', { params: { order: id } });
            applyHeld(held);
            setModal('held', false);
            notify(`Pesanan ${held.orderCode} dipulihkan.`);
        });
    };

    const loadHistory = (page = 1, currentFilters = filters) => runOperation('history', async () => {
        const params = { page, ...Object.fromEntries(Object.entries(currentFilters).filter(([, value]) => value)) };
        setHistory({ ...await posRequest('pos.transactions', { params }), filters: currentFilters });
    });

    const showReceipt = (order) => runOperation('receipt', async () => {
        const result = await posRequest('pos.receipt', { params: { order } });
        setLastReceipt(result.receipt);
        setModal('history', false);
        setModal('receipt', true);
    });

    const loadShift = async () => {
        if (!canCheckout) return;
        setShiftLoading(true);
        try {
            const result = await posRequest('pos.shift.show');
            setShift(result.shift);
            setLastClosedShift(result.lastClosed);
        } catch {
            setShift(null);
            notify('Status shift belum dapat dimuat. Buka Ringkasan Shift untuk mencoba lagi.');
        } finally {
            setShiftLoading(false);
        }
    };

    const showShift = () => {
        setCashCount('');
        setOperation({ name: '', error: '' });
        setModal('close', true);
        void loadShift();
    };

    const submitShift = (event) => {
        event.preventDefault();
        if (shiftLoading || (shift && pending) || checkoutInFlight.current || cashMinorUnits(cashCount) === null) return;

        runOperation('shift', async () => {
            if (shift?.status === 'open') {
                const result = await posRequest('pos.shift.close', {
                    params: { shift: shift.id }, data: { counted_cash: cashCount },
                });
                setLastClosedShift(result.shift);
                setShift(null);
                notify('Shift ditutup. Aplikasi tetap masuk.');
            } else {
                const result = await posRequest('pos.shift.open', { data: { opening_float: cashCount } });
                setShift(result.shift);
                notify('Shift dibuka.');
            }
            setCashCount('');
        });
    };

    const persistPending = (record) => {
        window.sessionStorage.setItem(recoveryKey, JSON.stringify(record));
        setPending(record);
    };

    const forgetPending = () => {
        try {
            window.sessionStorage.removeItem(recoveryKey);
        } catch {
            // Leaving a confirmed reference in storage only makes its receipt recoverable again.
        }
        checkoutAttempt.current = null;
        setPending(null);
        setRecoveryMessage('');
    };

    const acceptReceipt = (receipt) => {
        if (!receipt?.orderId || receipt.paymentStatus !== 'paid') {
            throw new Error('Struk pembayaran belum terkonfirmasi.');
        }

        forgetPending();
        setLastReceipt(receipt);
        setCart([]);
        setHeldOrderId(null);
        setHeldOrders(null);
        setCashPaid('');
        setOrderNote('');
        setModal('checkout', false);
        setModal('receipt', true);
        notify('Pembayaran tunai ' + formatPosAmount(receipt.totals.totalMinor) + ' tercatat.');
    };

    const recoverCheckout = async (record) => {
        if (!record || recoveryInFlight.current || checkoutInFlight.current) return;
        recoveryInFlight.current = true;
        setRecovering(true);
        try {
            const { receipt, heldUnavailable } = await posRequest('pos.checkout.recover', {
                params: { reference: record.reference, ...(record.heldOrderId && { held_order_id: record.heldOrderId }) },
            });
            if (receipt) {
                acceptReceipt(receipt);
                return;
            }

            if (heldUnavailable) {
                forgetPending();
                setCart([]);
                setHeldOrderId(null);
                setOrderNote('');
                setCashPaid('');
                setHeldOrders(null);
                setModal('checkout', false);
                notify('Pesanan tertahan sudah tidak tersedia. Periksa Histori Transaksi untuk mengetahui pembayarannya.');
                return;
            }

            setRecoveryMessage('Belum ada pembayaran tercatat untuk referensi ini. Untuk mencoba lagi, gunakan keranjang dan nominal yang sama.');
            if (record.heldOrderId && !checkoutAttempt.current) {
                try {
                    applyHeld(await posRequest('pos.held.show', { params: { order: record.heldOrderId } }));
                } catch (error) {
                    if (error.status === 404) {
                        setRecoveryMessage('Pesanan tertahan tidak tersedia. Periksa histori dan pilih pesanan berikutnya setelah status pembayaran dipastikan.');
                    }
                }
            }
        } catch {
            setRecoveryMessage('Status pembayaran belum dapat diperiksa. Coba lagi sebelum menerima pembayaran ulang.');
        } finally {
            recoveryInFlight.current = false;
            setRecovering(false);
        }
    };

    useEffect(() => {
        if (!canCheckout) return;
        void loadShift();
        void recoverCheckout(pending);
    }, [recoveryKey, canCheckout]);

    const openCheckout = () => {
        if (checkoutInFlight.current || recoveryInFlight.current || operationInFlight.current
            || !cart.length || !canCheckout || !supportsCash || checkoutTaxBasisPoints === null) return;

        if (checkoutAttempt.current) {
            setModal('checkout', true);
            return;
        }

        if (shift?.status !== 'open') {
            showShift();
            return;
        }

        if (cashPaidMinor === null || cashPaidMinor < totals.total) {
            notify('Periksa jumlah uang tunai yang diterima.');
            return;
        }

        setCheckoutError('');
        setModal('checkout', true);
    };

    const confirmCheckout = async () => {
        if (checkoutInFlight.current || recoveryInFlight.current) return;

        checkoutInFlight.current = true;
        setCheckoutProcessing(true);
        setCheckoutError('');
        const previous = pending !== null;

        try {
            if (!checkoutAttempt.current) {
                if (!recoveryKey || shift?.status !== 'open') {
                    throw new Error('Shift aktif dan penyimpanan pemulihan diperlukan.');
                }
                const record = pending ?? { reference: globalThis.crypto.randomUUID(), heldOrderId };
                persistPending(record);
                checkoutAttempt.current = {
                    ...orderDetails(),
                    idempotency_key: record.reference,
                    held_order_id: record.heldOrderId,
                    pos_session_id: shift.id,
                    payment_method: 'cash',
                    cash_confirmed: true,
                    cash_received: cashPaid,
                    expected_total_minor: totals.total,
                };
            }

            const result = await posRequest('pos.checkout', { data: checkoutAttempt.current });
            acceptReceipt(result.receipt);
        } catch (error) {
            if (!checkoutAttempt.current) {
                setCheckoutError('Checkout membutuhkan HTTPS dan penyimpanan tab yang dapat diakses.');
                return;
            }

            if (!previous && [401, 403, 404, 419, 422].includes(error.status)) {
                forgetPending();
            } else if (previous && error.status === 422) {
                checkoutAttempt.current = null;
            }

            setCheckoutError(error.status >= 400 && error.status < 500 && error.message
                ? error.message : 'Status transaksi belum diketahui. Coba lagi dengan referensi yang sama.');

            if (error.errors?.expected_total_minor || error.errors?.items) {
                router.reload({
                    only: ['posData'],
                    onSuccess: (page) => {
                        const prices = new Map(page.props.posData.posProducts.map((item) => [item.id, item.priceMinor]));
                        setCart((current) => current.map((item) => ({
                            ...item, unitPriceMinor: prices.get(item.id) ?? item.unitPriceMinor,
                        })));
                    },
                });
            } else if (error.status === 422 && !error.errors) {
                void loadShift();
            }
        } finally {
            checkoutInFlight.current = false;
            setCheckoutProcessing(false);
        }
    };

    const closeCashier = () => {
        if (preview) {
            router.visit('/dashboard/owner?view=cashierStaff');
            return;
        }

        router.post(route('logout'));
    };

    const cartLocked = Boolean(heldOrderId || checkoutAttempt.current || operation.name === 'hold');
    const confirmedTotal = checkoutAttempt.current?.expected_total_minor ?? totals.total;
    const confirmedCash = cashMinorUnits(checkoutAttempt.current?.cash_received ?? cashPaid) ?? 0;

    const formattedTime = now.toLocaleTimeString('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
    });

    if (!hasTenantContext) {
        return (
            <div className="min-h-screen bg-[var(--cf-background)] text-[var(--cf-text-primary)] antialiased">
                <Head title="POS tidak tersedia" />
                <main className="mx-auto flex min-h-screen max-w-xl flex-col justify-center gap-4 px-4 py-10">
                    <h1 className="text-xl font-bold tracking-[-0.03em]">
                        Terminal POS belum tersedia
                    </h1>
                    <p className="text-sm leading-6 text-[var(--cf-text-secondary)]">
                        Akun ini belum terhubung ke gerai yang valid. Hubungi
                        pemilik gerai atau administrator.
                    </p>
                    <Link
                        href="/"
                        className="w-fit rounded-lg bg-[#56311F] px-4 py-2.5 text-sm font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#56311F]"
                    >
                        Kembali ke CafeFinder
                    </Link>
                </main>
            </div>
        );
    }

    return (
        <div
            className="min-h-screen bg-[var(--cf-background)] text-[var(--cf-text-primary)] antialiased"
            style={{
                fontFamily:
                    "'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif",
            }}
        >
            <Head title="Terminal Kasir POS" />

            <header className="border-b border-[var(--cf-border)] bg-[var(--cf-surface)]">
                <div className="flex w-full flex-wrap items-center gap-x-4 gap-y-3 px-3 py-3 sm:px-4 lg:px-6">
                    <Link href="/" className="flex shrink-0 items-center gap-2">
                        <img src="/img/logo/logoamber.svg" alt="" className="h-8 w-8" />
                        <span className="text-[18px] font-bold tracking-[-0.035em] text-[#56311F]">
                            CafeFinder
                        </span>
                        <span className="rounded-md bg-[var(--cf-surface-muted)] px-2 py-1 text-[10px] font-semibold text-[var(--cf-text-secondary)]">
                            POS v3.4
                        </span>
                    </Link>

                    <div className="hidden h-8 w-px bg-[#ECECF3] sm:block" />

                    <div className="min-w-0">
                        <p className="text-sm font-semibold text-[var(--cf-text-primary)]">
                            {activeStore.name} · {activeStore.branch}
                        </p>
                        <p role="status" aria-live="polite" className="mt-0.5 flex items-center gap-2 text-xs text-[var(--cf-text-secondary)]">
                            <span className={`h-2 w-2 rounded-full ${shiftLoading ? 'bg-[#B45309]' : shift ? 'bg-[#15803D]' : 'bg-[#78716C]'}`} />
                            {shiftLoading ? 'Memeriksa shift' : shift ? 'Shift aktif' : preview ? 'Pratinjau' : 'Shift belum dibuka'}
                            <span className="text-[#D8D4DE]">•</span>
                            <Clock3 aria-hidden="true" className="h-3 w-3" />
                            {formattedTime} WIB
                        </p>
                    </div>

                    <div className="ml-auto flex items-center gap-2">
                        <span className="hidden text-right sm:block">
                            <span className="block text-sm font-semibold text-[var(--cf-text-primary)]">
                                {activeCashier.name}
                            </span>
                            <span className="block text-xs text-[var(--cf-text-secondary)]">
                                {preview
                                    ? 'Owner Preview'
                                    : `${activeCashier.staff_code ?? 'Kasir'}${activeCashier.shift ? ' · ' + activeCashier.shift : ''}`}
                            </span>
                        </span>
                        <span aria-hidden="true" className="inline-flex h-10 w-10 items-center justify-center rounded-full bg-[#FFF0DA] text-sm font-bold text-[#8D4B00]">
                            {initialsFor(activeCashier.name)}
                        </span>
                    </div>

                    <div className="flex w-full items-center gap-1.5 overflow-x-auto pt-1 sm:w-auto sm:pt-0">
                        {orderTypes.map((type) => {
                            const Icon = type.icon;
                            const isActive = orderType === type.id;

                            return (
                                <button
                                    key={type.id}
                                    type="button"
                                    aria-pressed={isActive}
                                    disabled={cartLocked}
                                    onClick={() => {
                                        setOrderType(type.id);
                                        if (type.id === 'take-away') {
                                            setTable('Take Away Counter');
                                        }
                                        if (type.id === 'delivery') {
                                            setTable('Delivery');
                                        }
                                    }}
                                    className={`inline-flex min-h-11 shrink-0 items-center gap-2 rounded-xl border px-3 py-2 text-left text-sm transition focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] ${
                                        isActive
                                            ? 'border-[#B97A45] bg-[#FFF8F0] text-[#6F3A0E]'
                                            : 'border-[var(--cf-border)] bg-[var(--cf-surface)] text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)]'
                                    }`}
                                >
                                    <Icon aria-hidden="true" className="h-3.5 w-3.5" />
                                    <span>
                                        <span className="block text-sm font-semibold">
                                            {type.label}
                                        </span>
                                        <span className="block text-xs text-[var(--cf-text-secondary)]">
                                            {type.note}
                                        </span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>

                    <div className="flex w-full max-w-full items-center gap-2 overflow-x-auto pb-1 lg:w-auto">
                        <button
                            type="button"
                            onClick={() => notify('Laci kas fisik dikelola di perangkat gerai.')}
                            className="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm font-semibold text-[var(--cf-text-secondary)] transition hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                        >
                            <Wallet aria-hidden="true" className="h-3.5 w-3.5" />
                            Info laci kas
                        </button>
                        <button
                            type="button"
                            onClick={holdOrder}
                            disabled={!canCheckout || cartLocked || Boolean(pending) || !cart.length}
                            className="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm font-semibold text-[var(--cf-text-secondary)] transition hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                        >
                            <Pause aria-hidden="true" className="h-3.5 w-3.5" />
                            Tahan
                        </button>
                        <button
                            type="button"
                            disabled={!canCheckout}
                            onClick={() => { setModal('held', true); void loadHeld(); }}
                            className="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm font-semibold text-[var(--cf-text-secondary)] transition hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                        >
                            <ListRestart aria-hidden="true" className="h-3.5 w-3.5" />
                            Pesanan Tertahan
                            {heldOrders?.total > 0 && (
                                <span className="inline-flex h-6 min-w-6 items-center justify-center rounded-full bg-[#FFE7D7] px-1.5 text-xs font-bold text-[#8D4B00]">
                                    {heldOrders.total}
                                </span>
                            )}
                        </button>
                        {canCheckout && (
                            <button type="button" onClick={() => { setModal('history', true); void loadHistory(); }}
                                className="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm font-semibold text-[var(--cf-text-secondary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]">
                                <ReceiptText aria-hidden="true" className="h-3.5 w-3.5" />
                                Histori Transaksi
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={showShift}
                            className="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-xl border border-[#F4D6D2] bg-[#FFF4F2] px-3 text-sm font-semibold text-[#B42318] transition hover:bg-[#FFE9E5] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                        >
                            <LogOut aria-hidden="true" className="h-3.5 w-3.5" />
                            {canCheckout ? 'Shift POS' : 'Keluar'}
                        </button>
                    </div>
                </div>

                {pending && canCheckout && (
                    <div className="flex flex-wrap items-center gap-2 border-t border-[#F0EFF4] bg-[#FFF8F0] px-4 py-2 text-[10px] text-[#6F3A0E]">
                        <p role="status">{recoveryMessage || 'Ada checkout yang statusnya perlu diperiksa.'}</p>
                        <button type="button" disabled={recovering || checkoutProcessing} onClick={() => recoverCheckout(pending)}
                            className="font-semibold underline disabled:opacity-50">
                            {recovering ? 'Memeriksa…' : 'Periksa pembayaran'}
                        </button>
                        {checkoutAttempt.current && <button type="button" onClick={openCheckout} className="font-semibold underline">Lanjutkan checkout</button>}
                    </div>
                )}
                {operation.error && !anyModalOpen && <p role="alert" className="px-4 py-2 text-[10px] text-[#B42318]">{operation.error}</p>}
                {preview && (
                    <div className="border-t border-[#F0EFF4] bg-[#FFF8F0] px-3 py-2 sm:px-4 lg:px-6">
                        <div className="flex w-full flex-wrap items-center justify-between gap-2 text-[9.5px]">
                            <span className="inline-flex items-center gap-1.5 text-[#6F543F]">
                                <ShieldCheck
                                    aria-hidden="true"
                                    className="h-3.5 w-3.5 text-[#B67932]"
                                />
                                Mode pratinjau Owner — transaksi ini tidak masuk ke
                                laporan shift kasir.
                            </span>
                            <Link
                                href="/dashboard/owner?view=cashierStaff"
                                className="font-semibold text-[#8D4B00] hover:text-[#603200]"
                            >
                                Kembali ke Kelola Staf Kasir
                            </Link>
                        </div>
                    </div>
                )}
            </header>

            <main className="flex w-full flex-col gap-3 px-3 py-3 sm:px-4 lg:px-6 xl:flex-row xl:items-start">
                <section className="min-w-0 flex-1">
                    <div className="rounded-2xl border border-[var(--cf-border)] bg-[var(--cf-surface)] p-4 shadow-sm">
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="relative min-w-55 flex-1">
                                <Search
                                    aria-hidden="true"
                                    className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[#8B8694]"
                                />
                                <input
                                    ref={searchInput}
                                    value={query}
                                    onChange={(event) => setQuery(event.target.value)}
                                    placeholder="Cari nama menu..."
                                    aria-label="Cari menu"
                                    className="h-11 w-full rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface-muted)] pl-10 pr-12 text-sm text-[var(--cf-text-primary)] placeholder:text-[var(--cf-text-secondary)] focus:border-[var(--cf-focus-ring)] focus:bg-[var(--cf-surface)] focus:outline-none focus:ring-2 focus:ring-[var(--cf-focus-ring)]/20"
                                />
                                <span className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 rounded bg-[#F1F1F6] px-1.5 py-0.5 text-[8px] font-medium text-[#6F6A78]">
                                    F1
                                </span>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShowFilters((current) => !current)}
                                aria-expanded={showFilters}
                                className="inline-flex h-11 items-center gap-2 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-4 text-sm font-semibold text-[var(--cf-text-secondary)] transition hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                            >
                                <SlidersHorizontal aria-hidden="true" className="h-3.5 w-3.5" />
                                Filter
                            </button>
                        </div>

                        {showFilters && (
                            <div className="mt-2 flex flex-wrap items-center gap-2 rounded-xl bg-[#F8F9FE] px-3 py-2.5 text-[9px] text-[#55515E]">
                                <label className="flex items-center gap-1.5">
                                    Urutkan:
                                    <select
                                        value={sortOrder}
                                        onChange={(event) => setSortOrder(event.target.value)}
                                        className="min-h-11 rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                                    >
                                        <option value="default">Default</option>
                                        <option value="name">Nama A-Z</option>
                                        <option value="price-low">Harga terendah</option>
                                        <option value="price-high">Harga tertinggi</option>
                                    </select>
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input
                                        type="checkbox"
                                        checked={onlyBestSeller}
                                        onChange={(event) => setOnlyBestSeller(event.target.checked)}
                                        className="h-5 w-5 rounded border-[#CFCBD6] text-[#8D4B00] focus:ring-2 focus:ring-[var(--cf-focus-ring)]"
                                    />
                                    Hanya Rekomendasi Barista
                                </label>
                            </div>
                        )}

                        <div className="mt-2.5 flex gap-1.5 overflow-x-auto pb-0.5">
                            {posCategories.map((item) => (
                                <button
                                    key={item.id}
                                    type="button"
                                    aria-pressed={category === item.id}
                                    onClick={() => setCategory(item.id)}
                                    className={`min-h-11 shrink-0 rounded-xl px-4 py-2 text-sm font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] ${
                                        category === item.id
                                            ? 'bg-[#231F2B] text-white'
                                            : 'bg-[var(--cf-surface-muted)] text-[var(--cf-text-secondary)] hover:bg-[var(--cf-border)]'
                                    }`}
                                >
                                    {item.label}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="mt-3 grid grid-cols-2 gap-3 md:grid-cols-3">
                        {filteredProducts.map((product) => (
                            <article
                                key={product.id}
                                className="group overflow-hidden rounded-2xl border border-[var(--cf-border)] bg-[var(--cf-surface)] shadow-sm transition hover:border-[#DCD5CB] hover:shadow-md"
                            >
                                <div className="relative aspect-4/3 overflow-hidden bg-[var(--cf-surface-muted)]">
                                    {product.image ? (
                                        <>
                                            <img
                                                src={product.image}
                                                srcSet={product.imageSrcSet || undefined}
                                                sizes="(max-width: 767px) 45vw, 30vw"
                                                width={product.imageWidth ?? undefined}
                                                height={product.imageHeight ?? undefined}
                                                alt=""
                                                onError={(event) => {
                                                    event.currentTarget.removeAttribute('srcset');
                                                    event.currentTarget.hidden = true;
                                                    event.currentTarget.nextElementSibling?.removeAttribute('hidden');
                                                }}
                                            className="h-full w-full object-cover transition duration-300 motion-reduce:transition-none group-hover:scale-[1.03] motion-reduce:group-hover:scale-100"
                                            />
                                            <div hidden className="absolute inset-0 flex flex-col items-center justify-center gap-2 text-sm text-[var(--cf-text-secondary)]">
                                                <Coffee aria-hidden="true" className="h-7 w-7" />
                                                Foto tidak tersedia
                                            </div>
                                        </>
                                    ) : (
                                        <div className="absolute inset-0 flex flex-col items-center justify-center gap-2 text-sm text-[var(--cf-text-secondary)]">
                                            <Coffee aria-hidden="true" className="h-7 w-7" />
                                            Foto tidak tersedia
                                        </div>
                                    )}
                                    {product.badge && (
                                        <span
                                            className={`absolute left-2 top-2 rounded-md px-2 py-1 text-xs font-semibold ${badgeTones[product.badgeTone] ?? badgeTones.amber}`}
                                        >
                                            {product.badge === 'Best Seller' ? 'Rekomendasi Barista' : product.badge}
                                        </span>
                                    )}
                                    {product.stock && (
                                        <span className="absolute bottom-2 left-2 rounded-md bg-[#231F2B]/80 px-1.5 py-1 text-[7.5px] font-medium text-white backdrop-blur">
                                            {product.stock}
                                        </span>
                                    )}
                                </div>
                                <div className="p-3">
                                    <h3 className="line-clamp-2 min-h-10 text-sm font-semibold leading-5 text-[var(--cf-text-primary)]">
                                        {product.name}
                                    </h3>
                                    <p className="mt-1 line-clamp-2 min-h-10 text-xs leading-5 text-[var(--cf-text-secondary)]">
                                        {categoryLabels.get(String(product.category)) ?? 'Menu'}
                                    </p>
                                    <div className="mt-2 flex items-center justify-between gap-2">
                                        <span className="text-sm font-bold text-[#6F3A0E]">
                                            {formatPosAmount(product.priceMinor)}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => addProduct(product)}
                                            disabled={cartLocked}
                                            aria-label={`Tambah ${product.name}`}
                                            className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] text-[#8D4B00] transition hover:border-[#B97A45] hover:bg-[#FFF8F0] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:cursor-not-allowed disabled:opacity-50"
                                        >
                                            <Plus aria-hidden="true" className="h-3.5 w-3.5" />
                                        </button>
                                    </div>
                                </div>
                            </article>
                        ))}
                    </div>

                    {filteredProducts.length === 0 && (
                        <div className="mt-3 rounded-2xl border border-dashed border-[#DCD9E4] bg-white py-12 text-center">
                            <Search aria-hidden="true" className="mx-auto h-5 w-5 text-[#8B8694]" />
                            <p className="mt-2 text-[11px] font-semibold text-[#292632]">
                                Menu tidak ditemukan
                            </p>
                            <p className="mt-1 text-[9.5px] text-[#6F6A78]">
                                Coba kata kunci lain atau ubah kategori.
                            </p>
                        </div>
                    )}
                </section>

                <aside className="w-full shrink-0 xl:sticky xl:top-3 xl:w-100 xl:max-h-[calc(100vh-1.5rem)] xl:overflow-y-auto">
                    <div className="flex min-h-full flex-col rounded-2xl border border-[#ECECF3] bg-white shadow-sm shadow-[#20263A]/3">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[#F0EFF4] px-4 py-3">
                            <div>
                                <div className="flex items-center gap-1.5">
                                    <span className="text-base font-bold text-[var(--cf-text-primary)]">
                                        Keranjang
                                    </span>
                                    <span className="rounded-full bg-[#FFE7D7] px-2 py-1 text-xs font-semibold text-[#8D4B00]">
                                        Pesanan Baru
                                    </span>
                                </div>
                                <p className="mt-1 text-xs text-[var(--cf-text-secondary)]">
                                    {totals.itemCount} item ·{' '}
                                    {orderTypes.find((type) => type.id === orderType)?.label}
                                </p>
                            </div>
                            <button
                                type="button"
                                disabled={cartLocked || Boolean(pending) || operation.name === 'hold'}
                                onClick={resetOrder}
                                className="inline-flex min-h-11 items-center gap-2 rounded-lg px-3 text-sm font-medium text-[#B42318] hover:bg-[#FFF4F2] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                            >
                                <RotateCcw aria-hidden="true" className="h-3 w-3" />
                                Kosongkan
                            </button>
                        </div>

                        <div className="space-y-3 p-3.5">
                            <div className="grid grid-cols-2 gap-2">
                                <label className="block">
                                    <span className="text-xs font-semibold uppercase tracking-[0.08em] text-[var(--cf-text-secondary)]">
                                        Lokasi Meja
                                    </span>
                                    <span className="mt-1 flex min-h-11 items-center gap-2 rounded-xl bg-[var(--cf-surface-muted)] px-3 py-2">
                                        <MapPin aria-hidden="true" className="h-4 w-4 shrink-0 text-[#8D4B00]" />
                                        <select
                                            value={table}
                                            disabled={cartLocked || orderType !== 'dine-in'}
                                            onChange={(event) => setTable(event.target.value)}
                                            className="min-w-0 flex-1 border-0 bg-transparent p-0 text-sm font-semibold text-[var(--cf-text-primary)] focus:ring-0 disabled:opacity-70"
                                        >
                                            {orderType === 'dine-in' ? (
                                                <>
                                                    <option value="">Tanpa meja</option>
                                                    {posTables.map((item) => (
                                                        <option key={item.id} value={item.id}>{item.label}</option>
                                                    ))}
                                                </>
                                            ) : (
                                                <option value={table}>—</option>
                                            )}
                                        </select>
                                    </span>
                                </label>

                                <div>
                                    <span className="text-xs font-semibold uppercase tracking-[0.08em] text-[var(--cf-text-secondary)]">
                                        Pelanggan / Member
                                    </span>
                                    <div className="mt-1 flex min-h-11 items-center gap-2 rounded-xl bg-[#FFF8F0] px-3 py-2">
                                        <UserRound aria-hidden="true" className="h-4 w-4 shrink-0 text-[#B67932]" />
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-semibold text-[var(--cf-text-primary)]">
                                                {customer}
                                            </p>
                                            <p className="text-xs text-[#8D4B00]">
                                                Pelanggan umum
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div className="max-h-[34vh] space-y-2 overflow-y-auto pr-0.5">
                                {cart.length === 0 && (
                                    <div className="rounded-xl border border-dashed border-[#DCD9E4] py-8 text-center">
                                        <Coffee aria-hidden="true" className="mx-auto h-5 w-5 text-[#B5AFBC]" />
                                        <p className="mt-2 px-4 text-sm text-[var(--cf-text-secondary)]">
                                            Belum ada item. Tambahkan menu dari katalog.
                                        </p>
                                    </div>
                                )}

                                {cart.map((item) => (
                                    <div key={item.id} className="rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] p-3">
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="break-words text-sm font-semibold text-[var(--cf-text-primary)]">
                                                    {item.name}
                                                </p>
                                                <p className="mt-1 text-xs leading-5 text-[var(--cf-text-secondary)]">
                                                    {item.options}
                                                </p>
                                            </div>
                                            <span className="shrink-0 text-sm font-bold text-[#6F3A0E]">
                                                {formatPosAmount(item.unitPriceMinor * item.quantity)}
                                            </span>
                                        </div>
                                        <div className="mt-2 flex items-center gap-1">
                                            <button
                                                type="button"
                                                aria-label={`Kurangi ${item.name}`}
                                                disabled={item.quantity <= 1 || cartLocked}
                                                onClick={() => changeQuantity(item.id, -1)}
                                                className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-[var(--cf-border)] text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:opacity-40"
                                            >
                                                <Minus aria-hidden="true" className="h-3 w-3" />
                                            </button>
                                            <span className="min-w-8 text-center text-sm font-semibold text-[var(--cf-text-primary)]">
                                                {item.quantity}
                                            </span>
                                            <button
                                                type="button"
                                                aria-label={`Tambah ${item.name}`}
                                                disabled={cartLocked}
                                                onClick={() => changeQuantity(item.id, 1)}
                                                className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl border border-[var(--cf-border)] text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                                            >
                                                <Plus aria-hidden="true" className="h-3 w-3" />
                                            </button>
                                            <button
                                                type="button"
                                                ref={(element) => {
                                                    if (element) {
                                                        cartRemoveButtons.current.set(item.id, element);
                                                    } else {
                                                        cartRemoveButtons.current.delete(item.id);
                                                    }
                                                }}
                                                disabled={cartLocked}
                                                onClick={() => removeLine(item.id)}
                                                aria-label={`Hapus ${item.name}`}
                                                className="ml-auto inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-[#B42318] hover:bg-[#FFF4F2] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                                            >
                                                <X aria-hidden="true" className="h-3 w-3" />
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                <button
                                    type="button"
                                    onClick={() => setModal('promo', true)}
                                    className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 py-2 text-sm font-medium text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                                >
                                    <Tag aria-hidden="true" className="h-3 w-3" />
                                    Promo (belum tersedia)
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (cartLocked) return;
                                        setNoteDraft(orderNote);
                                        setModal('note', true);
                                    }}
                                    className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 py-2 text-sm font-medium text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                                >
                                    <StickyNote aria-hidden="true" className="h-3 w-3" />
                                    Catatan Khusus
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setModal('split', true)}
                                    className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 py-2 text-sm font-medium text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                                >
                                    <Split aria-hidden="true" className="h-3 w-3" />
                                    Estimasi bagi
                                </button>
                            </div>

                            {orderNote && (
                                <p className="rounded-lg bg-[#FFF8F0] px-2.5 py-1.5 text-[8px] leading-3.5 text-[#6F543F]">
                                    Catatan: {orderNote}
                                </p>
                            )}

                            <div className="space-y-2 border-t border-[var(--cf-border)] pt-3">
                                <div className="flex items-center justify-between gap-3 text-sm">
                                    <span className="text-[var(--cf-text-secondary)]">Subtotal ({totals.itemCount} item)</span>
                                    <span className="font-semibold text-[#3F3B47]">
                                        {formatPosAmount(totals.subtotal)}
                                    </span>
                                </div>
                                <div className="flex items-center justify-between gap-3 text-sm">
                                    <span className="text-[var(--cf-text-secondary)]">Pajak</span>
                                    <span className="font-semibold text-[#3F3B47]">
                                        {formatPosAmount(totals.tax)}
                                    </span>
                                </div>
                            </div>

                            <div className="flex items-end justify-between gap-3 border-t border-[#E9E5DF] pt-3">
                                <span className="text-sm font-semibold text-[var(--cf-text-primary)]">Perkiraan total</span>
                                <span className="break-all text-right text-2xl font-bold tracking-[-0.04em] text-[#6F3A0E]">
                                    {formatPosAmount(totals.total)}
                                </span>
                            </div>
                            <p className="text-xs leading-5 text-[var(--cf-text-secondary)]">
                                Perkiraan berdasarkan harga katalog saat ini. Server memvalidasi harga dan total akhir saat checkout.
                            </p>

                            <div>
                                <p className="text-[8px] font-semibold uppercase tracking-widest text-[#6F6A78]">
                                    Metode Pembayaran
                                </p>
                                <div className="mt-1.5 grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    {paymentMethods.map((method) => {
                                        const Icon = method.icon;

                                        return (
                                            <div
                                                key={method.id}
                                                className="flex min-h-11 items-center justify-center gap-2 rounded-xl border border-[var(--cf-brand-secondary)] bg-[#FFF8F0] px-4 py-2 text-sm font-semibold text-[#6F3A0E]"
                                            >
                                                <Icon aria-hidden="true" className="h-5 w-5" />
                                                <span>{method.label}</span>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>

                            {!supportsCash && (
                                <p role="status" className="rounded-xl border border-[#F4D6D2] bg-[#FFF4F2] p-3 text-sm text-[#8A1C14]">
                                    Metode pembayaran tunai tidak tersedia untuk terminal ini.
                                </p>
                            )}
                            {canCheckout && checkoutTaxBasisPoints === null && (
                                <p role="status" className="text-[9px] text-[#B42318]">Tarif pajak POS belum dikonfigurasi.</p>
                            )}
                            {!canCheckout && (
                                <p role="status" className="text-[9px] text-[#6F6A78]">Checkout memerlukan izin transaksi kasir.</p>
                            )}

                            {supportsCash && (
                                <div className="rounded-xl bg-[var(--cf-surface-muted)] p-3">
                                    <label className="flex items-center justify-between gap-2">
                                        <span className="text-sm font-semibold text-[var(--cf-text-primary)]">Uang diterima</span>
                                        <span className="flex min-h-11 items-center gap-2 rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 py-1">
                        <span className="text-sm text-[var(--cf-text-secondary)]">Rp</span>
                                            <input
                                                type="number"
                                                min="0"
                                                max="9999999999.99"
                                                step="0.01"
                                                value={cashPaid}
                                                onChange={(event) => setCashPaid(event.target.value)}
                                                aria-label="Jumlah uang tunai diterima"
                                                className="w-28 border-0 bg-transparent p-0 text-right text-base font-semibold text-[var(--cf-text-primary)] focus:ring-0"
                                            />
                                        </span>
                                    </label>
                                    <div className="mt-3 flex flex-wrap gap-2">
                                        {cashSuggestions.map((amount) => (
                                            <button
                                                key={amount}
                                                type="button"
                                                onClick={() => setCashPaid(amountInput(amount))}
                                                className="min-h-11 rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 py-2 text-sm font-medium text-[var(--cf-text-secondary)] hover:bg-[#FFF8F0] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                                            >
                                                {amount === totals.total ? 'Uang Pas' : formatPosAmount(amount)}
                                            </button>
                                        ))}
                                    </div>
                                    <p role="status" className={`mt-3 text-sm font-medium ${(cashPaidMinor ?? 0) >= totals.total ? 'text-[#0D7A5F]' : 'text-[#B42318]'}`}>
                                        {(cashPaidMinor ?? 0) >= totals.total
                                            ? `Kembalian ${formatPosAmount(cashChange)}`
                                            : `Kurang ${formatPosAmount(totals.total - (cashPaidMinor ?? 0))}`}
                                    </p>
                                </div>
                            )}
                        </div>

                        <div className="mt-auto flex items-center gap-2 border-t border-[#F0EFF4] p-3">
                            <button
                                type="button"
                                onClick={() => {
                                    if (!lastReceipt) {
                                        notify('Belum ada transaksi untuk dicetak.');
                                        return;
                                    }
                                    setModal('receipt', true);
                                }}
                                aria-label="Lihat struk terakhir"
                                className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-[#E2E5EF] bg-white text-[#6F6A78] hover:bg-[#F8F9FE] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00]"
                            >
                                <ReceiptText aria-hidden="true" className="h-4 w-4" />
                            </button>
                            <button
                                type="button"
                                onClick={openCheckout}
                                disabled={!canCheckout || !supportsCash || shiftLoading || recovering || checkoutTaxBasisPoints === null || cart.length === 0 || (shift?.status === 'open' && (cashPaidMinor === null || cashPaidMinor < totals.total))}
                                className="inline-flex min-h-12 flex-1 items-center justify-center gap-2 rounded-xl bg-[var(--cf-brand-secondary)] px-4 text-base font-semibold text-white shadow-sm transition hover:bg-[var(--cf-brand-secondary-hover)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                <Printer aria-hidden="true" className="h-4 w-4" />
                                {canCheckout && !shiftLoading && shift?.status !== 'open' ? 'Buka Shift' : 'Bayar (F10)'}
                            </button>
                        </div>
                    </div>
                </aside>
            </main>

            <footer className="border-t border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 py-3 text-xs text-[var(--cf-text-secondary)] sm:px-4 lg:px-6">
                <div className="flex w-full flex-wrap items-center justify-between gap-2">
                    <span className="flex items-center gap-1.5">
                        <Printer aria-hidden="true" className="h-3 w-3 text-[#0D7A5F]" />
                        Cetak melalui dialog browser
                    </span>
                    <span className="hidden items-center gap-3 md:flex">
                        <span>Pintasan: F1 Cari</span>
                        <span>F4 Tahan</span>
                        <span>F10 Bayar</span>
                    </span>
                </div>
            </footer>

            <OwnerModal
                show={modals.promo}
                onClose={() => setModal('promo', false)}
                title="Promo & Diskon"
                description="Ketersediaan promo dan diskon untuk checkout."
                maxWidth="md"
            >
                <div className="px-5 py-5 text-[10.5px] text-[#6F6A78]">
                    Diskon member dan kode promo belum tersedia untuk checkout ini.
                </div>
                <div className="flex justify-end border-t border-[#F0EFF4] px-5 py-3.5">
                    <button
                        type="button"
                        onClick={() => setModal('promo', false)}
                        className="rounded-lg bg-[#8D4B00] px-4 py-2 text-[10.5px] font-semibold text-white hover:bg-[#733D00]"
                    >
                        Selesai
                    </button>
                </div>
            </OwnerModal>

            <OwnerModal
                show={modals.note}
                onClose={() => setModal('note', false)}
                title="Catatan Pesanan"
                description="Catatan ini akan dicetak pada tiket dapur dan struk."
                maxWidth="md"
            >
                <div className="px-5 py-5">
                    <label className="grid gap-2 text-sm font-semibold text-[var(--cf-text-primary)]">
                        Catatan untuk pesanan
                        <textarea
                            rows={4}
                            value={noteDraft}
                            onChange={(event) => setNoteDraft(event.target.value)}
                            placeholder="Contoh: tanpa es, seduh lebih pekat, alergi kacang..."
                            className="w-full rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 py-2.5 text-sm font-normal leading-5 text-[var(--cf-text-primary)] focus:border-[var(--cf-focus-ring)] focus:outline-none focus:ring-2 focus:ring-[var(--cf-focus-ring)]/20"
                        />
                    </label>
                </div>
                <div className="flex justify-end gap-2 border-t border-[#F0EFF4] px-5 py-3.5">
                    <button
                        type="button"
                        onClick={() => setModal('note', false)}
                        className="rounded-lg px-3 py-2 text-[10.5px] font-semibold text-[#6F6A78] hover:bg-[#F5F4F8]"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            setOrderNote(noteDraft.trim());
                            setModal('note', false);
                            notify(noteDraft.trim() ? 'Catatan pesanan disimpan.' : 'Catatan dihapus.');
                        }}
                        className="rounded-lg bg-[#8D4B00] px-4 py-2 text-[10.5px] font-semibold text-white hover:bg-[#733D00]"
                    >
                        Simpan Catatan
                    </button>
                </div>
            </OwnerModal>

            <OwnerModal
                show={modals.split}
                onClose={() => setModal('split', false)}
                title="Estimasi bagi tagihan"
                description="Perhitungan ini hanya panduan. Checkout tetap mencatat satu transaksi."
                maxWidth="md"
            >
                <div className="px-5 py-5">
                    <div className="flex gap-1.5">
                        {[2, 3, 4].map((count) => (
                            <button
                                key={count}
                                type="button"
                                onClick={() => setSplitCount(count)}
                                className={`min-h-11 flex-1 rounded-xl border px-3 py-2 text-sm font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] ${
                                    splitCount === count
                                        ? 'border-[#8D4B00] bg-[#FFF8F0] text-[#6F3A0E]'
                                        : 'border-[var(--cf-border)] bg-[var(--cf-surface)] text-[var(--cf-text-secondary)]'
                                }`}
                            >
                                Bagi {count}
                            </button>
                        ))}
                    </div>
                    <div className="mt-4 rounded-xl bg-[var(--cf-surface-muted)] p-4 text-center">
                        <p className="text-sm text-[var(--cf-text-secondary)]">Perkiraan total {formatPosAmount(totals.total)}</p>
                        <p className="mt-1 text-2xl font-bold text-[#6F3A0E]">
                            {formatPosAmount(Math.ceil(totals.total / splitCount))}
                        </p>
                        <p className="mt-1 text-sm text-[var(--cf-text-secondary)]">perkiraan per orang · {splitCount} orang</p>
                        <p className="mt-3 text-xs leading-5 text-[var(--cf-text-secondary)]">Pembagian pembayaran tidak diterapkan pada transaksi.</p>
                    </div>
                </div>
                <div className="flex justify-end border-t border-[#F0EFF4] px-5 py-3.5">
                    <button
                        type="button"
                        onClick={() => setModal('split', false)}
                        className="rounded-lg bg-[#8D4B00] px-4 py-2 text-[10.5px] font-semibold text-white hover:bg-[#733D00]"
                    >
                        Tutup
                    </button>
                </div>
            </OwnerModal>

            <OwnerModal
                show={modals.held}
                onClose={() => setModal('held', false)}
                title="Pesanan Tertahan"
                description={heldOrders ? `${heldOrders.total} pesanan menunggu dilanjutkan. Harga dan total akan divalidasi kembali saat checkout.` : undefined}
                maxWidth="lg"
            >
                <div className="space-y-2 px-5 py-5">
                    {operation.name && <p role="status" className="text-[10px]">Memuat…</p>}
                    {operation.error && <p role="alert" className="text-[10px] text-[#B42318]">{operation.error}</p>}
                    {operation.error && <button type="button" onClick={() => loadHeld(heldOrders?.current_page)} className={controlClass}>Muat ulang</button>}
                    {!operation.name && !operation.error && heldOrders?.total === 0 && (
                        <div className="rounded-xl border border-dashed border-[#DCD9E4] py-10 text-center">
                            <ListRestart aria-hidden="true" className="mx-auto h-5 w-5 text-[#8B8694]" />
                            <p className="mt-2 text-[10.5px] font-semibold text-[#292632]">Tidak ada pesanan tertahan</p>
                        </div>
                    )}
                    {heldOrders?.data.map((order) => (
                        <div key={order.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[#ECECF3] p-3">
                            <div>
                                <p className="text-[10.5px] font-semibold text-[#292632]">{order.orderCode}</p>
                                <p className="mt-0.5 text-[8.5px] text-[#6F6A78]">
                                    {orderTypes.find((type) => type.id === order.orderType)?.label ?? order.orderType} · {order.orderedAt}
                                </p>
                            </div>
                            <div className="flex items-center gap-2">
                                <span className="text-sm font-bold text-[#6F3A0E]">{formatPosAmount(order.totalMinor)}<span className="mt-1 block text-xs font-normal text-[var(--cf-text-secondary)]">Saat ditahan</span></span>
                                <button type="button" disabled={Boolean(operation.name)} onClick={() => restoreHeld(order.id)} className={actionClass}>
                                    Pulihkan
                                </button>
                            </div>
                        </div>
                    ))}
                </div>
                <PosPageControls page={heldOrders} loading={Boolean(operation.name)} onPage={loadHeld} />
            </OwnerModal>

            <OwnerModal show={modals.history} onClose={() => setModal('history', false)} title="Histori Transaksi" maxWidth="2xl">
                <div className="space-y-3 px-5 py-5">
                    <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => { event.preventDefault(); void loadHistory(1); }}>
                        <label className="grid gap-1 text-[10px] font-semibold">Tanggal
                            <input type="date" className={controlClass} value={filters.date} onChange={(event) => setFilters({ ...filters, date: event.target.value })} />
                        </label>
                        <label className="grid gap-1 text-[10px] font-semibold">Metode
                            <select className={controlClass} value={filters.method} onChange={(event) => setFilters({ ...filters, method: event.target.value })}>
                                <option value="">Semua metode</option>
                                {Object.entries(paymentLabel).map(([id, label]) => <option key={id} value={id}>{label}</option>)}
                            </select>
                        </label>
                        <label className="grid gap-1 text-[10px] font-semibold">Status pembayaran
                            <select className={controlClass} value={filters.status} onChange={(event) => setFilters({ ...filters, status: event.target.value })}>
                                <option value="">Semua status</option>
                                {Object.entries(paymentStatusLabel).map(([id, label]) => <option key={id} value={id}>{label}</option>)}
                            </select>
                        </label>
                        <button type="submit" disabled={Boolean(operation.name)} className={actionClass}>Terapkan</button>
                    </form>
                    {operation.name && <p role="status" className="text-[10px]">Memuat…</p>}
                    {operation.error && <p role="alert" className="text-[10px] text-[#B42318]">{operation.error}</p>}
                    {!operation.name && !operation.error && history?.total === 0 && <p className="py-6 text-center text-[10.5px] text-[#6F6A78]">Tidak ada transaksi yang cocok.</p>}
                    {history?.data.length > 0 && (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-[10px]">
                                <thead className="bg-[#F4F7FF]"><tr>
                                    {['Transaksi', 'Waktu', 'Kasir', 'Metode', 'Nominal', 'Status', ...(canPrintReceipt ? ['Struk'] : [])].map((label) => <th scope="col" key={label} className="p-2">{label}</th>)}
                                </tr></thead>
                                <tbody>
                                    {history.data.map((order) => <tr key={order.id} className="border-b border-[#ECECF3]">
                                        <td className="max-w-36 break-all p-2 font-semibold">{order.orderCode}</td>
                                        <td className="p-2">{order.orderedAt}</td>
                                        <td className="p-2">{order.cashier ?? '—'}</td>
                                        <td className="p-2">{paymentLabel[order.paymentMethod] ?? order.paymentMethod ?? '—'}</td>
                                        <td className="whitespace-nowrap p-2">{formatPosAmount(order.totalMinor)}</td>
                                        <td className="p-2">{paymentStatusLabel[order.paymentStatus] ?? order.paymentStatus ?? order.orderStatus}</td>
                                        {canPrintReceipt && <td className="p-2">{order.orderStatus === 'completed' && order.paymentStatus === 'paid' && <button type="button" disabled={Boolean(operation.name)} onClick={() => showReceipt(order.id)} className={controlClass}>Buka</button>}</td>}
                                    </tr>)}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
                <PosPageControls page={history} loading={Boolean(operation.name)} onPage={(page) => loadHistory(page, history.filters)} />
            </OwnerModal>

            <OwnerModal
                show={modals.checkout}
                onClose={() => { if (!checkoutInFlight.current) setModal('checkout', false); }}
                title="Konfirmasi Pembayaran"
                description="Periksa ringkasan pembayaran sebelum menyelesaikan transaksi."
                maxWidth="md"
            >
                <div className="space-y-3 px-5 py-5">
                    <div className="flex items-center justify-between gap-2 rounded-xl bg-[var(--cf-surface-muted)] p-4">
                        <div>
                            <p className="text-sm text-[var(--cf-text-secondary)]">Metode pembayaran</p>
                            <p className="mt-0.5 text-base font-semibold text-[var(--cf-text-primary)]">
                                Tunai
                            </p>
                        </div>
                        <Banknote aria-hidden="true" className="h-5 w-5 text-[#8D4B00]" />
                    </div>
                    <div className="space-y-1.5 text-[10px]">
                        <div className="flex justify-between">
                            <span className="text-[var(--cf-text-secondary)]">Perkiraan subtotal &amp; pajak</span>
                            <span className="font-semibold text-[#3F3B47]">{formatPosAmount(confirmedTotal)}</span>
                        </div>
                        <>
                                <div className="flex justify-between">
                                    <span className="text-[#6F6A78]">Uang diterima</span>
                                    <span className="font-semibold text-[#3F3B47]">{formatPosAmount(confirmedCash)}</span>
                                </div>
                                <div className="flex justify-between text-[#0D7A5F]">
                                    <span>Perkiraan kembalian</span>
                                    <span className="font-semibold">{formatPosAmount(Math.max(0, confirmedCash - confirmedTotal))}</span>
                                </div>
                        </>
                    </div>
                    <p className="text-sm leading-5 text-[var(--cf-text-secondary)]">
                        Total akan diverifikasi server. Lanjutkan setelah uang tunai diterima oleh {activeCashier.name}.
                    </p>
                    {checkoutError && <p role="alert" className="text-[10px] text-[#B42318]">{checkoutError}</p>}
                </div>
                <div className="flex justify-end gap-2 border-t border-[#F0EFF4] px-5 py-3.5">
                    <button
                        type="button"
                        onClick={() => setModal('checkout', false)}
                        disabled={checkoutProcessing}
                        className="min-h-11 rounded-xl px-4 py-2.5 text-sm font-semibold text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        onClick={confirmCheckout}
                        disabled={checkoutProcessing || recovering}
                        className="inline-flex min-h-11 items-center gap-2 rounded-xl bg-[var(--cf-brand-secondary)] px-4 py-2.5 text-sm font-semibold text-white hover:bg-[var(--cf-brand-secondary-hover)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                    >
                        <CheckCircle2 aria-hidden="true" className="h-3.5 w-3.5" />
                        {checkoutProcessing ? 'Mencatat…' : pending ? 'Coba Lagi' : 'Konfirmasi Tunai'}
                    </button>
                </div>
            </OwnerModal>

            <OwnerModal
                show={modals.receipt}
                onClose={() => setModal('receipt', false)}
                title="Struk Pembayaran"
                description="Transaksi berhasil diproses."
                maxWidth="md"
            >
                {lastReceipt && <div className="px-5 py-5"><ReceiptDocument receipt={lastReceipt} /></div>}
                {modals.receipt && lastReceipt && canPrintReceipt && createPortal(
                    <section id="pos-print-sheet" className="hidden" aria-hidden="true"><ReceiptDocument receipt={lastReceipt} /></section>,
                    document.body,
                )}
                <style>{`
                    @media print {
                        body:has(#pos-print-sheet) > :not(#pos-print-sheet) { display: none !important; }
                        #pos-print-sheet { display: block !important; }
                    }
                `}</style>
                <div className="flex flex-wrap justify-end gap-2 border-t border-[#F0EFF4] px-5 py-3.5">
                    <button
                        type="button"
                        onClick={() => setModal('receipt', false)}
                        className="rounded-lg px-3 py-2 text-[10.5px] font-semibold text-[#6F6A78] hover:bg-[#F5F4F8]"
                    >
                        Tutup
                    </button>
                    <button
                        type="button"
                        disabled={!canPrintReceipt || !lastReceipt}
                        onClick={() => window.print()}
                        className="inline-flex items-center gap-1.5 rounded-lg border border-[#E2E5EF] bg-white px-3 py-2 text-[10.5px] font-semibold text-[#55515E] disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        <Printer aria-hidden="true" className="h-3.5 w-3.5" />
                        Cetak Struk
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            setModal('receipt', false);
                            showShift();
                        }}
                        className="rounded-lg bg-[#8D4B00] px-4 py-2 text-[10.5px] font-semibold text-white hover:bg-[#733D00]"
                    >
                        Ringkasan Shift
                    </button>
                </div>
            </OwnerModal>

            <OwnerModal
                show={modals.close}
                onClose={() => { if (operation.name !== 'shift') setModal('close', false); }}
                title={canCheckout ? 'Ringkasan Shift' : 'Keluar dari Terminal'}
                maxWidth="md"
            >
                <form onSubmit={submitShift} className="space-y-3 px-5 py-5">
                    {shiftLoading && <p role="status" className="text-[10px]">Memuat shift…</p>}
                    {operation.error && <p role="alert" className="text-[10px] text-[#B42318]">{operation.error}</p>}
                    {(shift ?? lastClosedShift) && (() => {
                        const summary = shift ?? lastClosedShift;
                        const amounts = [
                            ['Total penjualan', summary.salesMinor],
                            ['Saldo awal', summary.openingMinor],
                            ['Pembayaran tunai', summary.cashSalesMinor],
                            ['Kas yang diharapkan', summary.expectedCashMinor],
                            ...(summary.status === 'closed' ? [
                                ['Uang tunai fisik', summary.countedCashMinor],
                                ['Selisih kas', summary.varianceMinor],
                            ] : []),
                        ];
                        return <div className="space-y-2 rounded-xl border border-[var(--cf-border)] p-4 text-sm text-[var(--cf-text-secondary)]">
                            <p className="font-semibold">{summary.status === 'closed' ? 'Shift terakhir ditutup' : 'Shift aktif'} · {summary.closedAt ?? summary.openedAt}</p>
                            <p className="flex justify-between gap-2"><span>Transaksi selesai</span><strong>{summary.transactionCount}</strong></p>
                            {amounts.map(([label, minor]) => <p key={label} className={`flex justify-between gap-2 ${label === 'Selisih kas' && minor !== 0 ? 'font-semibold text-[#B42318]' : ''}`}><span>{label}</span><strong>{minor === null ? '—' : formatPosAmount(minor)}</strong></p>)}
                            {summary.status === 'closed' && <p className="pt-2 text-xs leading-5">Selisih menunjukkan perbedaan antara kas yang diharapkan dan uang tunai fisik yang dihitung.</p>}
                        </div>;
                    })()}
                    {canCheckout && !shiftLoading && (
                        <label className="grid gap-1 text-[10.5px] font-semibold">
                            {shift ? 'Uang tunai fisik (Rp)' : 'Saldo awal shift (Rp)'}
                            <input type="text" inputMode="decimal" value={cashCount} onChange={(event) => setCashCount(event.target.value)} className={controlClass} />
                        </label>
                    )}
                    {canCheckout && shift && pending && <p role="status" className="text-[10px] text-[#6F3A0E]">Periksa status checkout sebelum mengubah shift.</p>}
                    <div className="flex flex-wrap justify-between gap-2 border-t border-[#F0EFF4] pt-3">
                        <button type="button" onClick={closeCashier} disabled={Boolean(operation.name)} className={controlClass}>
                            {preview ? 'Kembali ke Owner' : 'Keluar Aplikasi'}
                        </button>
                        {canCheckout && <>
                            <button type="button" onClick={loadShift} disabled={shiftLoading || Boolean(operation.name)} className={controlClass}>Segarkan</button>
                            <button type="submit" disabled={shiftLoading || Boolean(shift && pending) || Boolean(operation.name) || cashMinorUnits(cashCount) === null} className={actionClass}>
                                {operation.name === 'shift' ? 'Menyimpan…' : shift ? 'Tutup Shift' : 'Buka Shift'}
                            </button>
                        </>}
                    </div>
                </form>
            </OwnerModal>

            {toast && (
                <div
                    role="status"
                    aria-live="polite"
                    className="fixed bottom-14 right-4 z-70 flex max-w-90 items-start gap-2 rounded-xl bg-[#231F2B] px-4 py-3 text-[10.5px] font-medium leading-4 text-white shadow-xl shadow-[#231F2B]/25"
                >
                    <CheckCircle2 aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0 text-[#8FE5C6]" />
                    {toast}
                </div>
            )}
        </div>
    );
}
