(function(){
    'use strict';

    var groups        = document.querySelectorAll('.ctf-filter-group');
    var form          = document.getElementById('ctfFilterForm');
    var clearBtn      = document.getElementById('ctfClearFilters');
    var priceWrap     = document.getElementById('ctfPriceOptions');
    var filterBar     = document.getElementById('ctfFilterBar');
    var mobileNav     = document.getElementById('mobileFilterNavbar');
    var mobileBadge   = document.getElementById('mobileFilterBadge');
    var activeWrap    = document.getElementById('ctfActiveFiltersWrap');
    var activeFilters = document.getElementById('ctfActiveFilters');
    var removeAllBtn  = document.getElementById('ctfRemoveAllFilters');
    var mobileCloseBtn = document.getElementById('mobileFormCloseBtn');
    var filterContainer = document.querySelector('.filter-container');

    if (!form) return;

    // ========================================
    // CONTEXT-AWARE FILTERING: Load available terms, price ranges, and i18n
    // ========================================
    var availableTerms = {};
    var priceRanges    = [];  // populated from PHP config below
    var i18n           = {};  // chip labels and aria strings from PHP

    try {
        if (filterContainer && filterContainer.dataset.filterConfig) {
            var config = JSON.parse(filterContainer.dataset.filterConfig);
            if (config) {
                if (config.available_terms) availableTerms = config.available_terms;
                // Price ranges and currency are defined in PHP (ctfkf_get_price_ranges()).
                // Each entry: { label: string, value: string } where value is '' or 'min-max'.
                if (config.price_ranges && config.price_ranges.length) priceRanges = config.price_ranges;
                // i18n strings for JS-generated UI elements (chip labels, aria-labels)
                if (config.i18n) i18n = config.i18n;
            }
        }
    } catch (e) {
        console.warn('CTFK: Failed to parse filter config:', e);
    }

    // Safe fallback if PHP config is missing (keeps the UI functional)
    if (!priceRanges.length) {
        priceRanges = [{ label: 'All Prices', value: '' }];
    }
    var i18nDefaults = {
        chip_fabric: 'Fabric', chip_season: 'Season', chip_department: 'Department',
        chip_theme: 'Theme', chip_price: 'Price', remove_filter: 'Remove filter'
    };
    Object.keys(i18nDefaults).forEach(function(k) {
        if (!i18n[k]) i18n[k] = i18nDefaults[k];
    });

    /**
     * Mark unavailable filter options as disabled/visual-feedback.
     * This prevents users from selecting filters that would return no products.
     */
    function markUnavailableTerms() {
        var taxFabric     = form.dataset.taxFabric     || 'pa_fabric';
        var taxSeason     = form.dataset.taxSeason     || 'pa_season';
        var taxTheme      = form.dataset.taxTheme      || 'product_tag';
        var taxDepartment = form.dataset.taxDepartment || 'product_cat';

        var taxonomyMap = {
            'fabric':     taxFabric,
            'season':     taxSeason,
            'theme':      taxTheme,
            'department': taxDepartment
        };

        Object.keys(taxonomyMap).forEach(function(filterType) {
            var taxonomy = taxonomyMap[filterType];
            var availableSlugs = availableTerms[taxonomy] || [];

            form.querySelectorAll('input[name="' + filterType + '"]').forEach(function(input) {
                var label = input.closest('label');
                if (!label) return;

                var isAvailable = availableSlugs.indexOf(input.value) !== -1;

                if (!isAvailable) {
                    // Mark as unavailable visually
                    label.classList.add('unavailable');
                    input.disabled = true;
                    // Don't uncheck it if it was already checked (server-rendered state is authoritative)
                    // Only mark disabled, let PHP handle the checked state
                } else {
                    label.classList.remove('unavailable');
                    input.disabled = false;
                }
            });
        });
    }

    // Price options are rendered from ctfkf_get_price_ranges() in PHP (see above).
    (function renderPriceOptions() {
        if (!priceWrap) return;
        priceRanges.forEach(function(item) {
            var label = document.createElement('label');
            var input = document.createElement('input');
            input.type = 'radio'; 
            input.name = 'price_range'; 
            input.value = item.value;
            
            // Check if this price range matches current min/max from URL
            if (item.value === '') {
                // "All Prices" is checked if no min/max params exist
                var params = new URLSearchParams(window.location.search);
                if (!params.get('min_price') && !params.get('max_price')) {
                    input.checked = true;
                }
            }
            
            input.addEventListener('change', debouncedApply);
            label.appendChild(input);
            label.appendChild(document.createTextNode(' ' + item.label));
            priceWrap.appendChild(label);
        });
    })();

    if (mobileNav) { mobileNav.addEventListener('click', function() { filterBar.classList.add('panel-open'); document.body.style.overflow = 'hidden'; }); }
    if (mobileCloseBtn) { mobileCloseBtn.addEventListener('click', function() { filterBar.classList.remove('panel-open'); document.body.style.overflow = ''; }); }

    groups.forEach(function(group) {
        group.querySelector('.ctf-filter-toggle').addEventListener('click', function(e) {
            e.preventDefault(); e.stopPropagation();
            groups.forEach(function(g) { if (g !== group) g.classList.remove('active'); });
            group.classList.toggle('active');
        });
    });

    document.addEventListener('click', function(e) {
        if (!e.target.closest('.ctf-filter-group')) groups.forEach(function(g) { g.classList.remove('active'); });
    });

    document.querySelectorAll('.ctf-filter-dropdown').forEach(function(d) {
        d.addEventListener('click', function(e) { e.stopPropagation(); });
    });

    function getInputLabel(input) {
        var label = input.closest('label');
        if (!label) return input.value;
        var cloned = label.cloneNode(true);
        cloned.querySelectorAll('input, i').forEach(function(el) { el.remove(); });
        return cloned.textContent.trim();
    }

    function buildChip(text, type, value) {
        var chip = document.createElement('div'); chip.className = 'ctf-filter-chip';
        var span = document.createElement('span'); span.textContent = text;
        var btn  = document.createElement('button'); btn.type = 'button';
        btn.setAttribute('aria-label', i18n.remove_filter);
        btn.innerHTML = '<i class="fa-solid fa-xmark"></i>';
        btn.dataset.filterType = type; btn.dataset.filterValue = value;
        chip.appendChild(span); chip.appendChild(btn);
        return chip;
    }

    function renderActiveFilters() {
        activeFilters.innerHTML = '';
        var hasFilters = false, totalActive = 0;

        form.querySelectorAll('input[name="fabric"]:checked').forEach(function(input) {
            activeFilters.appendChild(buildChip(i18n.chip_fabric + ': ' + getInputLabel(input), 'fabric', input.value));
            hasFilters = true; totalActive++;
        });
        form.querySelectorAll('input[name="season"]:checked').forEach(function(input) {
            activeFilters.appendChild(buildChip(i18n.chip_season + ': ' + getInputLabel(input), 'season', input.value));
            hasFilters = true; totalActive++;
        });
        form.querySelectorAll('input[name="department"]:checked').forEach(function(input) {
            activeFilters.appendChild(buildChip(i18n.chip_department + ': ' + getInputLabel(input), 'department', input.value));
            hasFilters = true; totalActive++;
        });
        form.querySelectorAll('input[name="theme"]:checked').forEach(function(input) {
            activeFilters.appendChild(buildChip(i18n.chip_theme + ': ' + getInputLabel(input), 'theme', input.value));
            hasFilters = true; totalActive++;
        });

        var priceInput = form.querySelector('input[name="price_range"]:checked');
        if (priceInput && priceInput.value !== '') {
            var priceLabel = priceInput.closest('label') ? priceInput.closest('label').textContent.trim() : priceInput.value;
            activeFilters.appendChild(buildChip(i18n.chip_price + ': ' + priceLabel, 'price_range', priceInput.value));
            hasFilters = true; totalActive++;
        }

        activeWrap.style.display = hasFilters ? 'flex' : 'none';
        if (totalActive > 0) { mobileBadge.textContent = totalActive; mobileBadge.classList.add('visible'); }
        else { mobileBadge.classList.remove('visible'); }
        updateFilterBadges();
    }

    function updateFilterBadges() {
        groups.forEach(function(group) {
            var checked = group.querySelectorAll('input[type="checkbox"]:checked');
            var titleRow = group.querySelector('.ctf-toggle-title-row');
            if (checked.length > 0 && titleRow) {
                var badge = titleRow.querySelector('.filter-badge');
                if (!badge) { badge = document.createElement('span'); badge.className = 'filter-badge'; titleRow.appendChild(badge); }
                badge.textContent = checked.length;
            } else {
                var badge = titleRow && titleRow.querySelector('.filter-badge');
                if (badge) badge.remove();
            }
        });
    }

    function clearAllSelections() {
        form.querySelectorAll('input[type="checkbox"]').forEach(function(i) { i.checked = false; });
        var allPrice = form.querySelector('input[name="price_range"][value=""]');
        if (allPrice) allPrice.checked = true;
        groups.forEach(function(g) { g.classList.remove('active'); });
        renderActiveFilters();
    }

    function safeSelectorValue(value) {
        if (window.CSS && CSS.escape) return CSS.escape(value);
        return value.replace(/["\\]/g, '\\$&');
    }

    function setCheckedValuesFromParam(name, values) {
        values.forEach(function(value) {
            var input = form.querySelector('input[name="' + name + '"][value="' + safeSelectorValue(value) + '"]');
            if (input && !input.disabled) input.checked = true;
        });
    }

    var taxFabric     = form.dataset.taxFabric     || 'pa_fabric';
    var taxSeason     = form.dataset.taxSeason     || 'pa_season';
    var taxTheme      = form.dataset.taxTheme      || 'product_tag';
    var taxDepartment = form.dataset.taxDepartment || 'product_cat';

    function initFiltersFromUrl() {
        var params = new URLSearchParams(window.location.search);
        setCheckedValuesFromParam('fabric',     (params.get('filter_' + taxFabric)     || '').split(',').filter(Boolean));
        setCheckedValuesFromParam('season',      (params.get('filter_' + taxSeason)     || '').split(',').filter(Boolean));
        setCheckedValuesFromParam('department',  (params.get('filter_' + taxDepartment) || '').split(',').filter(Boolean));
        setCheckedValuesFromParam('theme',       (params.get('filter_' + taxTheme)      || params.get('product_tag') || '').split(',').filter(Boolean));

        // IMPROVED: Better handling of custom min/max price ranges
        var minPrice = params.get('min_price');
        var maxPrice = params.get('max_price');
        
        if (minPrice || maxPrice) {
            // Try to match a predefined price range
            var priceValue = (minPrice || '0') + '-' + (maxPrice || '999999');
            var priceInput = form.querySelector('input[name="price_range"][value="' + safeSelectorValue(priceValue) + '"]');
            
            if (priceInput) {
                priceInput.checked = true;
            } else {
                // If no predefined range matches, show that a custom price filter is active
                // but don't force a radio button (custom min/max may not match presets)
                console.debug('Custom price range active: min=' + minPrice + ' max=' + maxPrice);
            }
        }
        
        renderActiveFilters();
    }

    // ==========================================
    // URL HANDLING: Improved approach
    // ==========================================
    function getSafeUrl() {
        var actionUrl = form.getAttribute('data-action-url');
        
        // If action_url is provided and valid, use it
        if (actionUrl && actionUrl.trim() !== '') {
            return new URL(actionUrl, window.location.origin);
        }
        
        // Otherwise, use the current URL
        var url = new URL(window.location.href);
        
        // IMPROVED: More generic handling - if we're on a single product page,
        // try to navigate to shop. Use the form's action or current pathname.
        if (url.pathname.indexOf('/product/') !== -1) {
            // Try to infer the shop URL from context
            var shopUrl = url.pathname.replace(/\/product\/[^\/]+\/?$/, '');
            if (shopUrl && shopUrl !== '/') {
                url.pathname = shopUrl;
            }
        }

        return url;
    }

    function applyFilters() {
        var url = getSafeUrl();

        var fabric = Array.from(form.querySelectorAll('input[name="fabric"]:checked')).map(function(el){ return el.value; });
        if (fabric.length) {
            url.searchParams.set('filter_' + taxFabric, fabric.join(','));
            if(taxFabric.indexOf('pa_') === 0) url.searchParams.set('query_type_' + taxFabric, 'or');
        } else {
            url.searchParams.delete('filter_' + taxFabric); 
            url.searchParams.delete('query_type_' + taxFabric);
        }

        var season = Array.from(form.querySelectorAll('input[name="season"]:checked')).map(function(el){ return el.value; });
        if (season.length) {
            url.searchParams.set('filter_' + taxSeason, season.join(','));
            if(taxSeason.indexOf('pa_') === 0) url.searchParams.set('query_type_' + taxSeason, 'or');
        } else {
            url.searchParams.delete('filter_' + taxSeason); 
            url.searchParams.delete('query_type_' + taxSeason);
        }

        var department = Array.from(form.querySelectorAll('input[name="department"]:checked')).map(function(el){ return el.value; });
        if (department.length) {
            url.searchParams.set('filter_' + taxDepartment, department.join(','));
        } else {
            url.searchParams.delete('filter_' + taxDepartment);
        }

        var theme = Array.from(form.querySelectorAll('input[name="theme"]:checked')).map(function(el){ return el.value; });
        if (theme.length) {
            url.searchParams.set('filter_' + taxTheme, theme.join(','));
            if(taxTheme.indexOf('pa_') === 0) url.searchParams.set('query_type_' + taxTheme, 'or');
        } else {
            url.searchParams.delete('filter_' + taxTheme); 
            url.searchParams.delete('query_type_' + taxTheme);
        }

        var price = (form.querySelector('input[name="price_range"]:checked') || {}).value || '';
        if (price) {
            var p = price.split('-');
            if (p[0]) url.searchParams.set('min_price', p[0]);
            if (p[1]) url.searchParams.set('max_price', p[1]);
        } else { 
            url.searchParams.delete('min_price'); 
            url.searchParams.delete('max_price'); 
        }

        // Reset pagination when filters change
        url.searchParams.delete('paged');

        window.location.href = url.toString();
    }

    // ==========================================
    // FILTER RESET: Clean parameter removal
    // ==========================================
    function hardResetFilters() {
        var url = getSafeUrl();

        var paramsToDelete = [];
        url.searchParams.forEach(function(value, key) {
            if (key.indexOf('filter_') === 0 ||
                key.indexOf('query_type_') === 0 ||
                key === 'product_tag' ||
                key === 'min_price' ||
                key === 'max_price') {
                paramsToDelete.push(key);
            }
        });

        paramsToDelete.forEach(function(key) {
            url.searchParams.delete(key);
        });

        window.location.href = url.toString();
    }

    var applyTimer = null;
    function debouncedApply() {
        renderActiveFilters();
        clearTimeout(applyTimer);
        applyTimer = setTimeout(applyFilters, 600);
    }

    form.querySelectorAll('input[type="checkbox"], input[type="radio"]').forEach(function(input) {
        input.addEventListener('change', debouncedApply);
    });

    activeFilters.addEventListener('click', function(e) {
        var btn = e.target.closest('button');
        if (!btn || !btn.dataset.filterType) return;
        var type = btn.dataset.filterType, value = btn.dataset.filterValue;
        if (type === 'price_range') {
            var allPrice = form.querySelector('input[name="price_range"][value=""]');
            if (allPrice) allPrice.checked = true;
        } else {
            var input = form.querySelector('input[name="' + type + '"][value="' + safeSelectorValue(value) + '"]');
            if (input) input.checked = false;
        }
        renderActiveFilters(); clearTimeout(applyTimer); applyFilters();
    });

    clearBtn.addEventListener('click', function(e) { e.preventDefault(); clearTimeout(applyTimer); hardResetFilters(); });
    removeAllBtn.addEventListener('click', function(e) { e.preventDefault(); clearTimeout(applyTimer); hardResetFilters(); });
    form.addEventListener('submit', function(e) { e.preventDefault(); applyFilters(); });

    // ========================================
    // Initialize: Mark unavailable terms, then load URL state
    // ========================================
    markUnavailableTerms();
    // Only re-sync from URL if not already set by PHP server-rendering
    // This respects the PHP-rendered checked state
    initFiltersFromUrl();

})();