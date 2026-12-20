define('eli-industrial-crm:views/inventory-map', ['lib!eli-leaflet', 'eli-industrial-crm:views/inventory-filters',
    'eli-industrial-crm:views/inventory-area'], (L, rules, areas) => {
        const statusColor = row => {
            if (row.status === 'Leased') return 'leased';
            if (row.status !== 'Available') return 'mixed';
            return {Sale: 'sale', Lease: 'lease'}[row.eliOffering] || 'mixed';
        };

        return class {
            constructor(element, unavailable, select, popup) {
                this.select = select;
                this.popup = popup;
                this.map = L.map(element, {zoomControl: false, maxZoom: 18}).setView([40.51, -74.40], 9);
                L.control.zoom({position: 'topright'}).addTo(this.map);
                const layer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
                });
                layer.on('tileerror', () => { unavailable.hidden = false; });
                layer.on('tileload', () => { unavailable.hidden = true; });
                layer.addTo(this.map);
                this.markers = L.layerGroup().addTo(this.map);
                this.map.on('zoomend', () => this.draw());
            }

            render(rows, selected, fit = false) {
                this.rows = rows.filter(rules.location);
                this.selected = selected;
                if (fit && this.rows.length) {
                    this.map.fitBounds(this.rows.map(row => this.coords(row)), {padding: [60, 60], maxZoom: 12});
                }
                this.draw();
            }

            coords(row) {
                return [Number(row.eliLatitude), Number(row.eliLongitude)];
            }

            attachAreaSearch(toolbar, applied, onChange) {
                const overlay = L.layerGroup().addTo(this.map);
                const draft = L.layerGroup().addTo(this.map);
                const mapElement = this.map.getContainer();
                const style = {color: '#245782', fillOpacity: 0.15, interactive: false};
                const status = document.createElement('span');
                status.setAttribute('role', 'status');
                const buttons = {};
                let kind = '';
                let points = [];
                const button = (text, action) => {
                    const control = document.createElement('button');
                    control.type = 'button';
                    control.textContent = text;
                    control.className = 'ei-button';
                    control.onclick = action;
                    toolbar.append(control);
                    return control;
                };
                const paint = () => {
                    overlay.clearLayers();
                    if (!applied) return;
                    if (applied.kind === 'circle') L.circle(applied.points[0], {...style, radius: applied.radius}).addTo(overlay);
                    if (applied.kind === 'rectangle') L.rectangle(applied.points, style).addTo(overlay);
                    if (applied.kind === 'polygon') L.polygon(applied.points, style).addTo(overlay);
                };
                const update = () => {
                    mapElement.classList.toggle('ei-area-drawing', !!kind);
                    if (kind) this.map.doubleClickZoom.disable();
                    else this.map.doubleClickZoom.enable();
                    for (const [key, control] of Object.entries(buttons)) control.setAttribute('aria-pressed', String(key === kind));
                    finish.hidden = kind !== 'polygon';
                    finish.disabled = points.length < 3;
                    cancel.hidden = !kind;
                    clear.hidden = !applied;
                    this.map.invalidateSize({pan: false});
                };
                const stop = text => {
                    kind = '';
                    points = [];
                    draft.clearLayers();
                    status.textContent = text;
                    update();
                };
                const apply = () => {
                    const shape = areas.create(kind, points);
                    if (!shape) {
                        points.pop();
                        drawDraft();
                        status.textContent = 'That area is too small or has repeated points. Choose a different point.';
                        update();
                        return;
                    }
                    applied = shape;
                    paint();
                    stop(`${areas.labels[shape.kind]} area applied.`);
                    onChange(shape);
                };
                const drawDraft = () => {
                    draft.clearLayers();
                    for (const point of points) L.circleMarker(point, {...style, radius: 4}).addTo(draft);
                    if (points.length > 1) L.polyline(points, {...style, dashArray: '4 4'}).addTo(draft);
                };
                for (const [key, label] of Object.entries(areas.labels)) {
                    buttons[key] = button(`Draw ${label.toLowerCase()}`, () => {
                        kind = key;
                        points = [];
                        this.map.closePopup();
                        drawDraft();
                        status.textContent = key === 'circle' ? 'Tap the center, then tap the edge of the circle.' :
                            key === 'rectangle' ? 'Tap two opposite corners.' : 'Tap the corners, then choose Finish polygon.';
                        update();
                    });
                }
                const finish = button('Finish polygon', apply);
                const cancel = button('Cancel drawing', () => stop('Drawing canceled.'));
                const clear = button('Clear map area', () => {
                    applied = null;
                    paint();
                    stop('Map area cleared.');
                    onChange(null);
                });
                toolbar.append(status);
                this.clearAreaSearch = () => clear.click();
                this.map.on('click', event => {
                    if (!kind || points.length >= areas.maxVertices) return;
                    const {lat, lng} = this.map.wrapLatLng(event.latlng);
                    points.push([lat, lng]);
                    if (kind !== 'polygon' && points.length === 2) {
                        apply();
                        return;
                    }
                    drawDraft();
                    status.textContent = kind === 'polygon' ? `${points.length} points. Add a corner or finish the polygon.` :
                        kind === 'circle' ? 'Tap the edge of the circle.' : 'Tap the opposite corner.';
                    update();
                });
                paint();
                update();
            }

            draw() {
                this.markers.clearLayers();
                const clusters = new Map();
                for (const row of this.rows || []) {
                    const point = this.map.project(this.coords(row));
                    const key = row.id === this.selected ? row.id : Math.floor(point.x / 48) + ':' + Math.floor(point.y / 48);
                    if (!clusters.has(key)) clusters.set(key, []);
                    clusters.get(key).push(row);
                }
                for (const group of clusters.values()) {
                    const row = group[0];
                    const status = statusColor(row);
                    const clustered = group.length > 1;
                    const kind = group.every(item => statusColor(item) === status) ? status : 'mixed';
                    const selected = row.id === this.selected;
                    const text = clustered ? String(group.length) :
                        rules.empty(row.eliAvailableSf) ? '•' : Math.round(row.eliAvailableSf / 1000) + 'k';
                    const label = document.createElement('span');
                    label.className = 'ei-pin-label';
                    label.textContent = text;
                    const marker = L.marker(this.coords(row), {
                        icon: L.divIcon({className: ['ei-pin', kind, clustered ? 'cluster' : 'single', selected && 'selected']
                            .filter(Boolean).join(' '), html: label, iconSize: [0, 0], iconAnchor: [0, 0]}),
                        zIndexOffset: selected ? 1000 : 0,
                        title: group.length > 1 ? group.length + ' properties' : row.name || 'Property',
                    }).addTo(this.markers);
                    marker.on('click', () => {
                        if (group.length === 1) {
                            this.select(row);
                            return;
                        }
                        if (this.map.getZoom() < 16 && group.some(item =>
                            item.eliLatitude !== row.eliLatitude || item.eliLongitude !== row.eliLongitude)) {
                            this.map.fitBounds(group.map(item => this.coords(item)), {
                                padding: [50, 50], maxZoom: Math.max(this.map.getZoom() + 2, 14),
                            });
                            return;
                        }
                        const list = document.createElement('div');
                        for (const item of group) {
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.textContent = item.name || 'Property';
                            button.onclick = () => this.select(item);
                            list.append(button, document.createElement('br'));
                        }
                        L.popup().setLatLng(this.coords(row)).setContent(list).openOn(this.map);
                    });
                }
            }

            open(row) {
                this.map.closePopup();
                if (!rules.location(row)) return;
                const location = this.coords(row);
                this.map.panInside(location, {padding: [45, 45]});
                L.popup({offset: [0, -12]}).setLatLng(location).setContent(this.popup(row)).openOn(this.map);
            }

            resize() {
                this.map.invalidateSize();
            }

            remove() {
                this.map.remove();
            }
        };
    });
