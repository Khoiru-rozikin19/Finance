document.addEventListener('DOMContentLoaded', () => {
    let pageAbortController = null;
    let waPollTimer = null;

    const escapeHtml = (str) => String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

    const fmtRp = (num) => 'Rp ' + Number(num || 0).toLocaleString('id-ID');

    // 2. Fallback for Invoker Commands (`command` / `commandfor`) on older browsers (global delegation)
    if (!('commandForElement' in HTMLButtonElement.prototype)) {
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('button[command][commandfor]');
            if (!btn) return;
            const target = document.getElementById(btn.getAttribute('commandfor'));
            if (!target || target.tagName !== 'DIALOG') return;
            const cmd = btn.getAttribute('command');
            if (cmd === 'show-modal' && !target.open) target.showModal();
            if (cmd === 'close' && target.open) target.close();
        });
    }

    // 4. Accessible :user-invalid ARIA sync & fallback (global delegation)
    {
        const linkError = (el, shown) => {
            const errorId = el.dataset.error;
            if (!errorId) return;
            const ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter((id) => id && id !== errorId);
            if (shown) ids.push(errorId);
            if (ids.length) el.setAttribute('aria-describedby', ids.join(' '));
            else el.removeAttribute('aria-describedby');
        };

        const supportsUserInvalid = CSS.supports('selector(:user-invalid)');
        const dirtyState = new WeakMap();
        const flagged = new WeakSet();

        const syncField = (el, fromSubmitOrBlur = false) => {
            if (!el.matches?.('input, select, textarea') || el.type === 'hidden') return;
            let invalid = false;

            if (supportsUserInvalid) {
                invalid = el.matches(':user-invalid');
            } else {
                const state = dirtyState.get(el) || { hasInteracted: false, hasBlurred: false };
                if (fromSubmitOrBlur && (state.hasInteracted || state.hasBlurred)) {
                    invalid = !el.validity.valid;
                    el.classList.toggle('user-invalid-fallback', invalid);
                } else if (!state.hasBlurred) {
                    invalid = false;
                } else {
                    invalid = !el.validity.valid;
                    el.classList.toggle('user-invalid-fallback', invalid);
                }
            }

            if (invalid) {
                el.setAttribute('aria-invalid', 'true');
                linkError(el, true);
                flagged.add(el);
            } else if (flagged.has(el) || el.getAttribute('aria-invalid') !== 'true') {
                el.setAttribute('aria-invalid', 'false');
                linkError(el, false);
                flagged.delete(el);
            }
        };

        document.addEventListener('blur', (e) => {
            const form = e.target.closest?.('form[data-validate-form]');
            if (!form) return;
            const state = dirtyState.get(e.target) || { hasInteracted: false, hasBlurred: false };
            state.hasBlurred = true;
            dirtyState.set(e.target, state);
            syncField(e.target, true);
        }, true);

        document.addEventListener('input', (e) => {
            const form = e.target.closest?.('form[data-validate-form]');
            if (!form) return;
            const state = dirtyState.get(e.target) || { hasInteracted: false, hasBlurred: false };
            state.hasInteracted = true;
            dirtyState.set(e.target, state);
            syncField(e.target, false);
        });

        document.addEventListener('invalid', (e) => {
            const form = e.target.closest?.('form[data-validate-form]');
            if (!form) return;
            dirtyState.set(e.target, { hasInteracted: true, hasBlurred: true });
            syncField(e.target, true);
        }, true);
    }

    // 5. Desktop Sidebar Collapse Toggle (264px <-> 76px rail)
    const appShell = document.getElementById('app-shell');
    const sidebarToggleBtn = document.getElementById('sidebar-collapse-btn');
    sidebarToggleBtn?.addEventListener('click', () => {
        if (!appShell) return;
        const collapsed = appShell.classList.toggle('is-collapsed');
        sidebarToggleBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    });

    // 6. Ctrl+K Quick Search Shortcut (global)
    const renderQuickSearch = (query) => {
        const quickSearchDialog = document.getElementById('quick-search-dialog');
        const quickSearchResults = document.getElementById('quick-search-results');
        if (!quickSearchResults) return;
        const q = query.trim().toLowerCase();
        const rows = Array.from(document.querySelectorAll('#tx-tbody tr[data-tx-row]'));
        if (rows.length === 0) {
            quickSearchResults.innerHTML = q
                ? `<a href="/transactions?q=${encodeURIComponent(query.trim())}" class="m3-row-card w-full flex items-center justify-between gap-3 text-start hover:border-[var(--primary)] no-underline">
                        <span class="text-xs font-semibold">Cari "${escapeHtml(query.trim())}" di Riwayat Transaksi</span>
                        <span class="text-xs font-semibold" style="color: var(--primary);">Buka →</span>
                   </a>`
                : '<div class="text-xs text-muted py-3 text-center">Ketik kata kunci lalu tekan Enter untuk mencari di seluruh Riwayat Transaksi.</div>';
            return;
        }
        const matches = rows.filter((r) => !q || (r.textContent || '').toLowerCase().includes(q)).slice(0, 6);

        if (matches.length === 0) {
            quickSearchResults.innerHTML = '<div class="text-xs text-muted py-4 text-center">Tidak ada transaksi ditemukan.</div>';
            return;
        }
        quickSearchResults.innerHTML = '';
        matches.forEach((row) => {
            const title = row.querySelector('th .font-semibold')?.textContent || '-';
            const meta = row.querySelector('th .font-mono-num')?.textContent || '';
            const amt = row.querySelector('td:last-child div')?.textContent || '';
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'm3-row-card w-full flex items-center justify-between gap-3 text-start hover:border-[var(--primary)] cursor-pointer';
            btn.innerHTML = `
                <div class="min-w-0">
                    <div class="text-sm font-semibold truncate">${escapeHtml(title)}</div>
                    <div class="text-xs text-muted truncate">${escapeHtml(meta)}</div>
                </div>
                <div class="font-mono-num text-sm font-bold shrink-0">${escapeHtml(amt)}</div>
            `;
            btn.addEventListener('click', () => {
                quickSearchDialog?.close();
                const txSearch = document.getElementById('tx-search');
                if (txSearch) {
                    txSearch.value = title;
                    txSearch.dispatchEvent(new Event('input'));
                }
                document.getElementById('riwayat-transaksi')?.scrollIntoView({ behavior: 'smooth' });
            });
            quickSearchResults.appendChild(btn);
        });
    };

    document.addEventListener('keydown', (e) => {
        const quickSearchDialog = document.getElementById('quick-search-dialog');
        if (quickSearchDialog && (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            if (!quickSearchDialog.open) {
                quickSearchDialog.showModal();
                renderQuickSearch('');
            }
        }
    });

    // 7. Theme settings controller (System / Light / Dark + Header quick toggle)
    const metaScheme = document.querySelector('meta[name="color-scheme"]');
    const headerThemeBtn = document.getElementById('header-theme-btn');

    const getEffectiveTheme = () => {
        const content = metaScheme?.content || 'light dark';
        if (content === 'dark') return 'dark';
        if (content === 'light') return 'light';
        return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    };

    const syncThemeUI = () => {
        let saved = 'system';
        try {
            const raw = localStorage.getItem('color-scheme');
            if (raw === 'light' || raw === 'dark') saved = raw;
        } catch (_) {}
        document.querySelectorAll('input[name="theme-preference"]').forEach((r) => {
            r.checked = r.value === saved;
        });
    };

    const setColorScheme = (mode) => {
        try {
            if (mode === 'system') {
                localStorage.removeItem('color-scheme');
                if (metaScheme) metaScheme.content = 'light dark';
            } else {
                localStorage.setItem('color-scheme', mode);
                if (metaScheme) metaScheme.content = mode;
            }
        } catch (_) {
            if (metaScheme) metaScheme.content = mode === 'system' ? 'light dark' : mode;
        }
        syncThemeUI();
    };

    headerThemeBtn?.addEventListener('click', () => {
        const sysDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
        const target = getEffectiveTheme() === 'dark' ? 'light' : 'dark';
        if ((target === 'dark' && sysDark) || (target === 'light' && !sysDark)) {
            setColorScheme('system');
        } else {
            setColorScheme(target);
        }
    });

    window.addEventListener('storage', (e) => {
        if (e.key === 'color-scheme' && metaScheme) {
            metaScheme.content = e.newValue ?? 'light dark';
            syncThemeUI();
        }
    });

    const bindPageFeatures = () => {
        pageAbortController?.abort();
        pageAbortController = new AbortController();
        const { signal } = pageAbortController;

        if (waPollTimer !== null) {
            clearInterval(waPollTimer);
            waPollTimer = null;
        }

        // 1. Light-dismiss fallback for browsers lacking <dialog closedby="any">
        if (!('closedBy' in HTMLDialogElement.prototype)) {
            const isOutside = (e, dialog) => {
                const r = dialog.getBoundingClientRect();
                return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
            };
            for (const dialog of document.querySelectorAll('dialog[closedby="any"]')) {
                let pressedOutside = false;
                dialog.addEventListener('pointerdown', (e) => {
                    pressedOutside = isOutside(e, dialog);
                }, { signal });
                dialog.addEventListener('pointerup', (e) => {
                    if (pressedOutside && isOutside(e, dialog)) dialog.close();
                }, { signal });
            }
        }

        // Close dialog helper without inline onclick handlers
        document.querySelectorAll('[data-close-dialog]').forEach((el) => {
            el.addEventListener('click', () => el.closest('dialog')?.close(), { signal });
        });

        // 3. Password visibility toggle (for Login / Settings forms)
        document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
            const targetId = btn.getAttribute('data-toggle-password');
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) return;

            btn.addEventListener('click', () => {
                const showing = input.type === 'text';
                input.type = showing ? 'password' : 'text';
                btn.setAttribute('aria-pressed', showing ? 'false' : 'true');
                btn.setAttribute('aria-label', showing ? 'Tampilkan kata sandi' : 'Sembunyikan kata sandi');
            }, { signal });
        });

        document.querySelectorAll('form[data-validate-form] input, form[data-validate-form] select, form[data-validate-form] textarea').forEach((el) => {
            if (el.type !== 'hidden') el.setAttribute('aria-invalid', 'false');
        });

        const quickSearchInput = document.getElementById('quick-search-input');
        quickSearchInput?.addEventListener('input', (e) => renderQuickSearch(e.target.value), { signal });
        document.querySelectorAll('[commandfor="quick-search-dialog"]').forEach((btn) => {
            btn.addEventListener('click', () => renderQuickSearch(quickSearchInput?.value || ''), { signal });
        });

        syncThemeUI();
        document.querySelectorAll('input[name="theme-preference"]').forEach((radio) => {
            radio.addEventListener('change', () => {
                if (radio.checked) setColorScheme(radio.value);
            }, { signal });
        });

        // 8. Transaction Table Filter & Search
        let activeFilter = 'all';
        const filterBtns = document.querySelectorAll('[data-tx-filter]');
        const searchInput = document.getElementById('tx-search');
        const txTbody = document.getElementById('tx-tbody');
        const txEmptyRow = document.getElementById('tx-empty-row');
        const txCountLabel = document.getElementById('tx-count-label');

        const applyTxFilters = () => {
            if (!txTbody) return;
            const q = (searchInput?.value || '').trim().toLowerCase();
            const rows = txTbody.querySelectorAll('tr[data-tx-row]');
            let visible = 0;
            rows.forEach((row) => {
                const type = row.getAttribute('data-type') || '';
                const source = (row.getAttribute('data-source') || '').toLowerCase();
                const text = (row.textContent || '').toLowerCase();

                let matchFilter = true;
                if (activeFilter === 'wa') {
                    matchFilter = source.includes('wa') || source.includes('ai');
                } else if (activeFilter !== 'all') {
                    matchFilter = type === activeFilter;
                }
                const matchSearch = !q || text.includes(q);
                const show = matchFilter && matchSearch;
                row.hidden = !show;
                if (show) visible++;
            });
            if (txEmptyRow) txEmptyRow.hidden = visible > 0;
            if (txCountLabel) txCountLabel.textContent = `${visible} transaksi ditampilkan`;
        };

        filterBtns.forEach((btn) => {
            btn.addEventListener('click', () => {
                activeFilter = btn.getAttribute('data-tx-filter') || 'all';
                filterBtns.forEach((b) => {
                    b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
                    b.classList.toggle('is-active', b === btn);
                });
                applyTxFilters();
            }, { signal });
        });

        searchInput?.addEventListener('input', applyTxFilters, { signal });

    // 9. Konter + Personal WhatsApp Parser Preview (single modal in Dashboard)
    const parseAmountToken = (token, unit = '') => {
        const base = parseFloat(String(token).replace(',', '.'));
        if (Number.isNaN(base)) return 0;
        const u = unit.toLowerCase();
        if (u === 'jt' || u === 'juta') return Math.round(base * 1_000_000);
        if (u === 'rb' || u === 'ribu' || u === 'k') return Math.round(base * 1_000);
        return Math.round(base);
    };

    const parseWaChatText = (raw) => {
        const text = raw.trim();
        const lower = text.toLowerCase();

        // Check konter sale with explicit modal & jual: e.g. "m 20150 j 22rb" or "20150 22000"
        let type = 'expense';
        let scope = 'pribadi';
        let amount = 0;
        let costAmount = 0;

        const mModalJual = lower.match(/\bm(?:odal)?\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\s+j(?:ual)?\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/);
        const mTwoNumbers = lower.match(/\b(\d{4,6}|\d+(?:[.,]\d+)?\s*(?:rb|ribu|k))\s+(\d{4,6}|\d+(?:[.,]\d+)?\s*(?:rb|ribu|k))\b/);

        if (mModalJual) {
            type = 'sale';
            scope = 'konter';
            costAmount = parseAmountToken(mModalJual[1], mModalJual[2] || '');
            amount = parseAmountToken(mModalJual[3], mModalJual[4] || '');
        } else if (/\b(kulak|deposit|tf|transfer|pindah)\b/.test(lower)) {
            type = 'transfer';
            scope = /\b(server|chip|pulsa|konter)\b/.test(lower) ? 'konter' : 'pribadi';
        } else if (/\b(pulsa|token|kuota|tsel|xl|isat|tri|smartfren)\b/.test(lower) && mTwoNumbers) {
            type = 'sale';
            scope = 'konter';
            const firstMatch = mTwoNumbers[1].match(/(\d+(?:[.,]\d+)?)\s*(rb|ribu|k)?/i);
            const secondMatch = mTwoNumbers[2].match(/(\d+(?:[.,]\d+)?)\s*(rb|ribu|k)?/i);
            costAmount = firstMatch ? parseAmountToken(firstMatch[1], firstMatch[2] || '') : 0;
            amount = secondMatch ? parseAmountToken(secondMatch[1], secondMatch[2] || '') : 0;
        } else if (/\b(admin|tarik|jasa|gaji|masuk|omzet|pendapatan)\b/.test(lower)) {
            type = 'income';
            scope = /\b(admin|tarik|jasa|konter|omzet)\b/.test(lower) ? 'konter' : 'pribadi';
        } else if (/\b(konter|nota|wifi konter|listrik konter)\b/.test(lower)) {
            type = 'expense';
            scope = 'konter';
        }

        if (amount === 0) {
            const mAmt = lower.match(/(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/);
            if (mAmt) amount = parseAmountToken(mAmt[1], mAmt[2] || '');
        }

        let wallet = 'Cash / Laci Konter';
        if (/\bbca\b/.test(lower)) wallet = 'Bank BCA';
        else if (/\b(dana|gopay|qris|ovo)\b/.test(lower)) wallet = 'DANA & GoPay';
        else if (type !== 'transfer' && /\bserver\b/.test(lower)) wallet = 'Saldo Server Pulsa';

        let category = scope === 'konter' ? 'Operasional Konter' : 'Makan & Minum';
        if (type === 'sale') category = /\btoken\b/.test(lower) ? 'Token Listrik & PPOB' : 'Penjualan Pulsa & Kuota';
        else if (type === 'transfer') category = 'Kulak / Transfer Dompet';
        else if (type === 'income') category = scope === 'konter' ? 'Jasa Transfer & Admin' : 'Pemasukan Lainnya';
        else if (/\b(bensin|pertalite|parkir)\b/.test(lower)) category = 'Transportasi & BBM';
        else if (/\b(sabun|indomaret|beras|rumah)\b/.test(lower)) category = 'Kebutuhan Rumah & Pribadi';

        return {
            scope,
            type,
            wallet,
            category,
            amount: amount || 20000,
            costAmount,
            profit: type === 'sale' && costAmount > 0 ? amount - costAmount : 0,
            raw: text,
        };
    };

    const waSimForm = document.getElementById('wa-sim-form');
    const waSimInput = document.getElementById('wa-sim-input');
    const waSimResult = document.getElementById('wa-sim-result');

    document.querySelectorAll('[data-wa-sample]').forEach((chip) => {
        chip.addEventListener('click', () => {
            if (waSimInput) {
                waSimInput.value = chip.getAttribute('data-wa-sample') || '';
                waSimInput.focus();
            }
        }, { signal });
    });

    waSimForm?.addEventListener('submit', (e) => {
        e.preventDefault();
        const raw = (waSimInput?.value || '').trim();
        if (!raw) return;
        const parsed = parseWaChatText(raw);

        if (waSimResult) {
            waSimResult.hidden = false;
            const profitHtml = parsed.type === 'sale' && parsed.costAmount > 0
                ? `<div class="text-xs text-muted mt-1">Modal Server: <span class="font-mono-num">${fmtRp(parsed.costAmount)}</span> · Laba Konter: <strong class="font-mono-num text-blue-700 dark:text-blue-300">+${fmtRp(parsed.profit)}</strong></div>`
                : '';

            waSimResult.innerHTML = `
                <div class="text-xs font-semibold text-emerald-700 dark:text-emerald-400 mb-1">✔ Hasil Parsing (${escapeHtml(parsed.scope.toUpperCase())} · ${escapeHtml(parsed.type)})</div>
                <div class="text-xs">Kategori: <strong>${escapeHtml(parsed.category)}</strong> · Dompet: <strong>${escapeHtml(parsed.wallet)}</strong> · Nominal: <strong class="font-mono-num">${fmtRp(parsed.amount)}</strong></div>
                ${profitHtml}
            `;
        }
    });

    // 10. Dynamic Transaction Create/Edit Form Fields (Stage 2)
    const syncTxFormFields = (form, preserveTarget = false) => {
        const typeSelect = form.querySelector('[data-tx-type-select]');
        const scopeSelect = form.querySelector('[data-tx-scope-select]');
        const walletLabel = form.querySelector('[data-tx-wallet-label]');
        const walletSelect = form.querySelector('[data-tx-wallet-select]');
        const targetWrap = form.querySelector('[data-tx-target-wrap]');
        const targetSelect = targetWrap?.querySelector('select');
        const targetLabel = form.querySelector('[data-tx-target-label]');
        const amountLabel = form.querySelector('[data-tx-amount-label]');
        const amountInput = form.querySelector('[data-tx-amount-input]');
        const costWrap = form.querySelector('[data-tx-cost-wrap]');
        const costInput = form.querySelector('[data-tx-cost-input]');
        const profitPreview = form.querySelector('[data-tx-profit-preview]');
        const productWrap = form.querySelector('[data-tx-product-wrap]');
        const splitWrap = form.querySelector('[data-tx-split-wrap]');
        const debtInput = form.querySelector('[data-tx-debt-input]');
        const splitWalletSelect = form.querySelector('[data-tx-split-wallet]');
        const splitAmountInput = form.querySelector('[data-tx-split-amount]');
        const splitSummary = form.querySelector('[data-tx-split-summary]');

        if (!typeSelect) return;
        const type = typeSelect.value;

        if (type === 'sale') {
            if (scopeSelect && !preserveTarget) scopeSelect.value = 'konter';
            if (walletLabel) walletLabel.textContent = 'Dompet Bayar Pelanggan (Cash / DANA / BCA)';
            if (walletSelect) walletSelect.required = false;
            if (productWrap) productWrap.hidden = false;
            if (splitWrap) splitWrap.hidden = false;
            if (targetWrap) targetWrap.hidden = false;
            if (targetLabel) targetLabel.textContent = 'Potong Modal dari Dompet (Server / DANA / Bank)';
            if (targetSelect) {
                targetSelect.required = false;
                if (!preserveTarget && targetSelect.dataset.defaultServer) {
                    targetSelect.value = targetSelect.dataset.defaultServer;
                }
            }
            if (amountLabel) amountLabel.innerHTML = 'Harga Jual (Rp) <span aria-hidden="true">*</span>';
            if (costWrap) costWrap.hidden = false;
        } else if (type === 'transfer') {
            if (walletLabel) walletLabel.textContent = 'Dari Dompet Asal';
            if (walletSelect) walletSelect.required = true;
            if (productWrap) productWrap.hidden = true;
            if (splitWrap) splitWrap.hidden = true;
            if (targetWrap) targetWrap.hidden = false;
            if (targetLabel) targetLabel.innerHTML = 'Ke Dompet Tujuan <span aria-hidden="true">*</span>';
            if (targetSelect) targetSelect.required = true;
            if (amountLabel) amountLabel.innerHTML = 'Nominal Transfer (Rp) <span aria-hidden="true">*</span>';
            if (costWrap) costWrap.hidden = true;
        } else {
            if (walletLabel) walletLabel.textContent = 'Dompet';
            if (walletSelect) walletSelect.required = true;
            if (productWrap) productWrap.hidden = true;
            if (splitWrap) splitWrap.hidden = true;
            if (targetWrap) targetWrap.hidden = true;
            if (targetSelect) {
                targetSelect.required = false;
                targetSelect.value = '';
            }
            if (amountLabel) amountLabel.innerHTML = 'Nominal (Rp) <span aria-hidden="true">*</span>';
            if (costWrap) costWrap.hidden = true;
        }

        if (profitPreview && amountInput && costInput) {
            const jual = Number(amountInput.value || 0);
            const modal = Number(costInput.value || 0);
            if (type === 'sale' && jual > 0 && modal !== 0) {
                const laba = jual - modal;
                profitPreview.textContent = `Perkiraan laba kotor: ${laba >= 0 ? '+' : '-'}${fmtRp(Math.abs(laba))}`;
            } else {
                profitPreview.textContent = '';
            }
        }

        if (splitSummary && amountInput) {
            const total = Number(amountInput.value || 0);
            const debt = Number(debtInput?.value || 0);
            const split2 = splitWalletSelect?.value ? Number(splitAmountInput?.value || 0) : 0;
            const first = Math.max(0, total - debt - split2);
            if (total > 0 && (debt > 0 || split2 > 0)) {
                const parts = [`Dompet 1: ${fmtRp(first)}`];
                if (split2 > 0) parts.push(`Dompet 2: ${fmtRp(split2)}`);
                if (debt > 0) parts.push(`Hutang: ${fmtRp(debt)}`);
                splitSummary.textContent = `Pembagian otomatis → ${parts.join(' · ')}`;
            } else {
                splitSummary.textContent = '';
            }
        }
    };

    document.querySelectorAll('form[data-tx-form]').forEach((form) => {
        syncTxFormFields(form, false);
        form.querySelector('[data-tx-type-select]')?.addEventListener('change', () => syncTxFormFields(form, false));
        form.querySelector('[data-tx-amount-input]')?.addEventListener('input', () => syncTxFormFields(form, true));
        form.querySelector('[data-tx-cost-input]')?.addEventListener('input', () => syncTxFormFields(form, true));
        form.querySelector('[data-tx-debt-input]')?.addEventListener('input', () => syncTxFormFields(form, true));
        form.querySelector('[data-tx-split-amount]')?.addEventListener('input', () => syncTxFormFields(form, true));
        form.querySelector('[data-tx-split-wallet]')?.addEventListener('change', () => syncTxFormFields(form, true));
    });

    // Live Product Picker in Create Transaction dialog
    const prodSearchInput = document.getElementById('create-tx-product-search');
    const prodResultsEl = document.getElementById('create-tx-product-results');
    if (prodSearchInput && prodResultsEl) {
        let searchTimer = null;
        const loadProducts = async (q) => {
            const url = prodSearchInput.dataset.productSearchUrl;
            if (!url) return;
            try {
                const res = await fetch(`${url}?q=${encodeURIComponent(q)}&limit=8`, {
                    headers: { Accept: 'application/json' },
                });
                if (!res.ok) return;
                const data = await res.json();
                prodResultsEl.innerHTML = '';
                (data.products || []).forEach((p) => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'm3-chip text-[11px] font-mono-num';
                    const sellText = p.sell_price !== null ? ` → Jual ${fmtRp(p.sell_price)}` : '';
                    btn.textContent = `${p.active_code} · ${p.name} (Modal ${fmtRp(p.cost_price)}${sellText})`;
                    btn.addEventListener('click', () => {
                        const form = prodSearchInput.closest('form');
                        if (!form) return;
                        const pid = form.querySelector('[data-tx-product-id]');
                        const titleEl = form.querySelector('[data-tx-title-input]');
                        const costEl = form.querySelector('[data-tx-cost-input]');
                        const amtEl = form.querySelector('[data-tx-amount-input]');
                        if (pid) pid.value = String(p.id);
                        if (titleEl) titleEl.value = `${p.active_code} · ${p.name}`;
                        if (costEl) costEl.value = String(p.cost_price);
                        if (amtEl && p.sell_price !== null) amtEl.value = String(p.sell_price);
                        syncTxFormFields(form, true);
                    });
                    prodResultsEl.appendChild(btn);
                });
            } catch {
                // ignore transient network errors
            }
        };

        prodSearchInput.addEventListener('input', () => {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(() => loadProducts(prodSearchInput.value.trim()), 200);
        });
    }

    // 11. Populate & Open Edit / Opname Modals (Wallets, Categories, Transactions)
    document.querySelectorAll('[data-edit-wallet]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const dialog = document.getElementById('wallet-edit-dialog');
            const form = document.getElementById('wallet-edit-form');
            if (!dialog || !form) return;
            form.action = btn.dataset.action || '';
            document.getElementById('ew-name').value = btn.dataset.name || '';
            document.getElementById('ew-type').value = btn.dataset.type || 'bank';
            document.getElementById('ew-aliases').value = btn.dataset.aliases || '';
            document.getElementById('ew-server').checked = btn.dataset.server === '1';
            dialog.showModal();
        });
    });

    document.querySelectorAll('[data-adjust-wallet]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const dialog = document.getElementById('wallet-adjust-dialog');
            const form = document.getElementById('wallet-adjust-form');
            const sub = document.getElementById('wallet-adjust-subtitle');
            if (!dialog || !form) return;
            form.action = btn.dataset.action || '';
            document.getElementById('aw-balance').value = btn.dataset.balance || '0';
            document.getElementById('aw-notes').value = '';
            if (sub) sub.textContent = `Dompet: ${btn.dataset.name || ''} (sistem: ${fmtRp(btn.dataset.balance)})`;
            dialog.showModal();
        });
    });

    document.querySelectorAll('[data-edit-category]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const dialog = document.getElementById('cat-edit-dialog');
            const form = document.getElementById('cat-edit-form');
            if (!dialog || !form) return;
            form.action = btn.dataset.action || '';
            document.getElementById('ec-name').value = btn.dataset.name || '';
            document.getElementById('ec-scope').value = btn.dataset.scope || 'pribadi';
            document.getElementById('ec-type').value = btn.dataset.type || 'expense';
            document.getElementById('ec-keywords').value = btn.dataset.keywords || '';
            dialog.showModal();
        });
    });

    document.querySelectorAll('[data-edit-tx]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const dialog = document.getElementById('tx-edit-dialog');
            const form = document.getElementById('tx-edit-form');
            if (!dialog || !form) return;
            form.action = btn.dataset.action || '';
            document.getElementById('etx-type').value = btn.dataset.type || 'expense';
            document.getElementById('etx-scope').value = btn.dataset.scope || 'pribadi';
            document.getElementById('etx-title').value = btn.dataset.title || '';
            document.getElementById('etx-wallet').value = btn.dataset.wallet || '';
            document.getElementById('etx-target').value = btn.dataset.target || '';
            document.getElementById('etx-category').value = btn.dataset.category || '';
            document.getElementById('etx-amount').value = btn.dataset.amount || '0';
            document.getElementById('etx-cost').value = btn.dataset.cost || '0';
            document.getElementById('etx-date').value = btn.dataset.date || '';
            document.getElementById('etx-notes').value = btn.dataset.notes || '';
            syncTxFormFields(form, true);
            dialog.showModal();
        });
    });

    // Bulk Product Row Checkboxes (/products)
    const selectAllProducts = document.getElementById('products-select-all');
    const productCheckboxes = Array.from(document.querySelectorAll('[data-product-checkbox]'));
    const selectedCountEl = document.getElementById('products-selected-count');
    const deleteSelectedBtn = document.getElementById('products-delete-selected-btn');
    const clearSelectBtn = document.getElementById('products-clear-select-btn');

    if (productCheckboxes.length > 0 && selectedCountEl && deleteSelectedBtn) {
        const syncProductSelectionUi = () => {
            const checkedCount = productCheckboxes.filter((cb) => cb.checked).length;
            selectedCountEl.textContent = String(checkedCount);
            deleteSelectedBtn.disabled = checkedCount === 0;
            if (clearSelectBtn) {
                clearSelectBtn.hidden = checkedCount === 0;
            }
            if (selectAllProducts) {
                selectAllProducts.checked = checkedCount > 0 && checkedCount === productCheckboxes.length;
                selectAllProducts.indeterminate = checkedCount > 0 && checkedCount < productCheckboxes.length;
            }
        };

        selectAllProducts?.addEventListener('change', () => {
            productCheckboxes.forEach((cb) => {
                cb.checked = Boolean(selectAllProducts.checked);
            });
            syncProductSelectionUi();
        });

        productCheckboxes.forEach((cb) => {
            cb.addEventListener('change', syncProductSelectionUi);
        });

        clearSelectBtn?.addEventListener('click', () => {
            productCheckboxes.forEach((cb) => {
                cb.checked = false;
            });
            syncProductSelectionUi();
        });

        syncProductSelectionUi();
    }

    // Populate & Open Edit Product / Pay Debt Modals
    document.querySelectorAll('[data-edit-product]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const dialog = document.getElementById('product-edit-dialog');
            const form = document.getElementById('product-edit-form');
            if (!dialog || !form) return;
            form.action = btn.dataset.action || '';
            document.getElementById('ep-server').value = btn.dataset.server || '';
            document.getElementById('ep-custom').value = btn.dataset.custom || '';
            document.getElementById('ep-category').value = btn.dataset.category || '';
            document.getElementById('ep-name').value = btn.dataset.name || '';
            document.getElementById('ep-cost').value = btn.dataset.cost || '0';
            document.getElementById('ep-sell').value = btn.dataset.sell || '';
            dialog.showModal();
        });
    });

    document.querySelectorAll('[data-pay-debt]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const dialog = document.getElementById('debt-pay-dialog');
            const form = document.getElementById('debt-pay-form');
            const sub = document.getElementById('dp-subtitle');
            if (!dialog || !form) return;
            form.action = btn.dataset.action || '';
            const amtEl = document.getElementById('dp-amount');
            const rem = btn.dataset.remaining || '0';
            if (amtEl) {
                amtEl.value = rem;
                amtEl.max = rem;
            }
            if (sub) {
                const kind = btn.dataset.type === 'payable' ? 'Bayar hutang ke' : 'Terima pelunasan dari';
                sub.textContent = `${kind} ${btn.dataset.name || ''} (sisa: ${fmtRp(rem)})`;
            }
            dialog.showModal();
        });
    });

    const renderFetchedModelChips = (listEl, models, targetInputId) => {
        listEl.innerHTML = '';
        (models || []).forEach((modelId) => {
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.className = 'm3-chip min-h-7 px-2.5 text-[11px] font-mono-num';
            chip.textContent = modelId;
            chip.addEventListener('click', () => {
                const input = document.getElementById(targetInputId);
                if (input) input.value = modelId;
            });
            listEl.appendChild(chip);
        });
    };

    const createProfileFetchBtn = document.getElementById('apc-fetch-models-btn');
    const createProfileModelsList = document.getElementById('apc-models-list');

    // Multi-Model AI Profiles Presets & Edit Dialog
    document.querySelectorAll('[data-ai-preset]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const dialog = document.getElementById('ai-profile-create-dialog');
            if (!dialog) return;
            document.getElementById('apc-alias').value = btn.dataset.alias || '';
            document.getElementById('apc-label').value = btn.dataset.label || '';
            document.getElementById('apc-provider').value = btn.dataset.provider || 'groq';
            document.getElementById('apc-model').value = btn.dataset.model || '';
            if (createProfileModelsList) createProfileModelsList.innerHTML = '';
            const keyEl = document.getElementById('apc-key');
            if (keyEl) keyEl.value = '';
            dialog.showModal();
            keyEl?.focus();
        });
    });

    createProfileFetchBtn?.addEventListener('click', async () => {
        const previewUrl = createProfileFetchBtn.dataset.previewModelsUrl;
        const provider = document.getElementById('apc-provider')?.value || '';
        const apiKey = document.getElementById('apc-key')?.value?.trim() || '';
        const csrfToken = createProfileFetchBtn.closest('form')?.querySelector('input[name="_token"]')?.value || '';
        if (!previewUrl || !createProfileModelsList) return;
        if (!apiKey) {
            createProfileModelsList.innerHTML = '<span class="text-rose-700 dark:text-rose-400">Tempel API Key dulu di atas sebelum cek model.</span>';
            return;
        }

        createProfileModelsList.innerHTML = '<span class="text-muted">Mengambil daftar model dari API...</span>';
        try {
            const res = await fetch(previewUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({ provider, api_key: apiKey }),
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                createProfileModelsList.innerHTML = `<span class="text-rose-700 dark:text-rose-400">${data.error || 'Gagal mengambil model.'}</span>`;
                return;
            }
            renderFetchedModelChips(createProfileModelsList, data.models, 'apc-model');
        } catch {
            createProfileModelsList.innerHTML = '<span class="text-rose-700 dark:text-rose-400">Koneksi ke server gagal.</span>';
        }
    });

    const editProfileFetchBtn = document.getElementById('ape-fetch-models-btn');
    const editProfileModelsList = document.getElementById('ape-models-list');

    document.querySelectorAll('[data-edit-ai-profile]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const dialog = document.getElementById('ai-profile-edit-dialog');
            const form = document.getElementById('ai-profile-edit-form');
            if (!dialog || !form) return;
            form.action = btn.dataset.action || '';
            if (editProfileFetchBtn) {
                editProfileFetchBtn.dataset.modelsUrl = btn.dataset.modelsUrl || '';
            }
            if (editProfileModelsList) {
                editProfileModelsList.innerHTML = '';
            }
            document.getElementById('ape-alias').value = btn.dataset.alias || '';
            document.getElementById('ape-label').value = btn.dataset.label || '';
            document.getElementById('ape-provider').value = btn.dataset.provider || 'groq';
            document.getElementById('ape-model').value = btn.dataset.model || '';
            document.getElementById('ape-key').value = '';
            document.getElementById('ape-active').checked = btn.dataset.active === '1';
            dialog.showModal();
        });
    });

    editProfileFetchBtn?.addEventListener('click', async () => {
        const url = editProfileFetchBtn.dataset.modelsUrl;
        if (!url || !editProfileModelsList) return;
        editProfileModelsList.innerHTML = '<span class="text-muted">Mengambil daftar model dari API...</span>';
        try {
            const res = await fetch(url, { headers: { Accept: 'application/json' } });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                editProfileModelsList.innerHTML = `<span class="text-rose-700 dark:text-rose-400">${data.error || 'Gagal mengambil model.'}</span>`;
                return;
            }
            renderFetchedModelChips(editProfileModelsList, data.models, 'ape-model');
        } catch {
            editProfileModelsList.innerHTML = '<span class="text-rose-700 dark:text-rose-400">Koneksi ke server gagal.</span>';
        }
    });

    // 12. WhatsApp Control Panel (/whatsapp): quick sample fill & live QR polling
    document.querySelectorAll('[data-wa-fill]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const input = document.getElementById('wa-test-input');
            if (input) {
                input.value = btn.getAttribute('data-wa-fill') || '';
                input.focus();
            }
        });
    });

    const waRefreshBtn = document.getElementById('wa-refresh-status-btn');
    const waQrContainer = document.getElementById('wa-qr-container');
    const waStatusBadge = document.getElementById('wa-status-badge');

    const pollWaStatus = async () => {
        const url = waRefreshBtn?.getAttribute('data-wa-status-url');
        if (!url || !waQrContainer || !waStatusBadge) return;
        try {
            const res = await fetch(url, { headers: { Accept: 'application/json' } });
            if (!res.ok) return;
            const data = await res.json();
            const status = data.status || 'offline';

            const badgeMap = {
                ready: { label: 'Terhubung (Online)', cls: 'px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' },
                qr: { label: 'Siap Scan QR', cls: 'px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-blue-500/15 text-blue-700 dark:text-blue-300' },
                connecting: { label: 'Menghubungkan...', cls: 'px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/15 text-amber-700 dark:text-amber-300' },
                offline: { label: 'Gateway Offline', cls: 'px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-rose-500/15 text-rose-700 dark:text-rose-300' },
            };
            const info = badgeMap[status] || badgeMap.offline;
            waStatusBadge.textContent = info.label;
            waStatusBadge.className = info.cls;

            if (data.qr_data_url) {
                waQrContainer.innerHTML = `
                    <div class="inline-block p-3 bg-white rounded-2xl border border-slate-200">
                        <img src="${escapeHtml(data.qr_data_url)}" alt="QR Code WhatsApp FinBot" class="w-52 h-52 mx-auto">
                    </div>
                    <p class="text-xs text-muted leading-relaxed">
                        Buka <strong>WhatsApp di HP</strong> → <strong>Perangkat Tertaut</strong> → <strong>Tautkan Perangkat</strong> lalu scan QR di atas.
                    </p>
                `;
            } else if (status === 'ready') {
                const phoneLine = data.phone ? `<div class="font-mono-num text-xs text-muted">Nomor Bot: +${escapeHtml(data.phone)}</div>` : '';
                waQrContainer.innerHTML = `
                    <div class="py-4 space-y-1">
                        <div class="text-sm font-bold text-emerald-700 dark:text-emerald-400">WhatsApp Bot Aktif &amp; Siap Menerima Chat</div>
                        ${phoneLine}
                        <p class="text-xs text-muted pt-1">Kirim chat dari nomor whitelist (contoh: <em>"saldo"</em> atau <em>"makan 20rb cash"</em>).</p>
                    </div>
                `;
            }
        } catch (_) {}
    };

    if (waRefreshBtn) {
        waRefreshBtn.addEventListener('click', pollWaStatus, { signal });
        waPollTimer = setInterval(() => {
            if (!document.hidden && waStatusBadge?.textContent?.trim() !== 'Terhubung (Online)') {
                pollWaStatus();
            }
        }, 4500);
    }

    // 14. Interactive Cashflow Combo Chart Inspector & Series Focus Toggle
    const cfChartRoot = document.querySelector('[data-cf-chart]');
    if (cfChartRoot) {
        let cfWeeks = [];
        try {
            cfWeeks = JSON.parse(cfChartRoot.dataset.cfWeeks || '[]');
        } catch (_) {
            cfWeeks = [];
        }

        const weekBtns = Array.from(cfChartRoot.querySelectorAll('[data-cf-week]'));
        const labelEl = document.getElementById('cf-inspector-label');
        const rangeEl = document.getElementById('cf-inspector-range');
        const inEl = document.getElementById('cf-inspector-in');
        const inSubEl = document.getElementById('cf-inspector-in-sub');
        const outEl = document.getElementById('cf-inspector-out');
        const outSubEl = document.getElementById('cf-inspector-out-sub');
        const profitEl = document.getElementById('cf-inspector-profit');
        const profitSubEl = document.getElementById('cf-inspector-profit-sub');
        const debtEl = document.getElementById('cf-inspector-debt');
        const debtSubEl = document.getElementById('cf-inspector-debt-sub');

        const selectWeek = (idx) => {
            const w = cfWeeks[idx];
            if (!w) return;
            weekBtns.forEach((b) => {
                b.setAttribute('aria-pressed', Number(b.dataset.cfWeek) === idx ? 'true' : 'false');
            });
            if (labelEl) labelEl.textContent = w.label || '-';
            if (rangeEl) rangeEl.textContent = w.range ? `(${w.range})` : '';
            if (inEl) inEl.textContent = fmtRp(w.income);
            if (inSubEl) {
                inSubEl.textContent = (w.receivable_paid || 0) > 0
                    ? `+Lunas piutang ${fmtRp(w.receivable_paid)}`
                    : 'Tunai/dompet';
            }
            if (outEl) outEl.textContent = fmtRp(w.expense);
            if (outSubEl) outSubEl.textContent = `Modal ${fmtRp(w.modal)}`;
            if (profitEl) {
                const pv = Number(w.profit || 0);
                profitEl.textContent = `${pv >= 0 ? '+' : '-'}${fmtRp(Math.abs(pv))}`;
            }
            if (profitSubEl) {
                profitSubEl.textContent = (w.pending_profit || 0) > 0
                    ? `Tertahan +${fmtRp(w.pending_profit)}`
                    : 'Laba bersih lunas';
            }
            if (debtEl) debtEl.textContent = fmtRp(w.debt);
            if (debtSubEl) {
                if ((w.debt_remaining || 0) > 0) {
                    debtSubEl.textContent = `Sisa ${fmtRp(w.debt_remaining)}`;
                } else {
                    debtSubEl.textContent = (w.debt || 0) > 0 ? 'Sudah lunas' : 'Tidak ada kasbon';
                }
            }
        };

        weekBtns.forEach((btn) => {
            const idx = Number(btn.dataset.cfWeek);
            btn.addEventListener('pointerenter', () => selectWeek(idx), { signal });
            btn.addEventListener('focus', () => selectWeek(idx), { signal });
            btn.addEventListener('click', () => selectWeek(idx), { signal });
        });

        const modeBtns = Array.from(document.querySelectorAll('[data-cf-mode]'));
        modeBtns.forEach((btn) => {
            btn.addEventListener('click', () => {
                const mode = btn.dataset.cfMode || 'all';
                cfChartRoot.dataset.cfActiveMode = mode;
                modeBtns.forEach((b) => {
                    const active = b === btn;
                    b.setAttribute('aria-pressed', active ? 'true' : 'false');
                    b.className = active
                        ? 'px-2.5 py-1 rounded-full cursor-pointer transition bg-[var(--surface-lowest)] text-[var(--on-surface)] shadow-xs'
                        : 'px-2.5 py-1 rounded-full cursor-pointer transition text-muted';
                });
            }, { signal });
        });
    }
    };

    bindPageFeatures();

    // 13. Premium In-App Directional View Transitions (Hover Prefetch + Instant DOM Swap)
    if (
        appShell
        && document.getElementById('main-content')
        && typeof document.startViewTransition === 'function'
        && !window.matchMedia('(prefers-reduced-motion: reduce)').matches
    ) {
        const progressBar = document.getElementById('vt-progress-bar');
        const prefetchCache = new Map();
        const routeRank = (pathname) => {
            const p = (pathname || '/').replace(/\/+$/, '') || '/';
            if (p === '/' || p === '/dashboard') return 0;
            if (p.startsWith('/transactions')) return 1;
            if (p.startsWith('/wallets')) return 2;
            if (p.startsWith('/debts')) return 3;
            if (p.startsWith('/products')) return 4;
            if (p.startsWith('/categories') || p.startsWith('/budgets')) return 5;
            if (p.startsWith('/whatsapp')) return 6;
            if (p.startsWith('/settings')) return 7;
            return 99;
        };

        const isEligibleLink = (a) => {
            if (!a || !a.href) return false;
            if (a.target && a.target !== '_self') return false;
            if (a.hasAttribute('download') || a.hasAttribute('data-no-vt')) return false;
            try {
                const url = new URL(a.href, location.href);
                if (url.origin !== location.origin) return false;
                if (url.pathname.startsWith('/logout') || url.pathname.includes('export')) return false;
                if (url.pathname === location.pathname && url.search === location.search && url.hash) return false;
                return true;
            } catch (_) {
                return false;
            }
        };

        const fetchPageHtml = (url, useCache = true) => {
            if (useCache) {
                const cached = prefetchCache.get(url);
                if (cached && Date.now() - cached.time < 12000) {
                    return cached.promise;
                }
            }
            const promise = fetch(url, {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'FinbotViewTransition' },
            }).then(async (res) => {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const finalUrl = res.url || url;
                if (new URL(finalUrl).pathname === '/login') throw new Error('AuthRedirect');
                const html = await res.text();
                return { html, finalUrl };
            });

            prefetchCache.set(url, { promise, time: Date.now() });
            promise.catch(() => prefetchCache.delete(url));
            return promise;
        };

        let hoverTimer = null;
        document.addEventListener('pointerenter', (e) => {
            const a = e.target.closest?.('a');
            if (!isEligibleLink(a)) return;
            hoverTimer = window.setTimeout(() => {
                fetchPageHtml(a.href, true).catch(() => {});
            }, 30);
        }, true);
        document.addEventListener('pointerleave', (e) => {
            if (e.target.closest?.('a')) window.clearTimeout(hoverTimer);
        }, true);
        document.addEventListener('pointerdown', (e) => {
            if (e.button !== 0) return;
            const a = e.target.closest?.('a');
            if (!isEligibleLink(a)) return;
            fetchPageHtml(a.href, true).catch(() => {});
        }, true);

        const swapFromHtml = async (url, dirHint = null, pushHistory = true) => {
            let showBarTimer = null;
            let barVisible = false;
            if (progressBar) {
                showBarTimer = window.setTimeout(() => {
                    barVisible = true;
                    progressBar.classList.remove('is-done');
                    progressBar.classList.add('is-loading');
                }, 60);
            }

            try {
                const { html, finalUrl } = await fetchPageHtml(url, true);
                prefetchCache.delete(url);
                window.clearTimeout(showBarTimer);

                const nextDoc = new DOMParser().parseFromString(html, 'text/html');
                const nextMain = nextDoc.getElementById('main-content');
                const curMain = document.getElementById('main-content');
                if (!nextDoc.getElementById('app-shell') || !nextMain || !curMain) {
                    window.location.href = finalUrl;
                    return;
                }

                const fromUrl = new URL(location.href);
                const toUrl = new URL(finalUrl, location.href);
                let dir = dirHint;
                if (!dir) {
                    if (fromUrl.pathname === toUrl.pathname) {
                        const scopeRank = { all: 0, pribadi: 1, konter: 2 };
                        const periodRank = { month: 0, week: 1, today: 2 };
                        const fromScope = scopeRank[fromUrl.searchParams.get('scope') || 'all'];
                        const toScope = scopeRank[toUrl.searchParams.get('scope') || 'all'];
                        const fromPeriod = periodRank[fromUrl.searchParams.get('period') || 'month'];
                        const toPeriod = periodRank[toUrl.searchParams.get('period') || 'month'];

                        if (fromScope !== undefined && toScope !== undefined && fromScope !== toScope) {
                            dir = toScope < fromScope ? 'backward' : 'forward';
                        } else if (fromPeriod !== undefined && toPeriod !== undefined && fromPeriod !== toPeriod) {
                            dir = toPeriod < fromPeriod ? 'backward' : 'forward';
                        } else {
                            dir = 'crossfade';
                        }
                    } else {
                        const fromRank = routeRank(fromUrl.pathname);
                        const toRank = routeRank(toUrl.pathname);
                        dir = (fromRank !== 99 && toRank !== 99 && toRank < fromRank) ? 'backward' : 'forward';
                    }
                }

                document.querySelectorAll('dialog[open]').forEach((d) => d.close());
                document.documentElement.dataset.vtDir = dir;

                const updateDom = () => {
                    document.title = nextDoc.title;
                    curMain.innerHTML = nextMain.innerHTML;
                    curMain.className = nextMain.className;

                    const curDialogs = document.getElementById('page-dialogs');
                    const nextDialogs = nextDoc.getElementById('page-dialogs');
                    if (curDialogs && nextDialogs) curDialogs.innerHTML = nextDialogs.innerHTML;

                    const curSearchSlot = document.getElementById('topbar-search-slot');
                    const nextSearchSlot = nextDoc.getElementById('topbar-search-slot');
                    if (curSearchSlot && nextSearchSlot) curSearchSlot.innerHTML = nextSearchSlot.innerHTML;

                    const curSideTop = document.querySelector('.m3-sidebar > div');
                    const nextSideTop = nextDoc.querySelector('.m3-sidebar > div');
                    if (curSideTop && nextSideTop) curSideTop.innerHTML = nextSideTop.innerHTML;

                    const curBottomNav = document.querySelector('.m3-bottom-nav');
                    const nextBottomNav = nextDoc.querySelector('.m3-bottom-nav');
                    if (curBottomNav && nextBottomNav) curBottomNav.innerHTML = nextBottomNav.innerHTML;

                    const curMobileNav = document.getElementById('mobile-nav-dialog');
                    const nextMobileNav = nextDoc.getElementById('mobile-nav-dialog');
                    if (curMobileNav && nextMobileNav) curMobileNav.innerHTML = nextMobileNav.innerHTML;

                    if (pushHistory) {
                        history.pushState({ vtUrl: finalUrl, vtRank: routeRank(toUrl.pathname) }, '', finalUrl);
                    }
                    window.scrollTo({ top: 0, behavior: 'instant' });
                    bindPageFeatures();
                };

                let transition;
                try {
                    transition = document.startViewTransition({ update: updateDom, types: [dir] });
                } catch (_) {
                    transition = document.startViewTransition(updateDom);
                }

                transition.finished.finally(() => {
                    delete document.documentElement.dataset.vtDir;
                });
            } catch (_) {
                window.clearTimeout(showBarTimer);
                window.location.href = url;
            } finally {
                if (progressBar && barVisible) {
                    progressBar.classList.remove('is-loading');
                    progressBar.classList.add('is-done');
                    window.setTimeout(() => progressBar.classList.remove('is-done'), 220);
                }
            }
        };

        let currentPathname = location.pathname;
        history.replaceState({ vtUrl: location.href, vtRank: routeRank(location.pathname) }, '', location.href);

        document.addEventListener('click', (e) => {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            const a = e.target.closest?.('a');
            if (!isEligibleLink(a)) return;
            e.preventDefault();
            swapFromHtml(a.href, null, true).then(() => {
                currentPathname = location.pathname;
            });
        });

        window.addEventListener('popstate', () => {
            const fromRank = routeRank(currentPathname);
            const toRank = routeRank(location.pathname);
            const dir = currentPathname === location.pathname
                ? 'crossfade'
                : (fromRank !== 99 && toRank !== 99 && toRank > fromRank ? 'forward' : 'backward');
            swapFromHtml(location.href, dir, false).then(() => {
                currentPathname = location.pathname;
            });
        });
    }
});
