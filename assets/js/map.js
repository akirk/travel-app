(function() {
    function RouteMap(root, data) {
        if (root.dataset.mapInitialized) { return; }
        root.dataset.mapInitialized = '1';
        var entries = data.entries || [];
        var seeded = data.seeded || {};
        var i18n = data.i18n || {};
        var demoMode = Boolean(data.demoMode);
        var ajax = data.ajax || {};
        var status = root.querySelector('[data-map-status]');
        var mapNode = root.querySelector('[data-map-canvas]');
        // Nominatim allows one lookup per second, so a fresh itinerary takes a while. What it
        // answers does not change, so coordinates are kept both in this browser and, through
        // admin-ajax, on each itinerary item, and the route is drawn as waypoints arrive.
        var CACHE_KEY = 'travel-app-geocode-v2';
        var PICK_KEY = 'travel-app-geocode-picks-v1';
        var CACHE_TTL = 30 * 24 * 60 * 60 * 1000;
        var MISS_TTL = 24 * 60 * 60 * 1000;
        var LOOKUP_DELAY = 1100;
        var CANDIDATES = 5;
        var OUTLIER_KM = 300;
        var OVERRIDE_RATIO = 0.5;
        var BOX_PADDING = 1.5;
        var loadButton = root.querySelector('[data-map-load]');
        var consent = root.querySelector('[data-map-consent]');
        var fullscreenButton = root.querySelector('[data-map-fullscreen]');
        var expanded = false;
        var inertSiblings = [];
        function setOutsideInert(active) {
            if (!active) {
                inertSiblings.forEach(function(sibling) {
                    sibling.inert = false;
                });
                inertSiblings = [];
                return;
            }
            var node = root;
            while (node && node.parentElement && node !== document.body) {
                var children = node.parentElement.children || [];
                for (var i = 0; i < children.length; i++) {
                    var sibling = children[i];
                    if (sibling !== node && !sibling.inert) {
                        sibling.inert = true;
                        inertSiblings.push(sibling);
                    }
                }
                node = node.parentElement;
            }
        }
        function setExpanded(value) {
            expanded = value;
            root.classList.toggle('is-fullscreen', expanded);
            document.body.classList.toggle('has-route-map-fullscreen', expanded);
            if (expanded) {
                root.setAttribute('role', 'dialog');
                root.setAttribute('aria-modal', 'true');
            } else {
                root.removeAttribute('role');
                root.removeAttribute('aria-modal');
            }
            setOutsideInert(expanded);
            fullscreenButton.setAttribute('aria-pressed', String(expanded));
            var label = expanded ? fullscreenButton.dataset.collapseLabel : fullscreenButton.dataset.expandLabel;
            fullscreenButton.setAttribute('aria-label', label);
            fullscreenButton.title = label;
            root.dispatchEvent(new Event('route-map-resize'));
            fullscreenButton.focus();
        }
        if (fullscreenButton) {
            fullscreenButton.addEventListener('click', function() { setExpanded(!expanded); });
            document.addEventListener('keydown', function(event) {
                if (expanded && event.key === 'Escape') {
                    setExpanded(false);
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            });
        }

        function getScrollBehavior() {
            return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
        }

        // Reuse the WordPress admin color scheme tones exposed as CSS custom properties.
        function appColor(token, fallback) {
            var value = getComputedStyle(root).getPropertyValue(token).trim();

            return value || fallback;
        }

        function beginRouteMap() {
            if (consent) {
                consent.hidden = true;
            }

            function setStatus(message) {
                if (status) {
                    status.textContent = message || '';
                }
            }

            function format(template, values) {
                var index = 0;

                return String(template).replace(/%(?:(\d+)\$)?s/g, function(match, position) {
                    return String(values[position ? position - 1 : index++]);
                });
            }

            if (!mapNode || typeof L === 'undefined') {
                setStatus(i18n.library);
                return;
            }

            var wrapControl = root.querySelector('[data-map-wrap]');
            var wrapValue = root.querySelector('[data-map-wrap-value]');
            var wrapKey = data.tripId ? 'travel-app-map-wrap-v1-' + data.tripId : null;
            var savedWrap = wrapKey ? readStore(wrapKey) : {};
            var wrapCenter = typeof savedWrap.center === 'number' && isFinite(savedWrap.center)
                && savedWrap.center >= -180 && savedWrap.center <= 180 ? savedWrap.center : 0;
            var west = wrapCenter - 180;
            var east = wrapCenter + 180;
            function updateWrapLabel() {
                var longitude = ((east + 180) % 360 + 360) % 360 - 180;
                var label = Math.abs(longitude) + '°' + (Math.abs(longitude) === 180 || longitude === 0
                    ? '' : (longitude > 0 ? ' E' : ' W'));
                wrapValue.textContent = label;
                wrapControl.setAttribute('aria-valuetext', label);
            }
            var map = L.map(mapNode, {
                maxBounds: [[-85.05112878, west], [85.05112878, east]],
                maxBoundsViscosity: 1,
                zoomSnap: 0.01,
                zoomAnimation: false
            });
            // Keep the single world wide enough to fill the canvas, including on resize.
            function updateMinimumZoom() {
                var width = map.getSize().x;
                if (width > 0) {
                    map.setMinZoom(Math.ceil(Math.log2(width / 256) * 100) / 100);
                }
            }
            updateMinimumZoom();
            map.on('resize', updateMinimumZoom);
            root.addEventListener('route-map-resize', function() { map.invalidateSize(); });
            // The canvas also shrinks when the playback bar appears next to it.
            if (window.ResizeObserver) {
                new ResizeObserver(function() { map.invalidateSize({ pan: false }); }).observe(mapNode);
            }
            // Tiles may cross the usual date line, but clip them to exactly one world.
            // Unlike tile bounds alone, this also clips a tile at a wrap point inside it.
            var worldPane = map.createPane('route-world');
            worldPane.style.zIndex = '200';
            function clipWorld() {
                var left = map.latLngToLayerPoint([0, west]).x;
                var right = map.latLngToLayerPoint([0, east]).x;
                worldPane.style.clipPath = 'polygon(' + left + 'px -100000px, ' + right
                    + 'px -100000px, ' + right + 'px 100000px, ' + left + 'px 100000px)';
            }
            map.on('move zoom resize', clipWorld);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                pane: 'route-world',
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
            }).addTo(map);

            map.setView([20, wrapCenter], 2);

            if (entries.length < 2) {
                setStatus(i18n.too_few);
                return;
            }

            if (wrapControl) {
                wrapControl.value = String(wrapCenter);
                updateWrapLabel();
                wrapControl.disabled = false;
                wrapControl.closest('label').hidden = false;
                wrapControl.addEventListener('input', function() {
                    var center = Number(wrapControl.value);
                    west = center - 180;
                    east = center + 180;
                    updateWrapLabel();
                    if (wrapKey) {
                        writeStore(wrapKey, { center: center });
                    }
                    var view = map.getCenter();
                    var halfWidth = (map.getBounds().getEast() - map.getBounds().getWest()) / 2;
                    autoMove(function() {
                        map.stop();
                        map.setMaxBounds(null);
                        // Only shift horizontally if the new world edges require it.
                        map.setView([view.lat, Math.max(west + halfWidth, Math.min(east - halfWidth, view.lng))],
                            map.getZoom(), { animate: false, reset: true });
                        map.setMaxBounds([[-85.05112878, west], [85.05112878, east]]);
                    });
                    userMoved = true;
                    renderRoute(true);
                    clipWorld();
                });
            }

            // Itinerary text arrives HTML-escaped, so an entity that is already there is left
            // alone - esc_html() does not double encode either.
            function escapeHtml(value) {
                return String(value || '')
                    .replace(/&(?![a-zA-Z][a-zA-Z0-9]{0,30};|#[0-9]{1,7};|#x[0-9a-fA-F]{1,6};)/g, '&amp;')
                    .replace(/[<>"']/g, function(character) {
                        return {
                            '<': '&lt;',
                            '>': '&gt;',
                            '"': '&quot;',
                            "'": '&#039;'
                        }[character];
                    });
            }

            function maskAttrName(type, key) {
                key = String(key || '').toLowerCase().replace(/[^a-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '');
                return 'data-' + type + (key ? '-' + key : '');
            }

            function maskAttr(type, key) {
                return ' ' + maskAttrName(type, key);
            }

            function setMaskAttr(node, type, key) {
                node.setAttribute(maskAttrName(type, key), '');
            }

            function createPlaybackIcon(kind) {
                var svgNs = 'http://www.w3.org/2000/svg';
                var svg = document.createElementNS(svgNs, 'svg');
                svg.setAttribute('class', 'playback-icon');
                svg.setAttribute('viewBox', '0 0 12 12');
                svg.setAttribute('aria-hidden', 'true');
                svg.setAttribute('focusable', 'false');

                if (kind === 'pause') {
                    [2.4, 6.9].forEach(function(x) {
                        var rect = document.createElementNS(svgNs, 'rect');
                        rect.setAttribute('x', String(x));
                        rect.setAttribute('y', '1.5');
                        rect.setAttribute('width', '2.7');
                        rect.setAttribute('height', '9');
                        rect.setAttribute('fill', 'currentColor');
                        svg.appendChild(rect);
                    });
                    return svg;
                }

                var path = document.createElementNS(svgNs, 'path');
                path.setAttribute('d', 'M2.6 1.4 10.2 6l-7.6 4.6Z');
                path.setAttribute('fill', 'currentColor');
                svg.appendChild(path);
                return svg;
            }

            function wait(milliseconds) {
                return new Promise(function(resolve) {
                    window.setTimeout(resolve, milliseconds);
                });
            }

            function readStore(key) {
                try {
                    return JSON.parse(window.localStorage.getItem(key)) || {};
                } catch (error) {
                    return {};
                }
            }

            function writeStore(key, value) {
                try {
                    window.localStorage.setItem(key, JSON.stringify(value));
                } catch (error) {
                    // Storage being full or unavailable only costs us the lookups next time.
                }
            }

            // Returns the cached candidate list, an empty list for a location known not to exist,
            // or undefined when the location still has to be looked up.
            function cachedCandidates(cache, location) {
                var record = cache[location];

                if (!record || !record.time || !record.candidates) {
                    return undefined;
                }

                if (Date.now() - record.time > (record.candidates.length ? CACHE_TTL : MISS_TTL)) {
                    return undefined;
                }

                return record.candidates;
            }

            // Nominatim rejects a hotel or venue name it does not know, so fall back to the
            // increasingly generic parts of the location, but never to a bare country name.
            function queryVariants(location) {
                var variants = [];
                var parts = String(location).split(',').map(function(part) {
                    return part.trim();
                }).filter(Boolean);

                function add(value) {
                    value = String(value || '').replace(/\s+/g, ' ').trim();

                    if (value.length > 2 && -1 === variants.indexOf(value)) {
                        variants.push(value);
                    }
                }

                add(location);
                add(String(location).replace(/\([^)]*\)/g, ' '));

                if (parts.length > 1) {
                    add(parts.slice(1).join(', '));
                    add(parts.slice(-2).join(', '));
                }

                return variants;
            }

            var nextLookup = 0;

            function search(query, box) {
                var url = new URL('https://nominatim.openstreetmap.org/search');
                url.searchParams.set('format', 'jsonv2');
                url.searchParams.set('limit', String(CANDIDATES));
                url.searchParams.set('dedupe', '1');
                url.searchParams.set('q', query);

                if (box) {
                    url.searchParams.set('viewbox', box.join(','));
                    url.searchParams.set('bounded', '1');
                }

                // Keep at least one second between requests, as the usage policy requires.
                return wait(Math.max(0, nextLookup - Date.now())).then(function() {
                    nextLookup = Date.now() + LOOKUP_DELAY;

                    return fetch(url.toString(), {
                        headers: {
                            'Accept': 'application/json'
                        }
                    });
                }).then(function(response) {
                    if (!response.ok) {
                        throw new Error('Geocoding failed');
                    }

                    return response.json();
                }).then(function(results) {
                    return results.map(function(result) {
                        return {
                            lat: parseFloat(result.lat),
                            lon: parseFloat(result.lon),
                            importance: parseFloat(result.importance) || 0,
                            label: String(result.display_name || '')
                        };
                    }).filter(function(candidate) {
                        return isFinite(candidate.lat) && isFinite(candidate.lon);
                    });
                });
            }

            // Remembers which query actually answered, so a hit from a shortened fallback can be
            // double-checked against the rest of the itinerary afterwards.
            function geocode(location) {
                return queryVariants(location).reduce(function(chain, query, position) {
                    return chain.then(function(result) {
                        if (result.candidates.length) {
                            return result;
                        }

                        return search(query).then(function(candidates) {
                            return { candidates: candidates, query: query, fallback: position > 0 };
                        });
                    });
                }, Promise.resolve({ candidates: [], query: location, fallback: false }));
            }

            function distanceKm(a, b) {
                var radius = 6371;
                var toRadians = Math.PI / 180;
                var deltaLat = (b.lat - a.lat) * toRadians;
                var deltaLon = (b.lon - a.lon) * toRadians;
                var h = Math.sin(deltaLat / 2) * Math.sin(deltaLat / 2)
                    + Math.cos(a.lat * toRadians) * Math.cos(b.lat * toRadians)
                    * Math.sin(deltaLon / 2) * Math.sin(deltaLon / 2);

                return 2 * radius * Math.asin(Math.min(1, Math.sqrt(h)));
            }

            var cache = readStore(CACHE_KEY);
            var picks = readStore(PICK_KEY);
            var candidates = {};
            var states = {};
            var fallbacks = {};
            var chosen = {};
            var hidden = {};
            var markers = {};
            var layer = L.layerGroup().addTo(map);
            var rows = {};
            var userMoved = false;
            var lookingUp = false;
            // Playback walks the route waypoint by waypoint, keeping the one before and the one
            // after in view, so a trip can be followed the way it was travelled.
            var playback = { active: false, playing: false, index: null, timer: null, zoom: null };
            // The timeline item being read next to the map: its waypoints, the zoom the viewer
            // settled on, and whether the map still has to move there.
            var follow = { indexes: [], zoom: null, pending: false };
            var followLayer = L.layerGroup().addTo(map);
            // Moving the map ourselves also fires Leaflet's zoom events, so they are ignored for a
            // moment afterwards: what arrives outside that window is the viewer's own doing.
            var autoMoveUntil = 0;

            function autoMove(move) {
                autoMoveUntil = Date.now() + 800;
                move();
            }
            var playbackBar = root.querySelector('[data-playback]');
            var playbackSteps = root.querySelector('[data-playback-steps]');
            var playbackTransport = root.querySelector('[data-playback-transport]');
            var playbackStart = root.querySelector('[data-playback-start]');
            var playbackToggle = root.querySelector('[data-playback-toggle]');
            var playbackPositionNode = root.querySelector('[data-playback-position]');
            var playbackFit = root.querySelector('[data-playback-fit]');
            var STEP_MS = 4000;

            Array.prototype.forEach.call(root.querySelectorAll('[data-route-item]'), function(row) {
                rows[row.getAttribute('data-route-item')] = row;
            });

            map.on('dragstart', function() {
                userMoved = true;
            });

            map.on('zoomend', function() {
                if (Date.now() <= autoMoveUntil) {
                    return;
                }
                if (playback.active) {
                    playback.zoom = map.getZoom();
                } else if (follow.indexes.length) {
                    follow.zoom = map.getZoom();
                }
            });

            map.on('popupopen', function(event) {
                if (window.maskPrivateData && typeof window.maskPrivateData.process === 'function' && event.popup) {
                    window.maskPrivateData.process(event.popup.getElement());
                }
            });

            function visibleEntries() {
                return entries.filter(function(entry, index) {
                    return !hidden[index];
                });
            }

            // A place name is rarely unique, so the neighbouring waypoints decide which candidate
            // is meant: the itinerary is the only context that tells one Springfield from another.
            // Importance breaks ties when nothing has been placed nearby yet.
            function chooseCandidates() {
                var visible = visibleEntries();

                Object.keys(candidates).forEach(function(location) {
                    var options = candidates[location];
                    var pinned = picks[location] ? options.filter(function(option) {
                        return option.label === picks[location];
                    })[0] : null;

                    chosen[location] = pinned || chosen[location] || options[0] || null;
                });

                // Two sweeps so a location settles against both its earlier and its later
                // neighbours, whichever of them was placed first.
                for (var sweep = 0; sweep < 2; sweep++) {
                    visible.forEach(function(entry, index) {
                        var options = candidates[entry.location];

                        if (!options || options.length < 2 || picks[entry.location]) {
                            return;
                        }

                        var anchors = [];

                        [index - 1, index + 1].forEach(function(position) {
                            var other = visible[position];

                            if (other && other.location !== entry.location && chosen[other.location]) {
                                anchors.push(chosen[other.location]);
                            }
                        });

                        if (!anchors.length) {
                            return;
                        }

                        // Nominatim ranks its results, so the first one wins unless it is an
                        // outlier and another candidate is dramatically closer to the itinerary.
                        // A flight leg is legitimately far from its neighbour; a place on the
                        // wrong continent is not.
                        var favourite = options[0];
                        var favouriteKm = nearestAnchorKm(favourite, anchors);
                        var best = favourite;
                        var bestKm = favouriteKm;

                        options.forEach(function(option) {
                            var km = nearestAnchorKm(option, anchors);

                            if (km < bestKm) {
                                bestKm = km;
                                best = option;
                            }
                        });

                        chosen[entry.location] = (favouriteKm > OUTLIER_KM && bestKm < favouriteKm * OVERRIDE_RATIO)
                            ? best
                            : favourite;
                    });
                }
            }

            function popupHtml(entry, index) {
                var entryKey = String(entry.id || index);
                var dateTime = [entry.date, entry.time].filter(Boolean).join(' ');
                var meta = [entry.type, entry.kind, dateTime].filter(Boolean).join(' · ');
                var title = escapeHtml(entry.title || i18n.untitled);
                var maskedTitle = '<span' + maskAttr('title', entryKey + '-item') + '>' + title + '</span>';
                var locationKey = entryKey + (entry.is_end ? '-end-location' : '-location');

                return [
                    '<div class="route-popup">',
                    '<div class="route-popup-title">' + (entry.url ? '<a href="' + encodeURI(entry.url) + '">' + maskedTitle + '</a>' : maskedTitle) + '</div>',
                    meta ? '<div class="route-popup-meta">' + escapeHtml(meta) + '</div>' : '',
                    '<div class="route-popup-location"' + maskAttr('place', locationKey) + '>' + escapeHtml(entry.location || '') + '</div>',
                    entry.details ? '<div class="route-popup-details"' + maskAttr('text', entryKey + '-details') + '>' + escapeHtml(entry.details) + '</div>' : '',
                    '</div>'
                ].join('');
            }

            // End a crossing at one edge of the world and resume at the opposite edge.
            // Interpolate in Mercator space so the two pieces follow the same straight line.
            function splitRoute(coordinates) {
                var segments = [];
                var segment = [];

                coordinates.forEach(function(point, index) {
                    var previous = coordinates[index - 1];

                    if (previous && Math.abs(point[1] - previous[1]) > 180) {
                        var lon = point[1] + (point[1] < previous[1] ? 360 : -360);
                        var edge = point[1] < previous[1] ? east : west;
                        var fraction = lon === previous[1] ? 0 : (edge - previous[1]) / (lon - previous[1]);
                        var from = map.project(previous, 0);
                        var to = map.project(point, 0);
                        var lat = map.unproject(L.point(from.x, from.y + fraction * (to.y - from.y)), 0).lat;

                        segment.push([lat, edge]);
                        segments.push(segment);
                        segment = [[lat, edge === east ? west : east]];
                    }

                    segment.push(point);
                });

                if (segment.length) {
                    segments.push(segment);
                }

                return segments;
            }

            function routeBounds(segments) {
                return L.latLngBounds([].concat.apply([], segments));
            }

            function renderRoute(preserveView) {
                chooseCandidates();

                var routePoints = placedPoints();
                var coordinates = routePoints.map(function(point) {
                    return [point.lat, point.lon];
                });
                var segments = splitRoute(coordinates);

                layer.clearLayers();
                markers = {};

                var steps = buildSteps(routePoints);
                var step = playbackStep(steps);
                var span = stepSpan(steps, step);

                if (coordinates.length > 1) {
                    L.polyline(segments, {
                        color: appColor('--wp-app-color-primary', '#2271b1'),
                        weight: 4,
                        opacity: span ? 0.25 : 0.84
                    }).addTo(layer);
                }

                if (span) {
                    var leg = coordinates.slice(span.from, span.to + 1);

                    if (leg.length > 1) {
                        L.polyline(splitRoute(leg), {
                            color: appColor('--travel-app-color-danger', '#d63638'),
                            weight: 5,
                            opacity: 0.95
                        }).addTo(layer);
                    }
                }

                routePoints.forEach(function(point, position) {
                    var current = span && position >= span.first && position <= span.last;
                    var state = '';

                    if (span) {
                        state = current
                            ? ' is-current'
                            : (position >= span.from && position <= span.to ? ' is-adjacent' : ' is-dim');
                    } else if (follow.indexes.indexOf(point.index) >= 0) {
                        state = ' is-current';
                    }

                    var icon = L.divIcon({
                        className: '',
                        html: '<span class="route-marker' + state + '">' + String(position + 1) + '</span>',
                        iconSize: [26, 26],
                        iconAnchor: [13, 13]
                    });

                    // Keys mirror the itinerary markup so a place keeps the same replacement in both views.
                    markers[point.index] = L.marker([point.lat, point.lon], {
                        icon: icon,
                        zIndexOffset: current ? 1000 : 0
                    })
                        .bindPopup(popupHtml(point.entry, point.index))
                        .on('click', function() {
                            root.dispatchEvent(new CustomEvent('route-map-select', { detail: { index: point.index } }));
                        })
                        .addTo(layer);
                });

                if (span && !preserveView) {
                    var bounds = routeBounds(splitRoute(coordinates.slice(span.from, span.to + 1)));
                    // Zoom the step needs: everything the step covers, at city level at the closest.
                    var fitZoom = bounds.getNorthEast().equals(bounds.getSouthWest())
                        ? Math.max(map.getZoom(), 11)
                        : map.getBoundsZoom(bounds, false, L.point(40, 40));

                    fitZoom = Math.min(fitZoom, 13);

                    // A zoom set during playback is kept as a ceiling rather than a fixed level:
                    // the map does not creep back in on the next step, but a long leg that would
                    // not fit still widens out for it.
                    var zoom = null === playback.zoom ? fitZoom : Math.min(playback.zoom, fitZoom);

                    autoMove(function() {
                        map.setView(bounds.getCenter(), zoom);
                    });
                } else if (coordinates.length && !userMoved && !preserveView) {
                    autoMove(function() {
                        map.fitBounds(routeBounds(segments), {
                            padding: [28, 28],
                            maxZoom: coordinates.length > 1 ? 19 : 11
                        });
                    });
                }

                updateRows(routePoints, steps[step]);
                updatePlayback(steps, step);
                applyFollow();

                var numbers = {};
                routePoints.forEach(function(point, position) {
                    numbers[point.index] = position + 1;
                });
                root.dispatchEvent(new CustomEvent('route-map-rendered', { detail: { numbers: numbers } }));

                return routePoints;
            }

            // Marks the followed waypoints on the existing markers: redrawing the whole route for
            // every item scrolled past would be too slow on a long trip.
            function applyFollow() {
                followLayer.clearLayers();

                if (playback.active) {
                    return;
                }

                var points = [];

                Object.keys(markers).forEach(function(index) {
                    var current = follow.indexes.indexOf(Number(index)) >= 0;
                    var element = markers[index].getElement();

                    if (element) {
                        element.firstChild.classList.toggle('is-current', current);
                    }

                    markers[index].setZIndexOffset(current ? 1000 : 0);

                    if (current) {
                        var position = markers[index].getLatLng();
                        points.push([position.lat, position.lng]);
                    }
                });

                if (!points.length) {
                    return;
                }

                var leg = splitRoute(points);

                if (points.length > 1) {
                    L.polyline(leg, {
                        color: appColor('--travel-app-color-danger', '#d63638'),
                        weight: 5,
                        opacity: 0.95,
                        interactive: false
                    }).addTo(followLayer);
                }

                if (!follow.pending) {
                    return;
                }

                // A place that is still being looked up is moved to once it has been found.
                follow.pending = false;
                var bounds = routeBounds(leg);
                var zoom = bounds.getNorthEast().equals(bounds.getSouthWest())
                    ? 11
                    : Math.min(13, map.getBoundsZoom(bounds, false, L.point(96, 96)));

                autoMove(function() {
                    map.setView(bounds.getCenter(), null === follow.zoom ? zoom : Math.min(follow.zoom, zoom), {
                        animate: 'smooth' === getScrollBehavior()
                    });
                });
            }

            root.addEventListener('route-map-show', function(event) {
                if (playback.active) {
                    return;
                }

                follow.indexes = event.detail.indexes;
                follow.pending = !event.detail.keepView;

                if (!follow.indexes.length) {
                    // Back above the first item: show the whole trip again.
                    follow.zoom = null;
                    userMoved = false;
                    renderRoute();
                    return;
                }

                userMoved = true;
                applyFollow();
            });

            // An itinerary item that goes somewhere contributes two waypoints, its start and its
            // end. Playback treats those as one step, so a leg reads "Vienna to Verona" once
            // instead of twice, while both places keep their own marker.
            function buildSteps(routePoints) {
                var steps = [];

                routePoints.forEach(function(point, position) {
                    point.position = position;

                    var open = steps[steps.length - 1];
                    var continues = open
                        && point.entry.id
                        && open.entry.id === point.entry.id
                        && point.entry.is_end
                        && 1 === open.points.length
                        && !open.points[0].entry.is_end;

                    if (continues) {
                        open.points.push(point);
                        return;
                    }

                    steps.push({ entry: point.entry, points: [ point ] });
                });

                return steps;
            }

            // Playback remembers where it is by the waypoint's place in the itinerary, so hiding a
            // waypoint or a better match arriving mid-play moves it along rather than losing it.
            function playbackStep(steps) {
                if (!playback.active || !steps.length) {
                    return -1;
                }

                var step = -1;

                steps.forEach(function(candidate, position) {
                    if (step < 0 && candidate.points[candidate.points.length - 1].index >= playback.index) {
                        step = position;
                    }
                });

                if (step < 0) {
                    step = steps.length - 1;
                }

                playback.index = steps[step].points[0].index;

                return step;
            }

            // The stretch of the route a step owns, plus the waypoint on either side of it: what
            // the map shows while that step is playing.
            function stepSpan(steps, step) {
                if (step < 0 || !steps[step]) {
                    return null;
                }

                var points = steps[step].points;
                var first = points[0].position;
                var last = points[points.length - 1].position;
                var total = steps.reduce(function(count, one) {
                    return count + one.points.length;
                }, 0);

                return {
                    first: first,
                    last: last,
                    from: Math.max(0, first - 1),
                    to: Math.min(total - 1, last + 1)
                };
            }

            function buildPlaceNodes(step) {
                var fragment = document.createDocumentFragment();

                step.points.forEach(function(point, position) {
                    if (position > 0) {
                        fragment.appendChild(document.createTextNode(' '));
                        var arrow = document.createElement('span');
                        arrow.className = 'playback-arrow';
                        arrow.setAttribute('aria-hidden', 'true');
                        arrow.textContent = '\u2192';
                        fragment.appendChild(arrow);
                        fragment.appendChild(document.createTextNode(' '));
                    }

                    var entry = point.entry;
                    var key = String(entry.id || point.index);
                    var place = document.createElement('span');
                    setMaskAttr(place, 'place', key + (entry.is_end ? '-end-location' : '-location'));
                    place.textContent = entry.location || '';
                    fragment.appendChild(place);
                });

                return fragment;
            }

            function stepCard(node, step, role, previous) {
                if (!node) {
                    return;
                }

                var isCurrent = 'BUTTON' !== node.tagName;
                var lineTag = isCurrent ? 'div' : 'span';
                var roleNode = document.createElement(lineTag);
                roleNode.className = 'playback-role';
                roleNode.textContent = role || '';

                if (!step) {
                    node.replaceChildren(roleNode);

                    if (!isCurrent) {
                        node.disabled = true;
                    }

                    return;
                }

                var entry = step.entry;
                var points = step.points;
                var key = String(entry.id || points[0].index);
                var dateTime = [entry.date, entry.time].filter(Boolean).join(' ');
                var kind = 1 === points.length && entry.is_end ? entry.kind : '';
                var meta = [entry.type, kind, dateTime].filter(Boolean).join(' · ');
                var distance = 0;
                var legLabel = '';

                if (isCurrent && points.length > 1) {
                    distance = Math.round(distanceKm(points[0], points[points.length - 1]));
                    legLabel = i18n.leg_item;
                } else if (isCurrent && previous) {
                    distance = Math.round(distanceKm(points[0], previous.points[previous.points.length - 1]));
                    legLabel = i18n.leg;
                }

                var children = [ roleNode ];

                var titleLine = document.createElement(lineTag);
                titleLine.className = 'playback-title';
                var titleText = document.createElement('span');
                setMaskAttr(titleText, 'title', key + '-item');
                titleText.textContent = entry.title || i18n.untitled;
                if (isCurrent && entry.url) {
                    var titleLink = document.createElement('a');
                    titleLink.href = entry.url;
                    titleLink.appendChild(titleText);
                    titleLine.appendChild(titleLink);
                } else {
                    titleLine.appendChild(titleText);
                }
                children.push(titleLine);

                if (meta) {
                    var metaLine = document.createElement(lineTag);
                    metaLine.className = 'playback-meta';
                    metaLine.textContent = meta;
                    children.push(metaLine);
                }

                var placeLine = document.createElement(lineTag);
                placeLine.className = 'playback-place';
                placeLine.appendChild(buildPlaceNodes(step));
                children.push(placeLine);

                if (isCurrent && entry.details) {
                    var detailsLine = document.createElement(lineTag);
                    detailsLine.className = 'playback-details';
                    setMaskAttr(detailsLine, 'text', key + '-details');
                    detailsLine.textContent = entry.details;
                    children.push(detailsLine);
                }

                if (distance) {
                    var legLine = document.createElement(lineTag);
                    legLine.className = 'playback-leg';
                    legLine.textContent = format(legLabel, [ distance ]);
                    children.push(legLine);
                }

                node.replaceChildren.apply(node, children);

                if (!isCurrent) {
                    node.disabled = false;
                }

                if (window.maskPrivateData && typeof window.maskPrivateData.process === 'function') {
                    window.maskPrivateData.process(node);
                }
            }

            function updatePlayback(steps, step) {
                if (!playbackBar) {
                    return;
                }

                playbackBar.hidden = steps.length < 2;

                if (playbackSteps) {
                    playbackSteps.hidden = step < 0;
                }

                if (playbackTransport) {
                    playbackTransport.hidden = step < 0;
                }

                if (playbackStart) {
                    playbackStart.hidden = step >= 0;
                }

                if (step < 0) {
                    return;
                }

                stepCard(
                    root.querySelector('[data-playback-card="previous"]'),
                    steps[step - 1],
                    steps[step - 1] ? i18n.step_previous : i18n.route_start
                );
                stepCard(
                    root.querySelector('[data-playback-card="current"]'),
                    steps[step],
                    i18n.step_current,
                    steps[step - 1]
                );
                stepCard(
                    root.querySelector('[data-playback-card="next"]'),
                    steps[step + 1],
                    steps[step + 1] ? i18n.step_next : i18n.route_end
                );

                if (playbackPositionNode) {
                    playbackPositionNode.textContent = format(i18n.position, [ step + 1, steps.length ]);
                }

                if (playbackFit) {
                    playbackFit.hidden = null === playback.zoom;
                }

                if (playbackToggle) {
                    var label = playback.playing
                        ? i18n.pause
                        : (step >= steps.length - 1 ? i18n.replay : i18n.resume);

                    playbackToggle.replaceChildren(
                        createPlaybackIcon(playback.playing ? 'pause' : 'play'),
                        document.createTextNode(label || '')
                    );
                }
            }

            function placedPoints() {
                var points = [];

                entries.forEach(function(entry, index) {
                    var point = hidden[index] ? null : chosen[entry.location];

                    if (point) {
                        var lon = ((point.lon - west) % 360 + 360) % 360 + west;
                        points.push({ entry: entry, index: index, lat: point.lat, lon: lon });
                    }
                });

                return points;
            }

            function currentSteps() {
                return buildSteps(placedPoints());
            }

            function stopPlaying() {
                playback.playing = false;

                if (playback.timer) {
                    window.clearInterval(playback.timer);
                    playback.timer = null;
                }
            }

            function startPlaying() {
                stopPlaying();
                playback.playing = true;
                playback.timer = window.setInterval(function() {
                    goToStep(1, true);
                }, STEP_MS);
            }

            // Moves by whole steps; auto-advance stops at the end rather than looping.
            function goToStep(offset, automatic) {
                var steps = currentSteps();
                var step = playbackStep(steps);

                if (step < 0) {
                    return;
                }

                var target = step + offset;

                if (target < 0 || target >= steps.length) {
                    if (automatic) {
                        stopPlaying();
                        renderRoute();
                    }

                    return;
                }

                playback.index = steps[target].points[0].index;

                if (playback.playing && !automatic) {
                    startPlaying();
                }

                renderRoute();
            }

            function enterPlayback(index) {
                var steps = currentSteps();

                if (steps.length < 2) {
                    return;
                }

                playback.active = true;
                playback.index = undefined === index ? steps[0].points[0].index : index;
                playback.zoom = null;
                root.classList.add('is-playing');
                autoMove(function() {
                    map.invalidateSize();
                });
                startPlaying();
                renderRoute();
                root.querySelector('.map-shell').scrollIntoView({ behavior: getScrollBehavior(), block: 'nearest' });
            }

            function exitPlayback() {
                stopPlaying();
                playback.active = false;
                playback.index = null;
                playback.zoom = null;
                userMoved = false;
                root.classList.remove('is-playing');
                autoMove(function() {
                    map.invalidateSize();
                });
                renderRoute();
            }

            function statusText(index, entry) {
                if (hidden[index]) {
                    return i18n.hidden;
                }

                return {
                    cached: i18n.cached,
                    queued: i18n.queued,
                    looking: i18n.looking,
                    found: i18n.found,
                    missing: i18n.missing,
                    failed: i18n.failed
                }[states[entry.location] || 'queued'] || '';
            }

            // The matched place comes from OpenStreetMap after the page was masked, so it has to
            // carry its own value for Mask Private Data and be run through it again.
            function showMatch(row, entry, placed) {
                var node = row.querySelector('[data-route-match]');

                if (!node) {
                    return;
                }

                var label = placed && !demoMode && chosen[entry.location] ? chosen[entry.location].label : '';

                node.textContent = label;
                node.setAttribute('data-private-value', label);

                if (label && window.maskPrivateData && typeof window.maskPrivateData.process === 'function') {
                    window.maskPrivateData.process(node);
                }
            }

            function updateRows(routePoints, step) {
                var numbers = {};
                var current = {};

                routePoints.forEach(function(point, position) {
                    numbers[point.index] = position + 1;
                });

                if (step) {
                    step.points.forEach(function(point) {
                        current[point.index] = true;
                    });
                }

                entries.forEach(function(entry, index) {
                    var row = rows[String(index)];

                    if (!row) {
                        return;
                    }

                    var placed = Boolean(numbers[index]);
                    var number = row.querySelector('[data-route-number]');
                    var statusNode = row.querySelector('[data-route-status]');
                    var pick = row.querySelector('[data-route-pick]');
                    var options = candidates[entry.location] || [];

                    if (number) {
                        number.textContent = placed ? String(numbers[index]) : '-';
                    }

                    if (statusNode) {
                        statusNode.textContent = statusText(index, entry);
                    }

                    showMatch(row, entry, placed);

                    if (hidden[index]) {
                        row.setAttribute('data-route-hidden', '');
                    } else {
                        row.removeAttribute('data-route-hidden');
                    }

                    if (current[index]) {
                        row.setAttribute('data-route-current', '');
                    } else {
                        row.removeAttribute('data-route-current');
                    }

                    if (placed) {
                        row.removeAttribute('data-route-unplaced');
                    } else {
                        row.setAttribute('data-route-unplaced', '');
                    }

                    if (!pick) {
                        return;
                    }

                    var signature = entry.location + '|' + options.length;

                    if (pick.getAttribute('data-route-signature') !== signature) {
                        pick.setAttribute('data-route-signature', signature);

                        var auto = document.createElement('option');
                        auto.value = '';
                        auto.textContent = i18n.auto_pick;
                        var optionNodes = [ auto ];

                        options.forEach(function(option, position) {
                            var choice = document.createElement('option');
                            choice.value = option.label;
                            choice.textContent = demoMode ? format(i18n.pick_number, [ position + 1 ]) : option.label;
                            optionNodes.push(choice);
                        });

                        pick.replaceChildren.apply(pick, optionNodes);
                    }

                    pick.value = picks[entry.location] || '';
                    pick.parentNode.hidden = options.length < 2;
                });
            }

            function summarize() {
                var placed = 0;
                var fromCache = 0;
                var lookedUp = 0;
                var missing = 0;

                entries.forEach(function(entry, index) {
                    if (!chosen[entry.location]) {
                        missing++;
                        return;
                    }

                    if (!hidden[index]) {
                        placed++;
                    }

                    if ('cached' === states[entry.location]) {
                        fromCache++;
                    } else if ('found' === states[entry.location]) {
                        lookedUp++;
                    }
                });

                if (!placed) {
                    setStatus(i18n.summary_none);
                    return;
                }

                var parts = [ format(i18n.summary_points, [ placed, entries.length ]) ];

                if (fromCache) {
                    parts.push(format(i18n.summary_cached, [ fromCache ]));
                }

                if (lookedUp) {
                    parts.push(format(i18n.summary_looked, [ lookedUp ]));
                }

                if (missing) {
                    parts.push(format(i18n.summary_missing, [ missing ]));
                }

                setStatus(parts.join(' · '));
            }

            function persist(found) {
                var locations = Object.keys(found);

                if (!locations.length || !ajax.nonce) {
                    return;
                }

                var body = new URLSearchParams();
                body.set('action', 'travel_app_cache_geocode');
                body.set('nonce', ajax.nonce);
                body.set('trip_id', data.tripId);
                body.set('locations', JSON.stringify(found));

                fetch(ajax.url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: body.toString()
                }).catch(function() {
                    // The browser cache still has them if saving to the items fails.
                });
            }

            function anchorsFor(location) {
                var visible = visibleEntries();
                var anchors = [];

                visible.forEach(function(entry, index) {
                    if (entry.location !== location) {
                        return;
                    }

                    [ index - 1, index + 1 ].forEach(function(position) {
                        var other = visible[position];

                        if (other && other.location !== location && chosen[other.location]) {
                            anchors.push(chosen[other.location]);
                        }
                    });
                });

                return anchors;
            }

            function nearestAnchorKm(point, anchors) {
                return anchors.reduce(function(shortest, anchor) {
                    return Math.min(shortest, distanceKm(point, anchor));
                }, Infinity);
            }

            // A shortened query such as a bare "Chianti" can land on the other side of the world.
            // When the hit came from such a fallback and sits far from its neighbours, ask again
            // inside the box the neighbours span - that is where the itinerary actually goes.
            function refine(found) {
                var suspects = Object.keys(fallbacks).filter(function(location) {
                    var point = chosen[location];
                    var anchors = point ? anchorsFor(location) : [];

                    return anchors.length && nearestAnchorKm(point, anchors) > OUTLIER_KM;
                });

                return suspects.reduce(function(chain, location) {
                    return chain.then(function() {
                        var anchors = anchorsFor(location);
                        var lats = anchors.map(function(anchor) { return anchor.lat; });
                        var lons = anchors.map(function(anchor) { return anchor.lon; });
                        var box = [
                            Math.min.apply(null, lons) - BOX_PADDING,
                            Math.max.apply(null, lats) + BOX_PADDING,
                            Math.max.apply(null, lons) + BOX_PADDING,
                            Math.min.apply(null, lats) - BOX_PADDING
                        ];

                        return search(fallbacks[location], box).then(function(results) {
                            if (!results.length) {
                                return;
                            }

                            candidates[location] = results;
                            delete chosen[location];
                            cache[location] = { candidates: results, time: Date.now() };
                            writeStore(CACHE_KEY, cache);
                            found[location] = results;
                            renderRoute();
                        }).catch(function() {
                            // Keeping the far-off match is better than losing the waypoint.
                        });
                    });
                }, Promise.resolve());
            }

            function lookUp(pending) {
                if (lookingUp || !pending.length) {
                    summarize();
                    return Promise.resolve();
                }

                lookingUp = true;

                var found = {};

                return pending.reduce(function(chain, location, index) {
                    return chain.then(function() {
                        states[location] = 'looking';
                        setStatus(format(i18n.progress, [ index + 1, pending.length ]));
                        renderRoute();

                        return geocode(location).then(function(result) {
                            var results = result.candidates;

                            candidates[location] = results;
                            states[location] = results.length ? 'found' : 'missing';
                            cache[location] = { candidates: results, time: Date.now() };
                            writeStore(CACHE_KEY, cache);

                            if (results.length) {
                                found[location] = results;
                            }

                            if (results.length && result.fallback) {
                                fallbacks[location] = result.query;
                            }
                        }).catch(function() {
                            // One failed lookup should not stop the rest of the itinerary.
                            states[location] = 'failed';
                        }).then(function() {
                            renderRoute();
                        });
                    });
                }, Promise.resolve()).then(function() {
                    return refine(found);
                }).then(function() {
                    lookingUp = false;
                    persist(candidates);
                    summarize();
                });
            }

            function collectPending() {
                var pending = [];

                entries.forEach(function(entry) {
                    if (Object.prototype.hasOwnProperty.call(candidates, entry.location)) {
                        return;
                    }

                    var known = cachedCandidates(cache, entry.location);

                    if (undefined === known) {
                        if (-1 === pending.indexOf(entry.location)) {
                            states[entry.location] = 'queued';
                            pending.push(entry.location);
                        }

                        return;
                    }

                    candidates[entry.location] = known;
                    states[entry.location] = known.length ? 'cached' : 'missing';
                });

                return pending;
            }

            root.addEventListener('change', function(event) {
                var toggle = event.target.closest ? event.target.closest('[data-route-toggle]') : null;

                if (toggle) {
                    hidden[toggle.getAttribute('data-route-toggle')] = !toggle.checked;
                    renderRoute();
                    summarize();
                    return;
                }

                var pick = event.target.closest ? event.target.closest('[data-route-pick]') : null;

                if (pick) {
                    var entry = entries[pick.getAttribute('data-route-pick')];

                    if (entry) {
                        if (pick.value) {
                            picks[entry.location] = pick.value;
                        } else {
                            delete picks[entry.location];
                            delete chosen[entry.location];
                        }

                        writeStore(PICK_KEY, picks);
                        userMoved = false;
                        renderRoute();
                    }
                }
            });

            root.addEventListener('click', function(event) {
                var target = event.target.closest ? event.target : null;

                if (!target) {
                    return;
                }

                if (target.closest('[data-playback-start]')) {
                    enterPlayback();
                    return;
                }

                if (target.closest('[data-playback-stop]')) {
                    exitPlayback();
                    return;
                }

                if (target.closest('[data-playback-fit]')) {
                    playback.zoom = null;
                    renderRoute();
                    return;
                }

                if (target.closest('[data-playback-toggle]')) {
                    if (playback.playing) {
                        stopPlaying();
                    } else {
                        var steps = currentSteps();

                        // Starting again from the end plays the route from the top.
                        if (playbackStep(steps) >= steps.length - 1) {
                            playback.index = steps.length ? steps[0].points[0].index : null;
                        }

                        startPlaying();
                    }

                    renderRoute();
                    return;
                }

                var stepper = target.closest('[data-playback-step]');

                if (stepper) {
                    goToStep(parseInt(stepper.getAttribute('data-playback-step'), 10) || 0);
                    return;
                }

                var focus = target.closest('[data-route-focus]');

                if (focus) {
                    var index = parseInt(focus.getAttribute('data-route-focus'), 10);

                    // While a route is playing, the list is a way to jump around it.
                    if (playback.active) {
                        playback.index = index;

                        if (playback.playing) {
                            startPlaying();
                        }

                        renderRoute();
                        root.querySelector('.map-shell').scrollIntoView({ behavior: getScrollBehavior(), block: 'nearest' });
                        return;
                    }

                    var marker = markers[String(index)];

                    if (marker) {
                        userMoved = true;
                        autoMove(function() {
                            map.setView(marker.getLatLng(), Math.max(map.getZoom(), 11));
                        });
                        marker.openPopup();
                        root.querySelector('.map-shell').scrollIntoView({ behavior: getScrollBehavior(), block: 'nearest' });
                    }

                    return;
                }

                var select = event.target.closest ? event.target.closest('[data-route-select]') : null;

                if (select) {
                    var show = 'all' === select.getAttribute('data-route-select');

                    entries.forEach(function(entry, index) {
                        hidden[index] = !show;
                        var toggle = rows[String(index)] && rows[String(index)].querySelector('[data-route-toggle]');

                        if (toggle) {
                            toggle.checked = show;
                        }
                    });

                    userMoved = false;
                    renderRoute();
                    summarize();
                    return;
                }

                if (event.target.closest && event.target.closest('[data-route-refresh]') && !lookingUp) {
                    // Forget what we know so a wrong or stale match can be looked up again.
                    entries.forEach(function(entry) {
                        delete cache[entry.location];
                        delete candidates[entry.location];
                        delete chosen[entry.location];
                        delete picks[entry.location];
                        delete fallbacks[entry.location];
                    });

                    writeStore(CACHE_KEY, cache);
                    writeStore(PICK_KEY, picks);
                    userMoved = false;
                    renderRoute();
                    lookUp(collectPending());
                }
            });

            root.addEventListener('keydown', function(event) {
                if (!playback.active || event.metaKey || event.ctrlKey || event.altKey) {
                    return;
                }

                var tag = event.target && event.target.tagName ? event.target.tagName : '';

                if ('INPUT' === tag || 'SELECT' === tag || 'TEXTAREA' === tag) {
                    return;
                }

                if ('ArrowRight' === event.key) {
                    goToStep(1);
                } else if ('ArrowLeft' === event.key) {
                    goToStep(-1);
                } else if ('Escape' === event.key) {
                    exitPlayback();
                } else {
                    return;
                }

                event.preventDefault();
            });

            // Coordinates saved with these itinerary items are on the page already.
            Object.keys(seeded).forEach(function(location) {
                candidates[location] = seeded[location];
                states[location] = 'cached';
            });

            var queue = collectPending();

            persist(candidates);
            renderRoute();
            lookUp(queue);
        }

        if (loadButton) {
            loadButton.addEventListener('click', beginRouteMap, { once: true });
            return;
        }

        beginRouteMap();
    }

    // Ties the map on a shared page to the timeline next to it: the item being read is shown on
    // the map, and a pin leads back to its item.
    function linkTimeline(content, root, data) {
        var timeline = document.getElementById('timeline');
        var waypoints = data.items || {};
        var items = [];
        var place = [];
        var current = null;
        var ready = false;
        var frame = 0;
        var moveTimer = null;
        var holdTimer = null;

        if (!timeline) {
            return { refresh: function() {} };
        }

        timeline.querySelectorAll('.timeline-item-wrap[id^="segment-"]').forEach(function(node) {
            var match = node.id.match(/^segment-(\d+)(-return)?$/);
            var own = match && waypoints[match[1]] || [];

            // A rental car is returned at the end of its route.
            if (match && match[2]) {
                own = own.slice(-1);
            }

            // Items without a location keep the map on the last known place.
            place = own.length ? own : place;
            items.push({ node: node, own: own, place: place, button: own.length ? addButton(node) : null });
        });

        function addButton(node) {
            var row = node.querySelector('.timeline-title-row');
            var title = row && row.firstElementChild;

            if (!title) {
                return null;
            }

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'timeline-pin-button';
            button.id = 'pin-' + node.id;
            button.hidden = true;
            title.id = title.id || 'title-' + node.id;
            button.setAttribute('aria-label', data.i18n && data.i18n.show_on_map || '');
            button.setAttribute('aria-labelledby', button.id + ' ' + title.id);
            row.appendChild(button);
            button.addEventListener('click', function() {
                items.forEach(function(item) {
                    if (item.button === button) {
                        setCurrent(item, true);
                        show(item);
                    }
                });
            });

            return button;
        }

        function show(item, keepView) {
            window.clearTimeout(moveTimer);
            root.dispatchEvent(new CustomEvent('route-map-show', {
                detail: { indexes: item ? item.place : [], keepView: Boolean(keepView) }
            }));
        }

        function setCurrent(item, immediate) {
            if (item === current) {
                return;
            }

            if (current) {
                current.node.classList.remove('is-on-map');
            }

            var moved = !current || !item || current.place !== item.place;
            current = item;

            if (current) {
                current.node.classList.add('is-on-map');
            }

            window.clearTimeout(moveTimer);

            // Wait for the scroll to settle on an item, so skimming does not load tiles on the way.
            if (!immediate && moved) {
                moveTimer = window.setTimeout(function() { show(current); }, 160);
            }
        }

        // The height in the viewport at which an item counts as being read.
        function readingLine() {
            var style = window.getComputedStyle(content);
            var beside = content.getBoundingClientRect().left >= timeline.getBoundingClientRect().right;

            return beside || 'sticky' !== style.position
                ? window.innerHeight * 0.45
                : (parseFloat(style.top) || 0) + content.offsetHeight + 32;
        }

        function update() {
            frame = 0;

            if (!ready || content.hidden || holdTimer) {
                return;
            }

            var line = readingLine();
            var page = document.documentElement;
            var remaining = page.scrollHeight - window.innerHeight - window.scrollY;

            // The last items cannot be scrolled up to the line, so it moves down to meet them.
            line = Math.max(line, window.innerHeight - Math.max(0, remaining));

            var found = null;

            for (var i = 0; i < items.length; i++) {
                var box = items[i].node.getBoundingClientRect();

                if (!box.height) {
                    continue;
                }

                if (box.top > line) {
                    break;
                }

                found = items[i];
            }

            setCurrent(found);
        }

        function schedule() {
            if (!frame) {
                frame = window.requestAnimationFrame(update);
            }
        }

        function release() {
            window.clearTimeout(holdTimer);
            holdTimer = null;
        }

        function scrollToItem(item) {
            var hidden = item.node.closest('[hidden]');
            var target = hidden ? hidden.closest('.timeline-day') : item.node;
            var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

            var distance = target.getBoundingClientRect().top - readingLine() + 8;

            // Do not follow the items passed on the way there.
            release();
            if (Math.abs(distance) < 1) {
                return;
            }
            holdTimer = window.setTimeout(release, 1500);
            window.addEventListener('scrollend', release, { once: true });
            window.scrollTo({
                top: window.scrollY + distance,
                behavior: reduced ? 'auto' : 'smooth'
            });
        }

        function selectWaypoint(index) {
            var item = items.filter(function(candidate) {
                return candidate.own.indexOf(index) >= 0;
            })[0];

            if (item) {
                setCurrent(item, true);
                show(item, true);
                scrollToItem(item);
            }
        }

        root.addEventListener('route-map-select', function(event) {
            selectWaypoint(event.detail.index);
        });

        // The popup links to the item with a full URL, which would reload the page.
        root.addEventListener('click', function(event) {
            var link = event.target.closest && event.target.closest('.route-popup-title a');
            var item = link && items.filter(function(candidate) { return '#' + candidate.node.id === link.hash; })[0];

            if (!item) {
                return;
            }

            event.preventDefault();

            if (root.classList.contains('is-fullscreen')) {
                root.querySelector('[data-map-fullscreen]').click();
            }

            setCurrent(item, true);
            show(item, true);
            scrollToItem(item);
        });

        root.addEventListener('route-map-rendered', function(event) {
            items.forEach(function(item) {
                if (!item.button) {
                    return;
                }

                var numbers = item.own.map(function(index) { return event.detail.numbers[index]; }).filter(Boolean);
                item.button.textContent = numbers.filter(function(number, position) {
                    return numbers.indexOf(number) === position;
                }).join('–');
                item.button.hidden = !numbers.length;
            });

            if (!ready) {
                ready = true;
                schedule();
            }
        });

        window.addEventListener('scroll', schedule, { passive: true });
        window.addEventListener('resize', schedule);

        return { refresh: schedule };
    }

    // Keeps the address in step with the map, so a copied link opens the same way.
    function rememberMap(open) {
        try {
            var url = new URL(window.location.href);
            if (open) {
                url.searchParams.set('map', '1');
            } else {
                url.searchParams.delete('map');
            }
            window.history.replaceState(window.history.state, '', url.toString());
        } catch (error) {
            // A downloaded page opened from disk cannot change its address.
        }
    }

    window.TravelAppRouteMap = RouteMap;
    document.querySelectorAll('[data-shared-map-toggle]').forEach(function(toggle) {
        var content = document.getElementById(toggle.getAttribute('aria-controls'));
        if (!content) { return; }
        var root = content.querySelector('[data-route-map]');
        var config = root && root.querySelector && root.querySelector('[data-route-map-data]');
        var link = config ? linkTimeline(content, root, JSON.parse(config.content.textContent)) : null;
        toggle.addEventListener('click', function() {
            content.hidden = !content.hidden;
            toggle.setAttribute('aria-expanded', String(!content.hidden));
            if (!content.hidden) {
                root.dispatchEvent(new Event('route-map-resize'));
            }
            rememberMap(!content.hidden);
            if (link) { link.refresh(); }
        });
    });
    document.querySelectorAll('[data-route-map]').forEach(function(root) {
        var config = root.querySelector('[data-route-map-data]');
        if (config) { new RouteMap(root, JSON.parse(config.content.textContent)); }
    });
})();
