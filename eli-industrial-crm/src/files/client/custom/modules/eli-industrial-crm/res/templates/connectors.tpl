<div class="eli-connectors">
    <header class="ec-heading">
        <div>
            <h1>Connectors</h1>
            <p>Manage your own connections. Provider access is read-only. Proposed changes stay in the CRM Approval Queue.</p>
            <a class="btn ec-button" href="#EliConnectors/automations" data-role="automations-link" hidden>Automations</a>
            <a class="btn ec-button" href="#EliConnectors/intake" data-role="intake-settings" hidden>Email intake</a>
        </div>
        <button class="btn ec-button ec-refresh" type="button" data-action="refresh">
            <span class="fas fa-sync-alt" aria-hidden="true"></span> Refresh status
        </button>
    </header>
    <div class="ec-notice" data-role="notice" role="status" aria-live="polite" hidden>
        <span class="fas fa-info-circle" aria-hidden="true"></span>
        <span data-role="notice-text"></span>
    </div>
    <div class="ec-cards" data-role="connectors"></div>
</div>
