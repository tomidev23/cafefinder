import { useEffect, useState } from 'react';

export default function Img({
    src,
    srcSet,
    sizes,
    alt,
    className = '',
    fallbackSrc = null,
    width,
    height,
    loading = 'lazy',
    fetchPriority,
}) {
    const [failed, setFailed] = useState(false);
    const [fallbackApplied, setFallbackApplied] = useState(false);
    const [currentSrc, setCurrentSrc] = useState(src);

    useEffect(() => {
        setFailed(false);
        setFallbackApplied(false);
        setCurrentSrc(src);
    }, [src]);

    if (failed || (!src && !fallbackSrc)) {
        return (
            <div
                role="img"
                aria-label={alt}
                className={`bg-linear-to-br from-amber-200 via-amber-500 to-amber-900 ${className}`}
            />
        );
    }

    return (
        <img
            src={currentSrc || fallbackSrc}
            srcSet={fallbackApplied ? undefined : srcSet}
            sizes={sizes}
            alt={alt}
            width={width}
            height={height}
            loading={loading}
            fetchPriority={fetchPriority}
            onError={() => {
                if (fallbackSrc && currentSrc !== fallbackSrc) {
                    setCurrentSrc(fallbackSrc);
                    setFallbackApplied(true);
                    return;
                }

                setFailed(true);
            }}
            className={`object-cover ${className}`}
        />
    );
}
