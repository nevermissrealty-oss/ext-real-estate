define('eli-industrial-crm:views/meeting-field-notes', ['eli-industrial-crm:views/quick-log-mic'], dictate => {
    const api = 'EliWorkspace/meeting-field';

    function node(tag, text = '') {
        const element = document.createElement(tag);
        element.textContent = text;
        return element;
    }

    function control(parent, title, tag = 'input', type = 'text', value = '') {
        const label = node('label', title);
        label.style.display = 'block';
        const field = node(tag);
        if (tag === 'input') field.type = type;
        field.className = type === 'checkbox' ? '' : 'form-control';
        field.value = value;
        label.append(field);
        parent.append(label);
        return field;
    }

    function button(title, handler, block = false) {
        const item = node('button', title);
        item.type = 'button';
        item.className = 'btn btn-default' + (block ? ' btn-block' : '');
        item.onclick = handler;
        return item;
    }

    const address = p => p.address || [p.addressStreet, p.addressCity, p.addressState, p.addressPostalCode].filter(Boolean).join(', ');
    const encode = file => new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result.split(',')[1]);
        reader.onerror = () => reject(new Error('A photo could not be read.'));
        reader.readAsDataURL(file);
    });

    return function attach(region, meetingId, propertyPanel) {
        let stopMic;
        let generation = 0;
        let working = false;
        const status = node('p');
        status.setAttribute('role', 'status');
        const view = node('div');
        region.append(status, view);

        const refresh = async () => {
            const token = ++generation;
            stopMic?.();
            stopMic = null;
            try {
                const data = await Espo.Ajax.getRequest(api, {id: meetingId}, {error: xhr => { xhr.errorIsHandled = true; }});
                if (region.isConnected && token === generation) render(data);
            } catch (error) {
                if (error?.status !== 403) status.textContent = 'Meeting notes could not be loaded.';
            }
        };
        const save = async (event, payload) => {
            if (working) return;
            working = true;
            const control = event.currentTarget;
            control.disabled = true;
            try {
                status.textContent = '';
                await Espo.Ajax.postRequest(api, {meetingId, ...await payload()});
                await refresh();
                propertyPanel.dispatchEvent(new Event('meeting-notes-changed'));
                status.textContent = 'Meeting notes updated.';
            } catch (error) {
                if (error?.status) error.errorIsHandled = true;
                status.textContent = error?.getResponseHeader?.('X-Status-Reason') || error?.message || 'The note could not be saved.';
            } finally {
                working = false;
                control.disabled = false;
            }
        };

        function render(data) {
            const summary = data.summary;
            view.replaceChildren(node('h3', 'Property notes'));
            if (data.type !== 'General') {
                view.append(node('p', `${summary.visited} properties visited · ${summary.conversations} conversations · ${summary.newLeads} new leads`));
            }
            const groupById = new Map(data.groups.map(p => [p.id, p]));
            const linked = new Set(data.properties.map(p => p.id));
            const editor = node('section');
            if (data.canEdit && data.type !== 'General') {
                view.append(button('Add unlisted property', () => showEditor(editor, data), true));
            }
            view.append(editor);
            for (const property of [...data.properties, ...data.groups.filter(p => !linked.has(p.id))]) {
                const section = node('section');
                const title = node('h4');
                const link = node('a', address(property) || property.name);
                link.href = '#RealEstateProperty/view/' + encodeURIComponent(property.id);
                title.append(link);
                if (!linked.has(property.id)) title.append(' (removed from meeting)');
                section.append(title);
                if (data.canEdit && linked.has(property.id)) {
                    section.append(button('Add note', () => showEditor(editor, data, property)));
                }
                for (const note of groupById.get(property.id)?.notes || []) {
                    const entry = node('article');
                    entry.append(node('strong', `${note.outcome} · ${note.notedAt} UTC`));
                    if (note.body) {
                        const text = node('p', note.body);
                        text.style.whiteSpace = 'pre-wrap';
                        entry.append(text);
                    }
                    const facts = [note.occupancy, note.condition, note.signPhone].filter(Boolean);
                    if (facts.length) entry.append(node('p', facts.join(' · ')));
                    for (const [index, id] of (note.photoIds || []).entries()) {
                        const photo = node('a', `Photo ${index + 1} `);
                        photo.href = '?entryPoint=image&id=' + encodeURIComponent(id);
                        photo.target = '_blank';
                        photo.rel = 'noopener';
                        entry.append(photo);
                    }
                    if (data.canEdit) {
                        entry.append(button('Edit note', () => showEditor(editor, data, property, note)),
                            button('Delete note', event => {
                                if (!window.confirm('Delete this note and its photos?')) return;
                                save(event, () => ({action: 'delete-note', noteId: note.id, revision: note.revision}));
                            }));
                    }
                    section.append(entry);
                }
                view.append(section);
            }
            if (data.canEdit && data.areaProperties.length) {
                const area = node('section');
                area.append(node('h4', `Other properties in ${data.area}`));
                const filter = control(area, 'Find property', 'input', 'search');
                const choices = node('div');
                area.append(choices);
                const search = () => {
                    const query = filter.value.trim().toLowerCase();
                    const matches = data.areaProperties.filter(p => !linked.has(p.id) && `${p.name} ${address(p)}`.toLowerCase().includes(query));
                    choices.replaceChildren(...matches.map(p => button(address(p) || p.name, () => showEditor(editor, data, p), true)));
                };
                filter.oninput = search;
                search();
                view.append(area);
            }
        }

        function showEditor(editor, data, property, note) {
            stopMic?.();
            editor.replaceChildren(node('h4', property ? (address(property) || property.name) : 'Unlisted property'));
            let newProperty = () => undefined;
            if (!property) newProperty = propertyFields(editor, data);
            const occupancy = control(editor, 'Occupancy', 'input', 'text', note?.occupancy || '');
            const condition = control(editor, 'Condition', 'input', 'text', note?.condition || '');
            const signPhone = control(editor, 'Sign phone', 'input', 'tel', note?.signPhone || '');
            occupancy.maxLength = condition.maxLength = 100;
            signPhone.maxLength = 35;
            const body = control(editor, 'Note', 'textarea', 'text', note?.body || '');
            body.maxLength = 5000;
            const mic = node('div');
            editor.append(mic);
            stopMic = dictate(body, mic);
            const photos = control(editor, 'Photos (up to three JPEGs or PNGs; 4 MB total)', 'input', 'file');
            photos.accept = 'image/jpeg,image/png';
            photos.multiple = true;
            const removed = (note?.photoIds || []).map((id, i) => ({id, toggle: control(editor, `Remove photo ${i + 1}`, 'input', 'checkbox')}));
            const key = crypto.randomUUID();
            const outcome = control(editor, 'Outcome', 'select');
            const outcomes = Array.from(new Set([note?.outcome, ...data.outcomes].filter(Boolean)));
            outcome.append(...outcomes.map(value => new Option(value, value)));
            outcome.value = note?.outcome || data.outcomes[0];
            const payload = async value => {
                const files = [...photos.files];
                if (files.length > 3 || files.reduce((total, file) => total + file.size, 0) > 4 * 1024 * 1024) {
                    throw new Error('Choose up to three photos under 4 MB total.');
                }
                return {action: note ? 'edit-note' : 'add-note', submissionKey: key, noteId: note?.id, revision: note?.revision,
                    outcome: value, body: body.value, occupancy: occupancy.value, condition: condition.value, signPhone: signPhone.value,
                    propertyId: property?.id || '', newProperty: newProperty(), photos: await Promise.all(files.map(encode)),
                    removePhotoIds: removed.filter(item => item.toggle.checked).map(item => item.id)};
            };
            if (note || data.type === 'General') {
                editor.append(button('Save note', event => save(event, () => payload(outcome.value)), true));
            } else {
                outcome.parentElement.hidden = true;
                editor.append(node('p', 'Tap an outcome to save this note.'));
                for (const value of data.outcomes) editor.append(button(value, event => save(event, () => payload(value)), true));
            }
            editor.append(button('Cancel', () => { stopMic?.(); editor.replaceChildren(); }));
            editor.scrollIntoView({block: 'start'});
        }

        function propertyFields(editor, data) {
            const street = control(editor, 'Street');
            const city = control(editor, 'Town', 'input', 'text', data.area);
            const state = control(editor, 'State');
            const zip = control(editor, 'ZIP code');
            const confirmed = control(editor, 'I verified this address', 'input', 'checkbox');
            for (const field of [street, city, state, zip]) field.oninput = () => { confirmed.checked = false; };
            const feedback = node('p');
            const point = {};
            editor.append(button('Use device GPS', () => {
                if (!navigator.geolocation) {
                    feedback.textContent = 'GPS is unavailable. Enter the verified address.';
                    return;
                }
                navigator.geolocation.getCurrentPosition(({coords}) => {
                    point.latitude = coords.latitude;
                    point.longitude = coords.longitude;
                    const exact = data.areaProperties.filter(p => p.eliLatitude != null && p.eliLongitude != null &&
                        Number(p.eliLatitude) === coords.latitude && Number(p.eliLongitude) === coords.longitude);
                    feedback.replaceChildren(node('span', 'GPS coordinates captured. '));
                    if (exact.length === 1) {
                        feedback.append(button('Copy exact CRM pin address', () => {
                            const match = exact[0];
                            street.value = match.addressStreet || '';
                            city.value = match.addressCity || '';
                            state.value = match.addressState || '';
                            zip.value = match.addressPostalCode || '';
                            confirmed.checked = false;
                        }));
                    } else {
                        feedback.append('Enter and verify the street address.');
                    }
                }, () => { feedback.textContent = 'GPS unavailable. Enter the verified address.'; },
                {enableHighAccuracy: true, timeout: 10000});
            }), feedback);
            return () => ({street: street.value, city: city.value, state: state.value, zip: zip.value, confirmed: confirmed.checked, ...point});
        }
        propertyPanel.addEventListener('meeting-properties-changed', refresh);
        refresh();
        return () => {
            generation++;
            stopMic?.();
            propertyPanel.removeEventListener('meeting-properties-changed', refresh);
        };
    };
});
