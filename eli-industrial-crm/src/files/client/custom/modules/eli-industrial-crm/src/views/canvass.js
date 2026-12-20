define('eli-industrial-crm:views/canvass', ['view', 'eli-industrial-crm:views/quick-log-mic'], (View, dictate) => {
    function node(tag, text = '', style = '') {
        const element = document.createElement(tag);
        element.textContent = text;
        element.className = style;
        return element;
    }

    function field(parent, title, tag = 'input', type = 'text') {
        const label = node('label', title, 'form-group');
        label.style.display = 'block';
        const input = node(tag, '', 'form-control');
        if (tag === 'input') input.type = type;
        label.append(input);
        parent.append(label);
        return input;
    }

    const post = data => Espo.Ajax.postRequest('EliWorkspace/canvass', data);
    const get = id => Espo.Ajax.getRequest('EliWorkspace/canvass', id ? {id} : {});
    const address = p => [p.addressStreet, p.addressCity, p.addressState, p.addressPostalCode].filter(Boolean).join(', ');

    return class extends View {
        template = 'eli-industrial-crm:canvass';

        afterRender() {
            this.content = this.el.querySelector('[data-role=canvass]');
            this.status = this.el.querySelector('[data-role=status]');
            this.once('remove', () => this.stopMic?.());
            this.load().catch(error => this.showError(error));
        }

        showError(error) {
            if (error?.status) error.errorIsHandled = true;
            this.status.textContent = error?.getResponseHeader?.('X-Status-Reason') || error?.message ||
                'The canvass could not be updated. Try again.';
        }

        button(title, onClick, block = false) {
            const button = node('button', title, 'btn btn-default' + (block ? ' btn-block' : ''));
            button.type = 'button';
            button.onclick = async () => {
                if (this.saving) return;
                this.saving = true;
                button.disabled = true;
                this.status.textContent = '';
                try {
                    await onClick();
                } catch (error) {
                    this.showError(error);
                } finally {
                    button.disabled = false;
                    this.saving = false;
                }
            };
            return button;
        }

        async load(id) {
            const data = await get(id);
            if (!this.content.isConnected) return;
            this.stopMic?.();
            this.stopMic = null;
            this.content.replaceChildren();
            if (id) this.session(data);
            else this.sessions(data.sessions);
        }

        sessions(sessions) {
            const panel = node('section');
            panel.append(node('h3', 'Start a session'));
            const area = field(panel, 'Town or area (use the CRM town name)');
            const partner = field(panel, 'Partner (optional)');
            area.maxLength = partner.maxLength = 100;
            panel.append(this.button('Start canvassing', async () => {
                const session = await post({action: 'start', area: area.value, partner: partner.value});
                await this.load(session.id);
            }, true), node('h3', 'Recent sessions'));
            for (const session of sessions) {
                panel.append(this.button(`${session.area} · ${session.finishedAt ? 'Finished' : 'Resume'}`,
                    () => this.load(session.id), true));
            }
            this.content.append(panel);
        }

        session(data) {
            const {session, properties} = data;
            this.content.append(this.button('All sessions', () => this.load()), node('h3', session.area),
                node('p', session.partner ? `Partner: ${session.partner}` : 'Solo session'),
                node('p', `${session.visited} properties visited · ${session.conversations} conversations · ${session.newLeads} new leads`));
            if (session.finishedAt) {
                this.content.append(node('p', 'Session finished.'));
                return;
            }

            const map = node('a', 'Open inventory and map');
            map.href = '#RealEstateProperty';
            this.content.append(map);
            const form = node('section');
            this.content.append(this.button('Add an unlisted property', () => this.visitForm(form, data), true), form);
            const search = field(this.content, 'Find a property in this town', 'input', 'search');
            const list = node('div');
            this.content.append(list);
            const visited = new Set(session.visitedPropertyIds);
            const render = () => {
                const needle = search.value.trim().toLowerCase();
                const matches = properties.filter(p => `${p.name} ${address(p)}`.toLowerCase().includes(needle));
                list.replaceChildren(...matches.map(p => this.button(
                    `${visited.has(p.id) ? '✓ ' : ''}${address(p) || p.name}`, () => this.visitForm(form, data, p), true)));
                if (!matches.length) list.append(node('p', 'No listed properties match. You can add an unlisted property.'));
            };
            search.oninput = render;
            render();
            this.content.append(this.button('Finish session', async () => {
                if (!window.confirm('Finish this canvass session?')) return;
                await post({action: 'finish', sessionId: session.id});
                await this.load(session.id);
            }, true));
        }

        visitForm(form, {session, properties, outcomes}, property) {
            this.stopMic?.();
            form.replaceChildren(node('h3', property ? (address(property) || property.name) : 'Unlisted property'));
            const location = {};
            let newProperty = () => null;
            if (!property) {
                const street = field(form, `Street address in ${session.area}`);
                const state = field(form, 'State');
                const zip = field(form, 'ZIP code');
                street.maxLength = 180;
                state.maxLength = 2;
                zip.maxLength = 10;
                const confirm = field(form, 'I verified this address', 'input', 'checkbox');
                confirm.classList.remove('form-control');
                for (const input of [street, state, zip]) input.oninput = () => { confirm.checked = false; };
                const status = node('p');
                form.append(this.button('Use device GPS', () => new Promise(resolve => {
                    if (!navigator.geolocation) {
                        status.textContent = 'GPS is not available. Enter the street address.';
                        resolve();
                        return;
                    }
                    navigator.geolocation.getCurrentPosition(({coords}) => {
                        location.latitude = coords.latitude;
                        location.longitude = coords.longitude;
                        const exact = properties.filter(p => p.eliLatitude != null && p.eliLongitude != null &&
                            Number(p.eliLatitude) === coords.latitude && Number(p.eliLongitude) === coords.longitude);
                        status.replaceChildren(node('span', exact.length === 1
                            ? 'A CRM pin has these exact coordinates. Review its address.'
                            : 'GPS coordinates captured. Enter and verify the street address.'));
                        if (exact.length === 1) {
                            const match = exact[0];
                            status.append(this.button(`Log a visit at ${address(match)}`,
                                () => this.visitForm(form, {session, properties, outcomes}, match)));
                            status.append(this.button('Copy this recorded address to review', () => {
                                street.value = match.addressStreet || '';
                                state.value = match.addressState || '';
                                zip.value = match.addressPostalCode || '';
                                confirm.checked = false;
                            }));
                        }
                        resolve();
                    }, () => {
                        status.textContent = 'GPS location unavailable. You can continue with a verified address.';
                        resolve();
                    }, {enableHighAccuracy: true, timeout: 10000});
                })), status);
                newProperty = () => ({street: street.value, state: state.value, zip: zip.value, confirmed: confirm.checked, ...location});
            }
            const occupancy = field(form, 'Occupancy (optional)');
            const condition = field(form, 'Condition (optional)');
            const signPhone = field(form, 'Sign phone (optional)', 'input', 'tel');
            occupancy.maxLength = condition.maxLength = 100;
            signPhone.maxLength = 35;
            const notes = field(form, 'Visit notes (optional)', 'textarea');
            notes.maxLength = 5000;
            const microphone = node('div');
            this.stopMic = dictate(notes, microphone);
            form.append(microphone);
            const photo = field(form, 'Photo (optional, JPEG or PNG up to 4 MB)', 'input', 'file');
            photo.accept = 'image/jpeg,image/png';
            photo.setAttribute('capture', 'environment');
            form.append(node('h4', 'Tap an outcome to log the visit'));
            const submissionKey = crypto.randomUUID();
            for (const outcome of outcomes) {
                form.append(this.button(outcome, async () => {
                    const image = photo.files[0];
                    if (image && image.size > 4 * 1024 * 1024) throw new Error('Choose a photo under 4 MB.');
                    const encoded = image ? await new Promise((resolve, reject) => {
                        const reader = new FileReader();
                        reader.onload = () => resolve(reader.result.split(',')[1]);
                        reader.onerror = () => reject(new Error('Could not read the photo.'));
                        reader.readAsDataURL(image);
                    }) : null;
                    await post({action: 'visit', sessionId: session.id, submissionKey, propertyId: property?.id || '',
                        newProperty: newProperty(), outcome, notes: notes.value, occupancy: occupancy.value,
                        condition: condition.value, signPhone: signPhone.value, photo: encoded});
                    await this.load(session.id);
                    this.status.textContent = 'Visit saved. Follow-up assigned to Eli.';
                }, true));
            }
            form.scrollIntoView({block: 'start'});
        }
    };
});
