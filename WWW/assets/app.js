(function () {
    const REFRESH_INTERVAL = 10_000;

    const rawBasePath = document.body?.dataset?.baseUrl || '';
    const basePath = (() => {
        if (!rawBasePath || rawBasePath === '/') {
            return '';
        }
        return rawBasePath.replace(/\/+$/, '');
    })();

    const toAbsoluteUrl = (path = '') => {
        if (!path) {
            return basePath || '/';
        }
        if (/^[a-z]+:/i.test(path) || path.startsWith('//')) {
            return path;
        }
        const normalized = path.replace(/^\/+/, '');
        if (!normalized) {
            return basePath || '/';
        }
        if (!basePath) {
            return `/${normalized}`;
        }
        return `${basePath}/${normalized}`;
    };

    const ready = (fn) => {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        }
    };

    const pad = (value) => value.toString().padStart(2, '0');

    const formatDateTime = (isoString) => {
        if (!isoString) {
            return null;
        }

        const date = new Date(isoString);
        if (Number.isNaN(date.getTime())) {
            return null;
        }

        return `${pad(date.getDate())}.${pad(date.getMonth() + 1)}.${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
    };

    const normalizeHardwareValue = (value) => {
        if (value === null || typeof value === 'undefined') {
            return null;
        }
        const stringValue = String(value).trim();
        if (!stringValue) {
            return null;
        }
        const lowered = stringValue.toLowerCase();
        if (['unknown', 'nieznany', 'nieokreślono', 'brak danych', 'n/a', 'null'].includes(lowered)) {
            return 'Nieokreślono';
        }
        return stringValue;
    };

    const diffForHumans = (isoString) => {
        if (!isoString) {
            return null;
        }

        const target = new Date(isoString);
        if (Number.isNaN(target.getTime())) {
            return null;
        }

        let seconds = Math.max(0, Math.floor((Date.now() - target.getTime()) / 1000));
        const units = [
            { size: 86400, suffix: 'd' },
            { size: 3600, suffix: 'h' },
            { size: 60, suffix: 'm' },
        ];

        const parts = [];
        for (const unit of units) {
            if (seconds >= unit.size) {
                const value = Math.floor(seconds / unit.size);
                parts.push(`${value}${unit.suffix}`);
                seconds -= value * unit.size;
            }
        }

        if (parts.length < 3 && seconds > 0) {
            parts.push(`${seconds}s`);
        }

        if (!parts.length) {
            parts.push('0s');
        }

        return parts.slice(0, 3).join(' ');
    };

    const updateClockElements = () => {
        const now = new Date();
        const formatted = `${pad(now.getDate())}.${pad(now.getMonth() + 1)}.${now.getFullYear()} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;
        document.querySelectorAll('[data-live-clock]').forEach((node) => {
            node.textContent = formatted;
            node.setAttribute('data-live-clock-iso', now.toISOString());
        });
    };

    const startLiveClock = () => {
        updateClockElements();
        window.setInterval(updateClockElements, 1000);
    };

    const ensureDataElement = (parent, dataAttr, options = {}) => {
        if (!parent) {
            return null;
        }

        const selector = `[${dataAttr}]`;
        let element = parent.querySelector(selector);
        if (!element) {
            element = document.createElement(options.tagName || 'span');
            element.setAttribute(dataAttr, '');
            if (options.className) {
                element.className = options.className;
            }
            if (options.prepend) {
                parent.prepend(element);
            } else {
                parent.appendChild(element);
            }
        }

        return element;
    };

    const setVisible = (element, visible) => {
        if (element) {
            element.classList.toggle('is-hidden', !visible);
        }
    };

    const setText = (element, text) => {
        if (element) {
            element.textContent = text || '';
        }
    };

    const setRelative = (element, isoString, { prefix = '', suffix = '' } = {}) => {
        if (!element) {
            return;
        }

        if (prefix) {
            element.setAttribute('data-relative-prefix', prefix);
        } else {
            element.removeAttribute('data-relative-prefix');
        }

        if (suffix) {
            element.setAttribute('data-relative-suffix', suffix);
        } else {
            element.removeAttribute('data-relative-suffix');
        }

        if (isoString) {
            element.setAttribute('data-relative', isoString);
            const diff = diffForHumans(isoString);
            if (diff) {
                element.textContent = `${prefix}${diff}${suffix}`;
                element.classList.remove('is-hidden');
                return;
            }
        } else {
            element.removeAttribute('data-relative');
        }

        element.textContent = '';
        element.classList.add('is-hidden');
    };

    const updateRelativeElements = () => {
        document.querySelectorAll('[data-relative]').forEach((element) => {
            const iso = element.getAttribute('data-relative');
            if (!iso) {
                return;
            }
            const diff = diffForHumans(iso);
            if (!diff) {
                return;
            }
            const prefix = element.getAttribute('data-relative-prefix') || '';
            const suffix = element.getAttribute('data-relative-suffix') || '';
            element.textContent = `${prefix}${diff}${suffix}`;
        });
    };

    ready(() => {
        startLiveClock()
        let currentCsrf = document.body.getAttribute('data-csrf') || '';
        const updateCsrfToken = (value) => {
            if (typeof value === 'string' && value) {
                currentCsrf = value;
                document.body.setAttribute('data-csrf', value);
            }
        };
        let closeAccountMenu = null;
        const account = document.querySelector('[data-account]');
        if (account) {
            const toggle = account.querySelector('[data-account-toggle]');
            const menu = account.querySelector('[data-account-menu]');
            if (toggle && menu) {
                let menuOpen = false;
                closeAccountMenu = () => {
                    menu.classList.remove('is-open');
                    toggle.setAttribute('aria-expanded', 'false');
                    menuOpen = false;
                };
                const openAccountMenu = () => {
                    menu.classList.add('is-open');
                    toggle.setAttribute('aria-expanded', 'true');
                    menuOpen = true;
                };

                toggle.addEventListener('click', (event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    if (menuOpen) {
                        closeAccountMenu();
                    } else {
                        openAccountMenu();
                    }
                });

                document.addEventListener('click', (event) => {
                    if (!menuOpen) {
                        return;
                    }
                    if (!account.contains(event.target)) {
                        closeAccountMenu();
                    }
                });

                document.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape' && menuOpen) {
                        closeAccountMenu();
                        toggle.focus();
                    }
                });
            }
        }

        const tokenModal = document.querySelector('[data-token-modal]');
        let tokenModalOpen = false;
        const setTokenModalState = (open) => {
            if (!tokenModal) {
                return;
            }
            tokenModalOpen = open;
            if (open) {
                tokenModal.hidden = false;
                requestAnimationFrame(() => {
                    tokenModal.classList.add('is-open');
                });
            } else {
                tokenModal.classList.remove('is-open');
                window.setTimeout(() => {
                    if (!tokenModalOpen) {
                        tokenModal.hidden = true;
                    }
                }, 200);
            }
        };
        const openTokenModal = () => {
            setTokenModalState(true);
            closeAccountMenu?.();
            const input = tokenModal?.querySelector('[data-token-input]');
            if (input) {
                window.setTimeout(() => {
                    input.focus();
                }, 150);
            }
        };
        const closeTokenModal = () => {
            setTokenModalState(false);
        };

        if (tokenModal) {
            tokenModal.querySelectorAll('[data-token-modal-close]').forEach((element) => {
                element.addEventListener('click', (event) => {
                    event.preventDefault();
                    closeTokenModal();
                });
            });
            tokenModal.addEventListener('click', (event) => {
                if (event.target === tokenModal) {
                    closeTokenModal();
                }
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && tokenModalOpen) {
                    closeTokenModal();
                }
            });
        }

        document.querySelectorAll('[data-token-modal-open]').forEach((element) => {
            element.addEventListener('click', (event) => {
                event.preventDefault();
                openTokenModal();
            });
        });
        const categoriesEndpoint = toAbsoluteUrl('API/categories.php');

        const postCategoryAction = async (action, payload = {}) => {
            let response;
            try {
                response = await fetch(categoriesEndpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({
                        action,
                        csrf: currentCsrf,
                        ...payload,
                    }),
                });
            } catch (error) {
                throw new Error('Nie udało się połączyć z serwerem.');
            }

            if (response.status === 401) {
                window.location.href = toAbsoluteUrl('login.php');
                throw new Error('Brak autoryzacji.');
            }

            let data = null;
            try {
                data = await response.json();
            } catch (error) {
                data = null;
            }

            if (data && data.csrf) {
                updateCsrfToken(data.csrf);
            }

            if (!response.ok || !data || data.success === false) {
                const errorMessage = data?.message || 'Nie udało się wykonać operacji.';
                const error = new Error(errorMessage);
                error.payload = data;
                throw error;
            }

            return data;
        };

        const boardGrid = document.querySelector('[data-grid]');
        const UNCATEGORIZED_KEY = 'uncategorized';
        const groupMap = new Map();
        const groupStateMap = new Map();

        const sanitizeGroupKeyForId = (key) => {
            const normalized = (key ?? '').toString().toLowerCase();
            const replaced = normalized.replace(/[^a-z0-9_-]+/g, '-');
            const trimmed = replaced.replace(/^-+|-+$/g, '');
            return trimmed || 'uncategorized';
        };

        const getGroupBodyId = (key) => `group-body-${sanitizeGroupKeyForId(key)}`;

        const updateGroupMetadata = (group) => {
            if (!group) {
                return;
            }
            const cards = group.cards ? Array.from(group.cards.querySelectorAll('.computer-card')) : [];
            if (group.count) {
                group.count.textContent = String(cards.length);
            }
            if (group.empty) {
                group.empty.classList.toggle('is-hidden', cards.length > 0);
            }
            group.element.classList.toggle('computer-group--has-cards', cards.length > 0);
        };

        const persistGroupState = (key, expanded) => {
            postCategoryAction('state', {
                category_key: key,
                expanded: !!expanded,
            }).catch((error) => {
                console.warn('Nie można zapisać stanu sekcji kategorii:', error);
            });
        };

        const setGroupExpanded = (group, expanded, { persist = true } = {}) => {
            if (!group) {
                return;
            }
            const normalized = !!expanded;
            if (group.expanded === normalized) {
                return;
            }
            group.expanded = normalized;
            groupStateMap.set(group.key, normalized);
            if (group.body) {
                group.body.hidden = !normalized;
                group.body.setAttribute('aria-hidden', normalized ? 'false' : 'true');
            }
            if (group.toggle) {
                group.toggle.setAttribute('aria-expanded', normalized ? 'true' : 'false');
            }
            if (group.element) {
                group.element.setAttribute('data-group-expanded', normalized ? 'true' : 'false');
                group.element.classList.toggle('computer-group--collapsed', !normalized);
            }
            if (persist) {
                persistGroupState(group.key, normalized);
            }
        };

        const toggleGroup = (key) => {
            const group = groupMap.get(key);
            if (!group) {
                return;
            }
            setGroupExpanded(group, !group.expanded);
        };

        const createGroupElement = (category, expanded = true) => {
            const element = document.createElement('section');
            element.className = 'computer-group';
            element.setAttribute('data-group', '');
            element.setAttribute('data-group-key', category.key);
            element.setAttribute('data-group-name', category.name || 'Bez kategorii');
            element.setAttribute('data-group-expanded', expanded ? 'true' : 'false');
            if (typeof category.sort_order === 'number') {
                element.setAttribute('data-group-sort', String(category.sort_order));
            }
            if (category.id) {
                element.setAttribute('data-group-id', String(category.id));
            }

            const header = document.createElement('header');
            header.className = 'computer-group__header';
            header.setAttribute('data-group-header', '');

            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'computer-group__toggle';
            toggle.setAttribute('data-group-toggle', '');
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');

            const title = document.createElement('span');
            title.className = 'computer-group__title';
            title.setAttribute('data-group-title', '');
            title.textContent = category.name || 'Bez kategorii';

            const label = document.createElement('span');
            label.className = 'computer-group__label';

            const chevron = document.createElement('span');
            chevron.className = 'computer-group__chevron';
            chevron.setAttribute('aria-hidden', 'true');

            label.appendChild(chevron);
            label.appendChild(title);

            const count = document.createElement('span');
            count.className = 'computer-group__count';
            count.setAttribute('data-group-count', '');
            count.textContent = '0';

            toggle.appendChild(label);
            toggle.appendChild(count);
            header.appendChild(toggle);
            element.appendChild(header);

            const body = document.createElement('div');
            body.className = 'computer-group__body';
            body.setAttribute('data-group-body', '');
            const bodyId = getGroupBodyId(category.key);
            body.id = bodyId;
            body.setAttribute('aria-hidden', expanded ? 'false' : 'true');
            toggle.setAttribute('aria-controls', bodyId);
            if (!expanded) {
                body.hidden = true;
                element.classList.add('computer-group--collapsed');
            }

            const cards = document.createElement('div');
            cards.className = 'computer-group__cards';
            cards.setAttribute('data-group-cards', '');

            const empty = document.createElement('p');
            empty.className = 'computer-group__empty is-hidden';
            empty.setAttribute('data-group-empty', '');
            empty.textContent = 'Brak komputerów w tej kategorii.';

            body.appendChild(cards);
            body.appendChild(empty);
            element.appendChild(body);

            return element;
        };

        const registerGroupElement = (element) => {
            if (!element) {
                return null;
            }
            const key = element.getAttribute('data-group-key');
            if (!key) {
                return null;
            }
            const toggleElement = element.querySelector('[data-group-toggle]');
            const body = element.querySelector('[data-group-body]');
            const headerElement = element.querySelector('[data-group-header]');
            const cards = element.querySelector('[data-group-cards]');
            const count = element.querySelector('[data-group-count]');
            const empty = element.querySelector('[data-group-empty]');
            const title = element.querySelector('[data-group-title]');
            const idAttr = element.getAttribute('data-group-id');
            const sortAttr = element.getAttribute('data-group-sort');
            const expandedAttr = element.getAttribute('data-group-expanded');
            const expanded = expandedAttr !== 'false';

            const group = {
                key,
                element,
                toggle: toggleElement,
                body,
                cards,
                count,
                empty,
                nameEl: title,
                id: idAttr ? Number.parseInt(idAttr, 10) || null : null,
                sort: sortAttr ? Number.parseInt(sortAttr, 10) || 0 : 0,
                expanded,
            };

            groupMap.set(key, group);
            groupStateMap.set(key, expanded);

            if (body) {
                const targetId = body.id || getGroupBodyId(key);
                body.id = targetId;
                body.hidden = !expanded;
                body.setAttribute('aria-hidden', expanded ? 'false' : 'true');
                if (toggleElement && !toggleElement.getAttribute('aria-controls')) {
                    toggleElement.setAttribute('aria-controls', targetId);
                }
            }
            if (toggleElement) {
                toggleElement.setAttribute('aria-expanded', expanded ? 'true' : 'false');
                toggleElement.addEventListener('click', () => {
                    toggleGroup(key);
                });
            }
            if (headerElement) {
                headerElement.addEventListener('click', (event) => {
                    if (event.target.closest('[data-group-toggle]')) {
                        return;
                    }
                    toggleGroup(key);
                });
            }

            if (group.element) {
                group.element.classList.toggle('computer-group--collapsed', !expanded);
            }

            updateGroupMetadata(group);

            return group;
        };

        document.querySelectorAll('[data-group]').forEach((element) => {
            registerGroupElement(element);
        });

        const gatherCategoryItems = () => {
            const items = [];
            document.querySelectorAll('[data-group]').forEach((group) => {
                const key = group.getAttribute('data-group-key') || '';
                if (!key || key === UNCATEGORIZED_KEY) {
                    return;
                }
                const idAttr = group.getAttribute('data-group-id');
                const id = idAttr ? Number.parseInt(idAttr, 10) : null;
                if (!id) {
                    return;
                }
                const name = group.getAttribute('data-group-name') || group.querySelector('[data-group-title]')?.textContent?.trim() || '';
                const sortAttr = group.getAttribute('data-group-sort');
                const sortOrder = sortAttr ? Number.parseInt(sortAttr, 10) : 0;
                items.push({ id, key, name, sort_order: sortOrder });
            });
            items.sort((a, b) => {
                const order = (a.sort_order ?? 0) - (b.sort_order ?? 0);
                if (order !== 0) {
                    return order;
                }
                return a.name.localeCompare(b.name, 'pl', { sensitivity: 'base' });
            });
            return items;
        };

        let categoryItems = gatherCategoryItems();

        const ensureGroupForCategory = (category, { expanded = true } = {}) => {
            if (!category) {
                return null;
            }
            const key = category.key || (category.id ? `cat:${category.id}` : UNCATEGORIZED_KEY);
            const savedExpanded = groupStateMap.has(key) ? groupStateMap.get(key) : expanded;
            let group = groupMap.get(key);
            if (!group) {
                const element = createGroupElement({
                    id: category.id ?? null,
                    key,
                    name: category.name || 'Bez kategorii',
                    sort_order: category.sort_order ?? 0,
                }, savedExpanded);
                if (boardGrid) {
                    const uncategorizedElement = groupMap.get(UNCATEGORIZED_KEY)?.element;
                    if (uncategorizedElement && uncategorizedElement.parentElement === boardGrid) {
                        boardGrid.insertBefore(element, uncategorizedElement);
                    } else {
                        boardGrid.appendChild(element);
                    }
                }
                group = registerGroupElement(element);
            } else {
                if (typeof category.id === 'number' && category.id > 0) {
                    group.id = category.id;
                    group.element.setAttribute('data-group-id', String(category.id));
                }
                if (typeof category.sort_order === 'number') {
                    group.sort = category.sort_order;
                    group.element.setAttribute('data-group-sort', String(category.sort_order));
                }
                if (category.name) {
                    group.element.setAttribute('data-group-name', category.name);
                    if (group.nameEl) {
                        group.nameEl.textContent = category.name;
                    }
                }
                if (expanded) {
                    setGroupExpanded(group, true, { persist: false });
                }
            }

            updateGroupMetadata(group);
            categoryItems = gatherCategoryItems();

            return group;
        };

        const cardMap = new Map();
        document.querySelectorAll('.computer-card').forEach((card) => {
            const appId = card.getAttribute('data-app-id');
            if (appId) {
                cardMap.set(appId, card);
            }
        });

        const moveCardToGroup = (card, key) => {
            if (!card) {
                return;
            }
            const targetKey = key || UNCATEGORIZED_KEY;
            const currentKey = card.getAttribute('data-category-key') || UNCATEGORIZED_KEY;
            if (currentKey === targetKey) {
                return;
            }
            const currentGroup = groupMap.get(currentKey);
            let targetGroup = groupMap.get(targetKey);
            if (!targetGroup) {
                targetGroup = ensureGroupForCategory({ key: targetKey }, { expanded: true });
            }
            if (!targetGroup || !targetGroup.cards) {
                return;
            }
            if (currentGroup && currentGroup.cards && currentGroup.cards.contains(card)) {
                currentGroup.cards.removeChild(card);
                updateGroupMetadata(currentGroup);
                if (currentGroup.key === UNCATEGORIZED_KEY) {
                    const remaining = currentGroup.cards
                        ? currentGroup.cards.querySelectorAll('.computer-card').length
                        : 0;
                    if (remaining === 0) {
                        if (currentGroup.element && currentGroup.element.parentElement) {
                            currentGroup.element.parentElement.removeChild(currentGroup.element);
                        }
                        groupMap.delete(currentKey);
                        categoryItems = gatherCategoryItems();
                        if (categoryModalOpen) {
                            refreshCategoryViews();
                        }
                    }
                }
            }
            targetGroup.cards.appendChild(card);
            updateGroupMetadata(targetGroup);
            card.setAttribute('data-category-key', targetKey);
            if (targetGroup.id) {
                card.setAttribute('data-category-id', String(targetGroup.id));
            } else {
                card.removeAttribute('data-category-id');
            }
        };

        groupMap.forEach((group) => {
            updateGroupMetadata(group);
        });

        const searchInput = document.querySelector('[data-search-input]');
        const filterButtons = document.querySelectorAll('[data-filter]');

        const applyFilters = () => {
            const cards = Array.from(cardMap.values());
            const query = (searchInput?.value || '').toLowerCase().trim();
            const activeButton = document.querySelector('[data-filter].is-active');
            const activeFilter = activeButton ? activeButton.getAttribute('data-filter') : 'all';

            let visibleCount = 0;
            const visiblePerGroup = new Map();

            cards.forEach((card) => {
                const haystack = card.getAttribute('data-search') || '';
                const matchesSearch = !query || haystack.includes(query);
                const status = card.getAttribute('data-status');
                const matchesFilter = activeFilter === 'all' || status === activeFilter;
                const shouldShow = matchesSearch && matchesFilter;
                card.style.display = shouldShow ? '' : 'none';
                if (shouldShow) {
                    visibleCount += 1;
                    const key = card.getAttribute('data-category-key') || UNCATEGORIZED_KEY;
                    visiblePerGroup.set(key, (visiblePerGroup.get(key) || 0) + 1);
                }
            });

            groupMap.forEach((group, key) => {
                const visibleInGroup = visiblePerGroup.get(key) || 0;
                group.element.classList.toggle('computer-group--filter-empty', visibleInGroup === 0);
                if (group.body) {
                    group.body.classList.toggle('is-filter-empty', visibleInGroup === 0);
                }
            });

            document.documentElement.style.setProperty('--visible-computers', String(visibleCount));
        };

        filterButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                filterButtons.forEach((other) => other.classList.remove('is-active'));
                btn.classList.add('is-active');
                applyFilters();
            });
        });

        searchInput?.addEventListener('input', () => {
            window.requestAnimationFrame(applyFilters);
        });

        applyFilters();

        const categoryModal = document.querySelector('[data-category-modal]');
        const categoryList = categoryModal?.querySelector('[data-category-list]');
        const categoryAssignments = categoryModal?.querySelector('[data-category-assignments]');
        const categoryStatus = categoryModal?.querySelector('[data-category-status]');
        const categoryCreateForm = categoryModal?.querySelector('[data-category-create]');
        const categoryCreateInput = categoryModal?.querySelector('[data-category-create-name]');
        let categoryModalOpen = false;

        const showCategoryStatus = (message, type = 'info') => {
            if (!categoryStatus) {
                return;
            }
            categoryStatus.textContent = message || '';
            categoryStatus.classList.remove('is-success', 'is-error', 'is-info');
            if (!message) {
                categoryStatus.classList.add('is-hidden');
                return;
            }
            categoryStatus.classList.remove('is-hidden');
            if (type === 'success') {
                categoryStatus.classList.add('is-success');
            } else if (type === 'error') {
                categoryStatus.classList.add('is-error');
            } else {
                categoryStatus.classList.add('is-info');
            }
        };

        const populateCategorySelect = (select, selectedId = null) => {
            if (!select) {
                return;
            }
            while (select.firstChild) {
                select.removeChild(select.firstChild);
            }
            const noneOption = document.createElement('option');
            noneOption.value = '';
            noneOption.textContent = 'Bez kategorii';
            select.appendChild(noneOption);
            categoryItems.forEach((category) => {
                const option = document.createElement('option');
                option.value = String(category.id);
                option.textContent = category.name;
                if (category.id === selectedId) {
                    option.selected = true;
                }
                select.appendChild(option);
            });
            if (selectedId === null || !categoryItems.some((item) => item.id === selectedId)) {
                noneOption.selected = true;
            }
        };

        const renderCategoriesList = () => {
            if (!categoryList) {
                return;
            }
            categoryList.innerHTML = '';
            if (!categoryItems.length) {
                const empty = document.createElement('p');
                empty.className = 'category-empty';
                empty.textContent = 'Brak kategorii. Dodaj pierwszą kategorię powyżej.';
                categoryList.appendChild(empty);
                return;
            }
            categoryItems.forEach((category) => {
                const form = document.createElement('form');
                form.className = 'category-edit';
                form.setAttribute('data-category-edit', '');
                form.dataset.categoryId = String(category.id);

                const input = document.createElement('input');
                input.type = 'text';
                input.className = 'category-edit__input';
                input.setAttribute('data-category-edit-input', '');
                input.value = category.name;
                input.maxLength = 180;
                input.required = true;
                input.setAttribute('aria-label', 'Nazwa kategorii');

                const actions = document.createElement('div');
                actions.className = 'category-edit__actions';

                const saveButton = document.createElement('button');
                saveButton.type = 'submit';
                saveButton.className = 'btn btn--small';
                saveButton.textContent = 'Zapisz';

                const deleteButton = document.createElement('button');
                deleteButton.type = 'button';
                deleteButton.className = 'btn btn--small btn--danger';
                deleteButton.setAttribute('data-category-delete', '');
                deleteButton.textContent = 'Usuń';

                actions.appendChild(saveButton);
                actions.appendChild(deleteButton);
                form.appendChild(input);
                form.appendChild(actions);
                categoryList.appendChild(form);
            });
        };

        const renderAssignmentsList = () => {
            if (!categoryAssignments) {
                return;
            }
            const computers = [];
            cardMap.forEach((card, appId) => {
                const name = (card.querySelector('[data-display-name]')?.textContent || appId).trim() || appId;
                const categoryIdAttr = card.getAttribute('data-category-id');
                const categoryId = categoryIdAttr ? Number.parseInt(categoryIdAttr, 10) : null;
                computers.push({
                    appId,
                    name,
                    categoryId,
                });
            });
            computers.sort((a, b) => a.name.localeCompare(b.name, 'pl', { sensitivity: 'base' }));

            categoryAssignments.innerHTML = '';
            if (!computers.length) {
                const empty = document.createElement('p');
                empty.className = 'category-empty';
                empty.textContent = 'Brak komputerów do przypisania.';
                categoryAssignments.appendChild(empty);
                return;
            }

            computers.forEach((computer) => {
                const row = document.createElement('div');
                row.className = 'category-assignment';

                const label = document.createElement('span');
                label.className = 'category-assignment__label';
                label.textContent = computer.name;

                const select = document.createElement('select');
                select.className = 'category-assignment__select';
                select.setAttribute('data-category-select', '');
                select.setAttribute('data-app-id', computer.appId);
                populateCategorySelect(select, computer.categoryId);
                select.setAttribute('data-prev-value', select.value);

                row.appendChild(label);
                row.appendChild(select);
                categoryAssignments.appendChild(row);
            });
        };

        const refreshCategoryViews = () => {
            categoryItems = gatherCategoryItems();
            renderCategoriesList();
            renderAssignmentsList();
        };

        if (categoryCreateForm) {
            categoryCreateForm.addEventListener('submit', async (event) => {
                event.preventDefault();
                const value = (categoryCreateInput?.value || '').trim();
                if (!value) {
                    showCategoryStatus('Podaj nazwę kategorii.', 'error');
                    return;
                }
                try {
                    categoryCreateForm.classList.add('is-busy');
                    const response = await postCategoryAction('create', { name: value });
                    const category = response?.category;
                    if (category) {
                        ensureGroupForCategory(category, { expanded: true });
                    }
                    categoryCreateInput.value = '';
                    refreshCategoryViews();
                    showCategoryStatus('Dodano kategorię.', 'success');
                    applyFilters();
                } catch (error) {
                    showCategoryStatus(error?.message || 'Nie udało się dodać kategorii.', 'error');
                } finally {
                    categoryCreateForm.classList.remove('is-busy');
                }
            });
        }

        categoryList?.addEventListener('submit', async (event) => {
            const form = event.target.closest('[data-category-edit]');
            if (!form) {
                return;
            }
            event.preventDefault();
            const categoryId = Number.parseInt(form.dataset.categoryId || '', 10);
            const input = form.querySelector('[data-category-edit-input]');
            const name = (input?.value || '').trim();
            if (!name) {
                showCategoryStatus('Podaj nazwę kategorii.', 'error');
                return;
            }
            try {
                form.classList.add('is-busy');
                const response = await postCategoryAction('rename', {
                    category_id: categoryId,
                    name,
                });
                const category = response?.category;
                if (category) {
                    ensureGroupForCategory(category, { expanded: true });
                }
                refreshCategoryViews();
                showCategoryStatus('Zmieniono nazwę kategorii.', 'success');
                applyFilters();
            } catch (error) {
                showCategoryStatus(error?.message || 'Nie udało się zapisać kategorii.', 'error');
            } finally {
                form.classList.remove('is-busy');
            }
        });

        categoryList?.addEventListener('click', async (event) => {
            const button = event.target.closest('[data-category-delete]');
            if (!button) {
                return;
            }
            event.preventDefault();
            const form = button.closest('[data-category-edit]');
            if (!form || form.classList.contains('is-busy')) {
                return;
            }
            const categoryId = Number.parseInt(form.dataset.categoryId || '', 10);
            if (!categoryId) {
                showCategoryStatus('Nie można usunąć tej kategorii.', 'error');
                return;
            }
            const confirmed = window.confirm('Czy na pewno chcesz usunąć tę kategorię? Wszystkie komputery przypisane do tej kategorii zostaną przeniesione do "Bez kategorii".');
            if (!confirmed) {
                return;
            }
            try {
                form.classList.add('is-busy');
                button.disabled = true;
                const response = await postCategoryAction('delete', {
                    category_id: categoryId,
                });
                const deleted = response?.category;
                if (deleted) {
                    const key = deleted.key || (deleted.id ? `cat:${deleted.id}` : null);
                    if (key) {
                        const group = groupMap.get(key);
                        if (group && group.cards) {
                            const cards = Array.from(group.cards.querySelectorAll('.computer-card'));
                            cards.forEach((card) => {
                                moveCardToGroup(card, UNCATEGORIZED_KEY);
                            });
                        }
                        if (group?.element && group.element.parentElement) {
                            group.element.parentElement.removeChild(group.element);
                        }
                        groupMap.delete(key);
                        groupStateMap.delete(key);
                    }
                }
                categoryItems = gatherCategoryItems();
                refreshCategoryViews();
                applyFilters();
                showCategoryStatus('Usunięto kategorię.', 'success');
            } catch (error) {
                console.error('Nie można usunąć kategorii:', error);
                showCategoryStatus(error?.message || 'Nie udało się usunąć kategorii.', 'error');
            } finally {
                button.disabled = false;
                form.classList.remove('is-busy');
            }
        });

        categoryAssignments?.addEventListener('change', async (event) => {
            const select = event.target.closest('[data-category-select]');
            if (!select) {
                return;
            }
            const applicationId = select.getAttribute('data-app-id') || '';
            if (!applicationId) {
                return;
            }
            const previousValue = select.getAttribute('data-prev-value') || '';
            const value = select.value;
            const categoryId = value ? Number.parseInt(value, 10) : null;

            try {
                select.disabled = true;
                const response = await postCategoryAction('assign', {
                    application_id: applicationId,
                    category_id: categoryId,
                });
                const assignment = response?.assignment || {};
                if (assignment.category) {
                    ensureGroupForCategory(assignment.category, { expanded: true });
                } else if (assignment.category_id && assignment.category_name) {
                    ensureGroupForCategory({
                        id: assignment.category_id,
                        key: assignment.category_key || (assignment.category_id ? `cat:${assignment.category_id}` : UNCATEGORIZED_KEY),
                        name: assignment.category_name,
                        sort_order: assignment.category_sort_order ?? 0,
                    }, { expanded: true });
                }
                const targetKey = assignment.category_key || (categoryId ? `cat:${categoryId}` : UNCATEGORIZED_KEY);
                const card = cardMap.get(applicationId);
                if (card) {
                    moveCardToGroup(card, targetKey);
                }
                refreshCategoryViews();
                showCategoryStatus('Zapisano przypisanie komputera.', 'success');
                applyFilters();
            } catch (error) {
                console.error('Nie można zapisać przypisania kategorii:', error);
                showCategoryStatus(error?.message || 'Nie udało się zapisać przypisania.', 'error');
                select.value = previousValue;
            } finally {
                select.disabled = false;
            }
        });

        const setCategoryModalState = (open) => {
            if (!categoryModal) {
                return;
            }
            categoryModalOpen = open;
            if (open) {
                categoryModal.hidden = false;
                requestAnimationFrame(() => {
                    categoryModal.classList.add('is-open');
                });
                refreshCategoryViews();
                showCategoryStatus('', 'info');
            } else {
                categoryModal.classList.remove('is-open');
                window.setTimeout(() => {
                    if (!categoryModalOpen) {
                        categoryModal.hidden = true;
                    }
                }, 200);
            }
        };

        const openCategoryModal = () => {
            if (!categoryModal) {
                return;
            }
            setCategoryModalState(true);
            closeAccountMenu?.();
            const focusTarget = categoryCreateInput || categoryModal.querySelector('[data-category-edit-input]');
            if (focusTarget) {
                window.setTimeout(() => {
                    focusTarget.focus();
                }, 150);
            }
        };

        const closeCategoryModal = () => {
            setCategoryModalState(false);
        };

        if (categoryModal) {
            categoryModal.querySelectorAll('[data-category-modal-close]').forEach((element) => {
                element.addEventListener('click', (event) => {
                    event.preventDefault();
                    closeCategoryModal();
                });
            });
            categoryModal.addEventListener('click', (event) => {
                if (event.target === categoryModal) {
                    closeCategoryModal();
                }
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && categoryModalOpen) {
                    closeCategoryModal();
                }
            });
        }

        document.querySelectorAll('[data-category-modal-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.preventDefault();
                openCategoryModal();
            });
        });

        const RELATIVE_UPDATE_INTERVAL = 1_000;
        let relativeTimerId = null;
        const startRelativeClock = () => {
            if (relativeTimerId) {
                window.clearTimeout(relativeTimerId);
            }
            const tick = () => {
                updateRelativeElements();
                relativeTimerId = window.setTimeout(() => {
                    if (!document.hidden) {
                        tick();
                    } else {
                        relativeTimerId = null;
                    }
                }, RELATIVE_UPDATE_INTERVAL);
            };
            tick();
        };
        const stopRelativeClock = () => {
            if (relativeTimerId) {
                window.clearTimeout(relativeTimerId);
                relativeTimerId = null;
            }
        };
        updateRelativeElements();
        startRelativeClock();

        const updateSummary = (summary) => {
            if (!summary) {
                return;
            }
            document.querySelectorAll('[data-summary]').forEach((node) => {
                const key = node.getAttribute('data-summary');
                if (key && typeof summary[key] !== 'undefined') {
                    node.textContent = summary[key];
                }
            });
        };

        const updateCard = (card, computer) => {
            const status = computer.status || {};
            const location = computer.location || {};

            card.setAttribute('data-search', (computer.search_index || '').toLowerCase());

            const state = (status.state || 'unknown').toLowerCase();
            card.setAttribute('data-status', state);
            card.classList.remove('computer-card--online', 'computer-card--offline', 'computer-card--unknown');
            card.classList.add(`computer-card--${state}`);

            const dot = card.querySelector('[data-status-dot]');
            if (dot) {
                dot.className = `status-dot status-dot--${state}`;
            }

            const statusLabel = card.querySelector('[data-status-label]');
            if (statusLabel) {
                statusLabel.textContent = status.label || 'Brak danych';
            }

            const heartbeatWrap = card.querySelector('[data-heartbeat]');
            if (heartbeatWrap) {
                const heartbeatLocal = status.last_heartbeat_local || formatDateTime(status.last_heartbeat);
                const valueEl = ensureDataElement(heartbeatWrap, 'data-heartbeat-value');
                const diffEl = ensureDataElement(heartbeatWrap, 'data-heartbeat-diff', { className: 'muted' });
                const emptyEl = ensureDataElement(heartbeatWrap, 'data-heartbeat-empty', { className: 'muted' });

                if (heartbeatLocal) {
                    setText(valueEl, heartbeatLocal);
                    setVisible(valueEl, true);
                    setRelative(diffEl, status.last_heartbeat, { prefix: ' ', suffix: ' temu' });
                    setVisible(emptyEl, false);
                } else {
                    setVisible(valueEl, false);
                    setRelative(diffEl, null, { prefix: ' ', suffix: ' temu' });
                    setVisible(emptyEl, true);
                }
            }

            const displayName = card.querySelector('[data-display-name]');
            if (displayName && computer.display_name) {
                displayName.textContent = computer.display_name;
            }

            const hostname = card.querySelector('[data-hostname]');
            if (hostname) {
                if (computer.hostname) {
                    hostname.textContent = computer.hostname;
                    hostname.classList.remove('is-hidden');
                } else {
                    hostname.textContent = '';
                    hostname.classList.add('is-hidden');
                }
            }

            const locationWrap = card.querySelector('[data-location]');
            if (locationWrap) {
                const valueEl = ensureDataElement(locationWrap, 'data-location-value');
                const emptyEl = ensureDataElement(locationWrap, 'data-location-empty', { className: 'muted' });
                const coordsEl = ensureDataElement(locationWrap, 'data-location-coords', { className: 'muted' });

                if (location.label) {
                    setText(valueEl, location.label);
                    setVisible(valueEl, true);
                    setVisible(emptyEl, false);
                } else {
                    setVisible(valueEl, false);
                    setVisible(emptyEl, true);
                }

                if (location.latitude && location.longitude) {
                    setText(coordsEl, `${location.latitude}, ${location.longitude}`);
                    setVisible(coordsEl, true);
                } else {
                    setVisible(coordsEl, false);
                }
            }

            const updateMetaItem = (key, value) => {
                const wrapper = card.querySelector(`[data-meta-${key}]`);
                if (!wrapper) {
                    return;
                }
                const valueEl = wrapper.querySelector(`[data-meta-${key}-value]`);
                if (value) {
                    if (valueEl) {
                        setText(valueEl, value);
                    }
                    wrapper.classList.remove('is-hidden');
                } else {
                    if (valueEl) {
                        setText(valueEl, '');
                    }
                    wrapper.classList.add('is-hidden');
                }
            };

            const hardware = computer.hardware || {};
            const cpuValue = normalizeHardwareValue(hardware.cpu || computer.cpu_name || computer.cpu || null);
            const gpuValue = normalizeHardwareValue(hardware.gpu || computer.gpu_name || computer.gpu || null);
            updateMetaItem('cpu', cpuValue);
            updateMetaItem('gpu', gpuValue);

            if (Object.prototype.hasOwnProperty.call(computer, 'category_key') || Object.prototype.hasOwnProperty.call(computer, 'category_id')) {
                const categoryId = typeof computer.category_id === 'number' ? computer.category_id : null;
                const categoryKey = computer.category_key || (categoryId ? `cat:${categoryId}` : UNCATEGORIZED_KEY);
                const categoryName = computer.category_name || null;
                if (categoryId && categoryName) {
                    ensureGroupForCategory({
                        id: categoryId,
                        key: categoryKey,
                        name: categoryName,
                        sort_order: computer.category_sort_order ?? 0,
                    }, { expanded: true });
                }
                moveCardToGroup(card, categoryKey);
            }
        };

        const updateTimestamp = (generatedAt) => {
            const target = document.querySelector('[data-live-updated-at]');
            if (!target) {
                return;
            }
            const formatted = formatDateTime(generatedAt) || formatDateTime(new Date().toISOString());
            if (formatted) {
                target.textContent = formatted;
            }
            if (generatedAt) {
                target.setAttribute('data-live-updated-iso', generatedAt);
            } else {
                target.removeAttribute('data-live-updated-iso');
            }
        };

        const refreshDashboard = async () => {
            const refreshUrl = document.body.getAttribute('data-refresh-url');
            if (!refreshUrl) {
                return;
            }

            const refreshEndpoint = toAbsoluteUrl(refreshUrl);

            try {
                const separator = refreshEndpoint.includes('?') ? '&' : '?';
                const response = await fetch(`${refreshEndpoint}${separator}_=${Date.now()}`, {
                    headers: {
                        'Accept': 'application/json',
                    },
                    cache: 'no-store',
                    credentials: 'same-origin',
                });
                if (response.status === 401) {
                    window.location.href = toAbsoluteUrl('login.php');
                    return;
                }
                if (!response.ok) {
                    return;
                }

                const payload = await response.json();
                if (!payload || payload.success === false) {
                    return;
                }

                updateSummary(payload.summary);
                const computers = payload.computers || [];
                computers.forEach((computer) => {
                    const card = cardMap.get(computer.application_id);
                    if (card) {
                        updateCard(card, computer);
                    }
                });
                updateTimestamp(payload.generated_at);
                applyFilters();
                updateRelativeElements();
            } catch (error) {
                console.warn('Nie można odświeżyć listy komputerów:', error);
            }
        };

        let refreshTimerId = null;
        const scheduleRefresh = () => {
            if (refreshTimerId) {
                window.clearTimeout(refreshTimerId);
            }
            const run = async () => {
                await refreshDashboard();
                if (!document.hidden) {
                    refreshTimerId = window.setTimeout(run, REFRESH_INTERVAL);
                } else {
                    refreshTimerId = null;
                }
            };
            run();
        };
        const stopRefresh = () => {
            if (refreshTimerId) {
                window.clearTimeout(refreshTimerId);
                refreshTimerId = null;
            }
        };

        scheduleRefresh();

        const manualRefresh = async () => {
            stopRefresh();
            await refreshDashboard();
            scheduleRefresh();
        };

        document.querySelectorAll('[data-refresh-now]').forEach((button) => {
            button.addEventListener('click', () => {
                manualRefresh();
            });
        });

        const tokenManager = document.querySelector('[data-token-manager]');
        const addTokenUrl = document.body.getAttribute('data-add-token-url');
        if (tokenManager && addTokenUrl) {
            const addTokenEndpoint = toAbsoluteUrl(addTokenUrl);
            const form = tokenManager.querySelector('[data-token-form]');
            const input = tokenManager.querySelector('[data-token-input]');
            const status = tokenManager.querySelector('[data-token-status]');
            const setStatus = (message, type = 'info') => {
                if (!status) {
                    return;
                }
                status.textContent = message || '';
                status.classList.remove('is-success', 'is-error', 'is-info');
                status.classList.add(`is-${type}`);
                status.classList.toggle('is-hidden', !message);
            };

            const submitToken = async () => {
                const value = (input?.value || '').trim();
                if (!value) {
                    setStatus('Podaj token komputera.', 'error');
                    return;
                }

                try {
                    setStatus('Dodawanie tokenu...', 'info');
                    const response = await fetch(addTokenEndpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({
                            token: value,
                            csrf: currentCsrf,
                        }),
                    });

                    if (response.status === 401) {
                        window.location.href = toAbsoluteUrl('login.php');
                        return;
                    }

                    const payload = await response.json();
                    if (!response.ok || payload.success === false) {
                        const errorMessage = payload?.message || 'Nie udało się dodać tokenu.';
                        setStatus(errorMessage, 'error');
                        if (payload?.csrf) {
                            updateCsrfToken(payload.csrf);
                        }
                        return;
                    }

                    input.value = '';
                    updateCsrfToken(payload.csrf || '');
                    if (payload.granted) {
                        setStatus('Token dodany. Lista komputerów została zaktualizowana.', 'success');
                    } else {
                        setStatus('Token był już przypisany do Twojego konta.', 'info');
                    }
                    await manualRefresh();
                    closeTokenModal();
                } catch (error) {
                    console.error('Nie można dodać tokenu:', error);
                    setStatus('Wystąpił błąd podczas dodawania tokenu.', 'error');
                }
            };

            form?.addEventListener('submit', (event) => {
                event.preventDefault();
                submitToken();
            });

            const submitButton = tokenManager.querySelector('[data-token-submit]');
            submitButton?.addEventListener('click', (event) => {
                event.preventDefault();
                submitToken();
            });
        }

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                stopRelativeClock();
                stopRefresh();
            } else {
                updateRelativeElements();
                if (!relativeTimerId) {
                    startRelativeClock();
                }
                if (!refreshTimerId) {
                    scheduleRefresh();
                }
            }
        });
    });
})();
