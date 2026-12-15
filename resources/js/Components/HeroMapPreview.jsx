import { useCallback, useEffect, useState } from 'react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { AttributionControl, CircleMarker, MapContainer, TileLayer, Tooltip, useMap } from 'react-leaflet';
import { jsonRequest } from '@/utils/jsonRequest';

function ResizeMap() {
    const map = useMap();

    useEffect(() => {
        const timer = window.setTimeout(() => map.invalidateSize(), 200);

        return () => window.clearTimeout(timer);
    }, [map]);

    return null;
}

function MapCameraController({ center, zoom }) {
    const map = useMap();

    useEffect(() => {
        if (center && center[0] != null && center[1] != null) {
            map.flyTo(center, zoom || 14, { duration: 0.8 });
        }
    }, [center, zoom, map]);

    return null;
}

function ViewportMarkers({ filters, selectedId, onStatusChange, onSelectCafe }) {
    const map = useMap();
    const [markers, setMarkers] = useState([]);
    const filterKey = JSON.stringify(filters);

    useEffect(() => {
        let timeoutId;
        let controller;

        const loadMarkers = () => {
            window.clearTimeout(timeoutId);
            controller?.abort();
            timeoutId = window.setTimeout(async () => {
                const bounds = map.getBounds();
                controller = new AbortController();
                const params = {
                    north: bounds.getNorth(),
                    south: bounds.getSouth(),
                    east: bounds.getEast(),
                    west: bounds.getWest(),
                    zoom: map.getZoom(),
                    ...(selectedId ? { selected_id: selectedId } : {}),
                    ...filters,
                };

                try {
                    const response = await jsonRequest('api.v2.cafes.viewport', {
                        params,
                        signal: controller.signal,
                    });

                    if (!controller.signal.aborted) {
                        const nextMarkers = response.data || [];
                        setMarkers(nextMarkers);
                        onStatusChange({ count: nextMarkers.length, limited: Boolean(response.limited), error: '' });
                    }
                } catch (error) {
                    if (!controller.signal.aborted) {
                        onStatusChange({ error: error.message || 'Marker peta belum dapat dimuat.' });
                    }
                }
            }, 250);
        };

        map.on('moveend', loadMarkers);
        map.on('zoomend', loadMarkers);
        loadMarkers();

        return () => {
            window.clearTimeout(timeoutId);
            controller?.abort();
            map.off('moveend', loadMarkers);
            map.off('zoomend', loadMarkers);
        };
    }, [filterKey, filters, map, onStatusChange, selectedId]);

    return (
        <>
            {markers.map((cafe) => (
                <CircleMarker
                    key={cafe.id || `${cafe.lat}-${cafe.lng}`}
                    center={[cafe.lat, cafe.lng]}
                    radius={7}
                    eventHandlers={{ click: () => onSelectCafe?.(cafe) }}
                    pathOptions={{ color: '#ffffff', weight: 2, fillColor: '#78350f', fillOpacity: 1 }}
                >
                    <Tooltip direction="top" offset={[0, -6]}>
                        <span className="text-xs font-bold">{cafe.name}</span>
                    </Tooltip>
                </CircleMarker>
            ))}
        </>
    );
}

export default function HeroMapPreview({
    mapBounds = null,
    center = null,
    zoom = 13,
    selectedCafe = null,
    filters = {},
    userLocation = null,
    retryVersion = 0,
    onSelectCafe,
    onStatusChange,
}) {
    const bounds = Array.isArray(mapBounds) && mapBounds.length === 4
        ? L.latLngBounds([[mapBounds[0], mapBounds[1]], [mapBounds[2], mapBounds[3]]])
        : null;
    const handleStatusChange = useCallback((status) => onStatusChange?.(status), [onStatusChange]);

    if (!bounds) {
        return <div className="h-full min-h-125 w-full bg-stone-900" role="status">Peta belum tersedia.</div>;
    }

    return (
        <MapContainer
            bounds={bounds}
            boundsOptions={{ padding: [40, 40] }}
            zoomControl={false}
            attributionControl={false}
            scrollWheelZoom={false}
            dragging
            doubleClickZoom={false}
            touchZoom
            keyboard={false}
            className="h-full min-h-125 w-full"
            aria-label="Peta sebaran kafe di Batam"
        >
            <ResizeMap />
            {center && <MapCameraController center={center} zoom={zoom} />}
            <TileLayer
                url="https://tile.openstreetmap.org/{z}/{x}/{y}.png"
                attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                maxZoom={19}
            />
            <AttributionControl position="topright" />
            <ViewportMarkers
                key={retryVersion}
                filters={filters}
                selectedId={selectedCafe?.id}
                onSelectCafe={onSelectCafe}
                onStatusChange={handleStatusChange}
            />
            {userLocation?.lat != null && (
                <>
                    <CircleMarker
                        center={[userLocation.lat, userLocation.lng]}
                        radius={18}
                        pathOptions={{ color: '#3b82f6', weight: 1.5, fillColor: '#60a5fa', fillOpacity: 0.25 }}
                    />
                    <CircleMarker
                        center={[userLocation.lat, userLocation.lng]}
                        radius={8}
                        pathOptions={{ color: '#ffffff', weight: 2.5, fillColor: '#2563eb', fillOpacity: 1 }}
                    >
                        <Tooltip permanent direction="top" offset={[0, -8]}>
                            <span className="text-[11px] font-bold text-blue-900">📍 Lokasi Anda</span>
                        </Tooltip>
                    </CircleMarker>
                </>
            )}
        </MapContainer>
    );
}
