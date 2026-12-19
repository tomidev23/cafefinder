import { useEffect, useRef, useState } from 'react';
import { ImagePlus, LoaderCircle, Trash2, Upload } from 'lucide-react';
import OwnerButton from '@/Components/Owner/OwnerButton';
import OwnerModal from '@/Components/Owner/OwnerModal';

async function uploadMenuItemImage(menuItemId, file) {
    const formData = new FormData();
    formData.append('image', file);

    const csrfCookie = document.cookie.split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
    const response = await fetch(route('owner.menu.media.store', { id: menuItemId }, false), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            ...(csrfCookie && { 'X-XSRF-TOKEN': decodeURIComponent(csrfCookie) }),
        },
        body: formData,
    });
    const result = await response.json().catch(() => ({}));

    if (!response.ok) {
        const validationMessage = Object.values(result.errors ?? {}).flat()[0];
        const fallback = response.status === 419
            ? 'Sesi berakhir. Muat ulang halaman lalu coba lagi.'
            : response.status === 429
                ? 'Terlalu banyak percobaan. Coba lagi beberapa saat lagi.'
                : 'Foto menu belum dapat diunggah. Coba lagi.';
        throw new Error(validationMessage || result.message || fallback);
    }

    return result;
}

async function removeMenuItemImage(menuItemId) {
    const csrfCookie = document.cookie.split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
    const response = await fetch(route('owner.menu.media.destroy', { id: menuItemId }, false), {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            ...(csrfCookie && { 'X-XSRF-TOKEN': decodeURIComponent(csrfCookie) }),
        },
    });
    const result = await response.json().catch(() => ({}));

    if (!response.ok) {
        const validationMessage = Object.values(result.errors ?? {}).flat()[0];
        const fallback = response.status === 419
            ? 'Sesi berakhir. Muat ulang halaman lalu coba lagi.'
            : response.status === 429
                ? 'Terlalu banyak perubahan. Coba lagi beberapa saat lagi.'
                : 'Referensi foto menu belum dapat dilepas. Coba lagi.';
        throw new Error(validationMessage || result.message || fallback);
    }

    return result;
}

function savedImageForItem(item) {
    if (item.image_managed) {
        return item.image || null;
    }

    return item.image && item.image !== '/images/cafe-placeholder.svg' ? item.image : null;
}

export default function MenuItemMediaEditor({ item, onUpdated, notify }) {
    const [selectedFile, setSelectedFile] = useState(null);
    const [selectedPreviewUrl, setSelectedPreviewUrl] = useState(null);
    const [imageUrl, setImageUrl] = useState(savedImageForItem(item));
    const [imageSrcSet, setImageSrcSet] = useState(item.image_srcset ?? null);
    const [hasManagedImage, setHasManagedImage] = useState(Boolean(item.image_managed));
    const [uploading, setUploading] = useState(false);
    const [removing, setRemoving] = useState(false);
    const [removeDialogOpen, setRemoveDialogOpen] = useState(false);
    const [error, setError] = useState('');
    const fileInputRef = useRef(null);
    const mutationInFlightRef = useRef(false);
    const busy = uploading || removing;

    useEffect(() => {
        setImageUrl(savedImageForItem(item));
        setImageSrcSet(item.image_srcset ?? null);
        setHasManagedImage(Boolean(item.image_managed));
    }, [item.image, item.image_managed, item.image_srcset]);

    useEffect(() => () => {
        if (selectedPreviewUrl) {
            URL.revokeObjectURL(selectedPreviewUrl);
        }
    }, [selectedPreviewUrl]);

    const updateSelection = (file) => {
        setError('');
        setSelectedFile(file);
        setSelectedPreviewUrl(file ? URL.createObjectURL(file) : null);
    };

    const upload = async () => {
        if (!selectedFile || busy || mutationInFlightRef.current) return;

        mutationInFlightRef.current = true;
        setUploading(true);
        setError('');
        try {
            const result = await uploadMenuItemImage(item.id, selectedFile);
            setImageUrl(result.data?.imageUrl ?? null);
            setImageSrcSet(result.data?.imageSrcSet ?? null);
            setHasManagedImage(Boolean(result.data?.imageUrl));
            updateSelection(null);
            if (fileInputRef.current) fileInputRef.current.value = '';
            await onUpdated();
            notify?.(`Foto menu ${item.name} berhasil disimpan.`);
        } catch (failure) {
            setError(failure.message || 'Foto menu belum dapat diunggah. Coba lagi.');
        } finally {
            mutationInFlightRef.current = false;
            setUploading(false);
        }
    };

    const remove = async () => {
        if (busy || mutationInFlightRef.current) return;

        mutationInFlightRef.current = true;
        setRemoving(true);
        setError('');
        try {
            const result = await removeMenuItemImage(item.id);
            setImageUrl(result.data?.imageUrl ?? null);
            setImageSrcSet(null);
            setHasManagedImage(false);
            updateSelection(null);
            if (fileInputRef.current) fileInputRef.current.value = '';
            setRemoveDialogOpen(false);
            await onUpdated();
            notify?.(`Referensi foto menu ${item.name} dilepas. File lama tetap disimpan.`);
        } catch (failure) {
            setError(failure.message || 'Referensi foto menu belum dapat dilepas. Coba lagi.');
        } finally {
            mutationInFlightRef.current = false;
            setRemoving(false);
        }
    };

    return (
        <div className="mt-3 grid min-w-0 gap-3 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface-muted)] p-3 sm:grid-cols-[minmax(0,1fr)_7rem] sm:items-center">
            <div className="min-w-0 space-y-2">
                <label htmlFor={`menu-image-${item.id}`} className="block text-xs font-semibold text-[var(--cf-text-primary)]">
                    Foto menu <span className="font-normal text-[var(--cf-text-secondary)]">(opsional)</span>
                </label>
                <p id={`menu-image-help-${item.id}`} className="text-[11px] leading-4 text-[var(--cf-text-secondary)]">
                    JPEG, PNG, atau WebP; maksimal 2 MiB. Gambar diproses sebelum disimpan.
                </p>
                <input
                    ref={fileInputRef}
                    id={`menu-image-${item.id}`}
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    disabled={busy || item.archived_at !== null}
                    aria-describedby={error ? `menu-image-error-${item.id}` : `menu-image-help-${item.id}`}
                    aria-invalid={Boolean(error)}
                    onChange={(event) => updateSelection(event.target.files?.[0] ?? null)}
                    className="block w-full min-w-0 text-xs text-[var(--cf-text-secondary)] file:mr-2 file:rounded-lg file:border-0 file:bg-[var(--cf-surface)] file:px-2.5 file:py-1.5 file:font-semibold file:text-[var(--cf-brand-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:opacity-60"
                />
                <div className="flex flex-wrap gap-2">
                    <OwnerButton size="sm" icon={uploading ? LoaderCircle : Upload} disabled={!selectedFile || busy || item.archived_at !== null} onClick={upload}>
                        {uploading ? 'Memproses…' : hasManagedImage ? 'Ganti foto' : 'Unggah foto'}
                    </OwnerButton>
                    {hasManagedImage && (
                        <OwnerButton size="sm" variant="danger" icon={Trash2} disabled={busy} onClick={() => setRemoveDialogOpen(true)}>
                            Lepas foto
                        </OwnerButton>
                    )}
                </div>
                {uploading && <p role="status" aria-live="polite" className="text-[11px] text-[var(--cf-text-secondary)]">Foto sedang diperiksa dan diproses…</p>}
                {removing && <p role="status" aria-live="polite" className="text-[11px] text-[var(--cf-text-secondary)]">Referensi foto sedang dilepas…</p>}
                {error && <p id={`menu-image-error-${item.id}`} role="alert" aria-live="assertive" className="text-xs text-[var(--cf-danger)]">{error}</p>}
                {item.archived_at !== null && <p className="text-[11px] text-[var(--cf-text-secondary)]">Menu diarsipkan; foto tidak dapat diubah.</p>}
            </div>

            <div className="grid min-h-24 grid-cols-2 gap-2 sm:grid-cols-1">
                {imageUrl && (
                    <figure className="min-w-0">
                        <div className="relative">
                            <img
                                src={imageUrl}
                                srcSet={imageSrcSet || undefined}
                                sizes="160px"
                                alt={`Foto tersimpan untuk menu ${item.name}`}
                                width={item.image_width || 160}
                                height={item.image_height || 120}
                                loading="lazy"
                                onError={(event) => {
                                    event.currentTarget.hidden = true;
                                    event.currentTarget.removeAttribute('srcset');
                                    event.currentTarget.nextElementSibling?.removeAttribute('hidden');
                                }}
                                className="aspect-[4/3] w-full rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] object-contain"
                            />
                            <div hidden className="absolute inset-0 flex items-center justify-center rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] text-[10px] text-[var(--cf-text-secondary)]">
                                Foto tidak tersedia
                            </div>
                        </div>
                        <figcaption className="mt-1 text-center text-[10px] text-[var(--cf-text-secondary)]">
                            {hasManagedImage ? 'Foto tersimpan' : 'Gambar lama'}
                        </figcaption>
                    </figure>
                )}
                {selectedPreviewUrl ? (
                    <figure className="min-w-0">
                        <img
                            src={selectedPreviewUrl}
                            alt={`Pratinjau foto pilihan untuk menu ${item.name}`}
                            className="aspect-[4/3] w-full rounded-lg border border-dashed border-[var(--cf-border)] bg-[var(--cf-surface)] object-contain"
                        />
                        <figcaption className="mt-1 text-center text-[10px] text-[var(--cf-text-secondary)]">Pratinjau pilihan</figcaption>
                    </figure>
                ) : !imageUrl ? (
                    <div className="col-span-2 flex min-h-24 items-center justify-center rounded-lg border border-dashed border-[var(--cf-border)] text-[var(--cf-text-secondary)] sm:col-span-1">
                        <span className="flex items-center gap-1.5 text-[10px]"><ImagePlus aria-hidden="true" className="h-3.5 w-3.5" /> Belum ada foto</span>
                    </div>
                ) : null}
            </div>

            <OwnerModal
                show={removeDialogOpen}
                onClose={() => { if (!removing) setRemoveDialogOpen(false); }}
                title="Lepas foto menu?"
                description="Referensi foto saat ini akan dilepas. File lama tetap disimpan dan menu tidak dihapus."
                maxWidth="sm"
            >
                <div className="flex flex-wrap justify-end gap-2 p-5">
                    <OwnerButton disabled={removing} onClick={() => setRemoveDialogOpen(false)}>Batal</OwnerButton>
                    <OwnerButton variant="danger" icon={removing ? LoaderCircle : Trash2} disabled={removing} onClick={remove}>
                        {removing ? 'Melepas…' : 'Lepas referensi'}
                    </OwnerButton>
                </div>
            </OwnerModal>
        </div>
    );
}
