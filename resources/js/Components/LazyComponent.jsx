import { Component, lazy, Suspense, useState } from 'react';

class LazyComponentErrorBoundary extends Component {
    state = { hasError: false };

    static getDerivedStateFromError() {
        return { hasError: true };
    }

    handleRetry = () => {
        this.props.onRetry();
    };

    render() {
        if (this.state.hasError) {
            if (typeof this.props.errorFallback === 'function') {
                return this.props.errorFallback(this.handleRetry);
            }

            if (this.props.errorFallback) {
                return this.props.errorFallback;
            }

            return (
                <div role="alert" className="flex min-h-24 items-center justify-center gap-3 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-200">
                    <span>{this.props.errorMessage || 'Bagian ini belum dapat dimuat.'}</span>
                    <button type="button" onClick={this.handleRetry} className="font-semibold underline underline-offset-2">
                        Coba lagi
                    </button>
                </div>
            );
        }

        return this.props.children;
    }
}

export default function LazyComponent({
    load,
    componentProps = {},
    loadingFallback = null,
    errorMessage,
    errorFallback = null,
    children,
}) {
    const [retryKey, setRetryKey] = useState(0);
    const [LoadedComponent, setLoadedComponent] = useState(() => lazy(load));
    const componentChildren = children ?? componentProps.children;
    const forwardedProps = Object.fromEntries(
        Object.entries(componentProps).filter(([key]) => key !== 'children'),
    );
    const retry = () => {
        setLoadedComponent(() => lazy(load));
        setRetryKey((key) => key + 1);
    };

    return (
        <LazyComponentErrorBoundary
            key={retryKey}
            onRetry={retry}
            errorMessage={errorMessage}
            errorFallback={errorFallback}
        >
            <Suspense fallback={loadingFallback || (
                <div role="status" aria-live="polite" className="min-h-24 animate-pulse rounded-xl bg-stone-100 dark:bg-stone-900" />
            )}>
                <LoadedComponent {...forwardedProps}>{componentChildren}</LoadedComponent>
            </Suspense>
        </LazyComponentErrorBoundary>
    );
}
