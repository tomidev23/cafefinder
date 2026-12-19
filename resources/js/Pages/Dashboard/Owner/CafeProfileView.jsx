import { useEffect, useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import OperatingHoursView from './OperatingHoursView';
import {
    Armchair,
    CheckCircle2,
    Coffee,
    MapPin,
    Plus,
    Save,
    Store,
    Trash2,
    UtensilsCrossed,
    Wifi,
} from 'lucide-react';
import OwnerButton from '@/Components/Owner/OwnerButton';
import OwnerModal from '@/Components/Owner/OwnerModal';
import MenuItemMediaEditor from './MenuItemMediaEditor';

export default function CafeProfileView({
    view = 'all',
    cafeProfile = null,
    menuItems = [],
    tablesList = [],
    operatingHours = [],
    storeCode = null,
    notify,
}) {
    const showProfile = view === 'all' || view === 'profile';
    const showMenu = view === 'all' || view === 'menu';
    const showTables = view === 'all' || view === 'tables';

    const profileForm = useForm({
        _method: 'patch',
        name: cafeProfile?.name ?? '',
        area: cafeProfile?.area ?? '',
        address: cafeProfile?.address ?? '',
        note: cafeProfile?.note ?? '',
        latitude: cafeProfile?.lat ?? '',
        longitude: cafeProfile?.lng ?? '',
        maps_url: cafeProfile?.maps_url ?? '',
        wifi_speed: cafeProfile?.wifi_speed ?? '',
        price_min: cafeProfile?.price_min ?? '',
        price_max: cafeProfile?.price_max ?? '',
        is_open: cafeProfile?.is_open ?? false,
        coworking: cafeProfile?.coworking ?? false,
        long_table: cafeProfile?.long_table ?? false,
        smoking: cafeProfile?.smoking ?? false,
        mushola: cafeProfile?.mushola ?? false,
        image: null,
        image_url: cafeProfile?.image_url ?? '',
    });

    const menuForm = useForm({
        name: '',
        category: 'Manual Brew',
        price: '',
        description: '',
        serving_temperature: 'hot',
        barista_recommendation: false,
        in_stock: true,
        image: null,
    });

    const tableForm = useForm({
        table_number: '',
        capacity: 4,
        zone_name: 'Indoor',
        status: 'available',
    });

    const [deletingMenuId, setDeletingMenuId] = useState(null);
    const [deletingTableId, setDeletingTableId] = useState(null);
    const [pendingDeletion, setPendingDeletion] = useState(null);
    const [selectedImagePreview, setSelectedImagePreview] = useState(null);
    const deletionInFlight = useRef(false);
    const imagePreviewObjectUrl = useRef(null);
    const imageInputRef = useRef(null);
    const menuImageInputRef = useRef(null);
    const [menuImagePreview, setMenuImagePreview] = useState(null);
    const imageUploadSucceeded = useRef(false);
    const imageUploadRejected = useRef(false);

    useEffect(() => () => {
        if (imagePreviewObjectUrl.current) {
            URL.revokeObjectURL(imagePreviewObjectUrl.current);
        }
    }, []);

    useEffect(() => () => {
        if (menuImagePreview) {
            URL.revokeObjectURL(menuImagePreview);
        }
    }, [menuImagePreview]);

    const selectMenuImage = (file) => {
        setMenuImagePreview(file ? URL.createObjectURL(file) : null);
        menuForm.setData('image', file ?? null);
        menuForm.clearErrors('image');
    };

    const refreshMenuItems = () => new Promise((resolve) => {
        router.reload({ only: ['menuItems'], preserveScroll: true, onFinish: resolve });
    });

    const clearImageSelection = () => {
        if (imagePreviewObjectUrl.current) {
            URL.revokeObjectURL(imagePreviewObjectUrl.current);
            imagePreviewObjectUrl.current = null;
        }
        setSelectedImagePreview(null);
        profileForm.setData('image', null);
        if (imageInputRef.current) {
            imageInputRef.current.value = '';
        }
    };

    const handleSaveProfile = (event) => {
        event.preventDefault();
        imageUploadSucceeded.current = false;
        imageUploadRejected.current = false;
        profileForm.post(route('owner.cafe.update'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: (page) => {
                imageUploadSucceeded.current = true;
                clearImageSelection();
                profileForm.setData(
                    'image_url',
                    page?.props?.cafeProfile?.image_url ?? page?.props?.cafeProfile?.image ?? cafeProfile?.image_url ?? cafeProfile?.image ?? '',
                );
                notify?.('Profil kafe berhasil disimpan ke database.');
            },
            onError: (errors) => {
                imageUploadRejected.current = true;
                if (errors.image || errors.image_url) {
                    clearImageSelection();
                }
            },
            onFinish: () => {
                if (!imageUploadSucceeded.current && !imageUploadRejected.current) {
                    clearImageSelection();
                }
                imageUploadSucceeded.current = false;
                imageUploadRejected.current = false;
            },
        });
    };

    const handleAddMenu = (event) => {
        event.preventDefault();
        menuForm.post(route('owner.menu.store'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                menuForm.reset('name', 'price', 'description', 'barista_recommendation');
                menuForm.setData('image', null);
                setMenuImagePreview(null);
                if (menuImageInputRef.current) {
                    menuImageInputRef.current.value = '';
                }
                notify?.('Menu baru berhasil ditambahkan.');
            },
        });
    };

    const handleDeleteMenu = (id) => {
        const item = menuItems.find((menuItem) => menuItem.id === id);

        setPendingDeletion({
            type: 'menu',
            id,
            name: item?.name ?? 'menu ini',
        });
    };

    const handleAddTable = (event) => {
        event.preventDefault();
        tableForm.post(route('owner.tables.store'), {
            preserveScroll: true,
            onSuccess: () => {
                tableForm.reset('table_number');
                notify?.('Meja berhasil ditambahkan.');
            },
        });
    };

    const handleDeleteTable = (id) => {
        const table = tablesList.find((currentTable) => currentTable.id === id);

        setPendingDeletion({
            type: 'table',
            id,
            name: table ? `meja #${table.table_number}` : 'meja ini',
        });
    };

    const confirmDeletion = () => {
        if (!pendingDeletion || deletionInFlight.current) {
            return;
        }

        deletionInFlight.current = true;
        const isMenu = pendingDeletion.type === 'menu';
        const setDeletingId = isMenu ? setDeletingMenuId : setDeletingTableId;
        const routeName = isMenu ? 'owner.menu.destroy' : 'owner.tables.destroy';

        setDeletingId(pendingDeletion.id);
        router.delete(route(routeName, pendingDeletion.id), {
            preserveScroll: true,
            onFinish: () => {
                deletionInFlight.current = false;
                setDeletingId(null);
                setPendingDeletion(null);
            },
            onSuccess: () => notify?.(
                isMenu
                    ? 'Menu diarsipkan. Histori terkait tetap tersimpan.'
                    : 'Meja berhasil dihapus.',
            ),
        });
    };

    return (
        <div className="space-y-6">
            {showProfile && (
                <>
                    <section className="rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-3 py-1 text-[11px] font-bold text-[#8D4B00] border border-amber-200/70">
                            <Store className="h-3.5 w-3.5" />
                            Setup &amp; Profil Kafe
                        </span>
                        <h1 className="mt-2 text-2xl font-bold tracking-tight text-[#292632]">
                            {cafeProfile?.name || 'Lengkapi Profil Kafe Anda'}
                        </h1>
                        <p className="mt-1 text-xs text-[#6F6A78]">
                            Informasi tersimpan digunakan pada halaman publik dan pemesanan setelah gerai memenuhi syarat untuk ditampilkan.
                        </p>
                    </div>
                    {(cafeProfile?.store_code || storeCode) && (
                        <div className="rounded-2xl border border-[#E6DFD6] bg-[#FAF8F5] px-4 py-2.5 text-right">
                            <span className="block text-[10px] font-semibold uppercase tracking-wider text-[#6F6A78]">
                                Kode Gerai
                            </span>
                            <span className="text-sm font-extrabold text-[#56311F]">
                                {cafeProfile?.store_code || storeCode}
                            </span>
                        </div>
                    )}
                </div>
                    </section>

                    <form onSubmit={handleSaveProfile} className="rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs space-y-5">
                <div className="flex items-center justify-between border-b border-stone-100 pb-4">
                    <div>
                        <h2 className="text-base font-bold text-[#292632]">1. Informasi Dasar, Lokasi &amp; Fasilitas</h2>
                        <p className="text-xs text-[#6F6A78]">Lengkapi identitas kafe agar mudah ditemukan pengunjung.</p>
                    </div>
                    <button
                        type="submit"
                        disabled={profileForm.processing}
                        className="inline-flex items-center gap-2 rounded-xl bg-[#56311F] px-5 py-2.5 text-xs font-bold text-white shadow-xs hover:bg-[#432516] disabled:opacity-50 transition"
                    >
                        <Save className="h-4 w-4" />
                        {profileForm.processing ? 'Menyimpan...' : 'Simpan Profil Kafe'}
                    </button>
                </div>

                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div>
                        <label htmlFor="owner-cafe-name" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Nama Kafe *</label>
                        <input
                            id="owner-cafe-name"
                            type="text"
                            required
                            value={profileForm.data.name}
                            onChange={(e) => profileForm.setData('name', e.target.value)}
                            placeholder="Contoh: Kedai Kopi Senja"
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                        {profileForm.errors.name && <p className="mt-1 text-xs text-rose-600">{profileForm.errors.name}</p>}
                    </div>

                    <div>
                        <label htmlFor="owner-cafe-area" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Area / Kecamatan *</label>
                        <input
                            id="owner-cafe-area"
                            type="text"
                            required
                            value={profileForm.data.area}
                            onChange={(e) => profileForm.setData('area', e.target.value)}
                            placeholder="Contoh: Batam Center"
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                        {profileForm.errors.area && <p className="mt-1 text-xs text-rose-600">{profileForm.errors.area}</p>}
                    </div>

                    <div className="md:col-span-2">
                        <label htmlFor="owner-cafe-address" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Alamat Lengkap *</label>
                        <input
                            id="owner-cafe-address"
                            type="text"
                            required
                            value={profileForm.data.address}
                            onChange={(e) => profileForm.setData('address', e.target.value)}
                            placeholder="Jl. Engku Putri No. 12, Teluk Tering"
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                        {profileForm.errors.address && <p className="mt-1 text-xs text-rose-600">{profileForm.errors.address}</p>}
                    </div>

                    <div className="md:col-span-2">
                        <label htmlFor="owner-cafe-description" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Deskripsi Singkat / Suasana</label>
                        <textarea
                            id="owner-cafe-description"
                            rows={2}
                            value={profileForm.data.note}
                            onChange={(e) => profileForm.setData('note', e.target.value)}
                            placeholder="Roastery tenang dengan colokan di setiap meja dan single origin Aceh Gayo."
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                    </div>

                    <div>
                        <label htmlFor="owner-cafe-price-min" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Harga Minimum (Rp)</label>
                        <input
                            id="owner-cafe-price-min"
                            type="number"
                            min={0}
                            value={profileForm.data.price_min}
                            onChange={(e) => profileForm.setData('price_min', e.target.value)}
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                    </div>

                    <div>
                        <label htmlFor="owner-cafe-price-max" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Harga Maksimum (Rp)</label>
                        <input
                            id="owner-cafe-price-max"
                            type="number"
                            min={0}
                            value={profileForm.data.price_max}
                            onChange={(e) => profileForm.setData('price_max', e.target.value)}
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                    </div>

                    <div>
                        <label htmlFor="owner-cafe-wifi-speed" className="block text-xs font-semibold text-[#4A4552] mb-1.5">
                            <span className="inline-flex items-center gap-1"><Wifi className="h-3.5 w-3.5" /> Kecepatan WiFi (Mbps)</span>
                        </label>
                        <input
                            id="owner-cafe-wifi-speed"
                            type="number"
                            min={0}
                            value={profileForm.data.wifi_speed}
                            onChange={(e) => profileForm.setData('wifi_speed', e.target.value)}
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                    </div>

                    <div>
                        <label htmlFor="owner-cafe-maps-url" className="block text-xs font-semibold text-[#4A4552] mb-1.5">
                            <span className="inline-flex items-center gap-1"><MapPin className="h-3.5 w-3.5" /> Link Google Maps</span>
                        </label>
                        <input
                            id="owner-cafe-maps-url"
                            type="url"
                            value={profileForm.data.maps_url}
                            onChange={(e) => profileForm.setData('maps_url', e.target.value)}
                            placeholder="https://maps.google.com/..."
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                    </div>

                    <div>
                        <label htmlFor="owner-cafe-latitude" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Latitude</label>
                        <input
                            id="owner-cafe-latitude"
                            type="number"
                            required
                            step="any"
                            value={profileForm.data.latitude}
                            onChange={(e) => profileForm.setData('latitude', e.target.value)}
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                    </div>

                    <div>
                        <label htmlFor="owner-cafe-longitude" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Longitude</label>
                        <input
                            id="owner-cafe-longitude"
                            type="number"
                            required
                            step="any"
                            value={profileForm.data.longitude}
                            onChange={(e) => profileForm.setData('longitude', e.target.value)}
                            className="w-full rounded-xl border border-stone-200 px-3.5 py-2.5 text-sm text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />
                    </div>

                    <div className="md:col-span-2">
                        <label htmlFor="owner-cafe-image" className="block text-xs font-semibold text-[#4A4552] mb-1.5">Foto Kafe</label>
                        <p className="mb-3 text-xs text-[#6F6A78]">Pilih JPEG, PNG, atau WebP. Gambar akan diproses sebelum ditampilkan.</p>
                        <div className="grid grid-cols-1 items-start gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                            <input
                                id="owner-cafe-image"
                                ref={imageInputRef}
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                disabled={profileForm.processing}
                                aria-invalid={Boolean(profileForm.errors.image)}
                                aria-describedby={profileForm.errors.image ? 'owner-cafe-image-error' : 'owner-cafe-image-help'}
                                onChange={(event) => {
                                    const file = event.target.files?.[0] ?? null;
                                    if (imagePreviewObjectUrl.current) {
                                        URL.revokeObjectURL(imagePreviewObjectUrl.current);
                                        imagePreviewObjectUrl.current = null;
                                    }
                                    const previewUrl = file ? URL.createObjectURL(file) : null;
                                    imagePreviewObjectUrl.current = previewUrl;
                                    setSelectedImagePreview(previewUrl);
                                    profileForm.setData('image', file);
                                }}
                                className="w-full rounded-xl border border-stone-200 px-3 py-2 text-xs text-stone-700 file:mr-3 file:rounded-lg file:border-0 file:bg-amber-50 file:px-3 file:py-1 file:text-xs file:font-semibold file:text-[#56311F]"
                            />
                            <div id="owner-cafe-image-help" className="space-y-2">
                                {profileForm.data.image_url && (
                                    <input
                                type="text"
                                        aria-label="Alamat gambar tersimpan"
                                        readOnly
                                value={profileForm.data.image_url}
                                        className="w-full rounded-xl border border-stone-200 bg-stone-50 px-3.5 py-2 text-xs text-stone-600"
                                    />
                                )}
                                <p className="text-xs text-stone-500">Alamat gambar lama tetap dipertahankan. Gambar baru harus diunggah melalui form ini.</p>
                            </div>
                        </div>
                        {profileForm.errors.image && <p id="owner-cafe-image-error" role="alert" aria-live="polite" className="mt-2 text-xs text-rose-600">{profileForm.errors.image}</p>}
                        {profileForm.errors.image_url && <p role="alert" aria-live="polite" className="mt-2 text-xs text-rose-600">{profileForm.errors.image_url}</p>}
                        {profileForm.processing && <p role="status" aria-live="polite" className="mt-2 text-xs text-[#6F6A78]">Gambar sedang diperiksa dan diproses…</p>}
                        {(selectedImagePreview || cafeProfile?.image_url || cafeProfile?.image) && (
                            <img
                                src={selectedImagePreview ?? cafeProfile?.image_url ?? cafeProfile?.image}
                                srcSet={selectedImagePreview ? undefined : cafeProfile?.image_srcset || undefined}
                                sizes="192px"
                                alt={`Foto profil ${cafeProfile?.name ?? 'kafe'}`}
                                width={cafeProfile?.image_width ?? undefined}
                                height={cafeProfile?.image_height ?? undefined}
                                className="mt-3 h-36 w-48 rounded-xl border border-stone-200 bg-stone-50 object-cover"
                                onError={(event) => { event.currentTarget.removeAttribute('srcset'); event.currentTarget.classList.add('hidden'); }}
                            />
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap gap-3 pt-2">
                    {[
                        { key: 'is_open', label: 'Sedang Buka (Bisa Order Online)' },
                        { key: 'coworking', label: 'Ramah WFC / Banyak Colokan' },
                        { key: 'long_table', label: 'Ada Long Table' },
                        { key: 'smoking', label: 'Area Smoking' },
                        { key: 'mushola', label: 'Tersedia Mushola' },
                    ].map((opt) => (
                        <label
                            key={opt.key}
                            className={`inline-flex items-center gap-2 rounded-xl border px-3.5 py-2 text-xs font-semibold cursor-pointer transition ${
                                profileForm.data[opt.key]
                                    ? 'border-[#56311F] bg-amber-50/70 text-[#56311F]'
                                    : 'border-stone-200 bg-white text-stone-600'
                            }`}
                        >
                            <input
                                type="checkbox"
                                checked={Boolean(profileForm.data[opt.key])}
                                onChange={(e) => profileForm.setData(opt.key, e.target.checked)}
                                className="rounded border-stone-300 text-[#56311F] focus:ring-[#56311F]"
                            />
                            {opt.label}
                        </label>
                    ))}
                </div>
                    </form>
                    {cafeProfile && <OperatingHoursView operatingHours={operatingHours} notify={notify} />}
                </>
            )}

            {(showMenu || showTables) && (
                <div className={`grid grid-cols-1 gap-6 ${showMenu && showTables ? 'lg:grid-cols-2' : ''}`}>
                    {showMenu && (
                        <section className="rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs space-y-4">
                    <div className="flex items-center justify-between">
                        <div>
                            <h2 className="text-base font-bold text-[#292632] flex items-center gap-2">
                                <UtensilsCrossed className="h-4 w-4 text-[#8D4B00]" />
                                2. Daftar Menu Kafe ({menuItems.length})
                            </h2>
                            <p className="text-xs text-[#6F6A78]">Menu yang ditambahkan akan muncul saat visitor memesan.</p>
                        </div>
                    </div>

                    <form onSubmit={handleAddMenu} className="rounded-2xl border border-stone-200 bg-[#FAF8F5] p-4 space-y-3">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <input
                                type="text"
                                aria-label="Nama menu"
                                required
                                placeholder="Nama menu (mis. V60 Aceh Gayo)"
                                value={menuForm.data.name}
                                onChange={(e) => menuForm.setData('name', e.target.value)}
                                className="rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                            />
                            <input
                                type="number"
                                aria-label="Harga menu dalam Rupiah"
                                required
                                min={0}
                                placeholder="Harga (Rp)"
                                value={menuForm.data.price}
                                onChange={(e) => menuForm.setData('price', e.target.value)}
                                className="rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                            />
                            <select
                                aria-label="Kategori menu"
                                value={menuForm.data.category}
                                onChange={(e) => menuForm.setData('category', e.target.value)}
                                className="rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                            >
                                <option value="Manual Brew">Manual Brew</option>
                                <option value="Espresso & Milk">Espresso &amp; Milk</option>
                                <option value="Cold Coffee">Cold Coffee</option>
                                <option value="Non-Coffee">Non-Coffee</option>
                                <option value="Pastry">Pastry &amp; Makanan</option>
                            </select>
                            <select
                                aria-label="Suhu penyajian menu"
                                value={menuForm.data.serving_temperature}
                                onChange={(e) => menuForm.setData('serving_temperature', e.target.value)}
                                className="rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                            >
                                <option value="hot">Hot</option>
                                <option value="ice">Ice</option>
                                <option value="warm">Warm</option>
                            </select>
                        </div>

                        <input
                            type="text"
                            aria-label="Deskripsi menu atau catatan rasa"
                            placeholder="Deskripsi singkat / tasting notes (opsional)"
                            value={menuForm.data.description}
                            onChange={(e) => menuForm.setData('description', e.target.value)}
                            className="w-full rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                        />

                        <div className="space-y-2">
                            <label htmlFor="owner-menu-image" className="block text-xs font-semibold text-[var(--cf-text-primary)]">
                                Foto menu <span className="font-normal text-[var(--cf-text-secondary)]">(opsional)</span>
                            </label>
                            <input
                                ref={menuImageInputRef}
                                id="owner-menu-image"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                disabled={menuForm.processing}
                                aria-describedby={menuForm.errors.image ? 'owner-menu-image-error' : 'owner-menu-image-help'}
                                aria-invalid={Boolean(menuForm.errors.image)}
                                onChange={(event) => selectMenuImage(event.target.files?.[0] ?? null)}
                                className="block w-full min-w-0 text-xs text-[var(--cf-text-secondary)] file:mr-2 file:rounded-lg file:border-0 file:bg-white file:px-2.5 file:py-1.5 file:font-semibold file:text-[var(--cf-brand-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:opacity-60"
                            />
                            <p id="owner-menu-image-help" className="text-[11px] leading-4 text-[var(--cf-text-secondary)]">
                                JPEG, PNG, atau WebP maksimal 2 MiB. Foto diproses saat menu disimpan.
                            </p>
                            {menuForm.errors.image && <p id="owner-menu-image-error" role="alert" className="text-xs text-[var(--cf-danger)]">{menuForm.errors.image}</p>}
                            {menuImagePreview && (
                                <img
                                    src={menuImagePreview}
                                    alt={`Pratinjau foto untuk menu ${menuForm.data.name || 'baru'}`}
                                    className="aspect-[4/3] w-28 rounded-lg border border-[var(--cf-border)] bg-white object-contain"
                                />
                            )}
                        </div>

                        <div className="flex items-center justify-between gap-2">
                            <label className="inline-flex items-center gap-2 text-xs font-medium text-stone-700 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={menuForm.data.barista_recommendation}
                                    onChange={(e) => menuForm.setData('barista_recommendation', e.target.checked)}
                                    className="rounded border-stone-300 text-[#56311F] focus:ring-[#56311F]"
                                />
                                Rekomendasi Barista
                            </label>
                            <button
                                type="submit"
                                disabled={menuForm.processing}
                                className="inline-flex items-center gap-1.5 rounded-xl bg-[#56311F] px-4 py-2 text-xs font-bold text-white hover:bg-[#432516] disabled:opacity-50 transition"
                            >
                                <Plus className="h-3.5 w-3.5" />
                                {menuForm.processing ? (menuForm.data.image ? 'Memproses foto…' : 'Menyimpan…') : 'Tambah Menu'}
                            </button>
                        </div>
                    </form>

                    {menuItems.length === 0 ? (
                        <div className="rounded-2xl border border-dashed border-stone-200 p-6 text-center text-xs text-stone-500">
                            <Coffee className="mx-auto mb-2 h-6 w-6 text-stone-300" />
                            Belum ada menu tersimpan. Tambahkan menu pertama Anda di atas.
                        </div>
                    ) : (
                        <div className="space-y-2.5 max-h-80 overflow-y-auto pr-1">
                            {menuItems.map((item) => (
                                <div key={item.id} className="flex items-start justify-between gap-3 rounded-2xl border border-stone-200 p-3">
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center gap-2">
                                            <p className="truncate text-xs font-bold text-stone-900">{item.name}</p>
                                            {item.barista_recommendation ? (
                                                <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-900">
                                                    Best Seller
                                                </span>
                                            ) : null}
                                        </div>
                                        <p className="text-[11px] text-stone-500">
                                            {item.category} • Rp {Number(item.price || 0).toLocaleString('id-ID')}
                                        </p>
                                        <MenuItemMediaEditor
                                            item={item}
                                            onUpdated={refreshMenuItems}
                                            notify={notify}
                                        />
                                    </div>
                                    <button
                                        type="button"
                                        disabled={deletingMenuId === item.id}
                                        onClick={() => handleDeleteMenu(item.id)}
                                        className="rounded-lg p-1.5 text-stone-400 hover:bg-rose-50 hover:text-rose-600 transition"
                                        title="Arsipkan menu"
                                        aria-label={`Arsipkan menu ${item.name}`}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                        </section>
                    )}

                    {showTables && (
                        <section className="rounded-3xl border border-[#EFEAE3] bg-white p-6 shadow-xs space-y-4">
                    <div>
                        <h2 className="text-base font-bold text-[#292632] flex items-center gap-2">
                            <Armchair className="h-4 w-4 text-[#8D4B00]" />
                            3. Meja &amp; Zona Duduk ({tablesList.length})
                        </h2>
                        <p className="text-xs text-[#6F6A78]">Meja yang ditambahkan bisa dipilih visitor saat order.</p>
                    </div>

                    <form onSubmit={handleAddTable} className="rounded-2xl border border-stone-200 bg-[#FAF8F5] p-4 space-y-3">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <input
                                type="text"
                                aria-label="Nomor meja"
                                required
                                placeholder="No. Meja (mis. 1)"
                                value={tableForm.data.table_number}
                                onChange={(e) => tableForm.setData('table_number', e.target.value)}
                                className="rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                            />
                            <input
                                type="text"
                                aria-label="Zona meja"
                                required
                                placeholder="Zona (mis. Indoor)"
                                value={tableForm.data.zone_name}
                                onChange={(e) => tableForm.setData('zone_name', e.target.value)}
                                className="rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                            />
                            <input
                                type="number"
                                aria-label="Kapasitas kursi meja"
                                required
                                min={1}
                                max={30}
                                placeholder="Kursi"
                                value={tableForm.data.capacity}
                                onChange={(e) => tableForm.setData('capacity', e.target.value)}
                                className="rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                            />
                        </div>

                        <div className="flex items-center justify-between gap-2">
                            <select
                                aria-label="Status meja tersimpan"
                                value={tableForm.data.status}
                                onChange={(e) => tableForm.setData('status', e.target.value)}
                                className="rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs text-stone-900 focus:border-[#56311F] focus:ring-0"
                            >
                                <option value="available">Tersedia</option>
                                <option value="occupied">Terisi</option>
                            </select>
                            <button
                                type="submit"
                                disabled={tableForm.processing}
                                className="inline-flex items-center gap-1.5 rounded-xl bg-[#56311F] px-4 py-2 text-xs font-bold text-white hover:bg-[#432516] disabled:opacity-50 transition"
                            >
                                <Plus className="h-3.5 w-3.5" />
                                Tambah Meja
                            </button>
                        </div>
                    </form>

                    {tablesList.length === 0 ? (
                        <div className="rounded-2xl border border-dashed border-stone-200 p-6 text-center text-xs text-stone-500">
                            <Armchair className="mx-auto mb-2 h-6 w-6 text-stone-300" />
                            Belum ada meja terdaftar. Tambahkan meja pertama Anda di atas.
                        </div>
                    ) : (
                        <div className="space-y-2.5 max-h-80 overflow-y-auto pr-1">
                            {tablesList.map((table) => (
                                <div key={table.id} className="flex items-center justify-between gap-3 rounded-2xl border border-stone-200 p-3">
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <p className="text-xs font-bold text-stone-900">Meja #{table.table_number}</p>
                                            <span className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-bold ${
                                                table.status === 'occupied'
                                                    ? 'bg-rose-50 text-rose-700'
                                                    : 'bg-emerald-50 text-emerald-700'
                                            }`}>
                                                <CheckCircle2 className="h-3 w-3" />
                                                {table.status === 'occupied' ? 'Terisi' : 'Tersedia'}
                                            </span>
                                        </div>
                                        <p className="text-[11px] text-stone-500">
                                            {table.zone_name} • {table.capacity} Kursi
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        disabled={deletingTableId === table.id}
                                        onClick={() => handleDeleteTable(table.id)}
                                        className="rounded-lg p-1.5 text-stone-400 hover:bg-rose-50 hover:text-rose-600 transition"
                                        title="Hapus meja"
                                        aria-label={`Hapus meja ${table.table_number}`}
                                    >
                                        <Trash2 className="h-4 w-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                        </section>
                    )}
                </div>
            )}

            <OwnerModal
                show={Boolean(pendingDeletion)}
                onClose={() => {
                    if (deletingMenuId === null && deletingTableId === null) {
                        setPendingDeletion(null);
                    }
                }}
                title={pendingDeletion?.type === 'menu' ? 'Arsipkan menu?' : 'Hapus meja?'}
                description={pendingDeletion?.type === 'menu'
                    ? `Menu “${pendingDeletion.name}” akan diarsipkan dan tidak lagi tersedia pada katalog. Histori terkait tetap tersimpan.`
                    : `Catatan ${pendingDeletion?.name ?? 'meja ini'} akan dihapus dari daftar meja.`}
                maxWidth="sm"
            >
                <div className="flex flex-col-reverse gap-2 p-5 sm:flex-row sm:justify-end">
                    <OwnerButton
                        variant="secondary"
                        disabled={deletingMenuId !== null || deletingTableId !== null}
                        onClick={() => setPendingDeletion(null)}
                    >
                        Kembali
                    </OwnerButton>
                    <OwnerButton
                        variant="danger"
                        disabled={deletingMenuId !== null || deletingTableId !== null}
                        onClick={confirmDeletion}
                    >
                        {pendingDeletion?.type === 'menu' ? 'Arsipkan menu' : 'Hapus meja'}
                    </OwnerButton>
                </div>
            </OwnerModal>
        </div>
    );
}
