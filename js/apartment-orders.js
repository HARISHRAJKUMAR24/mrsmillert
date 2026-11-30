/* =========================================================
   MRS MILL@ — MENU + APARTMENT ORDERS
   File: ./js/apartment-orders.js
   - Menu → Branch → tick apartments (multi select)
   - Individual House is one of the ticks (id = -1)
   - A slow old request can never replace the newly selected filter
   ========================================================= */

(function () {
    "use strict";

    const BASE_URL = (typeof window.ADMIN_URL === "string" && window.ADMIN_URL)
        ? window.ADMIN_URL
        : "./";

    /* DOM — Menu */
    const menuDdWrap    = document.getElementById("aoMenuDdWrap");
    const menuDdToggle  = document.getElementById("aoMenuDdToggle");
    const menuDdLabel   = document.getElementById("aoMenuDdLabel");
    const menuDdSearch  = document.getElementById("aoMenuDdSearch");
    const menuDdList    = document.getElementById("aoMenuDdList");
    const menuCodeInput = document.getElementById("aoMenuCode");

    /* DOM — Branch */
    const branchDdWrap   = document.getElementById("aoBranchDdWrap");
    const branchDdToggle = document.getElementById("aoBranchDdToggle");
    const branchDdLabel  = document.getElementById("aoBranchDdLabel");
    const branchDdSearch = document.getElementById("aoBranchDdSearch");
    const branchDdList   = document.getElementById("aoBranchDdList");
    const branchIdInput  = document.getElementById("aoBranchId");

    /* DOM — Apartment tick list */
    const pickList   = document.getElementById("aoPickList");
    const pickSearch = document.getElementById("aoPickSearch");
    const pickAll    = document.getElementById("aoPickAll");
    const pickClear  = document.getElementById("aoPickClear");
    const pickCount  = document.getElementById("aoPickCount");
    const pickNote   = document.getElementById("aoPickNote");

    /* DOM — Date */
    const dateFilter = document.getElementById("aoDateFilter");
    const customWrap = document.getElementById("aoCustomWrap");
    const dateFrom   = document.getElementById("aoDateFrom");
    const dateTo     = document.getElementById("aoDateTo");

    /* DOM — KPIs + Results */
    const kpisWrap    = document.getElementById("aoKpis");
    const kpiOrders   = document.getElementById("kpiOrders");
    const kpiProducts = document.getElementById("kpiProducts");
    const kpiQty      = document.getElementById("kpiQty");
    const kpiAmount   = document.getElementById("kpiAmount");
    const resultsWrap = document.getElementById("aoResultsWrap");

    /* STATE */
    let menusCache    = [];
    let branchesCache = null;       /* null = still loading */
    let items         = [];         /* ticks shown for menu + branch */
    const selected    = new Set();  /* ticked ids (strings) */
    let requestSeq    = 0;
    let listSeq       = 0;
    let loadTimer     = null;

    /* HELPERS */
    function esc(s) {
        return String(s == null ? "" : s)
            .replace(/&/g, "&amp;").replace(/</g, "&lt;")
            .replace(/>/g, "&gt;").replace(/"/g, "&quot;");
    }

    function money(n) {
        const v = Number(n) || 0;
        return "₹" + v.toFixed(2).replace(/\.00$/, "");
    }

    function fmtDate(s) {
        if (!s) return "—";
        try {
            const dt = new Date(s.replace(" ", "T"));
            if (isNaN(dt.getTime())) return s;
            const dd  = String(dt.getDate()).padStart(2, "0");
            const mon = dt.toLocaleString("en-IN", { month: "short" });
            const yr  = dt.getFullYear();
            let h = dt.getHours();
            const mm = String(dt.getMinutes()).padStart(2, "0");
            const ampm = h >= 12 ? "PM" : "AM";
            h = h % 12;
            if (h === 0) h = 12;
            const hh = String(h).padStart(2, "0");
            return `${dd} ${mon} ${yr} · ${hh}:${mm} ${ampm}`;
        } catch (e) { return s; }
    }

    function statusClass(s) {
        const map = {
            pending:    "ao-status-pending",
            confirmed:  "ao-status-confirmed",
            processing: "ao-status-processing",
            delivered:  "ao-status-delivered",
            cancelled:  "ao-status-cancelled"
        };
        return map[s] || "ao-status-pending";
    }

    function payClass(s) {
        return s === "paid" ? "ao-pay-paid" : "ao-pay-unpaid";
    }

    /* =========================================
       MENU DROPDOWN
       ========================================= */
    function renderMenuOptions(query) {
        if (!menuDdList) return;

        if (!menusCache.length) {
            menuDdList.innerHTML = `<div class="sd-empty">No menus available.</div>`;
            return;
        }

        const q = (query || "").trim().toLowerCase();
        const list = q
            ? menusCache.filter(m =>
                (m.menu_name || "").toLowerCase().includes(q) ||
                (m.menu_code || "").toLowerCase().includes(q))
            : menusCache;

        if (!list.length) {
            menuDdList.innerHTML = `<div class="sd-empty">No matches.</div>`;
            return;
        }

        menuDdList.innerHTML = list.slice(0, 60).map(m => {
            const selected = String(menuCodeInput.value) === String(m.menu_code);
            return `
                <div class="sd-option ${selected ? 'selected' : ''}"
                     data-code="${esc(m.menu_code)}"
                     data-name="${esc(m.menu_name)}">
                    <i class="bi bi-list-ul"></i>
                    <div class="name">${esc(m.menu_name)}</div>
                    <div class="meta">#${esc(m.menu_code || '')}</div>
                </div>
            `;
        }).join("");
    }

    function openMenuDd() {
        menuDdWrap.classList.add("open");
        closeBranchDd();
        if (menuDdSearch) {
            menuDdSearch.value = "";
            setTimeout(() => menuDdSearch.focus(), 60);
        }
        renderMenuOptions("");
    }

    function closeMenuDd() {
        menuDdWrap.classList.remove("open");
    }

    menuDdToggle?.addEventListener("click", function (e) {
        e.stopPropagation();
        if (menuDdWrap.classList.contains("open")) closeMenuDd();
        else openMenuDd();
    });

    menuDdSearch?.addEventListener("input", function () {
        renderMenuOptions(this.value);
    });

    menuDdList?.addEventListener("click", function (e) {
        const opt = e.target.closest(".sd-option");
        if (!opt) return;

        menuCodeInput.value = opt.dataset.code;

        menuDdLabel.textContent = opt.dataset.name + " (#" + opt.dataset.code + ")";
        menuDdLabel.classList.remove("placeholder");
        menuDdToggle.classList.add("has-value");

        closeMenuDd();
        loadList(false);
    });

    /* =========================================
       BRANCH DROPDOWN
       ========================================= */
    function renderBranchOptions(query) {
        if (!branchDdList) return;

        if (branchesCache === null) {
            branchDdList.innerHTML = `<div class="sd-empty">Loading branches…</div>`;
            return;
        }

        const q = (query || "").trim().toLowerCase();
        const all = [{ id: 0, branch_name: "All Branches" }].concat(branchesCache);
        const list = q
            ? all.filter(b => (b.branch_name || "").toLowerCase().includes(q))
            : all;

        if (!list.length) {
            branchDdList.innerHTML = `<div class="sd-empty">No matches.</div>`;
            return;
        }

        branchDdList.innerHTML = list.map(b => {
            const isSel = branchIdInput.value !== "" && String(branchIdInput.value) === String(b.id);
            return `
                <div class="sd-option ${isSel ? 'selected' : ''}"
                     data-id="${b.id}"
                     data-name="${esc(b.branch_name)}">
                    <i class="bi bi-shop"></i>
                    <div class="name">${esc(b.branch_name)}</div>
                </div>
            `;
        }).join("");
    }

    function openBranchDd() {
        branchDdWrap.classList.add("open");
        closeMenuDd();
        if (branchDdSearch) {
            branchDdSearch.value = "";
            setTimeout(() => branchDdSearch.focus(), 60);
        }
        renderBranchOptions("");
    }

    function closeBranchDd() {
        branchDdWrap.classList.remove("open");
    }

    branchDdToggle?.addEventListener("click", function (e) {
        e.stopPropagation();
        if (branchDdWrap.classList.contains("open")) closeBranchDd();
        else openBranchDd();
    });

    branchDdSearch?.addEventListener("input", function () {
        renderBranchOptions(this.value);
    });

    branchDdList?.addEventListener("click", function (e) {
        const opt = e.target.closest(".sd-option");
        if (!opt) return;

        branchIdInput.value = opt.dataset.id;

        branchDdLabel.textContent = opt.dataset.name;
        branchDdLabel.classList.remove("placeholder");
        branchDdToggle.classList.add("has-value");

        closeBranchDd();
        loadList(false);
    });

    /* =========================================
       APARTMENT TICK LIST
       ========================================= */
    function visibleItems() {
        const q = (pickSearch.value || "").trim().toLowerCase();
        return q
            ? items.filter(a =>
                (a.apartment_name || "").toLowerCase().includes(q) ||
                (a.apartment_code || "").toLowerCase().includes(q))
            : items;
    }

    function updatePickState() {
        pickCount.textContent = selected.size ? `(${selected.size} ticked)` : "";
        pickSearch.disabled = !items.length;
        pickAll.disabled    = !items.length;
        pickClear.disabled  = !selected.size;
    }

    function renderPickList() {
        const list = visibleItems();

        if (!list.length) {
            pickList.innerHTML = `<div class="sd-empty">No matches.</div>`;
        } else {
            pickList.innerHTML = list.map(a => {
                const id      = String(a.id);
                const checked = selected.has(id);
                const count   = a.order_count || 0;
                const cls     = [
                    "ao-tick",
                    checked ? "checked" : "",
                    a.is_individual ? "ih" : "",
                    count ? "" : "zero"
                ].join(" ");

                return `
                    <label class="${cls}">
                        <input type="checkbox" value="${esc(id)}" ${checked ? "checked" : ""}>
                        <i class="bi ${a.is_individual ? 'bi-house-door-fill' : 'bi-building'}"></i>
                        <span class="ao-tick-text">
                            <span class="ao-tick-name" title="${esc(a.apartment_name)}">${esc(a.apartment_name)}</span>
                            <span class="ao-tick-meta">${count} order${count === 1 ? '' : 's'}</span>
                        </span>
                    </label>
                `;
            }).join("");
        }

        updatePickState();
    }

    function pickMessage(text) {
        items = [];
        pickList.innerHTML = `<div class="sd-empty">${esc(text)}</div>`;
        pickNote.style.display = "none";
        updatePickState();
    }

    function filterParams() {
        const params = {
            menu_code: menuCodeInput.value,
            branch_id: branchIdInput.value,
            date:      dateFilter.value
        };
        if (dateFilter.value === "custom") {
            if (dateFrom.value) params.from = dateFrom.value;
            if (dateTo.value)   params.to   = dateTo.value;
        }
        return params;
    }

    /* keepTicks = true when only the date changed */
    function loadList(keepTicks) {
        const seq = ++listSeq;
        if (!keepTicks) {
            selected.clear();
            pickSearch.value = "";
        }
        resetResults();

        if (!menuCodeInput.value || branchIdInput.value === "") {
            pickMessage(menuCodeInput.value
                ? "Select a branch to see its apartments."
                : "Select a menu first.");
            return;
        }

        pickMessage("Loading apartments…");

        ajaxCall("branch_apartments", filterParams())
            .then(res => {
                if (seq !== listSeq) return;

                if (!res || !res.success || !res.data || !Array.isArray(res.data.items)) {
                    pickMessage((res && res.message) || "Failed to load apartments.");
                    return;
                }

                items = res.data.items;

                /* Drop ticks that are no longer listed */
                const ids = new Set(items.map(a => String(a.id)));
                Array.from(selected).forEach(id => { if (!ids.has(id)) selected.delete(id); });

                renderPickList();

                const un = res.data.unassigned_orders || 0;
                pickNote.style.display = un ? "block" : "none";
                pickNote.textContent = un
                    ? `${un} order${un === 1 ? '' : 's'} in this menu ${un === 1 ? 'has' : 'have'} no valid branch. Choose "All Branches" to see ${un === 1 ? 'it' : 'them'}.`
                    : "";

                if (selected.size) loadOrders();
            })
            .catch(() => {
                if (seq !== listSeq) return;
                pickMessage("Unable to connect.");
            });
    }

    /* Wait a moment so several quick ticks make one request */
    function selectionChanged() {
        resetResults();
        updatePickState();
        if (!selected.size) return;

        resultsWrap.innerHTML = `
            <div class="ao-card">
                <div style="text-align:center;padding:50px 20px;">
                    <span class="ao-spinner"></span>
                </div>
            </div>`;
        loadTimer = setTimeout(loadOrders, 300);
    }

    pickList?.addEventListener("change", function (e) {
        const box = e.target.closest('input[type="checkbox"]');
        if (!box) return;

        if (box.checked) selected.add(box.value);
        else selected.delete(box.value);

        box.closest(".ao-tick").classList.toggle("checked", box.checked);
        selectionChanged();
    });

    pickSearch?.addEventListener("input", renderPickList);

    /* Select All ticks everything currently shown (respects search) */
    pickAll?.addEventListener("click", function () {
        visibleItems().forEach(a => selected.add(String(a.id)));
        renderPickList();
        selectionChanged();
    });

    pickClear?.addEventListener("click", function () {
        selected.clear();
        renderPickList();
        selectionChanged();
    });

    document.addEventListener("click", function (e) {
        if (!e.target.closest("#aoMenuDdWrap"))   closeMenuDd();
        if (!e.target.closest("#aoBranchDdWrap")) closeBranchDd();
    });

    /* =========================================
       AJAX
       ========================================= */
    function ajaxCall(action, params) {
        const p = new URLSearchParams();
        p.set("action", action);
        if (params) {
            Object.keys(params).forEach(k => {
                if (params[k] !== undefined && params[k] !== null) {
                    p.set(k, params[k]);
                }
            });
        }

        return fetch(BASE_URL + "ajax/menu-apartment-orders.php?" + p.toString(), {
            credentials: "same-origin"
        })
            .then(r => r.json().catch(() => null));
    }

    /* =========================================
       DATE FILTER
       ========================================= */
    dateFilter?.addEventListener("change", function () {
        if (this.value === "custom") {
            customWrap.style.display = "grid";
            if (dateFrom.value && dateTo.value) loadList(true);
        } else {
            customWrap.style.display = "none";
            loadList(true);
        }
    });

    [dateFrom, dateTo].forEach(input => {
        input?.addEventListener("change", function () {
            if (dateFilter.value === "custom" && dateFrom.value && dateTo.value) {
                loadList(true);
            }
        });
    });

    /* =========================================
       RESET
       ========================================= */
    function resetResults() {
        requestSeq++; /* ignore any request still running */
        clearTimeout(loadTimer);
        kpisWrap.style.display = "none";
        resultsWrap.innerHTML = `
            <div class="ao-empty">
                <i class="bi bi-funnel"></i>
                <h3>Pick a menu, branch and apartments</h3>
                <p>Orders will appear here grouped by product.</p>
            </div>`;
    }

    /* =========================================
       LOAD ORDERS
       ========================================= */
    function loadOrders() {
        if (!menuCodeInput.value || !selected.size) return;
        const seq = ++requestSeq;

        resultsWrap.innerHTML = `
            <div class="ao-card">
                <div style="text-align:center;padding:50px 20px;">
                    <span class="ao-spinner"></span>
                </div>
            </div>
        `;
        kpisWrap.style.display = "none";

        const params = filterParams();
        params.apartment_ids = Array.from(selected).join(",");

        ajaxCall("summary", params)
            .then(res => {
                if (seq !== requestSeq) return;

                if (!res || !res.success) {
                    resultsWrap.innerHTML = `
                        <div class="ao-empty">
                            <i class="bi bi-exclamation-triangle"></i>
                            <h3>Failed to load</h3>
                            <p>${esc((res && res.message) || "Please try again.")}</p>
                        </div>`;
                    return;
                }

                renderSummary(res.data);
            })
            .catch(() => {
                if (seq !== requestSeq) return;
                resultsWrap.innerHTML = `
                    <div class="ao-empty">
                        <i class="bi bi-wifi-off"></i>
                        <h3>Unable to connect</h3>
                        <p>Please check your network.</p>
                    </div>`;
            });
    }

    /* =========================================
       RENDER SUMMARY
       ========================================= */
    function renderSummary(data) {
        const products = Array.isArray(data.products) ? data.products : [];
        const orders   = Array.isArray(data.orders)   ? data.orders   : [];

        const picked   = items.filter(a => selected.has(String(a.id)));
        const pickName = picked.length === 1
            ? picked[0].apartment_name
            : `${picked.length} selected`;
        const pickAllNames = picked.map(a => a.apartment_name).join(", ");
        const branchName = branchDdLabel.textContent;
        const menuName = data.menu_name || "";
        const menuCode = data.menu_code || "";

        if (data.kpis) {
            kpiOrders.textContent   = data.kpis.order_count   || 0;
            kpiProducts.textContent = data.kpis.product_count || 0;
            kpiQty.textContent      = data.kpis.total_qty     || 0;
            kpiAmount.textContent   = money(data.kpis.total_amount || 0);
            kpisWrap.style.display  = "grid";
        } else {
            kpisWrap.style.display = "none";
        }

        if (!products.length) {
            resultsWrap.innerHTML = `
                <div class="ao-empty">
                    <i class="bi bi-inbox"></i>
                    <h3>No orders found</h3>
                    <p>No orders for <strong>${esc(pickAllNames)}</strong> in menu <strong>#${esc(menuCode)}</strong> for this date filter.</p>
                </div>`;
            return;
        }

        /* ---- Products table ---- */
        const productsHtml = products.map(p => {
            const thumb = p.image
                ? `<img src="${esc(p.image)}" alt="" onerror="this.style.display='none';this.parentElement.innerHTML='📦';">`
                : '📦';

            const variantChips = (Array.isArray(p.variants) && p.variants.length)
                ? p.variants.map(v => `
                        <span class="ao-var-chip">
                            ${esc(v.name)}
                            <strong>${v.qty}</strong>
                        </span>
                    `).join('')
                : `<span style="color:#b5aca2;font-size:11px;">—</span>`;

            return `
                <tr>
                    <td style="width:70px;">
                        <div class="ao-prod-row-thumb">${thumb}</div>
                    </td>
                    <td>
                        <div class="ao-prod-cell-info">
                            <p class="ao-prod-cell-name">${esc(p.name)}</p>
                            <span class="ao-prod-cell-code">${p.code ? '#' + esc(p.code) : ''}</span>
                        </div>
                    </td>
                    <td>
                        <div class="ao-var-chips">${variantChips}</div>
                    </td>
                    <td style="width:100px;">
                        <div class="ao-qty-big">${p.qty}</div>
                        <div class="ao-qty-lbl">qty</div>
                    </td>
                </tr>
            `;
        }).join("");

        /* ---- Orders table ---- */
        const ordersHtml = orders.map(o => {
            const isOrderIH = (o.address_type || '') === 'individual_house';
            const addrCell  = isOrderIH
                ? `<div class="ao-order-name">
                        <span style="background:#eef7f0;color:#2e7d32;padding:3px 8px;border-radius:999px;font-size:10px;font-weight:800;display:inline-flex;align-items:center;gap:4px;">
                            <i class="bi bi-house-door"></i> Individual House
                        </span>
                   </div>
                   <div class="ao-order-time">${esc(o.division || '—')}</div>
                   <div class="ao-order-time">${esc(o.items_summary || '—')}</div>`
                : `<div class="ao-order-name"><i class="bi bi-building"></i> ${esc(o.apartment_name || 'Apartment')}</div>
                   <div class="ao-order-time">Div ${esc(o.division || '—')}</div>
                   <div class="ao-order-time">${esc(o.items_summary || '—')}</div>`;

            return `
                <tr>
                    <td>
                        <div class="ao-order-code">#${esc(o.order_code)}</div>
                        <div class="ao-order-time">${esc(fmtDate(o.created_at))}</div>
                    </td>
                    <td>
                        <div class="ao-order-name">${esc(o.customer_name)}</div>
                        <div class="ao-order-time">${esc(o.customer_mobile)}</div>
                    </td>
                    <td>${addrCell}</td>
                    <td>
                        <span class="ao-status-badge ${statusClass(o.status)}">${esc(o.status)}</span>
                    </td>
                    <td>
                        <span class="ao-pay-badge ${payClass(o.payment_status)}">${esc(o.payment_status)}</span>
                    </td>
                    <td style="text-align:right;">
                        <div class="ao-order-amt">${money(o.total_amount)}</div>
                        ${o.has_other_items ? '<div class="ao-order-time">incl. other menu items</div>' : ''}
                    </td>
                </tr>
            `;
        }).join("");

        const onlyIH    = picked.length === 1 && picked[0].is_individual;
        const titleIcon = onlyIH ? 'bi-house-door' : 'bi-box-seam';

        resultsWrap.innerHTML = `
            <div class="ao-card">
                <div class="ao-card-head">
                    <h2 class="ao-card-title">
                        <i class="bi ${titleIcon}"></i>
                        ${esc(pickName)}
                        · ${esc(branchName)}
                        ${menuName ? ' · ' + esc(menuName) : ''}
                    </h2>
                    <span class="ao-badge">
                        <i class="bi bi-bag"></i>
                        ${orders.length} order${orders.length === 1 ? '' : 's'}
                    </span>
                </div>

                ${picked.length > 1
                    ? `<p style="margin:-8px 0 16px;font-size:12px;color:#817a71;">${esc(pickAllNames)}</p>`
                    : ''}

                <h3 style="margin:0 0 12px;font-size:14px;font-weight:800;color:#4e4841;">
                    <i class="bi bi-grid-3x3-gap-fill" style="color:#b51f2c;"></i>
                    Products Ordered in This Menu
                </h3>

                <div style="overflow-x:auto;border-radius:14px;border:1px solid #f0ebe4;">
                    <table class="ao-prod-table">
                        <thead>
                            <tr>
                                <th style="width:70px;">Image</th>
                                <th>Product</th>
                                <th>Variants (with qty)</th>
                                <th style="text-align:right;width:100px;">Qty</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${productsHtml}
                        </tbody>
                    </table>
                </div>

                <div class="ao-orders-head">
                    <h4>
                        <i class="bi bi-receipt" style="color:#b51f2c;"></i>
                        All Orders
                    </h4>
                    <span class="ao-badge">
                        <i class="bi bi-list-ul"></i> ${orders.length}
                    </span>
                </div>

                <div style="overflow-x:auto;border-radius:14px;border:1px solid #f0ebe4;">
                    <table class="ao-table">
                        <thead>
                            <tr>
                                <th>Order</th>
                                <th>Customer</th>
                                <th>Address / Items</th>
                                <th>Status</th>
                                <th>Payment</th>
                                <th style="text-align:right;">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${ordersHtml}
                        </tbody>
                    </table>
                </div>
            </div>
        `;
    }

    /* =========================================
       INIT
       ========================================= */
    (function init() {
        menuDdList.innerHTML = `<div class="sd-empty">Loading menus…</div>`;
        updatePickState();

        ajaxCall("branches")
            .then(res => {
                branchesCache = (res && res.success && Array.isArray(res.data)) ? res.data : [];
                renderBranchOptions(branchDdSearch.value);
            })
            .catch(() => {
                branchesCache = [];
                renderBranchOptions(branchDdSearch.value);
            });

        ajaxCall("menus")
            .then(res => {
                if (!res || !res.success || !Array.isArray(res.data)) {
                    menuDdList.innerHTML = `<div class="sd-empty">Failed to load menus.</div>`;
                    return;
                }
                menusCache = res.data;
                renderMenuOptions("");
            })
            .catch(() => {
                menuDdList.innerHTML = `<div class="sd-empty">Unable to connect.</div>`;
            });
    })();

})();