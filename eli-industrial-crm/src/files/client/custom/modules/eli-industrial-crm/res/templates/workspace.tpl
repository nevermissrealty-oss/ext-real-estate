<section class="eli-workspace{{#if assistant}} eli-assist{{/if}}">
    {{#if assistant}}
    <header class="eli-assist-top">
        <div><a href="#EliWorkspace">Workspace</a> <span aria-hidden="true">/</span> <strong>Bussel Assist</strong></div>
        <div class="eli-assist-state"><span>Private workspace</span> Dry run · SMS off</div>
    </header>
    <div class="eli-assist-content">
    {{else}}
    <header class="eli-header">
        <div class="eli-brand">
            <img src="client/custom/modules/eli-industrial-crm/res/bussel-realty.png" alt="Bussel Realty" width="36" height="41">
            <div>
                <p class="eli-kicker">BUSSEL REALTY · INDUSTRIAL</p>
                <h1>Workspace</h1>
            </div>
        </div>
        <span class="eli-badge">Dry run · SMS off</span>
    </header>
    {{/if}}
    <nav aria-label="{{#if assistant}}Bussel Assist{{else}}Industrial workspace{{/if}}" class="eli-navigation">
        {{#unless assistant}}
        <button type="button" class="btn btn-default" data-panel="overview">Overview</button>
        <button type="button" class="btn btn-default" data-panel="inquiry">Listing inquiry</button>
        <button type="button" class="btn btn-default" data-panel="matcher">Match requirements</button>
        <button type="button" class="btn btn-default" data-panel="showing">Record showing</button>
        <button type="button" class="btn btn-default" data-panel="queue">Approval queue</button>
        <button type="button" class="btn btn-default" data-panel="leaseFollowUp">Lease follow-up</button>
        <button type="button" class="btn btn-default" data-panel="reports">Reports</button>
        {{/unless}}
        <button type="button" class="btn btn-default" data-panel="askAi">Ask AI</button>
        <button type="button" class="btn btn-default" data-panel="doIt">Let AI Do It</button>
    </nav>
    <p class="eli-status" role="status" aria-live="polite"></p>
    <div class="eli-panel"></div>
    {{#if assistant}}</div>{{/if}}
</section>
