import { Dialog, DialogBackdrop, DialogPanel, DialogTitle } from '@headlessui/react';
import { X } from 'lucide-react';

const maxWidthClasses = {
    md: 'max-w-md',
    lg: 'max-w-lg',
    xl: 'max-w-xl',
    '2xl': 'max-w-2xl',
};

export default function VisitorDialog({
    isOpen,
    onClose,
    title,
    eyebrow,
    subtitle,
    maxWidth = 'xl',
    closeDisabled = false,
    closeLabel = 'Tutup dialog',
    children,
}) {
    const close = () => {
        if (!closeDisabled) {
            onClose?.();
        }
    };

    return (
        <Dialog open={isOpen} onClose={close} className="relative z-[100]">
            <DialogBackdrop className="fixed inset-0 bg-stone-950/60" />
            <div className="fixed inset-0 overflow-y-auto p-3 sm:p-5">
                <div className="flex min-h-full items-center justify-center">
                    <DialogPanel
                        tabIndex={-1}
                        className={`cf-card-surface my-3 flex max-h-[calc(100dvh-1.5rem)] w-full ${maxWidthClasses[maxWidth] || maxWidthClasses.xl} flex-col overflow-hidden bg-white outline-none sm:my-5 sm:max-h-[calc(100dvh-2.5rem)]`}
                    >
                        <header className="flex shrink-0 items-start justify-between gap-4 border-b border-stone-200 bg-[#FAF8F5] px-4 py-4 sm:px-6">
                            <div className="min-w-0">
                                {eyebrow && <p className="text-xs font-bold uppercase tracking-wider text-amber-900">{eyebrow}</p>}
                                <DialogTitle className="mt-1 break-words text-lg font-bold text-stone-900 sm:text-xl">
                                    {title}
                                </DialogTitle>
                                {subtitle && <p className="mt-1 text-sm text-stone-600">{subtitle}</p>}
                            </div>
                            <button
                                type="button"
                                onClick={close}
                                disabled={closeDisabled}
                                aria-label={closeLabel}
                                className="inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-full text-stone-600 hover:bg-stone-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                <X aria-hidden="true" className="h-5 w-5" />
                            </button>
                        </header>
                        {children}
                    </DialogPanel>
                </div>
            </div>
        </Dialog>
    );
}
