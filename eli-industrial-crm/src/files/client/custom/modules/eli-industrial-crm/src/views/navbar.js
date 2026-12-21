define(['views/site/navbar', 'eli-industrial-crm:views/not-found'], (Navbar, NotFound) => {
    const icons = {
        Home: 'home',
        EliQuickLog: 'clipboard-list',
        EliWorkspace: 'layer-group',
        EliAssistant: 'robot',
        RealEstateProperty: 'warehouse',
        RealEstateRequest: 'search-location',
        Opportunity: 'handshake',
        EliShowings: 'map-marked-alt',
        Task: 'tasks',
        EliReports: 'chart-bar',
        Account: 'building',
        Contact: 'address-card',
        Lead: 'user-plus',
        Email: 'envelope',
        Meeting: 'users',
        Call: 'phone',
        Calendar: 'calendar-alt',
        Campaign: 'bullhorn',
        TargetList: 'bullseye',
        Document: 'file-alt',
        User: 'user',
        Team: 'people-carry',
        WorkingTimeCalendar: 'business-time',
        EmailTemplate: 'mail-bulk',
        Template: 'file-code',
        Import: 'file-import',
    };
    const hidden = /^(Case|KnowledgeBaseArticle)$/i;
    const approverTabs = ['RealEstateProperty', 'RealEstateRequest', 'Opportunity', 'Task', 'Contact', 'Account',
        'Lead', 'Meeting', 'Call', 'Calendar'];

    return class extends Navbar {
        getTabList() {
            const filter = tabs => {
                const visible = [];
                for (const tab of tabs) {
                    if (!tab) continue;
                    if (typeof tab === 'string' && hidden.test(tab)) continue;
                    if (tab?.type === 'url' && /#(?:Case|KnowledgeBaseArticle)(?:[/?]|$)/i.test(tab.url || '')) continue;
                    if (Array.isArray(tab?.itemList)) {
                        const itemList = filter(tab.itemList);
                        if (!itemList.some(item => !this.tabsHelper.isTabDivider(item))) continue;
                        visible.push({...tab, itemList});
                        continue;
                    }
                    visible.push(tab);
                }

                return visible.filter((tab, index) => {
                    if (tab?.type !== 'divider' || !/^\$?Support$/i.test(tab.text || '')) return true;
                    const next = visible[index + 1];
                    return next && !this.tabsHelper.isTabDivider(next) && !this.tabsHelper.isTabMoreDelimiter(next);
                });
            };

            const tabs = filter(super.getTabList());
            if (!this.eliIsApprover) return tabs;
            const available = tabs.flatMap(tab => typeof tab === 'string' ? [tab] : (tab.itemList || []));
            return [...tabs, ...approverTabs.filter(scope => !available.includes(scope) && this.tabsHelper.checkTabAccess(scope))];
        }

        prepareTabItemDefs(params, tab, index, vars) {
            const def = super.prepareTabItemDefs(params, tab, index, vars);
            if (!def.isDivider && this.isSide()) {
                const icon = typeof tab === 'string' ? icons[tab] : null;
                def.iconClass = icon ? 'fas fa-' + icon : def.iconClass || 'fas fa-link';
            }
            return def;
        }

        afterRender() {
            super.afterRender();
            this.element.classList.remove('eli-operations-allowed');
            this.eliWorkspaceStatus ??= Espo.Ajax.getRequest('EliWorkspace/summary');
            this.eliWorkspaceStatus.then(async summary => {
                if (!this.element?.isConnected) return;
                if (summary.canViewOperations) this.element.classList.add('eli-operations-allowed');
                if (!summary.approver || this.eliIsApprover) return;
                this.eliIsApprover = true;
                this.setupTabDefsList();
                await this.reRender();
                this.selectTab(this.currentTab);
            }).catch(() => {});
            this.element.classList.remove('eli-import-allowed');
            Espo.Ajax.getRequest('EliSpreadsheetImport', {}, {error: xhr => { xhr.errorIsHandled = true; }}).then(() => {
                if (this.element?.isConnected) this.element.classList.add('eli-import-allowed');
            }).catch(error => { if (error) error.errorIsHandled = true; });
            const base = this.getBaseController();
            if (!base.eliNotFoundInstalled) {
                base.eliNotFoundInstalled = true;
                base.error404 = () => base.entire(new NotFound());
            }

            if (!this.isSide()) return;
            this.element.classList.add('eli-sidebar');
            for (const link of this.element.querySelectorAll('.tabs a')) {
                const label = link.querySelector(':scope > .full-label')?.textContent.trim();
                if (label) {
                    link.title = label;
                    link.setAttribute('aria-label', label);
                }
            }
            const overflow = this.element.querySelector('#nav-more-tabs-dropdown');
            overflow?.setAttribute('aria-label', 'More navigation');
            if (overflow) overflow.title = 'More navigation';

            const toggle = this.element.querySelector('.minimizer');
            toggle.addEventListener('keydown', event => {
                if (event.key !== ' ' && event.key !== 'Enter') return;
                event.preventDefault();
                toggle.click();
            });
            this.updateMinimizer();
        }

        switchMinimizer() {
            super.switchMinimizer();
            this.updateMinimizer();
        }

        updateMinimizer() {
            if (!this.isSide()) return;
            const toggle = this.element.querySelector('.minimizer');
            const minimized = this.isMinimized();
            const label = minimized ? 'Expand sidebar' : 'Collapse sidebar';
            toggle.title = label;
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('aria-expanded', String(!minimized));
        }

        adjustSide() {
            super.adjustSide();
            // The sidebar and its flyouts scroll independently of the record page.
            $(window).off('scroll.navbar').on('scroll.navbar', () => {
                this.$navbarRight.toggleClass('shadowed', window.scrollY > 0);
            });
        }

        adjustBodyMinHeightSide() {
            document.body.style.minHeight = '';
        }

        selectTab(name) {
            const page = window.location.hash.split('/')[1];
            const imports = {Lead: 'leads', Contact: 'contacts', Account: 'companies', RealEstateProperty: 'properties',
                RealEstateRequest: 'requirements', EliListing: 'listings', Opportunity: 'opportunities', Task: 'tasks', EliNote: 'notes'};
            const type = Object.hasOwn(imports, name) ? imports[name] : null;
            for (const link of this.element.querySelectorAll('a[href^="#EliSpreadsheetImport"]')) {
                link.href = '#EliSpreadsheetImport' + (type ? '/spreadsheetImport/kind=' + type : '');
            }
            const workspaceTab = {showing: 'EliShowings', showings: 'EliShowings', reports: 'EliReports', match: 'RealEstateRequest'};
            const propertyChild = ['EliListing', 'EliLease'].includes(name);
            super.selectTab(propertyChild ? 'RealEstateProperty' : name === 'EliWorkspace' ? workspaceTab[page] || name : name);

            const parent = this.element.querySelector('li.tab[data-name="EliAssistant"]');
            if (!parent) return;

            let children = parent.querySelector('.eli-assist-subnav');
            if (!children) {
                children = document.createElement('ul');
                children.className = 'eli-assist-subnav list-unstyled';
                children.setAttribute('aria-label', 'Bussel Assist');
                for (const [scope, label, glyph] of [
                    ['EliAssistant', 'Ask AI', 'comment-dots'],
                    ['EliAssistActionPage', 'Let AI Do It', 'bolt'],
                ]) {
                    const item = document.createElement('li');
                    const link = document.createElement('a');
                    link.className = 'nav-link';
                    link.href = '#' + scope;
                    link.title = label;
                    const icon = document.createElement('span');
                    icon.className = 'eli-nav-child-icon fas fa-' + glyph;
                    icon.setAttribute('aria-hidden', 'true');
                    const text = document.createElement('span');
                    text.className = 'eli-nav-child-label';
                    text.textContent = label;
                    link.append(icon, text);
                    item.append(link);
                    children.append(item);
                }
                parent.append(children);
            }

            const active = name === 'EliAssistant' || name === 'EliAssistActionPage';
            if (this.isSide()) parent.classList.remove('active');
            else parent.classList.toggle('active', active);
            children.hidden = !active;
            for (const link of children.querySelectorAll('a')) {
                if (link.hash === '#' + name) link.setAttribute('aria-current', 'page');
                else link.removeAttribute('aria-current');
            }
        }
    };
});
