import { useEffect, useRef, useState } from 'react';
import { ImagePlus, LoaderCircle, Trash2, Upload } from 'lucide-react';
import OwnerButton from '@/Components/Owner/OwnerButton';
import OwnerModal from '@/Components/Owner/OwnerModal';
import { jsonRequest } from '@/utils/jsonRequest';

async function uploadPromotionImage(promotionId, file) {
    const formData = new FormData();
    formData.append('image', file);

    const csrfCookie = document.cookie.split('; ')
        .find((part) => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
    const response = await fetch(route('owner.promotions.media.store', { promotion: promotionId }, false), {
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
                : 'Gambar promosi belum dapat diunggah. Coba lagi.';
        throw new Error(validationMessage || result.message || fallback);
    }

    return result;
}

export default function PromotionMediaEditor({ promotion, onUpdated, notify }) {
    const [selectedFile, setSelectedFile] = useState(null);
    const [selectedPreviewUrl, setSelectedPreviewUrl] = useState(null);
    const [uploading, setUploading] = useState(false);
    const [removing, setRemoving] = useState(false);
    const [removeDialogOpen, setRemoveDialogOpen] = useState(false);
    const [error, setError] = useState('');
    const fileInputRef = useRef(null);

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
        if (!selectedFile || uploading || removing) return;

        setUploading(true);
        setError('');
        try {
            await uploadPromotionImage(promotion.id, selectedFile);
            updateSelection(null);
            if (fileInputRef.current) fileInputRef.current.value = '';
            notify('Gambar promosi berhasil disimpan.');
            await onUpdated();
        } catch (failure) {
            setError(failure.message || 'Gambar promosi belum dapat diunggah. Coba lagi.');
        } finally {
            setUploading(false);
        }
    };

    const remove = async () => {
        if (removing || uploading) return;

        setRemoving(true);
        setError('');
        try {
            await jsonRequest('owner.promotions.media.destroy', {
                method: 'DELETE',
                params: { promotion: promotion.id },
            });
            updateSelection(null);
            if (fileInputRef.current) fileInputRef.current.value = '';
            setRemoveDialogOpen(false);
            notify('Referensi gambar promosi berhasil dihapus. File lama tetap disimpan.');
            await onUpdated();
        } catch (failure) {
            setError(failure.message || 'Referensi gambar belum dapat dihapus. Coba lagi.');
        } finally {
            setRemoving(false);
        }
    };

    const busy = uploading || removing;

    return (
        <div className="mt-4 grid gap-4 rounded-xl border border-[var(--cf-border)] bg-[var(--cf-surface-muted)] p-4 sm:grid-cols-[minmax(0,1fr)_minmax(10rem,14rem)]">
            <div className="min-w-0 space-y-3">
                <div>
                    <label htmlFor={`promotion-image-${promotion.id}`} className="block text-sm font-semibold text-[var(--cf-text-primary)]">
                        Gambar utama promosi <span className="font-normal text-[var(--cf-text-secondary)]">(opsional)</span>
                    </label>
                    <p id={`promotion-image-help-${promotion.id}`} className="mt-1 text-xs leading-5 text-[var(--cf-text-secondary)]">
                    JPEG, PNG, atau WebP maksimal 2 MiB. Gambar diproses sebelum disimpan dan tampil jika promosi memenuhi syarat publik yang berlaku.
                    </p>
                </div>
                <input
                    ref={fileInputRef}
                    id={`promotion-image-${promotion.id}`}
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    disabled={busy}
                    aria-describedby={error ? `promotion-image-error-${promotion.id}` : `promotion-image-help-${promotion.id}`}
                    aria-invalid={Boolean(error)}
                    onChange={(event) => updateSelection(event.target.files?.[0] ?? null)}
                    className="block w-full min-w-0 text-sm text-[var(--cf-text-secondary)] file:mr-3 file:rounded-lg file:border-0 file:bg-[var(--cf-surface)] file:px-3 file:py-2 file:font-semibold file:text-[var(--cf-brand-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] disabled:opacity-60"
                />
                <div className="flex flex-wrap gap-2">
                    <OwnerButton icon={uploading ? LoaderCircle : Upload} disabled={!selectedFile || busy} onClick={upload}>
                        {uploading ? 'Memproses gambar…' : 'Unggah gambar'}
                    </OwnerButton>
                    {promotion.imageUrl && (
                        <OwnerButton
                            variant="danger"
                            icon={Trash2}
                            disabled={busy}
                            onClick={() => setRemoveDialogOpen(true)}
                        >
                            Hapus gambar
                        </OwnerButton>
                    )}
                </div>
                {uploading && <p role="status" aria-live="polite" className="text-xs text-[var(--cf-text-secondary)]">Gambar sedang diperiksa dan diproses…</p>}
                {removing && <p role="status" aria-live="polite" className="text-xs text-[var(--cf-text-secondary)]">Referensi gambar sedang dihapus…</p>}
                {error && <p id={`promotion-image-error-${promotion.id}`} role="alert" aria-live="assertive" className="text-sm text-[var(--cf-danger)]">{error}</p>}
            </div>

            <div className="grid grid-cols-2 gap-3 sm:grid-cols-1">
                {promotion.imageUrl && (
                    <figure className="min-w-0">
                        <img
                            src={promotion.imageUrl}
                            srcSet={promotion.imageSrcSet || undefined}
                            sizes="(max-width: 639px) 100vw, 14rem"
                            alt={`Gambar tersimpan untuk promosi ${promotion.title}`}
                            width={promotion.imageWidth || 320}
                            height={promotion.imageHeight || 200}
                            loading="lazy"
                            className="aspect-[16/10] w-full rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] object-cover"
                        />
                        <figcaption className="mt-1 text-xs text-[var(--cf-text-secondary)]">Gambar tersimpan</figcaption>
                    </figure>
                )}
                {selectedPreviewUrl ? (
                    <figure className="min-w-0">
                        <img
                            src={selectedPreviewUrl}
                            alt={`Pratinjau gambar pilihan untuk promosi ${promotion.title}`}
                            className="aspect-[16/10] w-full rounded-lg border border-dashed border-[var(--cf-border)] bg-[var(--cf-surface)] object-cover"
                        />
                        <figcaption className="mt-1 text-xs text-[var(--cf-text-secondary)]">Pratinjau pilihan</figcaption>
                    </figure>
                ) : !promotion.imageUrl ? (
                    <div className="flex min-h-28 items-center justify-center rounded-lg border border-dashed border-[var(--cf-border)] text-[var(--cf-text-secondary)]">
                        <span className="flex items-center gap-2 text-xs"><ImagePlus aria-hidden="true" className="h-4 w-4" /> Belum ada gambar</span>
                    </div>
                ) : null}
            </div>

            <OwnerModal
                show={removeDialogOpen}
                onClose={() => { if (!removing) setRemoveDialogOpen(false); }}
                title="Hapus gambar promosi?"
                description="Referensi gambar aktif akan dilepas. File tersimpan tidak dihapus dan histori promosi tetap dipertahankan."
                maxWidth="sm"
            >
                <div className="flex flex-wrap justify-end gap-2 p-5">
                    <OwnerButton disabled={removing} onClick={() => setRemoveDialogOpen(false)}>Batal</OwnerButton>
                    <OwnerButton variant="danger" icon={removing ? LoaderCircle : Trash2} disabled={removing} onClick={remove}>
                        {removing ? 'Menghapus…' : 'Hapus referensi'}
                    </OwnerButton>
                </div>
            </OwnerModal>
        </div>
    );
}
