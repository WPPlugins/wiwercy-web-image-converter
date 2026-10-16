(function () {
            const ajaxUrl = wwicStorageConfig.ajaxUrl;
            const nonce = wwicStorageConfig.nonce;
            const dashboard = Boolean(document.getElementById('wwic-dashboard-storage-status'));
            const prefix = dashboard ? 'wwic-dashboard-' : 'wwic-';
            const refresh = document.getElementById('wwic-storage-refresh');
            const status = document.getElementById(dashboard ? 'wwic-dashboard-storage-status' : 'wwic-storage-status');

            function setText(id, value) {
                const node = document.getElementById(id);
                if (node) node.textContent = value;
            }

            function fmt(bytes) {
                const units = ['B', 'KB', 'MB', 'GB', 'TB'];
                let value = Math.max(0, Number(bytes || 0));
                let index = 0;
                while (value >= 1024 && index < units.length - 1) {
                    value /= 1024;
                    index++;
                }
                const shown = index === 0 ? Math.round(value) : value.toFixed(value >= 100 ? 0 : (value >= 10 ? 1 : 2));
                return shown + ' ' + units[index];
            }

            async function scan() {
                if (refresh) refresh.disabled = true;
                if (status) status.textContent = wwicStorageConfig.strings.refreshing;

                try {
                    const body = new URLSearchParams({ action: 'wwic_storage_scan', nonce });
                    const response = await fetch(ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: body.toString()
                    });
                    const json = await response.json();
                    if (!json || !json.success) throw new Error('Refresh failed');

                    const data = json.data || {};
                    const values = data.scan || {};
                    const ext = values.by_extension || {};
                    const jpeg = Number(ext.jpg?.count || 0) + Number(ext.jpeg?.count || 0);

                    setText(prefix + 'format-avif', Number(ext.avif?.count || 0).toLocaleString());
                    setText(prefix + 'format-webp', Number(ext.webp?.count || 0).toLocaleString());
                    setText(prefix + 'format-jpeg', jpeg.toLocaleString());
                    setText(prefix + 'format-png', Number(ext.png?.count || 0).toLocaleString());
                    setText(prefix + 'storage-images', Number(values.image_file_count || 0).toLocaleString());
                    setText(prefix + 'storage-total', fmt(values.uploads_total_bytes || 0));

                    if (dashboard) {
                        const converted = data.conversion_stats || {};
                        setText('wwic-dashboard-storage-converted', Number(converted.converted || 0).toLocaleString());
                        setText('wwic-dashboard-storage-saved', fmt(converted.saved_bytes || 0));
                    }

                    if (status) status.textContent = wwicStorageConfig.strings.refreshed;
                } catch (error) {
                    if (status) status.textContent = wwicStorageConfig.strings.failed;
                } finally {
                    if (refresh) refresh.disabled = false;
                }
            }

            if (refresh) refresh.addEventListener('click', scan);
            scan();
        }());
