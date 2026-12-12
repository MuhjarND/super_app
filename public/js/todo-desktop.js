(function () {
    const board = document.querySelector('[data-desktop-matrix]');
    const floatButton = document.getElementById('todoFloat');
    let floatingWindow = null;
    let refreshing = false;

    function showStatus(message) {
        board.querySelector('[data-desktop-status]').textContent = message;
        const floatingStatus = floatingWindow?.document.querySelector('[data-desktop-status]');
        if (floatingStatus) floatingStatus.textContent = message;
    }

    function updateBoard(target, source) {
        const grid = target.querySelector('[data-desktop-grid]');
        const currentScroll = grid.querySelector('.todo-scroll');
        const updatedGrid = source.querySelector('[data-desktop-grid]');
        if (grid.innerHTML !== updatedGrid.innerHTML) {
            const scrollLeft = currentScroll?.scrollLeft ?? 0;
            const hadFocus = currentScroll && currentScroll === target.ownerDocument.activeElement;
            grid.replaceChildren(...Array.from(updatedGrid.childNodes, node => target.ownerDocument.importNode(node, true)));
            const updatedScroll = grid.querySelector('.todo-scroll');
            updatedScroll.scrollLeft = scrollLeft;
            if (hadFocus) updatedScroll.focus({ preventScroll: true });
        }
        target.querySelector('[data-desktop-period]').textContent = source.querySelector('[data-desktop-period]').textContent;
    }

    async function refresh() {
        if (refreshing) return;
        refreshing = true;
        try {
            const response = await fetch(window.location.href, { cache: 'no-store' });
            if (response.redirected || response.status === 401 || response.status === 403 || response.status === 419) {
                board.querySelector('[data-desktop-grid]').replaceChildren();
                floatingWindow?.document.querySelector('[data-desktop-grid]').replaceChildren();
                showStatus(document.body.hasAttribute('data-desktop-widget')
                    ? 'Akses matriks berakhir. Klik Segarkan untuk membuka kembali PAPEDA.'
                    : 'Akses matriks berakhir. Buka kembali melalui PAPEDA.');
                return;
            }
            if (!response.ok) throw new Error();
            const updated = new DOMParser().parseFromString(await response.text(), 'text/html')
                .querySelector('[data-desktop-matrix]');
            if (!updated) throw new Error();
            updateBoard(board, updated);
            const floatingBoard = floatingWindow?.document.querySelector('[data-desktop-matrix]');
            if (floatingBoard) updateBoard(floatingBoard, updated);
            showStatus('');
        } catch (_) {
            showStatus('Matriks belum dapat diperbarui. Sistem akan mencoba kembali.');
        } finally {
            refreshing = false;
        }
    }

    if (floatButton && 'documentPictureInPicture' in window) {
        floatButton.hidden = false;
        floatButton.addEventListener('click', async () => {
            if (floatingWindow) {
                floatingWindow.close();
                return;
            }
            floatButton.disabled = true;
            try {
                floatingWindow = await window.documentPictureInPicture.requestWindow({ width: 800, height: 500 });
                const floatingDocument = floatingWindow.document;
                floatingDocument.title = document.title;
                floatingDocument.documentElement.lang = 'id';
                floatingDocument.body.className = 'todo-desktop';
                const stylesheet = floatingDocument.createElement('link');
                stylesheet.rel = 'stylesheet';
                stylesheet.href = document.querySelector('link[rel="stylesheet"]').href;
                floatingDocument.head.append(stylesheet);
                const main = floatingDocument.createElement('main');
                main.className = 'todo-planner';
                main.append(floatingDocument.importNode(board, true));
                floatingDocument.body.append(main);
                floatingWindow.addEventListener('pagehide', () => {
                    floatingWindow = null;
                    floatButton.textContent = 'Jendela Mengambang';
                }, { once: true });
                floatButton.textContent = 'Tutup Jendela Mengambang';
                refresh();
            } catch (_) {
                showStatus('Jendela mengambang tidak tersedia di browser ini.');
            } finally {
                floatButton.disabled = false;
            }
        });
    }

    window.setInterval(refresh, 60000);
}());
