@props([
    'previewTowerId' => null,
])

@push('head')
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
@endpush
@push('scripts')
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script>
        (function () {
            const latInput = document.getElementById('latitude');
            const lngInput = document.getElementById('longitude');
            const gpsButton = document.getElementById('use-gps');
            const gpsLabel = gpsButton.querySelector('[data-gps-label]');
            const gpsStatus = document.getElementById('gps-status');
            const sourceInput = document.getElementById('location_source');
            const accuracyInput = document.getElementById('location_accuracy_m');
            const GPS_SECONDS = 30;
            const GPS_ENOUGH_METERS = 5;
            const GPS_GOOD_METERS = @json(\App\Support\TowerLocation::GOOD_ACCURACY_METERS);
            const GPS_ADJUST_METERS = 50;
            let gpsPoint = null;
            let gpsAccuracy = null;
            let accuracyCircle = null;
            const defaultLabel = gpsLabel.textContent;
            const previewUrl = @json(route('towers.location-preview'));
            const exceptTowerId = @json($previewTowerId);
            const proximityMessages = {
                locating: @json(__('app.towers.proximity_loading')),
                fromMap: @json(__('app.towers.proximity_from_map')),
                nearbyNone: @json(__('app.towers.nearby.none', ['radius' => number_format(\App\Support\TowerProximity::NEARBY_RADIUS_METERS)])),
            };
            const messages = {
                locating: @json(__('app.towers.locating')),
                reading: @json(__('app.towers.gps_reading')),
                useThis: @json(__('app.towers.gps_use_this')),
                good: @json(__('app.towers.gps_good')),
                weak: @json(__('app.towers.gps_weak')),
                denied: @json(__('app.towers.gps_denied')),
                unavailable: @json(__('app.towers.gps_unavailable')),
                timeout: @json(__('app.towers.gps_timeout')),
                unsupported: @json(__('app.towers.gps_unsupported')),
            };

            const nearbyAutoEl = document.getElementById('proximity-nearby-auto');

            let previewTimer = null;
            let previewRequest = 0;

            const mapLabels = {
                street: @json(__('app.towers.map_street')),
                satellite: @json(__('app.towers.map_satellite')),
                bigger: @json(__('app.towers.map_bigger')),
                smaller: @json(__('app.towers.map_smaller')),
                noLocation: @json(__('app.towers.no_location_yet')),
            };

            // New towers start without a location, so nothing is saved on a default spot by mistake.
            const startLat = parseFloat(latInput.value);
            const startLng = parseFloat(lngInput.value);
            const hasStart = latInput.value !== '' && lngInput.value !== '' && Number.isFinite(startLat) && Number.isFinite(startLng);

            const map = L.map('picker-map').setView(hasStart ? [startLat, startLng] : [9.75, 45.4], hasStart ? 15 : 6);
            const streetLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
            // shortcut: outside Hargeisa Esri has no pictures past zoom 17, so enlarge those; raise it when coverage improves.
            const satelliteLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxNativeZoom: 17, maxZoom: 19, attribution: 'Imagery &copy; Esri' });
            L.control.layers({ [mapLabels.street]: streetLayer, [mapLabels.satellite]: satelliteLayer }, null, { collapsed: false, position: 'topright' }).addTo(map);
            map.getContainer().style.cursor = 'crosshair';
            // The page can still be laying out when the map starts; a wrong size puts the pin off-centre.
            new ResizeObserver(() => map.invalidateSize()).observe(map.getContainer());

            const SizeControl = L.Control.extend({
                options: { position: 'bottomleft' },
                onAdd() {
                    const button = L.DomUtil.create('button', 'bg-white text-gray-800 text-xs font-semibold px-3 py-2 rounded-lg shadow border border-gray-300');
                    button.type = 'button';
                    button.textContent = mapLabels.bigger;
                    L.DomEvent.disableClickPropagation(button);
                    let large = false;
                    const container = map.getContainer();
                    const normalHeight = container.style.height;
                    button.addEventListener('click', () => {
                        large = ! large;
                        container.style.height = large ? '75vh' : normalHeight;
                        button.textContent = large ? mapLabels.smaller : mapLabels.bigger;
                        setTimeout(() => {
                            map.invalidateSize();
                            if (marker) {
                                map.panTo(marker.getLatLng());
                            }
                        }, 50);
                        if (large) {
                            container.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                    });

                    return button;
                },
            });
            new SizeControl().addTo(map);

            let marker = null;

            function placeMarker(ll) {
                if (! marker) {
                    marker = L.marker(ll, { draggable: true }).addTo(map);
                    marker.on('dragend', () => {
                        const dragged = marker.getLatLng();
                        moveByHand(dragged, 'map', map.getZoom());
                    });
                } else {
                    marker.setLatLng(ll);
                }
            }

            if (hasStart) {
                placeMarker([startLat, startLng]);
            }

            function applyAmenity(prefix, match) {
                const nameEl = document.getElementById(`nearest_${prefix}_name`);
                const distEl = document.getElementById(`nearest_${prefix}_m`);
                const hintEl = document.getElementById(`proximity-${prefix}-map-hint`);

                if (! nameEl || ! distEl) {
                    return;
                }

                if (match && match.distance_m !== null && match.distance_m !== undefined) {
                    if (match.name) {
                        nameEl.value = match.name;
                    }

                    distEl.value = match.distance_m;
                    hintEl?.classList.remove('hidden');
                } else {
                    nameEl.value = '';
                    distEl.value = '';
                    hintEl?.classList.add('hidden');
                }
            }

            function renderNearbyTowers(towers) {
                if (! nearbyAutoEl) {
                    return;
                }

                if (! towers || towers.length === 0) {
                    nearbyAutoEl.innerHTML = `<p id="proximity-nearby-empty" class="text-gray-500">${proximityMessages.nearbyNone}</p>`;
                    return;
                }

                nearbyAutoEl.innerHTML = '<ul class="space-y-1"></ul>';
                const list = nearbyAutoEl.querySelector('ul');

                towers.forEach((tower) => {
                    const item = document.createElement('li');
                    // Names are user-entered: build as text nodes, never as HTML.
                    const link = document.createElement('a');
                    link.href = tower.url;
                    link.className = 'text-brand hover:underline';
                    link.textContent = tower.name;
                    const meta = document.createElement('span');
                    meta.className = 'text-gray-500';
                    meta.textContent = `— ${tower.operator} (${Number(tower.distance_m).toLocaleString()} m)`;
                    item.append(link, ' ', meta);
                    list.appendChild(item);
                });
            }

            function setProximityLoading() {
                ['school', 'hospital', 'house'].forEach((prefix) => {
                    document.getElementById(`proximity-${prefix}-map-hint`)?.classList.add('hidden');
                });

                if (nearbyAutoEl) {
                    nearbyAutoEl.innerHTML = `<p class="text-gray-500">${proximityMessages.locating}</p>`;
                }
            }

            async function refreshLocationPreview() {
                const latitude = parseFloat(latInput.value);
                const longitude = parseFloat(lngInput.value);

                if (! Number.isFinite(latitude) || ! Number.isFinite(longitude)) {
                    return;
                }

                const requestId = ++previewRequest;
                setProximityLoading();

                const params = new URLSearchParams({
                    latitude: latitude.toString(),
                    longitude: longitude.toString(),
                });

                if (exceptTowerId) {
                    params.set('except_tower_id', exceptTowerId);
                }

                try {
                    const response = await fetch(`${previewUrl}?${params.toString()}`, {
                        headers: { Accept: 'application/json' },
                    });

                    if (! response.ok || requestId !== previewRequest) {
                        return;
                    }

                    const data = await response.json();

                    if (requestId !== previewRequest) {
                        return;
                    }

                    applyAmenity('school', data.school);
                    applyAmenity('hospital', data.hospital);
                    applyAmenity('house', data.house);
                    renderNearbyTowers(data.nearby_towers || []);
                } catch (error) {
                    if (requestId !== previewRequest) {
                        return;
                    }

                    renderNearbyTowers([]);
                }
            }

            function scheduleLocationPreview() {
                clearTimeout(previewTimer);
                previewTimer = setTimeout(refreshLocationPreview, 450);
            }

            function notifyLocationChange() {
                scheduleLocationPreview();
                window.dispatchEvent(new CustomEvent('tower-location-updated'));
            }

            function setLocation(nextLat, nextLng, zoom = 16) {
                const ll = L.latLng(nextLat, nextLng);
                latInput.value = ll.lat.toFixed(7);
                lngInput.value = ll.lng.toFixed(7);
                placeMarker(ll);
                map.setView(ll, zoom);
                if (gpsStatus.textContent === mapLabels.noLocation) {
                    gpsStatus.classList.add('hidden');
                }
                notifyLocationChange();
            }

            function showGpsStatus(text, isError = false) {
                gpsStatus.textContent = text;
                gpsStatus.classList.remove('hidden', 'text-gray-500', 'text-red-600', 'text-brand');
                gpsStatus.classList.add(isError ? 'text-red-600' : 'text-brand');
            }

            map.on('click', (e) => moveByHand(e.latlng, 'map', Math.max(map.getZoom(), 14)));

            ['change', 'input'].forEach((evt) => {
                latInput.addEventListener(evt, moveFromInputs);
                lngInput.addEventListener(evt, moveFromInputs);
            });

            function moveFromInputs() {
                const nextLat = parseFloat(latInput.value);
                const nextLng = parseFloat(lngInput.value);
                if (Number.isFinite(nextLat) && Number.isFinite(nextLng)) {
                    moveByHand(L.latLng(nextLat, nextLng), 'typed');
                    placeMarker([nextLat, nextLng]);
                    map.panTo([nextLat, nextLng]);
                    notifyLocationChange();
                }
            }

            // Phones start with a rough fix and improve, so keep the best reading of up to 30 seconds.
            let stopGps = null;

            function readGps() {
                let best = null;
                let secondsLeft = GPS_SECONDS;
                let failure = messages.timeout;

                const showButton = () => {
                    gpsLabel.textContent = `${best ? messages.useThis : messages.locating} (${secondsLeft})`;
                };

                const watch = navigator.geolocation.watchPosition(
                    ({ coords }) => {
                        if (best && coords.accuracy >= best.accuracy) {
                            return;
                        }
                        best = coords;
                        showGpsStatus(messages.reading.replace(':meters', Math.ceil(best.accuracy)));
                        showButton();
                        if (best.accuracy <= GPS_ENOUGH_METERS) {
                            stopGps(true);
                        }
                    },
                    (error) => {
                        failure = { 1: messages.denied, 2: messages.unavailable }[error.code] || messages.timeout;
                        if (error.code === 1) {
                            stopGps(true);
                        }
                    },
                    { enableHighAccuracy: true, maximumAge: 0 }
                );

                const timer = setInterval(() => {
                    secondsLeft -= 1;
                    showButton();
                    if (secondsLeft <= 0) {
                        stopGps(true);
                    }
                }, 1000);

                stopGps = (useReading) => {
                    navigator.geolocation.clearWatch(watch);
                    clearInterval(timer);
                    stopGps = null;
                    gpsLabel.textContent = defaultLabel;

                    if (! useReading) {
                        gpsStatus.classList.add('hidden');
                    } else if (best) {
                        useGpsReading(best);
                    } else {
                        showGpsStatus(failure, true);
                    }
                };

                showGpsStatus(messages.locating);
                showButton();
            }

            function useGpsReading({ latitude, longitude, accuracy }) {
                const meters = Math.ceil(accuracy);

                gpsPoint = L.latLng(latitude, longitude);
                gpsAccuracy = meters;
                accuracyCircle?.remove();
                accuracyCircle = L.circle(gpsPoint, { radius: accuracy, weight: 1, interactive: false }).addTo(map);
                map.removeLayer(streetLayer);
                map.addLayer(satelliteLayer);
                setLocation(latitude, longitude, meters > 100 ? 15 : 18);
                setSource('gps', meters);

                const good = meters <= GPS_GOOD_METERS;
                showGpsStatus((good ? messages.good : messages.weak).replace(':meters', meters), ! good);
            }

            function setSource(source, meters = '') {
                sourceInput.value = source;
                accuracyInput.value = meters;
            }

            // A small move after a GPS reading corrects it; a big one replaces it.
            function moveByHand(latlng, source, zoom) {
                stopGps?.(false);

                if (gpsPoint && gpsPoint.distanceTo(latlng) <= Math.max(GPS_ADJUST_METERS, gpsAccuracy)) {
                    setSource('gps_adjusted', gpsAccuracy);
                } else {
                    gpsPoint = null;
                    accuracyCircle?.remove();
                    setSource(source);
                    gpsStatus.classList.add('hidden');
                }

                if (zoom) {
                    setLocation(latlng.lat, latlng.lng, zoom);
                }
            }

            gpsButton.addEventListener('click', () => {
                if (stopGps) {
                    stopGps(true);
                } else if (navigator.geolocation) {
                    readGps();
                } else {
                    showGpsStatus(messages.unsupported, true);
                }
            });

            if (hasStart) {
                scheduleLocationPreview();
            } else {
                gpsStatus.textContent = mapLabels.noLocation;
                gpsStatus.classList.remove('hidden');
            }

            window.addEventListener('geography-map-focus', (event) => {
                const bounds = event.detail && event.detail.bounds;
                if (! bounds || bounds.south == null || bounds.west == null || bounds.north == null || bounds.east == null) {
                    return;
                }
                map.fitBounds(
                    [[bounds.south, bounds.west], [bounds.north, bounds.east]],
                    {
                        padding: [28, 28],
                        maxZoom: event.detail.maxZoom || 12,
                        animate: true,
                    }
                );
                setTimeout(() => map.invalidateSize(), 150);
            });
        })();
    </script>
@endpush
