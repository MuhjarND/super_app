(function () {
    const settings = document.currentScript.dataset;
    const api = 'https://www.googleapis.com/drive/v3';
    const uploads = 'https://www.googleapis.com/upload/drive/v3/files';
    const scope = 'https://www.googleapis.com/auth/drive.file';
    const folderMimeType = 'application/vnd.google-apps.folder';
    const fileFields = 'id,name,resourceKey';
    let libraries;
    let access;

    function script(url) {
        return new Promise((resolve, reject) => {
            const element = document.createElement('script');
            element.src = url;
            element.onload = resolve;
            element.onerror = () => {
                element.remove();
                reject(new Error('Layanan Google Drive gagal dimuat. Coba lagi.'));
            };
            document.head.append(element);
        });
    }

    function prepare() {
        if (!libraries) {
            libraries = Promise.all([
                window.google?.accounts?.oauth2 ? null : script('https://accounts.google.com/gsi/client'),
                window.gapi ? null : script('https://apis.google.com/js/api.js')
            ]).then(() => new Promise((resolve, reject) => {
                const fail = () => reject(new Error('Pemilih folder Google Drive gagal dimuat. Coba lagi.'));
                window.gapi.load('picker', { callback: resolve, onerror: fail, ontimeout: fail, timeout: 10000 });
            })).catch(error => {
                libraries = null;
                throw error;
            });
        }
        return libraries;
    }

    function accessToken() {
        if (access?.expires > Date.now()) return Promise.resolve(access.token);
        return new Promise((resolve, reject) => {
            const oauth = window.google?.accounts?.oauth2;
            if (!oauth) {
                reject(new Error('Google Drive masih dimuat. Coba lagi setelah beberapa saat.'));
                return;
            }
            oauth.initTokenClient({
                client_id: settings.clientId,
                scope,
                include_granted_scopes: false,
                callback: result => {
                    if (result.error || !result.access_token || !oauth.hasGrantedAllScopes(result, scope)) {
                        reject(new Error('Izin Google Drive belum diberikan.'));
                        return;
                    }
                    access = { token: result.access_token, expires: Date.now() + (Number(result.expires_in) - 60) * 1000 };
                    resolve(access.token);
                },
                error_callback: () => reject(new Error('Otorisasi Google dibatalkan atau jendela pop-up diblokir.'))
            }).requestAccessToken({ prompt: 'select_account' });
        });
    }

    async function driveRequest(url, token, { method = 'GET', headers = {}, body } = {}) {
        const response = await fetch(url, {
            method, headers: { ...headers, Authorization: 'Bearer ' + token }, body, redirect: 'error'
        });
        if (response.ok) return response;
        const error = new Error('Permintaan Google Drive gagal. Coba lagi.');
        error.status = response.status;
        error.reason = (await response.json().catch(() => ({}))).error?.errors?.[0]?.reason;
        if (error.status === 401) {
            access = null;
            error.message = 'Sesi Google berakhir. Klik kembali untuk menghubungkan akun.';
        } else if (error.reason === 'storageQuotaExceeded') {
            error.message = 'Ruang penyimpanan Google Drive sudah penuh.';
        } else if (error.status === 403 || error.status === 404) {
            error.message = 'Google Drive menolak akses. Pastikan akun Google memiliki izin pada folder RHK.';
        }
        throw error;
    }

    async function chooseFolder(token, folderId, panel) {
        const picker = window.google.picker;
        const folders = () => new picker.DocsView(picker.ViewId.FOLDERS)
            .setIncludeFolders(true).setSelectFolderEnabled(true).setMode(picker.DocsViewMode.LIST);
        const modal = window.jQuery(panel.closest('#todoDrawer')).data('bs.modal');
        // Picker owns focus while its dialog is above the Bootstrap drawer.
        window.jQuery(document).off('focusin.bs.modal');
        try {
            return await new Promise((resolve, reject) => {
                new picker.PickerBuilder()
                    .addView(folders())
                    .addView(folders().setEnableDrives(true))
                    .setOAuthToken(token).setDeveloperKey(settings.apiKey).setAppId(settings.projectNumber)
                    .setOrigin(window.location.origin)
                    .setCallback(result => {
                        if (result.action === picker.Action.PICKED) {
                            const selected = result.docs?.[0];
                            if (selected?.id === folderId) resolve(selected.resourceKey);
                            else reject(new Error('Pilih folder yang sesuai dengan tautan folder RHK.'));
                        } else if (result.action === picker.Action.CANCEL || result.action === 'error') {
                            reject(new Error('Pemilihan folder Google Drive tidak selesai.'));
                        }
                    }).build().setVisible(true);
            });
        } finally {
            modal?._enforceFocus();
            panel.closest('#todoDrawer').focus();
        }
    }

    window.bindTodoDrive = function (panel) {
        const input = panel.querySelector('#taskEvidenceFile');
        if (!input) return;
        const upload = panel.querySelector('#uploadTaskEvidence');
        const load = panel.querySelector('#loadTaskEvidence');
        const status = panel.querySelector('#taskEvidenceStatus');
        const list = panel.querySelector('#taskEvidenceFiles');
        const folderUrl = new URL(panel.dataset.folder);
        const folderId = folderUrl.pathname.match(/\/folders\/([A-Za-z0-9_-]+)\/?$/)[1];
        const taskKey = panel.dataset.taskKey;
        let resourceKey = folderUrl.searchParams.get('resourcekey');
        let pendingFileId;
        const resourceHeaders = () => /^[A-Za-z0-9_-]+$/.test(resourceKey || '')
            ? { 'X-Goog-Drive-Resource-Keys': folderId + '/' + resourceKey } : {};
        const folderMetadata = api + '/files/' + folderId
            + '?supportsAllDrives=true&fields=mimeType,trashed,capabilities(canAddChildren)';
        const fileById = id => api + '/files/' + id + '?supportsAllDrives=true&fields=' + fileFields;

        function showFile(file) {
            if (!file.id || !/^[A-Za-z0-9_-]+$/.test(file.id) || list.querySelector('[data-file-id="' + file.id + '"]')) return;
            const item = document.createElement('li');
            const link = document.createElement('a');
            const url = new URL('https://drive.google.com/file/d/' + file.id + '/view');
            if (file.resourceKey) url.searchParams.set('resourcekey', file.resourceKey);
            link.href = url.href;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = file.name;
            item.dataset.fileId = file.id;
            item.append(link);
            list.append(item);
        }

        async function writableFolder(token) {
            const read = () => driveRequest(folderMetadata, token, { headers: resourceHeaders() }).then(response => response.json());
            let folder;
            try {
                folder = await read();
            } catch (error) {
                if (error.status !== 404 && error.reason !== 'appNotAuthorizedToFile') throw error;
                status.textContent = 'Pilih folder yang sama dengan tautan folder RHK untuk memberi izin unggah.';
                await prepare();
                resourceKey = await chooseFolder(token, folderId, panel) || resourceKey;
                folder = await read();
            }
            if (folder.mimeType !== folderMimeType || folder.trashed || !folder.capabilities?.canAddChildren) {
                throw new Error('Folder RHK tidak dapat menerima berkas. Periksa izin edit di Google Drive.');
            }
        }

        async function sendFile(file, token) {
            await writableFolder(token);
            if (!pendingFileId) {
                const response = await driveRequest(api + '/files/generateIds?count=1', token);
                [pendingFileId] = (await response.json()).ids;
            }
            const mimeType = file.type || 'application/octet-stream';
            try {
                const response = await driveRequest(uploads + '?uploadType=resumable&supportsAllDrives=true&fields=' + fileFields, token, {
                    method: 'POST',
                    headers: { ...resourceHeaders(), 'Content-Type': 'application/json', 'X-Upload-Content-Type': mimeType, 'X-Upload-Content-Length': file.size },
                    body: JSON.stringify({ id: pendingFileId, name: file.name, parents: [folderId], appProperties: { papedaTask: taskKey } })
                });
                const location = response.headers.get('Location');
                const session = location ? new URL(location) : null;
                if (session?.origin !== 'https://www.googleapis.com' || session.pathname !== '/upload/drive/v3/files') {
                    throw new Error('Google Drive belum membuka sesi unggah. Coba lagi.');
                }
                status.textContent = 'Sedang mengunggah ke Google Drive…';
                return await (await driveRequest(session.href, token, {
                    method: 'PUT', headers: { 'Content-Type': mimeType }, body: file
                })).json();
            } catch (error) {
                // A retry after an interrupted response can find the file already created.
                if (error.status !== 409) throw error;
                return await (await driveRequest(fileById(pendingFileId), token)).json();
            }
        }

        async function run(action) {
            if (panel.dataset.busy === 'true') return;
            panel.dataset.busy = 'true';
            input.disabled = load.disabled = upload.disabled = true;
            status.textContent = 'Menghubungkan Google Drive…';
            try {
                const token = await accessToken();
                await action(token);
            } catch (error) {
                status.textContent = error instanceof TypeError ? 'Koneksi Google Drive terputus. Coba lagi.' : error.message;
            } finally {
                delete panel.dataset.busy;
                input.disabled = load.disabled = false;
                upload.disabled = !input.files.length;
            }
        }

        input.addEventListener('change', () => {
            pendingFileId = null;
            upload.disabled = !input.files.length;
        });
        upload.addEventListener('click', () => run(async token => {
            const file = input.files[0];
            if (!file.size) throw new Error('Berkas eviden kosong. Pilih berkas lain.');
            showFile(await sendFile(file, token));
            input.value = '';
            pendingFileId = null;
            status.textContent = 'Eviden tersimpan di Google Drive.';
        }));
        load.addEventListener('click', () => run(async token => {
            const query = new URLSearchParams({
                q: "trashed = false and appProperties has { key='papedaTask' and value='" + taskKey + "' }",
                fields: 'nextPageToken,files(' + fileFields + ')',
                supportsAllDrives: 'true',
                includeItemsFromAllDrives: 'true',
                orderBy: 'createdTime desc'
            });
            const files = [];
            do {
                const response = await driveRequest(api + '/files?' + query, token);
                const page = await response.json();
                files.push(...(page.files || []));
                if (page.nextPageToken) query.set('pageToken', page.nextPageToken);
                else break;
            } while (true);
            list.replaceChildren();
            files.forEach(showFile);
            status.textContent = files.length ? files.length + ' berkas eviden' : 'Belum ada eviden yang diunggah.';
        }));
        prepare().catch(error => { status.textContent = error.message; });
    };
}());
