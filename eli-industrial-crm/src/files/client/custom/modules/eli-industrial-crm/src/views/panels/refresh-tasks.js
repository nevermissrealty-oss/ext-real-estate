define('eli-industrial-crm:views/panels/refresh-tasks', ['crm:views/record/panels/tasks', 'helpers/record/create-related'],
    (Tasks, CreateRelated) => class extends Tasks {
        actionCreateTask() {
            const link = this.parentScope === 'Account' ? 'tasks' : this.link;
            new CreateRelated(this).process(this.model, link, {
                afterSave: () => this.collection.fetch(),
            });
        }
    });
