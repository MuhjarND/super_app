const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { test } = require('node:test');
const { runInNewContext } = require('node:vm');

test('evidence is sent from the browser to the saved Drive folder only', async () => {
    const folderId = 'rhk_folder';
    const file = { name: 'eviden.pdf', type: 'application/pdf', size: 3 };
    const taskKey = 'test-task';
    const calls = [];
    let selectedFolder = 'wrong_folder';
    let folderAllowed = false;
    const createElement = () => ({
        dataset: {}, children: [], handlers: {},
        addEventListener(name, handler) { this.handlers[name] = handler; },
        append(child) { this.children.push(child); },
        querySelector() { return null; },
    });
    const ids = ['taskEvidenceFile', 'uploadTaskEvidence', 'loadTaskEvidence', 'taskEvidenceStatus', 'taskEvidenceFiles'];
    const nodes = Object.fromEntries(ids.map(id => [id, createElement()]));
    nodes.taskEvidenceFile.files = [file];
    const panel = {
        dataset: { folder: 'https://drive.google.com/drive/folders/' + folderId, taskKey },
        querySelector: selector => nodes[selector.slice(1)],
        closest: () => ({ focus() {} }),
    };
    class FolderView {
        setIncludeFolders() { return this; }
        setSelectFolderEnabled() { return this; }
        setMode() { return this; }
        setEnableDrives() { return this; }
    }
    class PickerBuilder {
        addView() { return this; }
        setOAuthToken() { return this; }
        setDeveloperKey() { return this; }
        setAppId() { return this; }
        setOrigin() { return this; }
        setCallback(callback) { this.callback = callback; return this; }
        build() {
            return { setVisible: () => {
                folderAllowed = selectedFolder === folderId;
                this.callback({ action: 'picked', docs: [{ id: selectedFolder }] });
            } };
        }
    }
    const window = {
        location: { origin: 'http://localhost:8000' },
        gapi: { load(name, options) { options.callback(); } },
        jQuery: () => ({ off() {}, data: () => ({ _enforceFocus() {} }) }),
        google: {
            picker: { DocsView: FolderView, PickerBuilder, ViewId: {}, DocsViewMode: {}, Action: { PICKED: 'picked', CANCEL: 'cancel' } },
            accounts: { oauth2: {
                hasGrantedAllScopes: () => true,
                initTokenClient(options) {
                    assert.equal(options.scope, 'https://www.googleapis.com/auth/drive.file');
                    return { requestAccessToken: () => options.callback({ access_token: 'test-token', expires_in: 3600 }) };
                },
            } },
        },
    };
    const fetch = async (url, request) => {
        const target = new URL(url);
        assert.equal(target.origin, 'https://www.googleapis.com');
        assert.equal(request.headers.Authorization, 'Bearer test-token');
        calls.push(request);
        if (target.pathname === '/drive/v3/files/' + folderId) {
            return folderAllowed
                ? Response.json({ mimeType: 'application/vnd.google-apps.folder', capabilities: { canAddChildren: true } })
                : Response.json({}, { status: 404 });
        }
        if (target.pathname.endsWith('/generateIds')) return Response.json({ ids: ['uploaded_file'] });
        if (request.method === 'POST') {
            assert.deepEqual(JSON.parse(request.body), {
                id: 'uploaded_file', name: file.name, parents: [folderId], appProperties: { papedaTask: taskKey },
            });
            return new Response(null, { headers: { Location: 'https://www.googleapis.com/upload/drive/v3/files?upload_id=abc' } });
        }
        assert.equal(request.method, 'PUT');
        assert.equal(request.body, file);
        return Response.json({ id: 'uploaded_file', name: file.name });
    };
    const source = readFileSync(resolve(__dirname, '../../public/js/todo-drive.js'), 'utf8');
    runInNewContext(source, { window, document: { createElement, currentScript: { dataset: {} } }, fetch, URL });
    window.bindTodoDrive(panel);
    await nodes.uploadTaskEvidence.handlers.click();
    assert.match(nodes.taskEvidenceStatus.textContent, /Pilih folder yang sesuai/);
    assert.deepEqual(calls.map(call => call.method), ['GET']);

    selectedFolder = folderId;
    await nodes.uploadTaskEvidence.handlers.click();
    assert.deepEqual(calls.map(call => call.method), ['GET', 'GET', 'GET', 'GET', 'POST', 'PUT']);
    assert.equal(nodes.taskEvidenceFiles.children[0].children[0].href, 'https://drive.google.com/file/d/uploaded_file/view');
});
