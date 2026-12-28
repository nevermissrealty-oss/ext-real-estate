define('eli-industrial-crm:views/opportunity-pipelines', ['view'], View => {
    function node(tag, text, css) {
        const element = document.createElement(tag);
        if (text != null) element.textContent = text;
        if (css) element.className = css;
        return element;
    }

    function button(title, handler) {
        const control = node('button', title, 'btn btn-default');
        control.type = 'button';
        control.onclick = handler;
        return control;
    }

    function link(deal, edit = false) {
        const item = node('a', deal.name || 'Unnamed opportunity');
        item.href = '#Opportunity/' + (edit ? 'edit/' : 'view/') + encodeURIComponent(deal.id);
        return item;
    }

    const money = deal => {
        if (deal.amount == null || deal.amount === '') return 'Not entered';
        return /^[A-Z]{3}$/.test(deal.currency || '') ?
            new Intl.NumberFormat('en-US', {style: 'currency', currency: deal.currency}).format(Number(deal.amount)) :
            Number(deal.amount).toLocaleString('en-US');
    };

    return class extends View {
        template = 'eli-industrial-crm:opportunity-pipelines';

        afterRender() {
            this.root = this.el.querySelector('.eli-pipelines');
            this.pipelines = this.getMetadata().get('clientDefs.Opportunity.eliPipelines');
            this.transitions = this.getMetadata().get('clientDefs.Opportunity.eliStageTransitions');
            const first = Object.keys(this.pipelines)[0];
            try {
                const saved = sessionStorage.getItem('eli-opportunity-pipeline');
                this.pipeline = Object.hasOwn(this.pipelines, saved) ? saved : first;
            } catch {
                this.pipeline = first;
            }
            this.status = this.root.querySelector('.ep-status');
            this.board = this.root.querySelector('.ep-board');
            this.search = this.root.querySelector('input[type=search]');
            this.stage = this.root.querySelector('[data-role=stage-filter]');
            this.search.oninput = () => this.renderBoard();
            this.stage.onchange = () => this.renderBoard();
            this.root.querySelector('.ep-toolbar').append(button('Clear filters', () => {
                this.search.value = this.stage.value = '';
                this.renderBoard();
            }));
            this.load();
        }

        async load() {
            this.status.textContent = 'Loading opportunities…';
            try {
                this.dataSet = await Espo.Ajax.getRequest('EliOpportunityPipelines');
                if (!this.root.isConnected) return;
                this.status.textContent = '';
                if (this.dataSet.canCreate) {
                    const create = node('a', 'Create Opportunity', 'btn btn-primary');
                    create.href = '#Opportunity/create';
                    this.root.querySelector('.ep-heading').append(create);
                }
                this.select(this.pipeline);
            } catch {
                this.status.textContent = 'Opportunities could not be loaded. Refresh to try again.';
            }
        }

        select(pipeline) {
            this.pipeline = pipeline;
            this.board.replaceChildren();
            try {
                if (pipeline !== 'review') sessionStorage.setItem('eli-opportunity-pipeline', pipeline);
            } catch {
                // The selected board still works without storage.
            }
            this.status.textContent = '';
            const tabs = this.root.querySelector('.ep-tabs');
            tabs.replaceChildren();
            for (const [key, label] of [...Object.keys(this.pipelines).map(name => [name, name]),
                ['review', `Needs review (${this.dataSet.review.length})`]]) {
                const tab = button(label, () => this.select(key));
                tab.setAttribute('aria-pressed', String(pipeline === key));
                tabs.append(tab);
            }
            const any = node('option', 'All stages');
            any.value = '';
            this.stage.replaceChildren(any, ...(this.pipelines[pipeline] || []).map(stage => {
                const option = node('option', this.stageLabel(stage));
                option.value = stage;
                return option;
            }));
            this.stage.parentElement.hidden = pipeline === 'review';
            this.renderBoard();
        }

        renderBoard() {
            if (!this.dataSet) return;
            const totals = this.root.querySelector('.ep-totals');
            const query = this.search.value.trim().toLowerCase();
            const matches = deal => (deal.name || '').toLowerCase().includes(query);
            const scroll = this.board.querySelector('.ep-columns')?.scrollLeft || 0;
            this.board.replaceChildren();
            if (this.pipeline === 'review') {
                const review = this.dataSet.review.filter(matches);
                totals.textContent = `${review.length} opportunities are pending a reviewed stage mapping.`;
                for (const deal of review) {
                    const card = node('article', null, 'ep-card');
                    card.append(link(deal), node('p', `Recorded pipeline: ${deal.pipeline || '—'} · Recorded stage: ${deal.stage ? this.stageLabel(deal.stage) : '—'}`));
                    this.board.append(card);
                }
                return;
            }
            const deals = this.dataSet.deals.filter(deal => deal.pipeline === this.pipeline && matches(deal) &&
                (!this.stage.value || this.stage.value === deal.stage));
            totals.textContent = `${deals.length} shown`;
            const scroller = node('div', null, 'ep-columns');
            for (const stage of this.pipelines[this.pipeline]) {
                // Keep the entire stage sequence, including empty columns, when filtering.
                const column = node('section', null, 'ep-column');
                column.dataset.stage = stage;
                const rows = deals.filter(deal => stage === deal.stage);
                column.append(node('h2', this.stageLabel(stage)), node('span', String(rows.length), 'ep-count'));
                column.ondragover = event => {
                    if (this.drag?.pipeline === this.pipeline && this.transitions[this.pipeline]?.[this.drag.stage]?.includes(stage)) event.preventDefault();
                };
                column.ondrop = event => {
                    event.preventDefault();
                    if (this.drag?.pipeline === this.pipeline) this.move(this.drag, stage);
                    this.drag = null;
                };
                for (const deal of rows) column.append(this.card(deal));
                scroller.append(column);
            }
            this.board.append(scroller);
            scroller.scrollLeft = scroll;
        }

        card(deal) {
            const card = node('article', null, 'ep-card');
            card.append(link(deal));
            const stage = node('span', this.stageLabel(deal.stage), 'ep-stage-pill');
            stage.dataset.result = deal.stage === 'Closed/Won' ? 'won' : deal.stage === 'Lost' ? 'lost' : 'open';
            card.append(stage);
            const number = new Intl.NumberFormat('en-US');
            const specs = deal.availableSf != null ? `${number.format(deal.availableSf)} SF available` :
                deal.buildingSf != null ? `${number.format(deal.buildingSf)} SF total` : null;
            const facts = [
                ['Property', [deal.property, specs].filter(Boolean).join(' · ')],
                ['Contact', deal.contact], ['Amount', deal.amount == null ? null : money(deal)],
                ['Next step', deal.nextStep], ['Close date', deal.closeDate && this.getDateTime().toDisplayDate(deal.closeDate)],
            ];
            const details = node('dl', null, 'ep-card-facts');
            for (const [name, value] of facts) {
                if (value) details.append(node('dt', name), node('dd', value));
            }
            if (details.childElementCount) card.append(details);
            if (!deal.canMove) return card;
            card.draggable = true;
            card.ondragstart = event => {
                this.drag = deal;
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', deal.name || 'Opportunity');
            };
            card.ondragend = () => { this.drag = null; };
            const control = node('select', null, 'form-control ep-move');
            control.setAttribute('aria-label', 'Move ' + deal.name);
            const placeholder = node('option', 'Move to stage…');
            placeholder.value = '';
            control.append(placeholder, ...(this.transitions[deal.pipeline]?.[deal.stage] || [])
                .map(stage => {
                    const option = node('option', this.stageLabel(stage));
                    option.value = stage;
                    return option;
                }));
            control.onchange = () => {
                if (!control.value) return;
                if (!window.confirm(`Move ${deal.name || 'this opportunity'} from ${this.stageLabel(deal.stage)} to ${this.stageLabel(control.value)}?`)) {
                    control.value = '';
                    this.status.textContent = 'Move canceled.';
                    return;
                }
                this.move(deal, control.value);
            };
            card.append(control);
            return card;
        }

        async move(deal, stage) {
            if (this.moving || !this.transitions[deal.pipeline]?.[deal.stage]?.includes(stage)) return;
            this.moving = true;
            this.status.textContent = 'Saving stage…';
            try {
                await Espo.Ajax.postRequest('EliOpportunityPipelines', {
                    id: deal.id, pipeline: deal.pipeline, from: deal.stage, stage,
                });
                deal.stage = stage;
                this.status.textContent = 'Moved to ' + this.stageLabel(stage) + '.';
            } catch {
                this.status.textContent = 'Stage could not be saved. Refresh the board and try again.';
            } finally {
                this.moving = false;
                this.renderBoard();
            }
        }

        stageLabel(stage) {
            return this.getLanguage().translateOption(stage, 'eliStage', 'Opportunity');
        }
    };
});
