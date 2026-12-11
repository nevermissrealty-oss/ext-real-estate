define(['views/site/navbar'], (Navbar) => class extends Navbar {
    selectTab(name) {
        super.selectTab(name);

        const parent = this.element.querySelector('li.tab[data-name="EliAssistant"]');
        if (!parent) {
            return;
        }

        let children = parent.querySelector('.eli-assist-subnav');
        if (!children) {
            children = document.createElement('ul');
            children.className = 'eli-assist-subnav list-unstyled';
            children.setAttribute('aria-label', 'Bussel Assist');
            for (const [scope, label] of [['EliAssistant', 'Ask AI'], ['EliAssistActionPage', 'Let AI Do It']]) {
                const item = document.createElement('li');
                const link = document.createElement('a');
                link.className = 'nav-link';
                link.href = '#' + scope;
                link.textContent = label;
                item.append(link);
                children.append(item);
            }
            parent.append(children);
        }

        const active = name === 'EliAssistant' || name === 'EliAssistActionPage';
        parent.classList.toggle('active', active);
        children.hidden = !active;
        for (const link of children.querySelectorAll('a')) {
            if (link.hash === '#' + name) {
                link.setAttribute('aria-current', 'page');
            } else {
                link.removeAttribute('aria-current');
            }
        }
    }
});
