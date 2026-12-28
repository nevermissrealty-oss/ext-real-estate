define('eli-industrial-crm:views/contact-detail-bottom', ['views/record/detail-bottom'], Bottom => class extends Bottom {
    addRelationshipPanel(name, definition) {
        if (['opportunities', 'requestsPrimary', 'eliQuickActivities', 'targetLists'].includes(name)) return;
        super.addRelationshipPanel(name, definition);
    }

    alterPanels(layoutData) {
        const layout = {...(layoutData || this.layoutData || {})};
        for (const [name, index] of [['eliWorkingNotes', -2], ['stream', -1]]) {
            const panel = this.panelList.find(item => item.name === name);
            if (!panel) continue;
            panel.index = index;
            if (name === 'eliWorkingNotes') panel.label = 'Working Notes';
            if (layout[name]) layout[name] = {...layout[name], index};
        }
        super.alterPanels(layout);
    }
});
