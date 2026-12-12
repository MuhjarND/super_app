(function () {
    const drawer = document.getElementById('todoDrawer');
    if (!drawer || !window.jQuery) return;

    const dialog = drawer.querySelector('.modal-dialog');
    const modal = window.jQuery(drawer);
    let boardUrl = null;
    let opener = null;
    let loading = false;

    function showForm() {
        const month = dialog.querySelector('#taskMonth');
        const rhk = dialog.querySelector('#taskRhk');
        const fields = dialog.querySelector('#taskRhkFields');
        const name = dialog.querySelector('#taskRhkName');
        const folderFields = dialog.querySelector('#taskRhkFolderFields');
        const folder = dialog.querySelector('#taskRhkDriveFolder');
        const evidence = dialog.querySelector('#taskEvidence');
        const evidenceHint = dialog.querySelector('#taskEvidenceSaveHint');
        let previousRhk = rhk.value;
        const savedFolder = () => rhk.selectedOptions[0]?.dataset.driveFolder || '';
        const updateEvidence = () => {
            const ready = evidence && evidence.dataset.rhk === rhk.value && evidence.dataset.folder === folder.value.trim();
            if (evidence) evidence.hidden = !ready;
            evidenceHint.hidden = Boolean(ready);
        };
        const update = () => {
            const year = month.value.slice(0, 4);
            for (const option of rhk.querySelectorAll('[data-year]')) {
                option.hidden = option.disabled = option.dataset.year !== year;
                if (option.disabled && option.selected) rhk.value = '';
            }
            fields.hidden = rhk.value !== 'new';
            name.disabled = fields.hidden;
            name.required = !fields.hidden;
            folderFields.hidden = folder.disabled = !rhk.value;
            if (previousRhk !== rhk.value) folder.value = savedFolder();
            previousRhk = rhk.value;
            updateEvidence();
        };
        dialog.querySelector('#addTaskRhk').addEventListener('click', () => {
            rhk.value = 'new';
            update();
            name.focus();
        });
        month.addEventListener('change', update);
        rhk.addEventListener('change', update);
        folder.addEventListener('input', updateEvidence);
        folder.form.addEventListener('submit', event => {
            if (evidence?.dataset.busy === 'true') {
                event.preventDefault();
                return;
            }
            // An ordinary task edit must not overwrite a folder changed in another tab.
            if (rhk.value !== 'new' && folder.value.trim() === savedFolder()) folder.disabled = true;
        });
        if (evidence && window.bindTodoDrive) window.bindTodoDrive(evidence);
        update();
        modal.modal('show');
    }

    modal.on('shown.bs.modal', () => {
        const error = dialog.querySelector('.alert-danger');
        const target = error || dialog.querySelector('#taskTitle');
        if (error) error.tabIndex = -1;
        if (target) target.focus();
    });

    modal.on('hide.bs.modal', event => {
        if (dialog.querySelector('#taskEvidence[data-busy="true"]')) event.preventDefault();
    });

    modal.on('hidden.bs.modal', () => {
        if (!boardUrl) {
            window.location.assign(drawer.dataset.closeUrl);
            return;
        }
        window.history.replaceState(null, '', boardUrl);
        dialog.textContent = '';
        if (opener) opener.focus();
        boardUrl = null;
        opener = null;
    });

    document.addEventListener('click', async (event) => {
        const link = event.target.closest('a[data-todo-panel]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (loading) return;

        loading = true;
        link.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(link.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok || response.redirected) throw new Error('Formulir tugas tidak tersedia.');
            const html = await response.text();
            dialog.innerHTML = html;
            if (!dialog.querySelector('[data-todo-task-form]')) throw new Error('Formulir tugas tidak ditemukan.');
            boardUrl = window.location.href;
            opener = link;
            // Keep the form URL as the referrer so server-side validation reopens this panel.
            window.history.replaceState(null, '', link.href);
            showForm();
        } catch (error) {
            window.location.assign(link.href);
        } finally {
            link.removeAttribute('aria-busy');
            loading = false;
        }
    });

    if (dialog.querySelector('[data-todo-task-form]')) showForm();
}());
