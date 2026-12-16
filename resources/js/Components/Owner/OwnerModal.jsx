import {
    Dialog,
    DialogPanel,
    DialogTitle,
    Transition,
    TransitionChild,
} from '@headlessui/react';
import { X } from 'lucide-react';

const widths = {
    sm: 'sm:max-w-sm',
    md: 'sm:max-w-md',
    lg: 'sm:max-w-lg',
    xl: 'sm:max-w-xl',
    '2xl': 'sm:max-w-2xl',
};

export default function OwnerModal({
    show,
    onClose,
    title,
    description,
    children,
    maxWidth = 'lg',
}) {
    return (
        <Transition show={show} leave="duration-150">
            <Dialog
                as="div"
                className="relative z-60"
                onClose={onClose}
                aria-label={title}
                aria-describedby={description ? 'owner-dialog-description' : undefined}
            >
                <TransitionChild
                    enter="ease-out duration-200"
                    enterFrom="opacity-0"
                    enterTo="opacity-100"
                    leave="ease-in duration-150"
                    leaveFrom="opacity-100"
                    leaveTo="opacity-0"
                >
                    <div className="fixed inset-0 bg-[#1C160F]/45 backdrop-blur-[2px]" />
                </TransitionChild>

                <div className="fixed inset-0 overflow-y-auto p-4 sm:p-6">
                    <div className="flex min-h-full items-center justify-center">
                        <TransitionChild
                            enter="ease-out duration-200"
                            enterFrom="translate-y-2 opacity-0 sm:scale-95"
                            enterTo="translate-y-0 opacity-100 sm:scale-100"
                            leave="ease-in duration-150"
                            leaveFrom="translate-y-0 opacity-100 sm:scale-100"
                            leaveTo="translate-y-2 opacity-0 sm:scale-95"
                        >
                            <DialogPanel
                                className={`w-full max-h-[calc(100dvh-2rem)] overflow-y-auto rounded-2xl border border-[var(--cf-border)] bg-[var(--cf-surface)] shadow-2xl shadow-[#241A10]/20 transition ${widths[maxWidth]}`}
                            >
                                <div className="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-[var(--cf-border)] bg-[var(--cf-surface)] px-5 py-4">
                                    <div>
                                        <DialogTitle className="text-[17px] font-semibold tracking-[-0.02em] text-[var(--cf-text-primary)]">
                                            {title}
                                        </DialogTitle>
                                        {description && (
                                            <p id="owner-dialog-description" className="mt-1 text-[11.5px] leading-5 text-[var(--cf-text-secondary)]">
                                                {description}
                                            </p>
                                        )}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={onClose}
                                        aria-label="Tutup dialog"
                                        className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-[var(--cf-text-secondary)] transition hover:bg-[var(--cf-surface-muted)] hover:text-[var(--cf-text-primary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                                    >
                                        <X aria-hidden="true" className="h-4 w-4" />
                                    </button>
                                </div>

                                {children}
                            </DialogPanel>
                        </TransitionChild>
                    </div>
                </div>
            </Dialog>
        </Transition>
    );
}
