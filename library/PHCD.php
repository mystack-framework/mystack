<?php

/**
 * ============================================================================
 * Class: PHCD
 * Title: Client Package & UI Manager
 * ============================================================================
 * 
 * Handles authorized, atomic client-package installations, updates, and package UI rendering. Safely integrates external dependencies into the framework ecosystem.
 * 
 * Features:
 * - Atomic client-package installation and updates.
 * - Package UI management.
 * - Authorized access and integrity checks.
 * 
 * Usage Example:
 * ```php
 * PHCD::install('vendor/package');
 * PHCD::updateAll();
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */



class PHCD {
    // Base URL for the CDNJS API to fetch library data.
    private static $apiBaseUrl = 'https://api.cdnjs.com/libraries';
    // Paths for storing CSS and JS files.
    private static $cssPath = __DIR__ . '/../src/css/';
    private static $jsPath = __DIR__ . '/../src/js/';
    // State URL path for handling CDN-related requests.
    private static $state = '/cdn';
    // Remote access must be explicitly authorized by the application.
    private static $authorize = null;

    public static function setAuthorize(?callable $callback): void {
        self::$authorize = $callback;
    }

    /**
     * Renders the web UI for interacting with the CDN.
     */
    public static function renderWebUI(string $apiBase = ''): string {
        ob_start();
        self::webUI($apiBase);
        return (string) ob_get_clean();
    }

    public static function webUI(string $apiBase = '') {
        if (!self::requireAccess(false)) return;
        $decodedText1 = <<<'HTML'
    <style>
        h1 {
            text-align: center;
            margin-bottom: 20px;
            color: #ffffff;
        }

        .tabs {
            display: flex;
            justify-content: space-around;
            background-color: rgba(41, 43, 61, 0.8);
            border-radius: 10px;
            overflow: hidden;
            margin-bottom: 20px;
            backdrop-filter: blur(10px);
        }

        .tab {
            flex: 1;
            padding: 15px;
            text-align: center;
            cursor: pointer;
            background-color: rgba(41, 43, 61, 0.8);
            transition: background-color 0.3s ease;
            border-bottom: 3px solid transparent;
            backdrop-filter: blur(10px);
        }

        .tab.active {
            background-color: rgba(57, 65, 79, 0.8);
            border-bottom: 3px solid #4a8cfd;
        }

        .tab:hover {
            background-color: rgba(57, 65, 79, 0.8);
        }

        .tab-content {
            display: none;
            animation: fadeIn 0.5s;
            backdrop-filter: blur(10px);
        }

        .tab-content.active {
            display: block;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
            }
            to {
                opacity: 1;
            }
        }

        .search-box {
            margin-bottom: 20px;
            text-align: center;
        }

        .search-box input {
            width: 100%;
            max-width: 600px;
            padding: 10px;
            border: none;
            border-radius: 5px;
            background-color: rgba(41, 43, 61, 0.8);
            color: #ffffff;
            font-size: 16px;
            outline: none;
            transition: all 0.3s ease;
            backdrop-filter: blur(10px);
        }

        .search-box input:focus {
            border: 2px solid #4a8cfd;
        }

        .results,
        .installed-packages,
        .update-packages {
            margin-top: 20px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .result-item,
        .installed-item,
        .update-item {
            background-color: rgba(41, 43, 61, 0.8);
            padding: 15px;
            border-radius: 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            transition: transform 0.3s ease;
            backdrop-filter: blur(10px);
        }

        .result-item:hover,
        .installed-item:hover,
        .update-item:hover {
            transform: translateY(-5px);
        }

        .result-item strong,
        .installed-item strong,
        .update-item strong {
            color: #4a8cfd;
        }

        .result-item button,
        .installed-item button,
        .update-item button {
            padding: 8px 15px;
            border: none;
            border-radius: 5px;
            background-color: #4a8cfd;
            color: #ffffff;
            cursor: pointer;
            transition: background-color 0.3s ease;
            margin-left: 10px;
            backdrop-filter: blur(10px);
        }

        .result-item button:hover,
        .installed-item button:hover,
        .update-item button:hover {
            background-color: #376fd6;
        }

        .result-item-buttons,
        .installed-item-buttons,
        .update-item-buttons {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        /* Responsive design */
        @media (max-width: 768px) {
            .search-box input {
                width: 100%;
            }

            .tabs {
                flex-direction: column;
            }

            .result-item,
            .installed-item,
            .update-item {
                flex-direction: column;
                align-items: flex-start;
            }

            .result-item button,
            .installed-item button,
            .update-item button {
                margin-top: 10px;
                width: 100%;
                text-align: center;
            }
        }

        /* Footer */
        .footer {
            position: fixed;
            bottom: 0;
            left: 0;
            width: 100%;
            background-color: rgba(41, 43, 61, 0.8);
            color: #c9d1d9;
            text-align: center;
            padding: 10px;
            backdrop-filter: blur(10px);
        }

        /* Modals */
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.5);
            justify-content: center;
            align-items: center;
            backdrop-filter: blur(10px);
            overflow-y: auto;
            z-index: 1000;
        }

        .modal-content {
            background: rgba(41, 43, 61, 0.9);
            border-radius: 10px;
            padding: 20px;
            max-width: 500px;
            width: 100%;
            text-align: center;
            max-height: 80vh; /* Restrict modal height */
            overflow-y: auto; /* Enable scrolling if content is too long */
        }

        .modal-footer {
            padding: 2px;
            background-color: rgba(41, 43, 61, 0.8);
            border-top: 1px solid #4a8cfd;
        }

        .modal-header {
            padding: 2px;
            background-color: rgba(41, 43, 61, 0.8);
            border-bottom: 1px solid #4a8cfd;
            position: sticky;
            top: 0;
            z-index: 1;
        }

        .modal-content h2 {
            margin-bottom: 10px;
            color: #ffffff;
        }
        #modal-details-modal-content {
            margin-top: 10px;
            margin-bottom: 10px;
        }

        .modal-content button {
            background-color: #4a8cfd;
            color: #ffffff;
            border: none;
            padding: 10px 20px;
            border-radius: 5px;
            cursor: pointer;
            margin-top: 10px;
        }

        .modal-content button:hover {
            background-color: #376fd6;
        }

        .toast {
            position: fixed;
            bottom: 20px;
            right: 20px;
            background: rgba(41, 43, 61, 0.9);
            color: #ffffff;
            padding: 10px 20px;
            border-radius: 5px;
            display: none;
        }
    </style>
    <h1>CDN Package Manager</h1>
    <!-- Tab navigation -->
    <div class="tabs">
        <div class="tab active" data-tab="search-tab">Search</div>
        <div class="tab" data-tab="installed-tab">Installed</div>
        <div class="tab" data-tab="update-tab">Update</div>
    </div>
    <!-- Tab contents -->
    <div id="search-tab" class="tab-content active">
        <div class="search-box">
            <input type="text" id="search-input" placeholder="Search for a package...">
        </div>
        <div class="results" id="results"></div>
    </div>
    <div id="installed-tab" class="tab-content">
        <div class="installed-packages" id="installed-packages">
            <!-- Installed packages will be listed here -->
        </div>
    </div>
    <div id="update-tab" class="tab-content">
        <div class="update-packages" id="update-packages">
            <!-- Packages needing updates will be listed here -->
        </div>
    </div>
    <!-- Footer -->
    <div class="footer">
        &copy; <span id="phcd-year">2026</span> CDN Package Manager
    </div>
    <!-- Modals -->
    <div id="details-modal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Package Details</h2>
            </div>
            <div id="modal-details-modal-content">
                <!-- Content will be dynamically inserted here -->
            </div>
            <div class="modal-footer">
                <button onclick="closeModal('details-modal')">Close</button>
            </div>
        </div>
    </div>
    <div id="versions-modal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Available Versions</h2>
            </div>
            <div id="modal-versions-modal-content">
                <!-- Content will be dynamically inserted here -->
            </div>
            <div class="modal-footer">
                <button onclick="closeModal('versions-modal')">Close</button>
            </div>
        </div>
    </div>
    <div id="toast" class="toast"></div>
    <script>
        function phcdEscHtml(v) {
            return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
        const apiBase = __PHCD_API_BASE__;
        __PHCD_CSRF_SETUP__
        const tabs = document.querySelectorAll('.tab[data-tab]');
        const tabContents = document.querySelectorAll('.tab-content');
    
        function showTab(tabId) {
            if (!tabId) return;
            tabs.forEach(tab => tab.classList.remove('active'));
            tabContents.forEach(content => content.classList.remove('active'));
            const activeTab = document.querySelector(`.tab[data-tab="${tabId}"]`);
            const activePane = document.getElementById(tabId);
            if (activeTab) activeTab.classList.add('active');
            if (activePane) activePane.classList.add('active');
            if (tabId === 'search-tab') {
                const q = (document.getElementById('search-input')?.value || '').trim();
                if (q.length > 2) fetchResults(q);
                else fetchDefult();
            } else if (tabId === 'installed-tab') {
                fetchInstalledPackages();
            } else if (tabId === 'update-tab') {
                fetchUpdatePackages();
            }
        }
    
        function showToast(message) {
            const toast = document.getElementById('toast');
            toast.textContent = message;
            toast.style.display = 'block';
            setTimeout(() => {
                toast.style.display = 'none';
            }, 3000);
        }
    
    	function showModal(modalId, content) {
    		const modal = document.getElementById(modalId);
    		const modalContent = document.getElementById(`modal-${modalId}-content`);

    		if (modal && modalContent) {
    			modalContent.innerHTML = content;
    			modal.style.display = 'flex';
                document.body.style.overflow = 'hidden';
    		} else {
    			console.error(`Modal or modal content not found for ID: ${modalId}`);
    		}
    	}
    
    	function closeModal(modalId) {
    		const modal = document.getElementById(modalId);
    		if (modal) {
                document.body.style.overflow = 'auto';
    			modal.style.display = 'none';
    		}
    	}
    
        function escapeHtmlText(str) {
            return String(str ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
        }

        function renderSearchItems(items, emptyMessage) {
            const resultsContainer = document.getElementById('results');
            if (!resultsContainer) return;
            resultsContainer.innerHTML = '';
            if (!Array.isArray(items) || items.length === 0) {
                const emptyEl = document.createElement('div');
                emptyEl.className = 'result-item phcd-empty';
                emptyEl.textContent = emptyMessage || 'No packages found.';
                resultsContainer.appendChild(emptyEl);
                return;
            }
            items.forEach(item => {
                const itemElement = document.createElement('div');
                itemElement.classList.add('result-item');
                const titleEl = document.createElement('strong');
                titleEl.textContent = `${item.name}@${item.latest_version}`;
                const btns = document.createElement('div');
                btns.className = 'result-item-buttons';

                const detailsBtn = document.createElement('button');
                detailsBtn.type = 'button';
                detailsBtn.textContent = 'Details';
                detailsBtn.addEventListener('click', () => showDetails(item.name, item.latest_version, item.description || 'No description available.'));

                const installBtn = document.createElement('button');
                installBtn.type = 'button';
                const isReinstall = Boolean(item.is_installed);
                installBtn.textContent = isReinstall ? 'Reinstall' : 'Install';
                installBtn.addEventListener('click', () => installPackage(item.name, item.latest_version, isReinstall, installBtn));

                btns.appendChild(detailsBtn);
                btns.appendChild(installBtn);
                itemElement.appendChild(titleEl);
                itemElement.appendChild(btns);
                resultsContainer.appendChild(itemElement);
            });
        }

        function fetchResults(query) {
            const trimmed = String(query || '').trim();
            if (trimmed.length === 0) {
                fetchDefult();
                return;
            }
            if (trimmed.length > 2) {
                const resultsContainer = document.getElementById('results');
                if (resultsContainer) {
                    resultsContainer.innerHTML = '<div class="result-item phcd-empty">Searching packages...</div>';
                }
                fetch(apiBase, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: `action=search&query=${encodeURIComponent(trimmed)}`
                })
                .then(response => response.json())
                .then(data => {
                    renderSearchItems(data.results || [], 'No matching packages found.');
                })
                .catch(() => {
                    showToast('Failed to fetch results.');
                });
            }
        }
    
        function fetchDefult() {
            const resultsContainer = document.getElementById('results');
            if (resultsContainer && !resultsContainer.children.length) {
                resultsContainer.innerHTML = '<div class="result-item phcd-empty">Loading popular packages...</div>';
            }
            fetch(apiBase, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: `action=search&query=0`
            })
            .then(response => response.json())
            .then(data => {
                renderSearchItems(data.results || [], 'No packages available.');
            })
            .catch(() => {
                showToast('Failed to fetch results.');
            });
        }
    
        function fetchInstalledPackages() {
            const installedContainer = document.getElementById('installed-packages');
            if (installedContainer) {
                installedContainer.innerHTML = '<div class="installed-item phcd-empty">Loading installed packages...</div>';
            }
            fetch(apiBase, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: 'action=installed'
            })
            .then(response => response.json())
            .then(data => {
                installedContainer.innerHTML = '';
                const list = Array.isArray(data.installed) ? data.installed : [];
                if (list.length === 0) {
                    const emptyEl = document.createElement('div');
                    emptyEl.className = 'installed-item phcd-empty';
                    emptyEl.textContent = 'No packages installed yet.';
                    installedContainer.appendChild(emptyEl);
                    return;
                }
                list.forEach(item => {
                    const itemElement = document.createElement('div');
                    itemElement.classList.add('installed-item');
                    const titleEl = document.createElement('strong');
                    titleEl.textContent = `${item.name}@${item.version}`;
                    const btns = document.createElement('div');
                    btns.className = 'installed-item-buttons';

                    const reinstallBtn = document.createElement('button');
                    reinstallBtn.type = 'button';
                    reinstallBtn.textContent = 'Reinstall';
                    reinstallBtn.addEventListener('click', () => installPackage(item.name, item.version, true, reinstallBtn));

                    const uninstallBtn = document.createElement('button');
                    uninstallBtn.type = 'button';
                    uninstallBtn.textContent = 'Uninstall';
                    uninstallBtn.addEventListener('click', () => uninstallPackage(item.name, uninstallBtn));

                    btns.appendChild(reinstallBtn);
                    btns.appendChild(uninstallBtn);
                    itemElement.appendChild(titleEl);
                    itemElement.appendChild(btns);
                    installedContainer.appendChild(itemElement);
                });
            })
            .catch(() => {
                if (installedContainer) {
                    installedContainer.innerHTML = '<div class="installed-item phcd-empty">Failed to fetch installed packages.</div>';
                }
                showToast('Failed to fetch installed packages.');
            });
        }
    
        function fetchUpdatePackages() {
            const updateContainer = document.getElementById('update-packages');
            if (updateContainer) {
                updateContainer.innerHTML = '<div class="update-item phcd-empty">Checking for updates...</div>';
            }
            fetch(apiBase, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: 'action=update'
            })
            .then(response => response.json())
            .then(data => {
                updateContainer.innerHTML = '';
                const list = Array.isArray(data.updates) ? data.updates : [];
                if (list.length === 0) {
                    const emptyEl = document.createElement('div');
                    emptyEl.className = 'update-item phcd-empty';
                    emptyEl.textContent = 'All installed packages are up to date.';
                    updateContainer.appendChild(emptyEl);
                    return;
                }
                list.forEach(item => {
                    const itemElement = document.createElement('div');
                    itemElement.classList.add('update-item');
                    const titleEl = document.createElement('strong');
                    titleEl.textContent = `${item.name}@${item.current_version} → ${item.latest_version}`;
                    const btns = document.createElement('div');
                    btns.className = 'update-item-buttons';

                    const updateBtn = document.createElement('button');
                    updateBtn.type = 'button';
                    updateBtn.textContent = 'Update';
                    updateBtn.addEventListener('click', () => installPackage(item.name, item.latest_version, true, updateBtn));

                    const reinstallBtn = document.createElement('button');
                    reinstallBtn.type = 'button';
                    reinstallBtn.textContent = 'Reinstall';
                    reinstallBtn.addEventListener('click', () => installPackage(item.name, item.latest_version, true, reinstallBtn));

                    const uninstallBtn = document.createElement('button');
                    uninstallBtn.type = 'button';
                    uninstallBtn.textContent = 'Uninstall';
                    uninstallBtn.addEventListener('click', () => uninstallPackage(item.name, uninstallBtn));

                    btns.appendChild(updateBtn);
                    btns.appendChild(reinstallBtn);
                    btns.appendChild(uninstallBtn);
                    itemElement.appendChild(titleEl);
                    itemElement.appendChild(btns);
                    updateContainer.appendChild(itemElement);
                });
            })
            .catch(() => {
                if (updateContainer) {
                    updateContainer.innerHTML = '<div class="update-item phcd-empty">Failed to fetch update packages.</div>';
                }
                showToast('Failed to fetch update packages.');
            });
        }
    
        function showDetails(name, version, description) {
            showModal('details-modal', `
                <p><strong>Name:</strong> ${escapeHtmlText(name)}</p>
                <p><strong>Description:</strong> ${escapeHtmlText(description || 'No description available.')}</p>
                <p><strong>Version:</strong> ${escapeHtmlText(version)}</p>
            `);
        }
    
        function installPackage(name, version, reinstall = false, triggerBtn = null) {
            const action = reinstall ? 'reinstall' : 'install';
            const prevText = triggerBtn ? triggerBtn.textContent : '';
            if (triggerBtn) {
                triggerBtn.disabled = true;
                triggerBtn.textContent = reinstall ? 'Updating...' : 'Installing...';
            }
            fetch(apiBase, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: `action=${action}&name=${encodeURIComponent(name)}&version=${encodeURIComponent(version)}`
            })
            .then(response => response.json())
            .then(data => {
                const ok = Boolean(data && !data.error && (data.success || data.message));
                if (ok) {
                    showToast(data.message || 'Package installed successfully.');
                    fetchInstalledPackages();
                    fetchUpdatePackages();
                    const q = (document.getElementById('search-input')?.value || '').trim();
                    if (q.length > 2) fetchResults(q);
                    else fetchDefult();
                } else {
                    showToast((data && data.error) ? data.error : 'Failed to install package.');
                }
            })
            .catch(() => {
                showToast('Failed to install package.');
            })
            .finally(() => {
                if (triggerBtn) {
                    triggerBtn.disabled = false;
                    triggerBtn.textContent = prevText;
                }
            });
        }
    
    	function showAvailableVersions(packageName) {
    		fetch(apiBase, {
    			method: 'POST',
    			headers: {
    				'Content-Type': 'application/x-www-form-urlencoded'
    			},
    			body: `action=versions&name=${encodeURIComponent(packageName)}`
    		})
    		.then(response => response.json())
    		.then(data => {
    			if (Array.isArray(data.versions)) {
    				const versionContent = data.versions.map(version => `
    					<div>
    						<span>${phcdEscHtml(version)}</span>
    						<button type="button" class="phcd-ver-btn" data-pkg="${phcdEscHtml(packageName)}" data-ver="${phcdEscHtml(version)}">Install</button>
    					</div>
    				`).join('');
    
    				showModal('versions-modal', `
    					<h2>Available Versions for ${phcdEscHtml(packageName)}</h2>
    					${versionContent}
    					<button type="button" onclick="closeModal('versions-modal')">Close</button>
    				`);
    				const modalContent = document.getElementById('modal-versions-modal-content');
    				if (modalContent) {
    					modalContent.querySelectorAll('.phcd-ver-btn').forEach(btn => {
    						btn.addEventListener('click', () => installPackage(btn.dataset.pkg || '', btn.dataset.ver || '', true, btn));
    					});
    				}
    			} else {
    				showToast('No versions available for this package.');
    			}
    		})
    		.catch(() => {
    			showToast('Failed to fetch available versions.');
    		});
    	}
    
        function uninstallPackage(name, triggerBtn = null) {
            const prevText = triggerBtn ? triggerBtn.textContent : '';
            if (triggerBtn) {
                triggerBtn.disabled = true;
                triggerBtn.textContent = 'Removing...';
            }
            fetch(apiBase, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: `action=uninstall&name=${encodeURIComponent(name)}`
            })
            .then(response => response.json())
            .then(data => {
                const ok = Boolean(data && !data.error && (data.success || data.message));
                if (ok) {
                    showToast(data.message || 'Package uninstalled successfully.');
                    fetchInstalledPackages();
                    fetchUpdatePackages();
                    const q = (document.getElementById('search-input')?.value || '').trim();
                    if (q.length > 2) fetchResults(q);
                    else fetchDefult();
                } else {
                    showToast((data && data.error) ? data.error : 'Failed to uninstall package.');
                }
            })
            .catch(() => {
                showToast('Failed to uninstall package.');
            })
            .finally(() => {
                if (triggerBtn) {
                    triggerBtn.disabled = false;
                    triggerBtn.textContent = prevText;
                }
            });
        }
    
        function initialize() {
            const yrEl = document.getElementById('phcd-year');
            if (yrEl) yrEl.textContent = String(new Date().getFullYear());

            tabs.forEach(tab => {
                tab.addEventListener('click', () => {
                    showTab(tab.getAttribute('data-tab'));
                });
            });
    
            document.getElementById('search-input').addEventListener('input', (e) => {
                fetchResults(e.target.value);
            });

            window.addEventListener('phcd:refresh', () => {
                const activeTab = document.querySelector('.tab.active[data-tab]');
                if (activeTab) showTab(activeTab.getAttribute('data-tab'));
            });
    
            fetchDefult();
            fetchInstalledPackages();
            fetchUpdatePackages();
        }
    
        initialize();
    </script>
HTML;

        
        $csrfBootstrap = '';
        if (class_exists('PHRO') && is_callable(['PHRO', 'getToken'])) {
            $csrfToken = json_encode(
                PHRO::getToken(),
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            );
            $csrfBootstrap = "const phcdNativeFetch = window.fetch.bind(window);\n"
                . "        window.fetch = (input, init = {}) => {\n"
                . "            const url = typeof input === 'string' ? input : (input && input.url ? input.url : '');\n"
                . "            if (/^https?:\\/\\//i.test(url) && !url.startsWith(window.location.origin)) {\n"
                . "                return phcdNativeFetch(input, init);\n"
                . "            }\n"
                . "            const headers = new Headers(init.headers || {});\n"
                . "            headers.set('X-CSRF-Token', {$csrfToken});\n"
                . "            return phcdNativeFetch(input, { ...init, headers });\n"
                . "        };";
        }
        $uiEnhancement = <<<'HTML'
<style id="phcd-enhancements">
    .phcd-toolbar{display:flex;align-items:center;justify-content:center;gap:8px;flex-wrap:wrap;margin:-8px auto 18px;max-width:1200px}
    .phcd-toolbar button{border:1px solid #4a8cfd;border-radius:7px;padding:8px 13px;background:#273e67;color:#fff;cursor:pointer;font-weight:600}
    .phcd-toolbar button:hover{background:#376fd6}.phcd-toolbar button:disabled{opacity:.55;cursor:wait}
    .phcd-status{min-height:20px;color:#9fb7d9;font-size:13px;flex:1 1 180px;text-align:center}
    .phcd-status[data-state="error"]{color:#fda4af}.phcd-status[data-state="ok"]{color:#86efac}
    .result-item,.installed-item,.update-item{min-width:0}.result-item strong,.installed-item strong,.update-item strong{overflow-wrap:anywhere}
    .result-item-buttons,.installed-item-buttons,.update-item-buttons{display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end}
    @media(max-width:640px){body{padding:12px}.phcd-toolbar{align-items:stretch}.phcd-toolbar button,.phcd-status{width:100%;flex-basis:100%}}
</style>
<script>
(() => {
    const heading = document.querySelector('#pane-cdn > h1, body > h1');
    if (!heading || document.querySelector('.phcd-toolbar')) return;
    const toolbar = document.createElement('div');
    toolbar.className = 'phcd-toolbar';
    toolbar.innerHTML = '<button type="button" data-phcd-action="installed">Refresh installed</button>'
        + '<button type="button" data-phcd-action="updates">Check updates</button>'
        + '<span class="phcd-status" role="status" aria-live="polite" data-state="ok">Ready</span>';
    heading.insertAdjacentElement('afterend', toolbar);
    const status = toolbar.querySelector('.phcd-status');
    const setStatus = (message, state = 'ok') => { status.textContent = message; status.dataset.state = state; };
    toolbar.addEventListener('click', event => {
        const button = event.target.closest('button[data-phcd-action]');
        if (!button) return;
        button.disabled = true;
        setStatus(button.dataset.phcdAction === 'updates' ? 'Checking updates…' : 'Refreshing installed packages…');
        try {
            if (button.dataset.phcdAction === 'updates' && typeof fetchUpdatePackages === 'function') fetchUpdatePackages();
            else if (button.dataset.phcdAction === 'installed' && typeof fetchInstalledPackages === 'function') fetchInstalledPackages();
            else setStatus('Action is not available.', 'error');
        } catch (_) { setStatus('Request could not be started.', 'error'); }
        window.setTimeout(() => { button.disabled = false; if (status.dataset.state !== 'error') setStatus('Ready'); }, 900);
    });
    const search = document.getElementById('search-input');
    if (search) {
        let searchTimer = null;
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter' && typeof fetchResults === 'function') fetchResults(search.value.trim());
        });
        search.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                if (typeof fetchResults === 'function' && search.value.trim().length >= 2) {
                    fetchResults(search.value.trim());
                }
            }, 300);
        });
    }
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') document.querySelectorAll('.modal').forEach(modal => { modal.style.display = 'none'; document.body.style.overflow = ''; });
    });
    window.addEventListener('unhandledrejection', () => setStatus('A background request failed.', 'error'));
})();
</script>
HTML;
        $decodedText1 = str_contains($decodedText1, '</body>')
            ? str_replace('</body>', $uiEnhancement . '</body>', $decodedText1)
            : ($decodedText1 . "\n" . $uiEnhancement);
        $targetApi = $apiBase !== '' ? $apiBase : self::$state;
        $apiBaseUrl = (class_exists('PHRO', false) && method_exists('PHRO', 'root') ? PHRO::root() : '') . $targetApi;
        $apiBaseJson = json_encode($apiBaseUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?: '""';
        print str_replace(['__PHCD_API_BASE__', '__PHCD_CSRF_SETUP__'], [$apiBaseJson, $csrfBootstrap], $decodedText1);
    }

    /**
     * Handles incoming POST requests related to CDN operations.
     * It processes actions such as searching, installing, uninstalling, and listing packages.
     */
    public static function handleRequest() {
        if (!self::requireAccess(true)) return;
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
            $action = strtolower(trim((string) $_POST['action']));
            $response = [];

            switch ($action) {
                case 'search':
                    if (isset($_POST['query'])) {
                        $response = self::searchPackages($_POST['query']);
                    }
                    break;
                case 'versions':
                    if (isset($_POST['name'])) {
                        $response = self::getPackageVersions($_POST['name']);
                    }
                    break;
                case 'install':
                    if (isset($_POST['name']) && isset($_POST['version'])) {
                        $response = self::installPackage($_POST['name'], $_POST['version'], false);
                    }
                    break;
                case 'reinstall':
                    if (isset($_POST['name']) && isset($_POST['version'])) {
                        $response = self::installPackage($_POST['name'], $_POST['version'], true);
                    }
                    break;
                case 'uninstall':
                    if (isset($_POST['name'])) {
                        $response = self::uninstallPackage($_POST['name']);
                    }
                    break;
                case 'installed':
                    $response = self::listInstalledPackages();
                    break;
                case 'update':
                    $response = self::listUpdates();
                    break;
                default:
                    http_response_code(400);
                    $response = ['error' => 'Invalid action'];
                    break;
            }

            echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(405);
            echo json_encode(['error' => 'Invalid request method']);
        }
    }

    /**
     * Searches for packages on the CDNJS API based on the provided query.
     * 
     * @param string $query The search term to find matching packages.
     */
    private static function searchPackages($query) {
        $searchUrl = empty($query) || strlen($query) < 3 
            ? self::$apiBaseUrl . "?fields=name,author,description,version,repository&limit=100"
            : self::$apiBaseUrl . "?search=" . urlencode($query) . '&fields=name,author,description,version,repository';

        $response = json_decode((string) self::download($searchUrl), true);
        $results = [];

        foreach (($response['results'] ?? []) as $pkg) {
            $results[] = [
                'name' => $pkg['name'],
                'author' => $pkg['author'],
                'description' => $pkg['description'],
                'repository' => $pkg['repository'],
                'latest_version' => $pkg['version'],
                'is_installed' => self::checkIfInstalled($pkg['name'], $pkg['version'])
            ];
        }
        return ['results' => $results];
    }

    /**
     * Retrieves all available versions for a specific package.
     *
     * @param string $name The name of the package to retrieve versions for.
     */
    private static function getPackageVersions($name) {
        $packageUrl = self::$apiBaseUrl . '/' . urlencode($name) . '?fields=name,versions';
        $packageData = json_decode((string) self::download($packageUrl), true);

        if (isset($packageData['versions']) && is_array($packageData['versions'])) {
            $versions = $packageData['versions'];
            usort($versions, 'version_compare');
            $versions = array_reverse($versions);
            return ['versions' => $versions];
        } else {
            return ['error' => 'Package not found or no versions available'];
        }
    }

    /**
     * Checks if a specific version of a package is already installed.
     *
     * @param string $name The package name.
     * @param string $version The package version.
     * @return bool Returns true if the package version is installed, false otherwise.
     */
    private static function checkIfInstalled($name, $version) {
        $folderName = strtolower(str_replace(' ', '-', $name)) . '@' . $version;
        return is_dir(self::$jsPath . $folderName) || is_dir(self::$cssPath . $folderName);
    }

    /**
     * Installs a specific version of a package by downloading its assets from the CDNJS API.
     *
     * @param string $name The package name.
     * @param string $version The version of the package to install.
     * @param bool $reinstall Whether to reinstall the package (uninstall and then install again).
     */
    private static function installPackage($name, $version, $reinstall = false) {
        $name = self::validatePackageName($name);
        if ($name === null || !is_string($version) || !preg_match('/^\d+(?:\.\d+){0,3}(?:[-+][A-Za-z0-9.-]+)?$/', $version)) {
            return ['error' => 'Invalid package name or version.'];
        }

        $packageUrl = self::$apiBaseUrl . '/' . urlencode($name);
        $packageData = json_decode((string) self::download($packageUrl), true);

        if (!$packageData) {
            return ["error" => "Failed to fetch package data from CDNJS API for: $name"];
        }
        if (!isset($packageData['assets'])) {
            return ["error" => "No assets found for package: $name"];
        }

        foreach ($packageData['assets'] as $asset) {
            if (($asset['version'] ?? null) !== $version || !is_array($asset['files'] ?? null)) continue;

            $folderName = strtolower(str_replace(' ', '-', $name)) . '@' . $version;
            $token = bin2hex(random_bytes(8));
            $roots = [
                'css' => rtrim(self::$cssPath, '/\\') . DIRECTORY_SEPARATOR,
                'js' => rtrim(self::$jsPath, '/\\') . DIRECTORY_SEPARATOR,
            ];
            $stages = $targets = $backups = $seen = [];

            try {
                foreach ($roots as $type => $root) {
                    if (!is_dir($root) && !mkdir($root, 0755, true) && !is_dir($root)) {
                        throw new \RuntimeException("Failed to create package root: {$root}");
                    }
                    $targets[$type] = $root . $folderName;
                    $stages[$type] = $root . '.phcd-stage-' . $folderName . '-' . $token;
                    $backups[$type] = $root . '.phcd-backup-' . $folderName . '-' . $token;
                }

                foreach ($asset['files'] as $file) {
                    if (!is_string($file) || $file === '' || str_contains($file, "\0")) continue;
                    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                    if (!in_array($extension, ['css', 'js'], true)) continue;
                    $type = $extension;
                    $baseName = basename(str_replace('\\', '/', $file));
                    if ($baseName === '' || in_array($baseName, ['.', '..'], true)) continue;
                    if (isset($seen[$type][$baseName])) {
                        throw new \RuntimeException("Package contains duplicate flattened filename: {$baseName}");
                    }
                    $seen[$type][$baseName] = true;
                    if (!is_dir($stages[$type]) && !mkdir($stages[$type], 0755, true) && !is_dir($stages[$type])) {
                        throw new \RuntimeException("Failed to create package staging directory.");
                    }

                    $encodedPath = implode('/', array_map('rawurlencode', explode('/', ltrim(str_replace('\\', '/', $file), '/'))));
                    $fileUrl = 'https://cdnjs.cloudflare.com/ajax/libs/' . rawurlencode($name) . '/' . rawurlencode($version) . '/' . $encodedPath;
                    $contents = self::download($fileUrl);
                    if ($contents === false) {
                        throw new \RuntimeException("Failed to download package asset: {$baseName}");
                    }
                    if (file_put_contents($stages[$type] . DIRECTORY_SEPARATOR . $baseName, $contents, LOCK_EX) === false) {
                        throw new \RuntimeException("Failed to stage package asset: {$baseName}");
                    }
                }

                if (!$seen) throw new \RuntimeException('The selected package version has no installable assets.');

                $committed = [];
                foreach (array_keys($seen) as $type) {
                    if (is_dir($targets[$type]) && !rename($targets[$type], $backups[$type])) {
                        throw new \RuntimeException("Failed to create package rollback point.");
                    }
                    if (!rename($stages[$type], $targets[$type])) {
                        if (is_dir($backups[$type])) @rename($backups[$type], $targets[$type]);
                        throw new \RuntimeException("Failed to activate staged package.");
                    }
                    $committed[] = $type;
                }

                foreach ($committed as $type) {
                    if (is_dir($backups[$type])) self::deleteDir($backups[$type], $roots[$type]);
                }
                return $reinstall
                    ? ["success" => true, "message" => "Reinstalled package: $name@$version"]
                    : ["success" => true, "message" => "Installed package: $name@$version"];
            } catch (\Throwable $error) {
                foreach (array_keys($roots) as $type) {
                    if (isset($stages[$type]) && is_dir($stages[$type])) self::deleteDir($stages[$type], $roots[$type]);
                    if (isset($backups[$type]) && is_dir($backups[$type])) {
                        if (isset($targets[$type]) && is_dir($targets[$type])) self::deleteDir($targets[$type], $roots[$type]);
                        @rename($backups[$type], $targets[$type]);
                    } elseif (in_array($type, $committed ?? [], true) && isset($targets[$type]) && is_dir($targets[$type])) {
                        self::deleteDir($targets[$type], $roots[$type]);
                    }
                }
                return ['error' => $error->getMessage()];
            }
        }

        return ["error" => "Version $version not found for package: $name"];
    }

    /**
     * Lists all installed packages by scanning the CSS and JS directories.
     * 
     * @return void Outputs the list of installed packages in JSON format.
     */
    private static function listInstalledPackages() {
        $installedPackages = [];
        $jsDirs = glob(rtrim(self::$jsPath, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
        $cssDirs = glob(rtrim(self::$cssPath, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];

        $allDirs = array_merge($jsDirs, $cssDirs);

        foreach ($allDirs as $dir) {
            $dirName = basename($dir);
            if (preg_match('/^(.+)@([0-9]+(?:\.[0-9]+){0,3}(?:[-+][A-Za-z0-9.-]+)?)$/', $dirName, $matches)) {
                $packageName = $matches[1];
                $packageVersion = $matches[2];

                $exists = false;
                foreach ($installedPackages as $package) {
                    if ($package['name'] === $packageName && $package['version'] === $packageVersion) {
                        $exists = true;
                        break;
                    }
                }

                if (!$exists) {
                    $installedPackages[] = [
                        'name' => $packageName,
                        'version' => $packageVersion,
                    ];
                }
            }
        }

        return ['installed' => $installedPackages];
    }

    /**
     * Lists available updates for installed packages by comparing current versions with the latest ones.
     * 
     * @return array Returns an array containing the list of packages with available updates.
     */
    private static function listUpdates() {
        $installedPackages = [];
        $jsDirs = glob(rtrim(self::$jsPath, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
        $cssDirs = glob(rtrim(self::$cssPath, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];

        $allDirs = array_merge($jsDirs, $cssDirs);
        $packageCache = [];
        $seenPackages = [];

        foreach ($allDirs as $dir) {
            $dirName = basename($dir);
            if (preg_match('/^(.+)@([0-9]+(?:\.[0-9]+){0,3}(?:[-+][A-Za-z0-9.-]+)?)$/', $dirName, $matches)) {
                $packageName = $matches[1];
                $installedVersion = $matches[2];
                if (isset($seenPackages[$packageName])) {
                    continue;
                }
                $seenPackages[$packageName] = true;

                if (!isset($packageCache[$packageName])) {
                    $packageUrl = self::$apiBaseUrl . '/' . urlencode($packageName);
                    $response = self::download($packageUrl);

                    if ($response === false) {
                        continue;
                    }

                    $packageData = json_decode($response, true);

                    if (json_last_error() !== JSON_ERROR_NONE) {
                        continue;
                    }

                    $packageCache[$packageName] = $packageData;
                } else {
                    $packageData = $packageCache[$packageName];
                }

                if (isset($packageData['version']) && version_compare($packageData['version'], $installedVersion, '>')) {
                    $installedPackages[] = [
                        'name' => $packageName,
                        'current_version' => $installedVersion,
                        'latest_version' => $packageData['version'],
                    ];
                }
            }
        }

        return ['updates' => $installedPackages];
    }

    private static function download(string $url, int $maxBytes = 5242880): string|false {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') return false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) return false;
            $body = '';
            $curlOpts = [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'MyStack-PHCD/1.0',
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $maxBytes): int {
                    if (strlen($body) + strlen($chunk) > $maxBytes) return 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (defined('CURLPROTO_HTTPS')) {
                $curlOpts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
                $curlOpts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            curl_setopt_array($ch, $curlOpts);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            return $ok !== false && $error === '' && $status >= 200 && $status < 300 ? $body : false;
        }
        $context = stream_context_create([
            'http' => ['timeout' => 20, 'ignore_errors' => true, 'header' => "User-Agent: MyStack-PHCD/1.0\r\n"],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($url, false, $context, 0, $maxBytes + 1);
        if ($body === false || strlen($body) > $maxBytes) return false;
        $status = 0;
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $match)) $status = (int) $match[1];
        return $status >= 200 && $status < 300 ? $body : false;
    }

    /**
     * Uninstalls a package by removing its corresponding CSS and JS directories.
     *
     * @param string $name The name of the package to uninstall.
     */
    private static function uninstallPackage($name) {
        $name = self::validatePackageName($name);
        if ($name === null) {
            return ['error' => 'Invalid package name.'];
        }

        $targetDirJs = rtrim(self::$jsPath, '/\\') . DIRECTORY_SEPARATOR . strtolower($name) . '@*';
        $jsDirs = glob($targetDirJs, GLOB_ONLYDIR) ?: [];
        foreach ($jsDirs as $dir) {
            self::deleteDir($dir, self::$jsPath);
        }

        $targetDirCss = rtrim(self::$cssPath, '/\\') . DIRECTORY_SEPARATOR . strtolower($name) . '@*';
        $cssDirs = glob($targetDirCss, GLOB_ONLYDIR) ?: [];
        foreach ($cssDirs as $dir) {
            self::deleteDir($dir, self::$cssPath);
        }

        return ['success' => true, 'message' => "Uninstalled package: $name"];
    }

    /**
     * Deletes a directory and all its contents.
     *
     * @param string $dir The directory to delete.
     * @return bool Returns true if the directory was successfully deleted, false otherwise.
     */
    private static function deleteDir($dirPath, $allowedRoot) {
        $root = realpath($allowedRoot);
        $resolved = realpath($dirPath);
        if ($root === false || $resolved === false || !is_dir($resolved) || is_link($dirPath)) {
            return false;
        }

        $rootPrefix = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $resolvedNormalized = rtrim(str_replace('\\', '/', $resolved), '/');
        if (!str_starts_with($resolvedNormalized . '/', $rootPrefix) || $resolvedNormalized === rtrim($rootPrefix, '/')) {
            return false;
        }

        $files = array_diff(scandir($resolved) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $filePath = $resolved . DIRECTORY_SEPARATOR . $file;
            if (is_link($filePath)) {
                @unlink($filePath);
            } elseif (is_dir($filePath)) {
                if (!self::deleteDir($filePath, $root)) {
                    return false;
                }
            } elseif (!is_file($filePath) || !@unlink($filePath)) {
                return false;
            }
        }
        return @rmdir($resolved);
    }

    private static function validatePackageName($name): ?string {
        if (!is_string($name)) {
            return null;
        }
        $name = strtolower(trim($name));
        return preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/', $name) ? $name : null;
    }

    private static function requireAccess(bool $json): bool {
        $allowed = false;
        if (PHP_SAPI === 'cli') {
            $allowed = true;
        } elseif (is_callable(self::$authorize)) {
            try {
                $allowed = (bool) call_user_func(self::$authorize);
            } catch (\Throwable $error) {
                $allowed = false;
            }
        } elseif (class_exists('PHDE', false) && PHDE::isDebug()) {
            $allowed = true;
        } else {
            if (session_status() === PHP_SESSION_ACTIVE) {
                if (!empty($_SESSION['phmo_devtools_unlocked'])) {
                    $allowed = true;
                } else {
                    foreach ($_SESSION as $k => $v) {
                        if (is_string($k) && str_starts_with($k, 'phmo_devtools_auth_') && !empty($v)) {
                            $allowed = true;
                            break;
                        }
                    }
                }
            }
            if (!$allowed && class_exists('PHDE', false) && PHDE::isDebug()) {
                $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                $allowed = in_array($remoteAddress, ['127.0.0.1', '::1'], true);
            }
        }

        if ($allowed) {
            return true;
        }

        http_response_code(403);
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            if ($json) {
                header('Content-Type: application/json; charset=utf-8');
            }
        }
        echo $json
            ? json_encode(['error' => 'Forbidden'], JSON_UNESCAPED_SLASHES)
            : 'Forbidden';
        return false;
    }

    /**
     * Retrieves a list of files for specified packages based on their type (JavaScript or CSS).
     *
     * This method checks the installed packages and returns the list of files that match the specified
     * package names, file types (JavaScript or CSS), and filters. It supports single and multiple
     * values for each parameter, as well as boolean values for broad filtering.
     *
     * @param string|array|bool $package A single package name, a comma-separated list of package names, 
     *                                   an array of package names, or a boolean value. 
     *                                   - If string and no comma, retrieves files for the single package.
     *                                   - If string with a comma, retrieves files for the specified packages.
     *                                   - If empty string, retrieves files for all installed packages.
     *                                   - If true, retrieves files for all packages without filtering.
     *                                   - If false, returns an empty result.
     * @param string|array|bool $type The type of files to retrieve. Can be 'js' for JavaScript files, 'css' for CSS files,
     *                                or a boolean value.
     *                                - If string and no comma, retrieves files for the specified type.
     *                                - If string with a comma, retrieves files for the specified types.
     *                                - If empty string, retrieves files of all types.
     *                                - If true, retrieves files of all types.
     *                                - If false, returns an empty result.
     * @param string|array|bool $skipPKG Optional. A single package name, a comma-separated list of package names to skip,
     *                                   an array of package names to skip, or a boolean value.
     *                                   - If string and no comma, skips the specified package.
     *                                   - If string with a comma, skips the specified packages.
     *                                   - If empty string, skips no packages.
     *                                   - If true, skips no packages.
     *                                   - If false, skips all packages.
     * @param string|array|bool $skipFILE Optional. A single file name, a comma-separated list of file names to skip,
     *                                    an array of file names to skip, or a boolean value.
     *                                    - If string and no comma, skips the specified file.
     *                                    - If string with a comma, skips the specified files.
     *                                    - If empty string, skips no files.
     *                                    - If true, skips no files.
     *                                    - If false, skips all files.
     * @return array Returns the list of installed file paths relative to the "/src" directory
     *               for the specified packages and types.
     */
    public static function get($package = true, $type = true, $skipPKG = true, $skipFILE = true) {
        $results = [];

        $normalize = static function ($value, array $defaults = []) {
            if (is_bool($value)) return $value ? $defaults : null;
            $values = is_array($value) ? $value : explode(',', (string) $value);
            return array_values(array_filter(array_map(static fn($item) => trim((string) $item), $values), static fn($item) => $item !== ''));
        };
        $packages = $normalize($package);
        $types = $normalize($type, ['js', 'css']);
        $skipPKGs = $normalize($skipPKG);
        $skipFILES = $normalize($skipFILE);

        if ($packages === null || $types === null || $skipPKGs === null || $skipFILES === null) {
            return [];
        }

        $installedPackages = self::listInstalledPackages()['installed'];
        if (empty($packages) && $package !== false) {
            $packages = array_column($installedPackages, 'name');
        }

        foreach ($packages as $pkg) {
            $packageParts = explode('@', (string) $pkg, 2);
            $pkgName = strtolower(trim($packageParts[0]));
            $requestedVersion = $packageParts[1] ?? null;

            if (in_array($pkgName, array_map('strtolower', $skipPKGs), true)) {
                continue;
            }

            $found = false;

            foreach ($installedPackages as $installed) {
                if ($installed['name'] === $pkgName && ($requestedVersion === null || $installed['version'] === $requestedVersion)) {
                    $found = true;
                    break;
                }
            }

            if ($found) {
                $folderName = strtolower(str_replace(' ', '-', $pkgName)) . '@' . $installed['version'];

                foreach ($types as $ext) {
                    $dirPath = ($ext === 'css') ? self::$cssPath . $folderName : self::$jsPath . $folderName;

                    if (is_dir($dirPath)) {
                        $files = glob($dirPath . '/*.' . $ext) ?: [];
                        foreach ($files as $file) {
                            $fileName = basename($file);
                            if (!in_array($fileName, $skipFILES)) {
                            $projectRoot = dirname(__DIR__);
                            $relativePath = '/' . trim(str_replace('\\', '/', str_replace($projectRoot, '', $file)), '/');
                            $results[] = $relativePath;
                            }
                        }
                    }
                }
            }
        }

        return $results;
    }

    /**
     * Generates HTML <link> or <script> tags for the specified packages and file types.
     *
     * @param string|array|bool $package A single package name, a comma-separated list of package names, 
     *                                   an array of package names, or a boolean value. 
     *                                   - If string and no comma, retrieves files for the single package.
     *                                   - If string with a comma, retrieves files for the specified packages.
     *                                   - If empty string, retrieves files for all installed packages.
     *                                   - If true, retrieves files for all packages without filtering.
     *                                   - If false, returns an empty result.
     * @param string|array|bool $type The type of files to retrieve. Can be 'js' for JavaScript files, 'css' for CSS files,
     *                                or a boolean value.
     *                                - If string and no comma, retrieves files for the specified type.
     *                                - If string with a comma, retrieves files for the specified types.
     *                                - If empty string, retrieves files of all types.
     *                                - If true, retrieves files of all types.
     *                                - If false, returns an empty result.
     * @param string|array|bool $skipPKG Optional. A single package name, a comma-separated list of package names to skip,
     *                                   an array of package names to skip, or a boolean value.
     *                                   - If string and no comma, skips the specified package.
     *                                   - If string with a comma, skips the specified packages.
     *                                   - If empty string, skips no packages.
     *                                   - If true, skips no packages.
     *                                   - If false, skips all packages.
     * @param string|array|bool $skipFILE Optional. A single file name, a comma-separated list of file names to skip,
     *                                    an array of file names to skip, or a boolean value.
     *                                    - If string and no comma, skips the specified file.
     *                                    - If string with a comma, skips the specified files.
     *                                    - If empty string, skips no files.
     *                                    - If true, skips no files.
     *                                    - If false, skips all files.
     * @param bool $defer Optional. Whether to add the `defer` attribute to JavaScript files. Default is false.
     * @return string Returns a string containing the generated HTML <link> or <script> tags.
     */
    public static function use($package = true, $type = true, $skipPKG = true, $skipFILE = true, $defer = false) {
        $files = self::get($package, $type, $skipPKG, $skipFILE);
        if (!is_array($files)) {
            $decoded = json_decode((string) $files, true);
            $files = is_array($decoded['files'] ?? null) ? $decoded['files'] : [];
        }
        $html = '';
        $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        foreach ($files as $filePath) {
            $ext = pathinfo($filePath, PATHINFO_EXTENSION);
            if ($docRoot !== '') {
                $filePath = str_replace($docRoot, '', str_replace('\\', '/', $filePath));
            }
            if ($ext === 'css') {
                $html .= '<link rel="stylesheet" href="' . htmlspecialchars($filePath) . '">' . PHP_EOL;
            } elseif ($ext === 'js') {
                $html .= '<script src="' . htmlspecialchars($filePath) . '"' . ($defer ? ' defer' : '') . '></script>' . PHP_EOL;
            }
        }
        return $html;
    }
}
?>
