// ==========================================================================
// Общие обработчики админ-панели
// ==========================================================================
document.addEventListener('DOMContentLoaded', function() {
    // Валидация форм
    const forms = document.querySelectorAll('form');
    forms.forEach(form => {
        form.addEventListener('submit', function(e) {
            const requiredFields = form.querySelectorAll('[required]');
            let isValid = true;

            requiredFields.forEach(field => {
                if (!field.value.trim()) {
                    isValid = false;
                    field.classList.add('error');
                } else {
                    field.classList.remove('error');
                }
            });

            if (!isValid) {
                e.preventDefault();
                alert('Пожалуйста, заполните все обязательные поля');
            }
        });
    });

    // Обработка загрузки файлов
    const fileInputs = document.querySelectorAll('input[type="file"]');
    fileInputs.forEach(input => {
        input.addEventListener('change', function() {
            const fileName = this.files[0]?.name;
            const fileLabel = this.nextElementSibling;
            if (fileLabel) {
                fileLabel.textContent = fileName || 'Выберите файл';
            }
        });
    });

    // Инициализация графиков и карточек квартального налога на дашборде
    if (window.DashboardCharts) {
        window.DashboardCharts.initFromPage();
    }
    initQuarterTaxCards();
});

// Функции для работы с датами
function formatDate(date) {
    return date.toISOString().split('T')[0];
}

function calculateDaysLeft(endDate) {
    const now = new Date();
    const end = new Date(endDate);
    const diff = end - now;
    return Math.ceil(diff / (1000 * 60 * 60 * 24));
}

// Обновление статусов хостинга
function updateHostingStatuses() {
    const hostingRows = document.querySelectorAll('.hosting-row');
    hostingRows.forEach(row => {
        const endDate = row.dataset.endDate;
        const daysLeft = calculateDaysLeft(endDate);
        const statusCell = row.querySelector('.days-left');

        if (daysLeft < 0) {
            row.classList.add('expired');
        } else if (daysLeft < 30) {
            row.classList.add('warning');
        }

        if (statusCell) {
            statusCell.textContent = `${daysLeft} дней`;
        }
    });
}

// Функции для модальных окон
function showModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) {
        modal.style.display = 'block';

        // Закрытие по клику вне модального окна
        modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                modal.style.display = 'none';
            }
        });

        // Закрытие по Escape
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                modal.style.display = 'none';
            }
        });
    }
}

// Обработка AJAX запросов
async function makeRequest(url, data) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(data)
        });

        if (!response.ok) {
            throw new Error(`HTTP error! status: ${response.status}`);
        }

        return await response.json();
    } catch (error) {
        console.error('Error:', error);
        alert('Произошла ошибка при выполнении запроса');
        return null;
    }
}

// Функции для работы со счетами
async function markAsPaid(invoiceId) {
    if (confirm('Отметить счет как оплаченный?')) {
        const result = await makeRequest('ajax/mark_paid.php', { invoice_id: invoiceId });
        if (result?.success) {
            location.reload();
        }
    }
}

async function createHostingInvoice(hostingId) {
    const result = await makeRequest('ajax/create_hosting_invoice.php', {
        hosting_id: hostingId
    });

    if (result?.success) {
        alert('Счет успешно создан');
    } else {
        alert('Произошла ошибка при создании счета');
    }
}

// ==========================================================================
// Карточки оплаты налога по кварталам (без конфликта имен с markAsPaid)
// ==========================================================================
function setQuarterCardPaidState(cardId, isPaid) {
    const card = document.querySelector(`[data-quarter-card="${cardId}"]`);
    const checkbox = document.getElementById('checkbox_' + cardId);
    if (!card || !checkbox) {
        return;
    }
    checkbox.checked = isPaid;
    card.classList.toggle('is-paid', isPaid);
    try {
        if (isPaid) {
            localStorage.setItem('pnl_quarter_paid_' + cardId, 'true');
        } else {
            localStorage.removeItem('pnl_quarter_paid_' + cardId);
        }
    } catch (err) {
        // Игнорируем ограничения localStorage в приватном режиме
    }
}

function initQuarterTaxCards() {
    const checkboxes = document.querySelectorAll('.quarter-checkbox[data-quarter-id]');
    if (!checkboxes.length) {
        return;
    }

    checkboxes.forEach(checkbox => {
        const cardId = checkbox.dataset.quarterId;
        let saved = false;
        try {
            saved = localStorage.getItem('pnl_quarter_paid_' + cardId) === 'true'
                || localStorage.getItem('paid_' + cardId) === 'true';
        } catch (err) {
            saved = false;
        }
        if (saved) {
            setQuarterCardPaidState(cardId, true);
        }

        checkbox.addEventListener('change', function() {
            setQuarterCardPaidState(cardId, this.checked);
        });
    });
}

// ==========================================================================
// Темные люксовые glassmorphism-графики дашборда (Chart.js 4.x)
// ==========================================================================
(function(global) {
    'use strict';

    const PALETTE = {
        teal: '#2DD4BF',
        tealGlow: 'rgba(45, 212, 191, 0.52)',
        tealTop: 'rgba(45, 212, 191, 0.30)',
        tealBottom: 'rgba(45, 212, 191, 0.00)',
        tealBarTop: 'rgba(45, 212, 191, 0.94)',
        tealBarBottom: 'rgba(20, 184, 166, 0.38)',

        blue: '#3B82F6',
        blueTop: 'rgba(59, 130, 246, 0.24)',
        blueBottom: 'rgba(59, 130, 246, 0.00)',

        gold: '#EAB308',
        goldWarm: '#F2B94B',
        goldTop: 'rgba(234, 179, 8, 0.26)',
        goldBottom: 'rgba(234, 179, 8, 0.00)',
        goldBarTop: 'rgba(231, 201, 138, 0.94)',
        goldBarBottom: 'rgba(212, 175, 106, 0.40)',

        emerald: '#34D399',
        emeraldGlow: 'rgba(52, 211, 153, 0.45)',

        coral: '#F87171',
        coralTop: 'rgba(248, 113, 113, 0.88)',
        coralBottom: 'rgba(248, 113, 113, 0.30)',

        textPrimary: '#F8FAFC',
        textSecondary: '#94A3B8',
        textMuted: '#64748B',
        grid: 'rgba(255, 255, 255, 0.06)',
        ringBorder: 'rgba(10, 19, 29, 0.92)',
        emptyRing: 'rgba(255, 255, 255, 0.09)'
    };

    const FONT_FAMILY = '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Inter", sans-serif';
    const instances = {};

    function formatCurrency(value, currency = '€') {
        const num = Number.isFinite(Number(value)) ? Number(value) : 0;
        const formatted = new Intl.NumberFormat('ru-RU', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }).format(num);
        return `${formatted} ${currency}`;
    }

    function formatCompactCurrency(value, currency = '€') {
        const num = Number.isFinite(Number(value)) ? Number(value) : 0;
        if (Math.abs(num) >= 1000000) {
            return `${(num / 1000000).toFixed(1).replace('.', ',')} млн ${currency}`;
        }
        if (Math.abs(num) >= 1000) {
            return `${(num / 1000).toFixed(1).replace('.', ',')} тыс. ${currency}`;
        }
        return `${Math.round(num)} ${currency}`;
    }

    function createVerticalGradient(ctx, chartArea, topColor, bottomColor) {
        if (!chartArea) {
            return topColor;
        }
        const gradient = ctx.createLinearGradient(0, chartArea.top, 0, chartArea.bottom);
        gradient.addColorStop(0, topColor);
        gradient.addColorStop(1, bottomColor);
        return gradient;
    }

    function destroyChart(key) {
        if (instances[key]) {
            instances[key].destroy();
            delete instances[key];
        }
    }

    // Плагин: мягкое бирюзовое свечение главного сплайна
    const splineGlowPlugin = {
        id: 'pnlSplineGlow',
        beforeDatasetDraw(chart, args) {
            const ds = chart.data.datasets[args.index];
            if (!ds || !ds.pnlGlowColor) {
                return;
            }
            const ctx = chart.ctx;
            ctx.save();
            ctx.shadowColor = ds.pnlGlowColor;
            ctx.shadowBlur = 14;
            ctx.shadowOffsetX = 0;
            ctx.shadowOffsetY = 2;
        },
        afterDatasetDraw(chart, args) {
            const ds = chart.data.datasets[args.index];
            if (!ds || !ds.pnlGlowColor) {
                return;
            }
            chart.ctx.restore();
        }
    };

    // Плагин: бирюзовая вертикальная направляющая при наведении
    const verticalHoverLinePlugin = {
        id: 'pnlVerticalHoverLine',
        afterDatasetsDraw(chart) {
            if (chart.config.type !== 'line') {
                return;
            }
            const active = chart.tooltip?.getActiveElements?.() || [];
            if (!active.length) {
                return;
            }
            const x = active[0].element.x;
            const { top, bottom } = chart.chartArea;
            const ctx = chart.ctx;

            ctx.save();
            ctx.beginPath();
            ctx.setLineDash([4, 4]);
            ctx.lineWidth = 1;
            ctx.strokeStyle = 'rgba(45, 212, 191, 0.38)';
            ctx.moveTo(x, top);
            ctx.lineTo(x, bottom);
            ctx.stroke();
            ctx.restore();
        }
    };

    // Плагин: центральный KPI текст внутри кольцевого графика (Doughnut)
    const centerTextPlugin = {
        id: 'pnlDoughnutCenter',
        afterDraw(chart, args, pluginOptions) {
            if (!pluginOptions || !pluginOptions.enabled) {
                return;
            }
            const { ctx, chartArea } = chart;
            if (!chartArea) {
                return;
            }
            const centerX = (chartArea.left + chartArea.right) / 2;
            const centerY = (chartArea.top + chartArea.bottom) / 2;

            const currency = pluginOptions.currency || '€';
            const isEmpty = Boolean(pluginOptions.isEmpty);
            let total = 0;

            if (!isEmpty) {
                const dataset = chart.data.datasets[0];
                if (dataset && Array.isArray(dataset.data)) {
                    dataset.data.forEach((val, idx) => {
                        if (chart.getDataVisibility(idx)) {
                            total += Number(val) || 0;
                        }
                    });
                }
            }

            ctx.save();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';

            ctx.font = `600 11px ${FONT_FAMILY}`;
            ctx.fillStyle = PALETTE.textSecondary;
            ctx.fillText(pluginOptions.subtitle || 'Итого доход', centerX, centerY - 12);

            ctx.font = `700 18px ${FONT_FAMILY}`;
            ctx.fillStyle = PALETTE.textPrimary;
            ctx.fillText(formatCurrency(total, currency), centerX, centerY + 11);

            ctx.restore();
        }
    };

    function showChartFallbacks(message) {
        document.querySelectorAll('.chart-canvas-wrap').forEach(wrap => {
            const canvas = wrap.querySelector('canvas');
            const fallback = wrap.querySelector('.chart-fallback');
            if (canvas) {
                canvas.style.display = 'none';
            }
            if (fallback) {
                fallback.textContent = message;
                fallback.style.display = 'flex';
            }
        });
    }

    function applyGlobalChartDefaults() {
        Chart.defaults.font.family = FONT_FAMILY;
        Chart.defaults.font.size = 12;
        Chart.defaults.color = PALETTE.textSecondary;
        Chart.defaults.borderColor = PALETTE.grid;

        Chart.defaults.plugins.tooltip.backgroundColor = 'rgba(8, 16, 26, 0.95)';
        Chart.defaults.plugins.tooltip.titleColor = PALETTE.textPrimary;
        Chart.defaults.plugins.tooltip.bodyColor = '#CBD5E1';
        Chart.defaults.plugins.tooltip.footerColor = PALETTE.teal;
        Chart.defaults.plugins.tooltip.borderColor = 'rgba(45, 212, 191, 0.28)';
        Chart.defaults.plugins.tooltip.borderWidth = 1;
        Chart.defaults.plugins.tooltip.padding = 13;
        Chart.defaults.plugins.tooltip.cornerRadius = 12;
        Chart.defaults.plugins.tooltip.displayColors = true;
        Chart.defaults.plugins.tooltip.boxPadding = 6;
    }

    // 1. Row 2 Hero: Динамика доходов (Smooth Spline Area с бирюзовым свечением)
    function renderRevenueTrendChart(data) {
        const canvas = document.getElementById('revenueTrendChart');
        if (!canvas) {
            return;
        }
        destroyChart('revenueTrend');

        const currency = data.currency || '€';
        const labels = data.months || [];
        const invoicesSeries = data.monthly?.invoices || [];
        const subscriptionsSeries = data.monthly?.subscriptions || [];
        const visitsSeries = data.monthly?.engineer_visits || [];

        // Совокупный тренд (главная светящаяся бирюзовая линия) + разбивка по источникам
        const totalSeries = labels.map((_, i) =>
            Number(((Number(invoicesSeries[i]) || 0)
                + (Number(subscriptionsSeries[i]) || 0)
                + (Number(visitsSeries[i]) || 0)).toFixed(2))
        );

        instances.revenueTrend = new Chart(canvas, {
            type: 'line',
            plugins: [splineGlowPlugin, verticalHoverLinePlugin],
            data: {
                labels,
                datasets: [
                    {
                        label: 'Общий доход',
                        data: totalSeries,
                        borderColor: PALETTE.teal,
                        pnlGlowColor: PALETTE.tealGlow,
                        borderWidth: 3,
                        tension: 0.42,
                        fill: true,
                        backgroundColor(context) {
                            const { ctx, chartArea } = context.chart;
                            return createVerticalGradient(ctx, chartArea, PALETTE.tealTop, PALETTE.tealBottom);
                        },
                        pointRadius: 3.5,
                        pointHoverRadius: 7,
                        pointBackgroundColor: '#ECFEFF',
                        pointBorderColor: PALETTE.teal,
                        pointBorderWidth: 2.5,
                        pointHoverBackgroundColor: '#FFFFFF',
                        pointHoverBorderColor: PALETTE.teal,
                        pointHoverBorderWidth: 3
                    },
                    {
                        label: 'Счета (чистый доход)',
                        data: invoicesSeries,
                        borderColor: PALETTE.blue,
                        borderWidth: 2,
                        tension: 0.42,
                        fill: true,
                        backgroundColor(context) {
                            const { ctx, chartArea } = context.chart;
                            return createVerticalGradient(ctx, chartArea, PALETTE.blueTop, PALETTE.blueBottom);
                        },
                        pointRadius: 2.5,
                        pointHoverRadius: 5.5,
                        pointBackgroundColor: '#DBEAFE',
                        pointBorderColor: PALETTE.blue,
                        pointBorderWidth: 2
                    },
                    {
                        label: 'Подписки TV',
                        data: subscriptionsSeries,
                        borderColor: PALETTE.emerald,
                        borderWidth: 2,
                        borderDash: [5, 4],
                        tension: 0.42,
                        fill: false,
                        pointRadius: 2.5,
                        pointHoverRadius: 5.5,
                        pointBackgroundColor: '#ECFDF5',
                        pointBorderColor: PALETTE.emerald,
                        pointBorderWidth: 2
                    },
                    {
                        label: 'Выезды инженера / исправления',
                        data: visitsSeries,
                        borderColor: PALETTE.goldWarm,
                        borderWidth: 2.2,
                        tension: 0.42,
                        fill: true,
                        backgroundColor(context) {
                            const { ctx, chartArea } = context.chart;
                            return createVerticalGradient(ctx, chartArea, PALETTE.goldTop, PALETTE.goldBottom);
                        },
                        pointRadius: 3,
                        pointHoverRadius: 6,
                        pointBackgroundColor: '#FEF9C3',
                        pointBorderColor: PALETTE.gold,
                        pointBorderWidth: 2
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: {
                            color: PALETTE.textSecondary,
                            usePointStyle: true,
                            pointStyle: 'circle',
                            boxWidth: 8,
                            boxHeight: 8,
                            padding: 16,
                            font: { weight: '600', size: 12 }
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label(ctx) {
                                return ` ${ctx.dataset.label}: ${formatCurrency(ctx.parsed.y, currency)}`;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        border: { display: false },
                        ticks: { color: PALETTE.textSecondary, font: { weight: '500' } }
                    },
                    y: {
                        beginAtZero: true,
                        border: { display: false, dash: [4, 5] },
                        grid: {
                            color: PALETTE.grid,
                            drawTicks: false
                        },
                        ticks: {
                            color: PALETTE.textSecondary,
                            padding: 10,
                            callback(value) {
                                return formatCompactCurrency(value, currency);
                            }
                        }
                    }
                }
            }
        });
    }

    // 2. Row 3 Right: Структура доходов (Thick Segmented Donut + Center KPI + Dot Legend)
    function renderRevenueMixChart(data) {
        const canvas = document.getElementById('revenueMixChart');
        const legendContainer = document.getElementById('revenueMixLegend');
        if (!canvas) {
            return;
        }
        destroyChart('revenueMix');

        const currency = data.currency || '€';
        const mix = data.mix || {};
        const items = [
            { label: 'Подписки TV', value: Number(mix.subscriptions) || 0, color: PALETTE.teal },
            { label: 'Счета клиентов', value: Number(mix.invoices) || 0, color: PALETTE.blue },
            { label: 'Выезды инженера / исправления', value: Number(mix.engineer_visits) || 0, color: PALETTE.gold }
        ];

        if ((Number(mix.hosting) || 0) > 0) {
            items.push({ label: 'Хостинг', value: Number(mix.hosting) || 0, color: PALETTE.emerald });
        }

        const total = items.reduce((sum, item) => sum + item.value, 0);
        const isEmpty = total <= 0;

        const chart = new Chart(canvas, {
            type: 'doughnut',
            plugins: [centerTextPlugin],
            data: {
                labels: isEmpty ? ['Нет данных'] : items.map(i => i.label),
                datasets: [{
                    data: isEmpty ? [1] : items.map(i => i.value),
                    backgroundColor: isEmpty ? [PALETTE.emptyRing] : items.map(i => i.color),
                    borderColor: PALETTE.ringBorder,
                    borderWidth: isEmpty ? 0 : 3.5,
                    hoverOffset: isEmpty ? 0 : 7,
                    borderRadius: isEmpty ? 0 : 5
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                plugins: {
                    legend: { display: false },
                    pnlDoughnutCenter: {
                        enabled: true,
                        isEmpty,
                        currency,
                        subtitle: 'Общий доход'
                    },
                    tooltip: {
                        enabled: !isEmpty,
                        callbacks: {
                            label(ctx) {
                                const val = Number(ctx.parsed) || 0;
                                const pct = total > 0 ? ((val / total) * 100).toFixed(1).replace('.', ',') : '0,0';
                                return ` ${ctx.label}: ${formatCurrency(val, currency)} (${pct}%)`;
                            }
                        }
                    }
                }
            }
        });

        instances.revenueMix = chart;

        if (legendContainer) {
            legendContainer.innerHTML = '';
            items.forEach((item, index) => {
                const pct = total > 0 ? ((item.value / total) * 100).toFixed(1).replace('.', ',') : '0,0';
                const li = document.createElement('li');
                li.className = 'chart-legend-item';
                li.setAttribute('role', 'button');
                li.setAttribute('tabindex', '0');

                const left = document.createElement('div');
                left.className = 'chart-legend-left';

                const dot = document.createElement('span');
                dot.className = 'chart-legend-dot';
                dot.style.backgroundColor = item.color;
                dot.style.color = item.color;

                const name = document.createElement('span');
                name.className = 'chart-legend-name';
                name.textContent = item.label;

                left.appendChild(dot);
                left.appendChild(name);

                const right = document.createElement('div');
                right.className = 'chart-legend-right';

                const amount = document.createElement('span');
                amount.className = 'chart-legend-amount';
                amount.textContent = formatCurrency(item.value, currency);

                const badge = document.createElement('span');
                badge.className = 'chart-legend-pct';
                badge.textContent = `${pct}%`;

                right.appendChild(amount);
                right.appendChild(badge);

                li.appendChild(left);
                li.appendChild(right);

                if (!isEmpty) {
                    const toggleSlice = () => {
                        chart.toggleDataVisibility(index);
                        chart.update();
                        li.classList.toggle('is-hidden', !chart.getDataVisibility(index));
                    };
                    li.addEventListener('click', toggleSlice);
                    li.addEventListener('keydown', e => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            toggleSlice();
                        }
                    });
                }

                legendContainer.appendChild(li);
            });
        }
    }

    // 3. Row 3 Left: Подписки TV vs Платные выезды инженера (Grouped / Stacked Rounded Bars)
    function renderTvVsVisitsChart(data) {
        const canvas = document.getElementById('tvVsVisitsChart');
        if (!canvas) {
            return;
        }
        destroyChart('tvVsVisits');

        const currency = data.currency || '€';
        const labels = data.months || [];
        const subscriptionsSeries = data.monthly?.subscriptions || [];
        const visitsSeries = data.monthly?.engineer_visits || [];

        const chart = new Chart(canvas, {
            type: 'bar',
            data: {
                labels,
                datasets: [
                    {
                        label: 'Подписки TV',
                        data: subscriptionsSeries,
                        backgroundColor(context) {
                            const { ctx, chartArea } = context.chart;
                            return createVerticalGradient(ctx, chartArea, PALETTE.tealBarTop, PALETTE.tealBarBottom);
                        },
                        hoverBackgroundColor: PALETTE.teal,
                        borderRadius: 8,
                        borderSkipped: false,
                        maxBarThickness: 22
                    },
                    {
                        label: 'Платные выезды инженера',
                        data: visitsSeries,
                        backgroundColor(context) {
                            const { ctx, chartArea } = context.chart;
                            return createVerticalGradient(ctx, chartArea, PALETTE.goldBarTop, PALETTE.goldBarBottom);
                        },
                        hoverBackgroundColor: PALETTE.goldWarm,
                        borderRadius: 8,
                        borderSkipped: false,
                        maxBarThickness: 22
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'start',
                        labels: {
                            color: PALETTE.textSecondary,
                            usePointStyle: true,
                            pointStyle: 'rectRounded',
                            boxWidth: 10,
                            boxHeight: 10,
                            padding: 14,
                            font: { weight: '600', size: 12 }
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label(ctx) {
                                return ` ${ctx.dataset.label}: ${formatCurrency(ctx.parsed.y, currency)}`;
                            },
                            footer(items) {
                                const sum = items.reduce((acc, item) => acc + (Number(item.parsed.y) || 0), 0);
                                return `Итого TV-направление: ${formatCurrency(sum, currency)}`;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        stacked: false,
                        grid: { display: false },
                        border: { display: false },
                        ticks: { color: PALETTE.textSecondary }
                    },
                    y: {
                        stacked: false,
                        beginAtZero: true,
                        border: { display: false, dash: [4, 5] },
                        grid: { color: PALETTE.grid, drawTicks: false },
                        ticks: {
                            color: PALETTE.textSecondary,
                            padding: 10,
                            callback(value) {
                                return formatCompactCurrency(value, currency);
                            }
                        }
                    }
                }
            }
        });

        instances.tvVsVisits = chart;

        const toggleButtons = document.querySelectorAll('[data-tv-chart-mode]');
        toggleButtons.forEach(btn => {
            btn.addEventListener('click', function() {
                const stacked = this.dataset.tvChartMode === 'stacked';
                toggleButtons.forEach(b => b.classList.toggle('is-active', b === this));
                chart.options.scales.x.stacked = stacked;
                chart.options.scales.y.stacked = stacked;
                chart.update();
            });
        });
    }

    // 4. Row 4 Left: Квартальные налоги и доходы (Combo Bar + Glowing Emerald Line)
    function renderQuarterlyTaxChart(data) {
        const canvas = document.getElementById('quarterlyTaxChart');
        if (!canvas) {
            return;
        }
        destroyChart('quarterlyTax');

        const currency = data.currency || '€';
        const labels = data.quarters?.labels || ['1 кв.', '2 кв.', '3 кв.', '4 кв.'];
        const taxes = data.quarters?.taxes || [0, 0, 0, 0];
        const income = data.quarters?.income || [0, 0, 0, 0];

        instances.quarterlyTax = new Chart(canvas, {
            type: 'bar',
            plugins: [splineGlowPlugin],
            data: {
                labels,
                datasets: [
                    {
                        type: 'bar',
                        label: 'Налог за квартал',
                        data: taxes,
                        backgroundColor(context) {
                            const { ctx, chartArea } = context.chart;
                            return createVerticalGradient(ctx, chartArea, PALETTE.coralTop, PALETTE.coralBottom);
                        },
                        hoverBackgroundColor: PALETTE.coral,
                        borderRadius: 9,
                        borderSkipped: false,
                        maxBarThickness: 40,
                        order: 2
                    },
                    {
                        type: 'line',
                        label: 'Чистый доход (счета)',
                        data: income,
                        borderColor: PALETTE.emerald,
                        pnlGlowColor: PALETTE.emeraldGlow,
                        backgroundColor: PALETTE.emerald,
                        borderWidth: 2.5,
                        tension: 0.38,
                        pointRadius: 4.5,
                        pointHoverRadius: 7,
                        pointBackgroundColor: '#ECFDF5',
                        pointBorderColor: PALETTE.emerald,
                        pointBorderWidth: 2.5,
                        order: 1
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'start',
                        labels: {
                            color: PALETTE.textSecondary,
                            usePointStyle: true,
                            boxWidth: 10,
                            boxHeight: 10,
                            padding: 14,
                            font: { weight: '600', size: 12 }
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label(ctx) {
                                return ` ${ctx.dataset.label}: ${formatCurrency(ctx.parsed.y, currency)}`;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        border: { display: false },
                        ticks: { color: PALETTE.textSecondary }
                    },
                    y: {
                        beginAtZero: true,
                        border: { display: false, dash: [4, 5] },
                        grid: { color: PALETTE.grid, drawTicks: false },
                        ticks: {
                            color: PALETTE.textSecondary,
                            padding: 10,
                            callback(value) {
                                return formatCompactCurrency(value, currency);
                            }
                        }
                    }
                }
            }
        });
    }

    function init(data) {
        if (!data) {
            return;
        }
        if (typeof global.Chart === 'undefined') {
            showChartFallbacks('Не удалось загрузить библиотеку графиков Chart.js. Проверьте подключение к интернету.');
            return;
        }

        applyGlobalChartDefaults();
        renderRevenueTrendChart(data);
        renderRevenueMixChart(data);
        renderTvVsVisitsChart(data);
        renderQuarterlyTaxChart(data);
    }

    function initFromPage() {
        const dataEl = document.getElementById('dashboard-chart-data');
        if (!dataEl) {
            return;
        }
        try {
            const parsed = JSON.parse(dataEl.textContent || '{}');
            init(parsed);
        } catch (err) {
            console.error('Ошибка разбора данных графиков дашборда:', err);
            showChartFallbacks('Ошибка подготовки данных для графиков.');
        }
    }

    global.DashboardCharts = {
        init,
        initFromPage,
        formatCurrency
    };
})(window);
