<main class="eli-quick-log">
    <header class="ql-header">
        <div>
            <h1>Quick Log</h1>
            <p>Say it once. We file it right.</p>
        </div>
        <span class="ql-ready">Ready</span>
    </header>
    <section class="ql-language" aria-label="Natural-language Quick Log">
        <div class="ql-composer">
            <h2>Log in your own words</h2>
            <div class="ql-examples">
                <p><strong>Examples:</strong> Try saying:</p>
                <div class="ql-example-list">
                    <button type="button" class="ql-example" data-starter="Called "><i class="fas fa-phone" aria-hidden="true"></i> Called</button>
                    <button type="button" class="ql-example" data-starter="Showed "><i class="far fa-building" aria-hidden="true"></i> Showed</button>
                    <button type="button" class="ql-example" data-starter="Received new requirement: "><i class="fas fa-plus" aria-hidden="true"></i> New requirement</button>
                    <button type="button" class="ql-example" data-starter="Property no longer available: "><i class="fas fa-ban" aria-hidden="true"></i> Property unavailable</button>
                </div>
            </div>
        </div>
        <div class="ql-empty-review">
            <svg viewBox="0 0 96 96" width="80" height="80" aria-hidden="true" focusable="false">
                <path d="M46 9c5 23 13 31 35 36-22 5-30 13-35 36-5-23-13-31-35-36C33 40 41 32 46 9ZM76 3c2 9 6 13 15 15-9 2-13 6-15 15-2-9-6-13-15-15C70 16 74 12 76 3ZM17 56c2 9 6 13 15 15-9 2-13 6-15 15-2-9-6-13-15-15C11 69 15 65 17 56Z" fill="currentColor"/>
            </svg>
            <h2>Your parsed log will appear here</h2>
            <p>Nothing saves until you confirm.</p>
        </div>
    </section>
    <div class="ql-status" role="status" aria-live="polite"></div>
    <details class="ql-manual">
    <summary>Edit details / log manually</summary>
    <form class="ql-form">
        <label>Date <input class="form-control" type="date" name="date" required></label>
        <div data-picker="contact"></div>
        <div data-picker="property"></div>
        <details class="ql-links">
            <summary>Opportunity, Requirement, and follow-up</summary>
            <div class="ql-options">
                <label>Opportunity <select class="form-control" name="opportunityId" disabled></select></label>
                <label>Requirement <select class="form-control" name="requirementId" disabled></select></label>
                <label>Follow-up due date <input class="form-control" type="date" name="followUp"></label>
            </div>
            <div class="ql-link-status" role="status"></div>
        </details>
        <label>Notes <textarea class="form-control" name="notes" rows="4" maxlength="10000"></textarea></label>
        <details>
            <summary>Communication type and interest</summary>
            <div class="ql-options">
                <label>Communication Type
                    <select class="form-control" name="communicationType">
                        <option>Showing</option><option>Email</option><option>Call</option><option>Text</option>
                    </select>
                </label>
                <label>Interest Status
                    <select class="form-control" name="interestStatus">
                        <option value="">Not entered</option><option>Interested</option>
                        <option>Not Interested</option><option>Under Consideration</option>
                    </select>
                </label>
            </div>
        </details>
        <button class="btn btn-primary" type="submit">Save activity</button>
    </form>
    </details>
    <a class="ql-dashboard" href="#Home/dashboard">Dashboard</a>
</main>
