const variants = {
    primary:
        'bg-[var(--cf-brand-secondary)] text-white shadow-sm hover:bg-[var(--cf-brand-secondary-hover)] active:bg-[#623300]',
    secondary:
        'border border-[var(--cf-border)] bg-[var(--cf-surface)] text-[var(--cf-text-primary)] shadow-sm hover:bg-[var(--cf-surface-muted)]',
    soft: 'border border-[#E8D7C8] bg-[#F7EDE4] text-[var(--cf-brand-primary)] hover:bg-[#F1E3D6]',
    ghost: 'text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] hover:text-[var(--cf-text-primary)]',
    danger:
        'border border-[#F4D6D2] bg-[#FFF4F2] text-[#B42318] hover:bg-[#FFE9E5]',
};

const sizes = {
    sm: 'h-8 gap-1.5 px-2.5 text-[10.5px]',
    md: 'h-9 gap-1.5 px-3.5 text-[11.5px]',
    lg: 'h-10 gap-2 px-4 text-[12px]',
};

export default function OwnerButton({
    variant = 'secondary',
    size = 'md',
    icon: Icon,
    className = '',
    children,
    type = 'button',
    ...props
}) {
    return (
        <button
            type={type}
            className={`inline-flex shrink-0 items-center justify-center rounded-lg font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:opacity-50 ${variants[variant]} ${sizes[size]} ${className}`}
            {...props}
        >
            {Icon && <Icon aria-hidden="true" className="h-3.5 w-3.5" />}
            {children}
        </button>
    );
}
