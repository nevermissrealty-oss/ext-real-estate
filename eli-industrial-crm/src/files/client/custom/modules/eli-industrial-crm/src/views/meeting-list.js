define('eli-industrial-crm:views/meeting-list', ['views/list', 'eli-industrial-crm:views/meeting-start'], (List, start) =>
    class extends List {
        afterRender() {
            super.afterRender();
            this.el.querySelector('.eli-start-meeting')?.remove();
            const region = document.createElement('section');
            region.className = 'eli-start-meeting';
            this.el.prepend(region);
            start(this, region);
        }
    });
