define('eli-industrial-crm:views/account-requests', ['view'], View => {
    function node(tag, text) {
        const result = document.createElement(tag);
        if (text) result.textContent = text;
        return result;
    }

    function select(label, choices, parent) {
        const wrapper = node('label', label);
        const input = node('select');
        input.className = 'form-control';
        input.add(new Option('Choose ' + label.toLowerCase(), ''));
        for (const item of choices) input.add(new Option(item.name, item.id));
        wrapper.append(input);
        parent.append(wrapper);
        return input;
    }

    return class extends View {
        template = 'eli-industrial-crm:account-requests';

        afterRender() {
            this.load();
        }

        status(text) {
            const notice = this.el.querySelector('[data-review-status]');
            notice.hidden = !text;
            notice.textContent = text;
        }

        async load() {
            const host = this.el.querySelector('[data-request-list]');
            host.replaceChildren(node('p', 'Loading account requests…'));
            try {
                const data = await Espo.Ajax.getRequest('EliAccountReview');
                host.replaceChildren(...data.requests.map(row => this.card(row, data)));
                if (!data.requests.length) host.append(node('p', 'No account requests.'));
            } catch {
                host.replaceChildren();
                this.status('Could not load account requests.');
            }
        }

        card(row, data) {
            const card = node('article');
            card.className = 'eli-access-request';
            card.append(node('h2', row.name), node('p', row.status), node('p', row.emailAddress + ' · ' + row.companyRole),
                node('p', 'Username: ' + row.requestedUsername));
            if (row.requestNote) card.append(node('p', row.requestNote));
            if (row.reviewedAt) card.append(node('p', 'Reviewed ' + new Date(row.reviewedAt * 1000).toLocaleString()));
            if (row.status !== 'Approval pending') return card;
            card.append(node('p', 'Review before ' + new Date(row.expiresAt * 1000).toLocaleString()));
            const role = select('Role', data.roles, card);
            const team = select('Team', data.teams, card);
            const decide = async decision => {
                if (decision === 'approve' && (!role.value || !team.value)) {
                    this.status('Choose a role and team before approving.');
                    return;
                }
                approve.disabled = reject.disabled = true;
                this.status('');
                try {
                    await Espo.Ajax.postRequest('EliAccountReview', {
                        id: row.id, proof: row.proof, decision, roleId: role.value, teamId: team.value,
                    });
                    await this.load();
                    this.status(decision === 'approve' ? 'Account approved.' : 'Request rejected.');
                } catch (xhr) {
                    this.status(xhr?.getResponseHeader?.('X-Status-Reason') || 'Could not complete the review. Refresh and try again.');
                } finally {
                    approve.disabled = reject.disabled = false;
                }
            };
            const approve = node('button', 'Approve');
            const reject = node('button', 'Reject');
            approve.className = 'btn btn-primary';
            reject.className = 'btn btn-default';
            approve.onclick = () => decide('approve');
            reject.onclick = () => decide('reject');
            card.append(approve, reject);
            return card;
        }
    };
});
