<div x-data="filamentMultiTabs()"
     x-init="initTabs()"
     @popstate.window="handleNavigation()"
     @hashchange.window="updateActiveTabUrl()"
     @sm-url-changed.window="updateActiveTabUrl()"
     style="display: flex; flex-direction: row; align-items: center; width: 100%; max-width: 100%; box-sizing: border-box; position: -webkit-sticky; position: sticky; top: 4rem; z-index: 25; margin-top: 0;"
     class="filament-multi-tabs-wrapper border-b border-slate-200/80 dark:border-slate-800 bg-slate-50 dark:bg-slate-900 px-3 py-1.5 transition-all shadow-xs">
    
    <div style="display: flex; flex-direction: row; align-items: center; justify-content: space-between; width: 100%; max-width: 100%; box-sizing: border-box; gap: 8px; min-width: 0;">
        <!-- Tabs List Container (Horizontal Scrollable Flex Row) -->
        <div id="filament-multi-tabs-scroll-container"
             @wheel.prevent="$el.scrollLeft += $event.deltaY"
             style="display: flex; flex-direction: row; align-items: center; gap: 6px; overflow-x: auto; overflow-y: hidden; flex: 1 1 0%; min-width: 0; max-width: 100%; padding: 2px 0;" 
             class="scrollbar-none scroll-smooth">
            <template x-for="(tab, index) in tabs" :key="tab.path">
                <div :class="tab.active ? 'filament-tab-pill is-active' : 'filament-tab-pill'"
                     style="display: inline-flex; flex-direction: row; align-items: center; gap: 6px; padding: 5px 10px; border-radius: 8px; font-size: 12px; font-weight: 600; white-space: nowrap; flex-shrink: 0; cursor: pointer; transition: all 0.15s ease;"
                     @click="openTab(tab.url)">
                    
                    <!-- Tab Menu Icon (Extracted from Sidebar) -->
                    <span x-html="tab.iconSvg || getFallbackIcon()" 
                          style="display: inline-flex; align-items: center; justify-content: center; width: 15px; height: 15px; flex-shrink: 0;"
                          :class="tab.active ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400 dark:text-slate-500'"></span>

                    <!-- Tab Title -->
                    <span x-text="tab.title" style="white-space: nowrap; max-width: 140px; overflow: hidden; text-overflow: ellipsis;"></span>

                    <!-- Close Button -->
                    <button type="button"
                            @click.stop.prevent="closeTab(index)"
                            title="Tutup Tab"
                            style="display: inline-flex; align-items: center; justify-content: center; width: 18px; height: 18px; border-radius: 4px; border: none; background: transparent; cursor: pointer; margin-left: 2px; flex-shrink: 0;"
                            class="tab-close-btn text-slate-400 hover:text-rose-600 hover:bg-rose-100 dark:hover:bg-rose-950/60 dark:hover:text-rose-400 transition">
                        <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="width: 11px; height: 11px; flex-shrink: 0;">
                            <path d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
            </template>
        </div>

        <!-- Scroll Controls & Action Button (Tutup Lainnya) -->
        <div style="display: flex; flex-direction: row; align-items: center; gap: 4px; flex-shrink: 0; margin-left: auto; padding-left: 4px; z-index: 5;">
            <!-- Scroll Left Button -->
            <button type="button" 
                    @click="scrollTabs(-220)" 
                    title="Geser Kiri"
                    style="display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 6px; border: 1px solid #cbd5e1; background-color: #ffffff; color: #475569; cursor: pointer; flex-shrink: 0;"
                    class="hover:bg-slate-100 dark:hover:bg-slate-800 dark:bg-slate-800 dark:border-slate-700 dark:text-slate-300 transition">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M15 19l-7-7 7-7"></path>
                </svg>
            </button>

            <!-- Scroll Right Button -->
            <button type="button" 
                    @click="scrollTabs(220)" 
                    title="Geser Kanan"
                    style="display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 6px; border: 1px solid #cbd5e1; background-color: #ffffff; color: #475569; cursor: pointer; flex-shrink: 0;"
                    class="hover:bg-slate-100 dark:hover:bg-slate-800 dark:bg-slate-800 dark:border-slate-700 dark:text-slate-300 transition">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 5l7 7-7 7"></path>
                </svg>
            </button>

            <!-- Tutup Lainnya Button -->
            <button type="button" 
                    x-show="tabs.length > 1" 
                    @click="closeOtherTabs()"
                    title="Tutup Tab Lainnya"
                    style="font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 6px; border: 1px solid #cbd5e1; background-color: #ffffff; color: #475569; cursor: pointer; white-space: nowrap; flex-shrink: 0;"
                    class="hover:border-rose-300 hover:text-rose-600 hover:bg-rose-50 dark:bg-slate-800 dark:border-slate-700 dark:text-slate-300 dark:hover:bg-rose-950/30 dark:hover:text-rose-400 transition">
                Tutup Lainnya
            </button>
        </div>
    </div>
</div>

<script>
if (!window.__smHistoryUrlHooked) {
    window.__smHistoryUrlHooked = true;
    ['pushState', 'replaceState'].forEach(function (method) {
        const original = history[method];
        if (typeof original === 'function') {
            history[method] = function () {
                const result = original.apply(this, arguments);
                window.dispatchEvent(new Event('sm-url-changed'));
                return result;
            };
        }
    });
}

function filamentMultiTabs() {
    return {
        tabs: [],
        closedPaths: {},
        storageKey: 'sm_filament_admin_tabs',
        manualTabSwitch: false,
        _timers: [],
        _onClick: null,
        _onNavigated: null,

        normalizePath(path) {
            if (!path) return '/admin';
            const clean = String(path).split('?')[0].split('#')[0].replace(/\/+$/, '');
            return clean || '/admin';
        },

        isFormTab(path) {
            if (!path) return false;
            const clean = this.normalizePath(path);
            return clean.includes('/edit') || 
                   clean.includes('/create') || 
                   clean.endsWith('-pos') || 
                   clean.includes('create-') ||
                   /\/edit(\/|$)/.test(clean) || 
                   /\/create(\/|$)/.test(clean) ||
                   /^\/admin\/[^/]+\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(\/|$)/i.test(clean) ||
                   /^\/admin\/[^/]+\/\d+(\/|$)/.test(clean);
        },

        isPathBlacklisted(path) {
            if (!path) return false;
            const clean = this.normalizePath(path);
            const expiry = this.closedPaths[clean];
            return expiry && Date.now() < expiry;
        },

        blacklistPath(path, duration = 5000) {
            if (!path) return;
            const clean = this.normalizePath(path);
            this.closedPaths[clean] = Date.now() + duration;
        },

        getParentUrl(path) {
            if (!path) return '/admin';
            const clean = this.normalizePath(path);
            
            // Extract parent list resource:
            // e.g. /admin/goods-receipts/create -> /admin/goods-receipts
            // e.g. /admin/goods-receipts/5/edit -> /admin/goods-receipts
            // e.g. /admin/purchase-orders/<uuid> -> /admin/purchase-orders
            // e.g. /admin/stock-opnames/create-pos -> /admin/stock-opnames
            let parent = clean
                .replace(/\/create(-pos)?$/, '')
                .replace(/\/[0-9a-zA-Z_-]+\/edit$/, '')
                .replace(/\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i, '')
                .replace(/\/\d+$/, '');
                
            if (parent && parent !== clean && parent.startsWith('/admin')) {
                const existingParentTab = this.tabs.find(t => this.normalizePath(t.path) === parent);
                return existingParentTab ? existingParentTab.url : parent;
            }
            
            // Fallback: look for an existing tab in this.tabs that is not a form tab
            const existingListTab = this.tabs.find(t => !this.isFormTab(t.path) && this.normalizePath(t.path) !== '/admin');
            if (existingListTab) {
                return existingListTab.url;
            }
            
            return '/admin';
        },

        schedule(fn, delay) {
            const id = setTimeout(() => {
                this._timers = this._timers.filter(t => t !== id);
                fn();
            }, delay);
            this._timers.push(id);
            return id;
        },

        destroy() {
            this._timers.forEach(id => clearTimeout(id));
            this._timers = [];

            if (this._onClick) {
                document.removeEventListener('click', this._onClick, true);
                this._onClick = null;
            }
            if (this._onNavigated) {
                document.removeEventListener('livewire:navigated', this._onNavigated);
                this._onNavigated = null;
            }
        },

        initTabs() {
            // Bersihkan listener lama jika komponen di-mount ulang saat SPA navigation
            if (typeof window.__smMultiTabsCleanup === 'function') {
                window.__smMultiTabsCleanup();
            }

            this.loadTabsFromStorage();

            // Intercept sidebar menu clicks (activate existing tab instead of opening duplicate)
            // and Batal / Cancel clicks on forms to cleanly close the form tab and return to parent tab
            this._onClick = (e) => {
                // 1. Jika klik link menu di Sidebar / Header shortcut yang sudah terbuka di tab, langsung aktifkan tab tsb
                const navLink = e.target.closest('.fi-sidebar a[href], aside a[href], .fi-topbar a[href]');
                if (navLink && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey && navLink.target !== '_blank') {
                    try {
                        const targetUrlObj = new URL(navLink.href, window.location.origin);
                        if (targetUrlObj.origin === window.location.origin && targetUrlObj.pathname.startsWith('/admin')) {
                            const targetPath = this.normalizePath(targetUrlObj.pathname);
                            if (!targetPath.includes('/logout') && !targetPath.includes('/login')) {
                                const existingTab = this.tabs.find(t => this.normalizePath(t.path) === targetPath);
                                if (existingTab) {
                                    e.preventDefault();
                                    e.stopImmediatePropagation();
                                    this.openTab(existingTab.url);
                                    return;
                                }
                            }
                        }
                    } catch (_) {}
                }

                // 2. Intercept Batal / Cancel / Kembali pada halaman form
                const btn = e.target.closest('a, button');
                if (!btn) return;
                const text = (btn.innerText || btn.textContent || '').trim().toLowerCase();
                if (text === 'batal' || text === 'cancel' || text === 'kembali') {
                    const currentPath = this.normalizePath(window.location.pathname);
                    if (this.isFormTab(currentPath)) {
                        this.blacklistPath(currentPath, 5000);
                        
                        const formIdx = this.tabs.findIndex(t => this.normalizePath(t.path) === currentPath || (t.active && this.isFormTab(t.path)));
                        let parentUrl = null;
                        if (formIdx !== -1) {
                            const closingTab = this.tabs[formIdx];
                            if (closingTab.parentUrl && !this.isFormTab(closingTab.parentUrl)) {
                                parentUrl = closingTab.parentUrl;
                            }
                            this.tabs.splice(formIdx, 1);
                        }
                        
                        if (!parentUrl) {
                            parentUrl = this.getParentUrl(currentPath);
                        }

                        const parentClean = this.normalizePath(parentUrl);
                        const parentTab = this.tabs.find(t => this.normalizePath(t.path) === parentClean || t.url === parentUrl);
                        if (parentTab) {
                            this.tabs.forEach(t => t.active = false);
                            parentTab.active = true;
                        }
                        this.saveTabsToStorage();
                    }
                }
            };
            document.addEventListener('click', this._onClick, true);

            this._onNavigated = () => {
                this.schedule(() => {
                    this.captureCurrentPage();
                    this.refreshAllTabIcons();
                    this.scrollToActiveTab();
                }, 100);
            };
            document.addEventListener('livewire:navigated', this._onNavigated);

            window.__smMultiTabsCleanup = () => this.destroy();

            // Initial capture & icon refresh after DOM renders
            this.schedule(() => {
                this.captureCurrentPage();
                this.refreshAllTabIcons();
                this.scrollToActiveTab();
            }, 250);
            this.schedule(() => {
                this.captureCurrentPage();
                this.refreshAllTabIcons();
            }, 800);
        },

        scrollTabs(amount) {
            const container = document.getElementById('filament-multi-tabs-scroll-container');
            if (container) {
                container.scrollBy({ left: amount, behavior: 'smooth' });
            }
        },

        scrollToActiveTab() {
            setTimeout(() => {
                const activeTabEl = document.querySelector('.filament-tab-pill.is-active');
                if (activeTabEl) {
                    activeTabEl.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'nearest' });
                }
            }, 100);
        },

        updateActiveTabUrl() {
            const currentFullUrl = window.location.pathname + window.location.search;
            const currentPath = this.normalizePath(window.location.pathname);

            const activeTab = this.tabs.find(t => t.active);
            if (activeTab && this.normalizePath(activeTab.path) === currentPath) {
                if (activeTab.url !== currentFullUrl) {
                    activeTab.url = currentFullUrl;
                    this.saveTabsToStorage();
                }
            }
        },

        refreshAllTabIcons() {
            let updated = false;
            this.tabs.forEach(t => {
                const newIcon = this.extractSidebarIcon(t.path);
                if (newIcon && t.iconSvg !== newIcon) {
                    t.iconSvg = newIcon;
                    updated = true;
                }
            });
            if (updated) {
                this.saveTabsToStorage();
            }
        },

        loadTabsFromStorage() {
            try {
                const stored = sessionStorage.getItem(this.storageKey);
                if (stored) {
                    const parsed = JSON.parse(stored);
                    if (Array.isArray(parsed)) {
                        // Normalisasi path & hilangkan duplikat tab dengan menu/path yang sama
                        const seen = new Set();
                        this.tabs = [];
                        for (const t of parsed) {
                            const normPath = this.normalizePath(t.path || t.url);
                            if (seen.has(normPath)) continue;
                            seen.add(normPath);
                            this.tabs.push({
                                ...t,
                                path: normPath,
                            });
                        }
                    }
                }
            } catch (e) {
                this.tabs = [];
            }
        },

        saveTabsToStorage() {
            try {
                sessionStorage.setItem(this.storageKey, JSON.stringify(this.tabs));
            } catch (e) {}
        },

        cleanTitle(rawTitle) {
            if (!rawTitle) return 'Halaman';
            return rawTitle
                .replace(/\s*-\s*SM Inventory ERP.*$/i, '')
                .replace(/\s*-\s*Filament.*$/i, '')
                .replace(/\s*\|\s*.*$/i, '')
                .trim() || 'Halaman';
        },

        getSidebarTitle(currentPath) {
            try {
                const cleanPath = (currentPath || '').split('?')[0].replace(/\/$/, '');
                if (!cleanPath) return null;

                const sidebarLinks = document.querySelectorAll('.fi-sidebar-item a, .fi-sidebar-item-button, .fi-sidebar a, aside a');
                for (let link of sidebarLinks) {
                    const linkPath = (link.pathname || '').replace(/\/$/, '');
                    if (linkPath && linkPath === cleanPath) {
                        const labelEl = link.querySelector('.fi-sidebar-item-label') || link.querySelector('span');
                        const text = (labelEl ? labelEl.innerText : link.innerText) || '';
                        if (text.trim()) {
                            return text.trim();
                        }
                    }
                }
            } catch (e) {}
            return null;
        },

        getPageTitle(currentPath) {
            const cleanPath = (currentPath || '').split('?')[0].replace(/\/$/, '');
            const isForm = this.isFormTab(currentPath);

            // 1. If it's a non-form list page, exact matching sidebar menu label is the most accurate
            if (!isForm) {
                const sidebarTitle = this.getSidebarTitle(cleanPath);
                if (sidebarTitle) {
                    return sidebarTitle;
                }
            }

            // 2. Check the h1 header on the current page
            const h1 = document.querySelector('h1.fi-header-heading, header h1, .fi-header-heading, h1');
            if (h1 && h1.innerText && h1.innerText.trim()) {
                const h1Text = h1.innerText.trim();
                // If on a non-form page, reject stale form headings
                if (!isForm && /^(ubah|edit|tambah|create|buat)\b/i.test(h1Text)) {
                    // Stale heading from previous form page
                } else {
                    return h1Text;
                }
            }

            // 3. Check document.title
            const docTitle = this.cleanTitle(document.title);
            if (docTitle && docTitle !== 'Halaman' && docTitle !== 'Dashboard') {
                if (!isForm && /^(ubah|edit|tambah|create|buat)\b/i.test(docTitle)) {
                    // Stale document.title from previous form page
                } else {
                    return docTitle;
                }
            }

            // 4. Fallback for form tabs: construct from parent resource title
            if (isForm) {
                const parentPath = this.getParentUrl(currentPath);
                const parentTitle = this.getSidebarTitle(parentPath);
                if (parentTitle) {
                    if (cleanPath.includes('/create')) return `Tambah ${parentTitle}`;
                    if (cleanPath.includes('/edit')) return `Ubah ${parentTitle}`;
                }
            }

            return docTitle || 'Halaman';
        },

        extractSidebarIcon(currentPath) {
            try {
                const cleanPath = currentPath.split('?')[0].replace(/\/$/, '');
                const sidebarLinks = document.querySelectorAll('.fi-sidebar-item a, .fi-sidebar-item-button, .fi-sidebar a, aside a');
                
                let bestSvg = null;
                let longestMatchLength = 0;

                for (let link of sidebarLinks) {
                    const linkPath = (link.pathname || '').replace(/\/$/, '');
                    if (!linkPath) continue;

                    if (linkPath === cleanPath) {
                        const svg = link.querySelector('svg');
                        if (svg) return this.formatSvg(svg);
                    }

                    if (linkPath !== '/admin' && cleanPath.startsWith(linkPath)) {
                        if (linkPath.length > longestMatchLength) {
                            longestMatchLength = linkPath.length;
                            const svg = link.querySelector('svg');
                            if (svg) bestSvg = svg;
                        }
                    }
                }

                if (bestSvg) {
                    return this.formatSvg(bestSvg);
                }
            } catch (e) {}
            return null;
        },

        formatSvg(svg) {
            const clone = svg.cloneNode(true);
            clone.setAttribute('width', '15');
            clone.setAttribute('height', '15');
            clone.setAttribute('style', 'width: 15px; height: 15px; flex-shrink: 0; min-width: 15px; min-height: 15px; display: inline-block;');
            return clone.outerHTML;
        },

        getFallbackIcon() {
            return `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 15px; height: 15px; flex-shrink: 0;"><path d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"></path></svg>`;
        },

        captureCurrentPage() {
            const currentPath = this.normalizePath(window.location.pathname);
            const currentUrl = currentPath + window.location.search;

            if (currentPath.includes('/login') || currentPath.includes('/logout')) {
                return;
            }

            // If this path was recently closed, DO NOT capture or re-add it!
            if (this.isPathBlacklisted(currentPath)) {
                const idx = this.tabs.findIndex(t => this.normalizePath(t.path) === currentPath);
                if (idx !== -1) {
                    this.tabs.splice(idx, 1);
                    this.saveTabsToStorage();
                }
                return;
            }

            const isCurrentForm = this.isFormTab(currentPath);
            const pageTitle = this.getPageTitle(currentPath);
            const iconSvg = this.extractSidebarIcon(currentPath);

            // Save currently active tab as parentUrl for new form tab
            const currentActiveTab = this.tabs.find(t => t.active);
            const parentUrl = (currentActiveTab && this.normalizePath(currentActiveTab.path) !== currentPath) ? currentActiveTab.url : null;

            // If the user was on a form/view tab (edit/create/view) and navigated back to its parent list (via Simpan, Approve, Batal, or breadcrumb):
            if (!this.manualTabSwitch && currentActiveTab && this.isFormTab(currentActiveTab.path)) {
                const parentPath = this.normalizePath(this.getParentUrl(currentActiveTab.path));
                if (currentPath === parentPath) {
                    const formTabIdx = this.tabs.findIndex(t => this.normalizePath(t.path) === this.normalizePath(currentActiveTab.path));
                    if (formTabIdx !== -1) {
                        this.tabs.splice(formTabIdx, 1);
                    }
                }
            }
            this.manualTabSwitch = false;

            this.tabs.forEach(t => t.active = false);

            const existingIndex = this.tabs.findIndex(t => this.normalizePath(t.path) === currentPath);

            if (existingIndex !== -1) {
                this.tabs[existingIndex].active = true;
                this.tabs[existingIndex].path = currentPath;
                // Jika kembali ke URL polos tanpa query string (mis. redirect setelah Simpan/Approve),
                // pertahankan query string terakhir hanya jika memang berasal dari URL dengan query, atau update jika ada query baru
                if (window.location.search) {
                    this.tabs[existingIndex].url = currentUrl;
                }
                
                // Never overwrite a list tab's title with a form title (e.g. "Ubah ...")
                const isFormTitle = /^(ubah|edit|tambah|create|buat|lihat|view)\b/i.test(pageTitle);
                if (pageTitle && pageTitle !== 'Halaman' && (!isFormTitle || isCurrentForm)) {
                    this.tabs[existingIndex].title = pageTitle;
                }
                if (iconSvg) {
                    this.tabs[existingIndex].iconSvg = iconSvg;
                }
            } else {
                this.tabs.push({
                    title: pageTitle,
                    url: currentUrl,
                    path: currentPath,
                    iconSvg: iconSvg,
                    parentUrl: parentUrl,
                    active: true
                });
            }

            this.saveTabsToStorage();
        },

        openTab(url) {
            this.manualTabSwitch = true;
            this.updateActiveTabUrl();

            const cleanPath = url.split('?')[0].replace(/\/$/, '');
            delete this.closedPaths[cleanPath];

            if (window.location.pathname + window.location.search === url) {
                this.manualTabSwitch = false;
                return;
            }

            if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                window.Livewire.navigate(url);
            } else {
                window.location.href = url;
            }
        },

        closeTab(index) {
            if (index < 0 || index >= this.tabs.length) return;

            const closingTab = this.tabs[index];
            const isClosingActive = closingTab.active;
            const closingPath = closingTab.path;
            const parentUrl = closingTab.parentUrl;

            // Immediately blacklist path so captureCurrentPage cannot re-add it
            this.blacklistPath(closingPath, 5000);

            // Remove from array and storage immediately
            this.tabs.splice(index, 1);
            this.saveTabsToStorage();

            if (isClosingActive) {
                let targetUrl = null;
                if (parentUrl && !this.isFormTab(parentUrl)) {
                    const parentTab = this.tabs.find(t => t.url === parentUrl || t.path === parentUrl.split('?')[0]);
                    targetUrl = parentTab ? parentTab.url : parentUrl;
                }

                if (!targetUrl) {
                    targetUrl = this.getParentUrl(closingPath);
                }

                const targetTab = this.tabs.find(t => t.url === targetUrl || t.path === targetUrl.split('?')[0]);
                if (targetTab) {
                    this.openTab(targetTab.url);
                } else if (this.tabs.length > 0) {
                    const fallbackTab = this.tabs.slice(0, index).reverse().find(t => !this.isFormTab(t.path)) || this.tabs[Math.max(0, index - 1)];
                    this.openTab(fallbackTab ? fallbackTab.url : targetUrl);
                } else {
                    this.openTab(targetUrl || '/admin');
                }
            }
        },

        closeOtherTabs() {
            this.tabs = this.tabs.filter(t => t.active);
            this.saveTabsToStorage();
        },

        handleNavigation() {
            setTimeout(() => {
                this.captureCurrentPage();
                this.refreshAllTabIcons();
                this.scrollToActiveTab();
            }, 100);
        }
    };
}
</script>
