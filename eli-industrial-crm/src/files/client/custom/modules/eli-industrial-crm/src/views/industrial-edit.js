define('eli-industrial-crm:views/industrial-edit', ['views/edit'], Edit => {
    return class extends Edit {
        afterRender() {
            super.afterRender();
            const field = this.options.params?.field;
            if (typeof field !== 'string' || !/^(?:eli|address)[A-Za-z]+$/.test(field)) return;

            this.getRecordView().whenRendered().then(() => {
                const name = field.startsWith('address') ? 'address' : field;
                const cell = this.el.querySelector(`.cell[data-name="${name}"]`);
                const control = cell?.querySelector(`:is(input, textarea, select)[data-name="${field}"]`) ??
                    cell?.querySelector(':is(input:not([type=hidden]), textarea, select)');
                if (!control) return;
                control.focus({preventScroll: true});
                cell.scrollIntoView({block: 'center'});
            });
        }
    };
});
