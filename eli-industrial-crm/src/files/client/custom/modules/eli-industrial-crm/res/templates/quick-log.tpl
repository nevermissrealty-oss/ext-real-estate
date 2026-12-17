<main class="eli-quick-log">
    <header class="ql-header">
        <h1>Quick Log</h1>
        <a href="#Home/dashboard">Dashboard</a>
    </header>
    <section class="ql-language" aria-label="Natural-language Quick Log"></section>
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
</main>
