define('eli-industrial-crm:handlers/empty-list', [], () => {
    const copy = {
        Lead: ['No leads yet', 'Track a prospective tenant, buyer, landlord, or seller before qualifying the deal.', 'Create lead', '#Lead/create'],
        Meeting: ['No meetings yet', 'Record a property showing or review upcoming visits.', 'Record showing', '#EliWorkspace/showing'],
        Call: ['No calls recorded', 'Keep notes on industrial prospecting and follow-up calls here.', 'Add a working note', '#EliNote/create'],
        Case: ['No cases yet', 'Use cases to track internal service or support questions.', 'Create case', '#Case/create'],
        KnowledgeBaseArticle: ['No articles yet', 'Keep internal brokerage procedures and reference notes here.', 'Draft article', '#KnowledgeBaseArticle/create'],
        Email: ['No email records', 'Demo messages go through the Approval Queue. Approval records a dry run only.', 'Request approval', '#EliWorkspace/inquiry'],
        EliListing: ['No listings yet', 'Link a property to a represented company or contact to start a listing.', 'Create listing', '#EliListing/create'],
        EliLease: ['No current leases', 'Record a signed lease with the property, tenant, start date, and expiration.', 'Record lease', '#EliLease/create'],
        EliNote: ['No working notes yet', 'Use a note to record internal property or brokerage follow-up.', 'Add a working note', '#EliNote/create'],
    };

    return class {
        process(view) {
            const [heading, detail, action, href] = copy[view.scope || view.entityType] ?? [];
            if (!heading) return;
            view.on('after:render', () => {
                const empty = view.el.querySelector('.no-data');
                if (!empty || view.collection?.data?.where?.length) return;

                const title = document.createElement('strong');
                title.textContent = heading;
                const body = document.createElement('p');
                body.textContent = detail;
                empty.replaceChildren(title, body);
                const target = href.split('/')[0].slice(1);
                if (target !== 'EliWorkspace' && !view.getAcl().checkScope(target, 'create')) return;
                if (view.scope === 'Meeting' && !view.getAcl().checkScope('Meeting', 'create')) return;

                const link = document.createElement('a');
                link.className = 'btn btn-default';
                link.textContent = action;
                link.href = href;
                empty.append(link);
            });
        }
    };
});
