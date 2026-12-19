/**
 * IPTV Dashboard — интерактивный выбор адреса с серверным геокодированием,
 * автодополнением (AbortController), перетаскиваемой меткой Leaflet и обратным геокодированием.
 */
(function (global) {
    'use strict';

    const DEFAULT_CENTER = [56.9496, 24.1052]; // Рига
    const DEFAULT_ZOOM = 11;

    function escapeHtml(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function isValidCoord(lat, lng) {
        if (lat === null || lng === null || lat === undefined || lng === undefined) {
            return false;
        }
        const sLat = String(lat).trim();
        const sLng = String(lng).trim();
        if (sLat === '' || sLng === '' || sLat.toLowerCase() === 'null' || sLng.toLowerCase() === 'null') {
            return false;
        }
        const nLat = Number(sLat);
        const nLng = Number(sLng);
        if (!Number.isFinite(nLat) || !Number.isFinite(nLng)) {
            return false;
        }
        if (Math.abs(nLat) < 0.000001 && Math.abs(nLng) < 0.000001) {
            return false;
        }
        return nLat >= -90 && nLat <= 90 && nLng >= -180 && nLng <= 180;
    }

    function createTileLayer() {
        return global.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
        });
    }

    /**
     * Виджет выбора адреса + интерактивная тёмная карта Leaflet.
     */
    class IptvAddressMapPicker {
        constructor(options) {
            this.geocodeUrl = options.geocodeUrl || '../api/geocode.php';
            this.csrfToken = options.csrfToken || '';
            this.addressInput = typeof options.addressInput === 'string'
                ? document.querySelector(options.addressInput)
                : options.addressInput;
            this.latInput = typeof options.latInput === 'string'
                ? document.querySelector(options.latInput)
                : options.latInput;
            this.lngInput = typeof options.lngInput === 'string'
                ? document.querySelector(options.lngInput)
                : options.lngInput;
            this.countrySelect = options.countrySelect
                ? (typeof options.countrySelect === 'string' ? document.querySelector(options.countrySelect) : options.countrySelect)
                : null;
            this.searchBtn = options.searchBtn
                ? (typeof options.searchBtn === 'string' ? document.querySelector(options.searchBtn) : options.searchBtn)
                : null;
            this.clearBtn = options.clearBtn
                ? (typeof options.clearBtn === 'string' ? document.querySelector(options.clearBtn) : options.clearBtn)
                : null;
            this.dropdown = typeof options.dropdown === 'string'
                ? document.querySelector(options.dropdown)
                : options.dropdown;
            this.statusEl = options.statusEl
                ? (typeof options.statusEl === 'string' ? document.querySelector(options.statusEl) : options.statusEl)
                : null;
            this.mapEl = typeof options.mapEl === 'string'
                ? document.querySelector(options.mapEl)
                : options.mapEl;

            this.map = null;
            this.marker = null;
            this.debounceTimer = null;
            this.searchController = null;
            this.reverseController = null;
            this.results = [];
            this.activeIndex = -1;
            this.verifiedAddress = '';

            if (!this.addressInput || !this.mapEl) {
                return;
            }

            this._initMap();
            this._bindEvents();

            if (this.latInput && this.lngInput && isValidCoord(this.latInput.value, this.lngInput.value)) {
                this.verifiedAddress = this.addressInput.value.trim();
                this._placeMarker(Number(this.latInput.value), Number(this.lngInput.value), 16, false);
                this._setStatus('verified', this._coordLabel(Number(this.latInput.value), Number(this.lngInput.value)));
            } else {
                this._clearCoords(false);
                this._setStatus('idle', 'Введите адрес и выберите подсказку или кликните точку на карте');
            }
        }

        _initMap() {
            if (!global.L) {
                this.mapEl.innerHTML = '<div style="padding:14px;color:#FCA5A5;background:rgba(248,113,113,0.14);border:1px solid rgba(248,113,113,0.32);border-radius:11px;">Не удалось загрузить библиотеку карты Leaflet.</div>';
                return;
            }
            this.mapEl.classList.add('geo-map-dark');
            this.map = global.L.map(this.mapEl, {
                center: DEFAULT_CENTER,
                zoom: DEFAULT_ZOOM,
                scrollWheelZoom: true,
            });
            createTileLayer().addTo(this.map);

            this.map.on('click', (e) => {
                this._handlePinMoved(e.latlng.lat, e.latlng.lng, true);
            });
        }

        _bindEvents() {
            this.addressInput.setAttribute('autocomplete', 'off');

            this.addressInput.addEventListener('input', () => {
                const current = this.addressInput.value.trim();
                // Защита от устаревших координат: сохраняем если пользователь лишь дописал квартиру/подъезд,
                // иначе сбрасываем старые координаты и предупреждаем
                if (this.latInput && this.lngInput && isValidCoord(this.latInput.value, this.lngInput.value)) {
                    const keepVerified = this.verifiedAddress !== '' &&
                        current.toLowerCase().startsWith(this.verifiedAddress.toLowerCase());
                    if (!keepVerified) {
                        this._clearCoords(false);
                        this._setStatus('warn', 'Адрес изменён — выберите подсказку, нажмите «Найти» или укажите точку на карте');
                    }
                }

                clearTimeout(this.debounceTimer);
                if (current.length < 3) {
                    this._hideDropdown();
                    return;
                }
                this.debounceTimer = setTimeout(() => {
                    this.searchAddress(current, false);
                }, 380);
            });

            this.addressInput.addEventListener('keydown', (e) => {
                if (!this.dropdown || this.dropdown.style.display === 'none' || this.results.length === 0) {
                    if (e.key === 'Enter' && e.target === this.addressInput) {
                        const hasCoords = this.latInput && this.lngInput && isValidCoord(this.latInput.value, this.lngInput.value);
                        if (!hasCoords && this.addressInput.value.trim().length >= 3) {
                            e.preventDefault();
                            this.searchAddress(this.addressInput.value.trim(), false);
                        }
                    }
                    return;
                }
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    this.activeIndex = (this.activeIndex + 1) % this.results.length;
                    this._highlightActive();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    this.activeIndex = (this.activeIndex - 1 + this.results.length) % this.results.length;
                    this._highlightActive();
                } else if (e.key === 'Enter') {
                    if (this.activeIndex >= 0 && this.results[this.activeIndex]) {
                        e.preventDefault();
                        this.selectCandidate(this.results[this.activeIndex]);
                    }
                } else if (e.key === 'Escape') {
                    this._hideDropdown();
                }
            });

            if (this.searchBtn) {
                this.searchBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    const q = this.addressInput.value.trim();
                    if (q.length < 2) {
                        this._setStatus('warn', 'Введите адрес для поиска (минимум 2 символа)');
                        this.addressInput.focus();
                        return;
                    }
                    this.searchAddress(q, true);
                });
            }

            if (this.clearBtn) {
                this.clearBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    this._clearCoords(true);
                    this._setStatus('idle', 'Точка сброшена. Выберите адрес из списка или кликните по карте.');
                });
            }

            if (this.countrySelect) {
                this.countrySelect.addEventListener('change', () => {
                    const q = this.addressInput.value.trim();
                    if (q.length >= 3) {
                        this.searchAddress(q, false);
                    }
                });
            }

            document.addEventListener('click', (e) => {
                if (!this.dropdown) return;
                if (e.target !== this.addressInput && !this.dropdown.contains(e.target) && e.target !== this.searchBtn) {
                    this._hideDropdown();
                }
            });
        }

        async searchAddress(query, autoSelectIfSingle) {
            if (this.searchController) {
                this.searchController.abort();
            }
            this.searchController = new AbortController();

            const country = this.countrySelect ? this.countrySelect.value : '';
            const params = new URLSearchParams({
                action: 'search',
                q: query,
                country: country,
                limit: '6',
            });

            this._setStatus('loading', 'Поиск адреса...');
            try {
                const res = await fetch(`${this.geocodeUrl}?${params.toString()}`, {
                    signal: this.searchController.signal,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-Token': this.csrfToken,
                    },
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    this._setStatus('error', data.error || 'Ошибка геокодирования');
                    this._hideDropdown();
                    return;
                }

                this.results = Array.isArray(data.results) ? data.results : [];
                this.activeIndex = -1;

                if (this.results.length === 0) {
                    this._renderEmptyDropdown();
                    this._setStatus('warn', 'Адрес не найден. Уточните город/улицу или кликните точку прямо на карте.');
                    return;
                }

                if (autoSelectIfSingle && this.results.length === 1) {
                    this.selectCandidate(this.results[0]);
                    return;
                }

                this._renderDropdown();
                this._setStatus('idle', `Найдено вариантов: ${this.results.length}. Выберите нужный адрес из списка.`);
            } catch (err) {
                if (err.name === 'AbortError') return;
                this._setStatus('error', 'Ошибка сети при поиске. Вы можете поставить точку на карте вручную.');
            }
        }

        _renderDropdown() {
            if (!this.dropdown) return;
            this.dropdown.innerHTML = '';
            this.results.forEach((item, idx) => {
                const row = document.createElement('button');
                row.type = 'button';
                row.className = 'geo-suggestion-item';
                row.dataset.index = String(idx);
                row.innerHTML =
                    `<div class="geo-suggestion-main">` +
                        `<span class="geo-suggestion-badge">${escapeHtml(item.type_label || 'Адрес')}</span>` +
                        `<span class="geo-suggestion-short">${escapeHtml(item.short_name || item.display_name)}</span>` +
                    `</div>` +
                    `<div class="geo-suggestion-full">${escapeHtml(item.display_name)}</div>`;
                row.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    this.selectCandidate(item);
                });
                this.dropdown.appendChild(row);
            });
            this.dropdown.style.display = 'block';
        }

        _renderEmptyDropdown() {
            if (!this.dropdown) return;
            this.dropdown.innerHTML = '<div class="geo-suggestion-empty">Совпадений не найдено. Уточните город или укажите точку на карте.</div>';
            this.dropdown.style.display = 'block';
        }

        _highlightActive() {
            if (!this.dropdown) return;
            const items = this.dropdown.querySelectorAll('.geo-suggestion-item');
            items.forEach((el, idx) => {
                el.classList.toggle('active', idx === this.activeIndex);
            });
        }

        _hideDropdown() {
            if (this.dropdown) {
                this.dropdown.style.display = 'none';
            }
            this.activeIndex = -1;
        }

        selectCandidate(item) {
            if (!item || !isValidCoord(item.lat, item.lng)) return;
            const chosenText = item.short_name || item.display_name;
            this.addressInput.value = chosenText;
            this.verifiedAddress = chosenText;
            this._setCoords(item.lat, item.lng);
            const zoom = item.has_house_number ? 17 : 15;
            this._placeMarker(item.lat, item.lng, zoom, true);
            this._hideDropdown();
            this._setStatus('verified', this._coordLabel(item.lat, item.lng));
        }

        _handlePinMoved(lat, lng, doReverse) {
            const rLat = Number(Number(lat).toFixed(7));
            const rLng = Number(Number(lng).toFixed(7));
            this._setCoords(rLat, rLng);
            this._placeMarker(rLat, rLng, Math.max(this.map ? this.map.getZoom() : 16, 15), false);
            this._hideDropdown();
            if (doReverse) {
                this._reverseGeocode(rLat, rLng);
            }
        }

        async _reverseGeocode(lat, lng) {
            if (this.reverseController) {
                this.reverseController.abort();
            }
            this.reverseController = new AbortController();

            this._setStatus('loading', `Определение адреса для ${lat.toFixed(6)}, ${lng.toFixed(6)}...`);
            try {
                const params = new URLSearchParams({
                    action: 'reverse',
                    lat: lat.toFixed(7),
                    lng: lng.toFixed(7),
                });
                const res = await fetch(`${this.geocodeUrl}?${params.toString()}`, {
                    signal: this.reverseController.signal,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-Token': this.csrfToken,
                    },
                });
                const data = await res.json();
                if (res.ok && data.ok && data.result) {
                    const addr = data.result.short_name || data.result.display_name;
                    if (addr) {
                        this.addressInput.value = addr;
                        this.verifiedAddress = addr;
                    }
                    this._setStatus('verified', this._coordLabel(lat, lng) + ' (уточнено по карте)');
                } else {
                    this._setStatus('verified', this._coordLabel(lat, lng) + ' (точка сохранена)');
                }
            } catch (err) {
                if (err.name === 'AbortError') return;
                this._setStatus('verified', this._coordLabel(lat, lng) + ' (точка сохранена)');
            }
        }

        _placeMarker(lat, lng, zoom, fly) {
            if (!this.map || !global.L) return;
            const latLng = [lat, lng];
            if (!this.marker) {
                this.marker = global.L.marker(latLng, { draggable: true }).addTo(this.map);
                this.marker.on('dragend', (ev) => {
                    const pos = ev.target.getLatLng();
                    this._handlePinMoved(pos.lat, pos.lng, true);
                });
            } else {
                this.marker.setLatLng(latLng);
            }
            if (fly) {
                this.map.flyTo(latLng, zoom || 16, { duration: 0.6 });
            } else {
                this.map.setView(latLng, zoom || this.map.getZoom());
            }
        }

        _setCoords(lat, lng) {
            if (this.latInput) this.latInput.value = Number(lat).toFixed(7);
            if (this.lngInput) this.lngInput.value = Number(lng).toFixed(7);
        }

        _clearCoords(removeMarker) {
            if (this.latInput) this.latInput.value = '';
            if (this.lngInput) this.lngInput.value = '';
            this.verifiedAddress = '';
            if (removeMarker && this.marker && this.map) {
                this.map.removeLayer(this.marker);
                this.marker = null;
            }
        }

        _coordLabel(lat, lng) {
            return `✓ Координаты: ${Number(lat).toFixed(6)}, ${Number(lng).toFixed(6)} (метку можно перетащить)`;
        }

        _setStatus(type, message) {
            if (!this.statusEl) return;
            this.statusEl.className = `geo-status geo-status--${type}`;
            this.statusEl.textContent = message;
        }

        setLocation(lat, lng, address) {
            this._hideDropdown();
            if (this.addressInput && address !== undefined) {
                this.addressInput.value = address || '';
            }
            if (isValidCoord(lat, lng)) {
                const nLat = Number(lat);
                const nLng = Number(lng);
                this.verifiedAddress = (address || '').trim();
                this._setCoords(nLat, nLng);
                this._placeMarker(nLat, nLng, 16, false);
                this._setStatus('verified', this._coordLabel(nLat, nLng));
            } else {
                this._clearCoords(true);
                if (this.map) {
                    this.map.setView(DEFAULT_CENTER, DEFAULT_ZOOM);
                }
                if (address && address.trim().length >= 3) {
                    this._setStatus('warn', 'Координаты ещё не сохранены. Нажмите «Найти на карте» или укажите точку вручную.');
                } else {
                    this._setStatus('idle', 'Введите адрес и выберите подсказку или кликните точку на карте');
                }
            }
            this.invalidate();
        }

        invalidate() {
            if (this.map) {
                setTimeout(() => {
                    this.map.invalidateSize();
                    if (this.marker) {
                        this.map.panTo(this.marker.getLatLng());
                    }
                }, 160);
            }
        }
    }

    /**
     * Облегчённый автокомплит (без отдельной мини-карты) для таблицы нераспознанных адресов в map.php.
     */
    class IptvAddressAutocomplete {
        constructor(options) {
            this.geocodeUrl = options.geocodeUrl || '../api/geocode.php';
            this.csrfToken = options.csrfToken || '';
            this.input = options.input;
            this.latInput = options.latInput;
            this.lngInput = options.lngInput;
            this.dropdown = options.dropdown;
            this.country = options.country || '';
            this.debounceTimer = null;
            this.controller = null;

            if (!this.input || !this.dropdown) return;
            this._bind();
        }

        _bind() {
            this.input.setAttribute('autocomplete', 'off');
            this.input.addEventListener('input', () => {
                if (this.latInput) this.latInput.value = '';
                if (this.lngInput) this.lngInput.value = '';
                clearTimeout(this.debounceTimer);
                const q = this.input.value.trim();
                if (q.length < 3) {
                    this.dropdown.style.display = 'none';
                    return;
                }
                this.debounceTimer = setTimeout(() => this.search(q), 380);
            });

            document.addEventListener('click', (e) => {
                if (e.target !== this.input && !this.dropdown.contains(e.target)) {
                    this.dropdown.style.display = 'none';
                }
            });
        }

        async search(query) {
            if (this.controller) this.controller.abort();
            this.controller = new AbortController();
            const params = new URLSearchParams({
                action: 'search',
                q: query,
                country: this.country,
                limit: '6',
            });
            try {
                const res = await fetch(`${this.geocodeUrl}?${params.toString()}`, {
                    signal: this.controller.signal,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-Token': this.csrfToken,
                    },
                });
                const data = await res.json();
                this.dropdown.innerHTML = '';
                if (res.ok && data.ok && Array.isArray(data.results) && data.results.length > 0) {
                    data.results.forEach((item) => {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'geo-suggestion-item';
                        btn.innerHTML =
                            `<div class="geo-suggestion-main">` +
                                `<span class="geo-suggestion-badge">${escapeHtml(item.type_label || 'Адрес')}</span>` +
                                `<span class="geo-suggestion-short">${escapeHtml(item.short_name || item.display_name)}</span>` +
                            `</div>` +
                            `<div class="geo-suggestion-full">${escapeHtml(item.display_name)}</div>`;
                        btn.addEventListener('mousedown', (e) => {
                            e.preventDefault();
                            this.input.value = item.short_name || item.display_name;
                            if (this.latInput) this.latInput.value = Number(item.lat).toFixed(7);
                            if (this.lngInput) this.lngInput.value = Number(item.lng).toFixed(7);
                            this.dropdown.style.display = 'none';
                        });
                        this.dropdown.appendChild(btn);
                    });
                    this.dropdown.style.display = 'block';
                } else {
                    this.dropdown.innerHTML = '<div class="geo-suggestion-empty">Совпадений не найдено</div>';
                    this.dropdown.style.display = 'block';
                }
            } catch (err) {
                if (err.name === 'AbortError') return;
            }
        }
    }

    global.IptvAddressMapPicker = IptvAddressMapPicker;
    global.IptvAddressAutocomplete = IptvAddressAutocomplete;
    global.iptvIsValidCoord = isValidCoord;
})(window);
