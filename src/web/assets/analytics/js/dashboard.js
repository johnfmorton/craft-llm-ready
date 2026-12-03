(function() {
    'use strict';

    var chart = null;
    var currentView = 'total';
    var currentData = null;
    var activeFilters = []; // Array of selected legend item names
    var filterType = null;  // 'bot' or 'type'

    // Color palette for stacked chart segments
    var COLORS = [
        { bg: 'rgba(225, 65, 60, 0.7)',  border: 'rgba(225, 65, 60, 1)' },
        { bg: 'rgba(52, 131, 210, 0.7)',  border: 'rgba(52, 131, 210, 1)' },
        { bg: 'rgba(81, 182, 105, 0.7)',  border: 'rgba(81, 182, 105, 1)' },
        { bg: 'rgba(245, 166, 35, 0.7)',  border: 'rgba(245, 166, 35, 1)' },
        { bg: 'rgba(144, 98, 196, 0.7)',  border: 'rgba(144, 98, 196, 1)' },
        { bg: 'rgba(42, 187, 187, 0.7)',  border: 'rgba(42, 187, 187, 1)' },
        { bg: 'rgba(232, 108, 64, 0.7)',  border: 'rgba(232, 108, 64, 1)' },
        { bg: 'rgba(165, 125, 86, 0.7)',  border: 'rgba(165, 125, 86, 1)' },
    ];

    var GRAY = { bg: 'rgba(200, 200, 200, 0.15)', border: 'rgba(200, 200, 200, 0.4)' };

    function initDashboard() {
        var chartCanvas = document.getElementById('requestsChart');
        if (!chartCanvas) return;

        currentData = JSON.parse(document.getElementById('chartData').textContent);
        renderChart();

        var toggleContainer = document.getElementById('chartViewToggle');
        if (toggleContainer) {
            toggleContainer.addEventListener('click', function(e) {
                var btn = e.target.closest('.chart-toggle-btn');
                if (!btn) return;
                var view = btn.getAttribute('data-view');
                if (view === currentView) return;

                currentView = view;
                clearFilters();
                toggleContainer.querySelectorAll('.chart-toggle-btn').forEach(function(b) {
                    b.classList.remove('active');
                });
                btn.classList.add('active');
                renderChart();
            });
        }

        var rangeSelect = document.getElementById('dateRange');
        var siteSelect = document.getElementById('siteSelect');

        if (rangeSelect) {
            rangeSelect.addEventListener('change', function() {
                clearFilters();
                fetchData();
            });
        }
        if (siteSelect) {
            siteSelect.addEventListener('change', function() {
                clearFilters();
                fetchData();
            });
        }

        var clearBtn = document.getElementById('clearFilter');
        if (clearBtn) {
            clearBtn.addEventListener('click', function() {
                clearFilters();
                restoreUnfilteredTables();
            });
        }
    }

    function clearFilters() {
        activeFilters = [];
        filterType = null;
        updateFilterIndicator();
    }

    function fetchData() {
        var range = document.getElementById('dateRange').value;
        var siteSelect = document.getElementById('siteSelect');
        var siteId = siteSelect ? siteSelect.value : '';

        var params = new URLSearchParams({ range: range });
        if (siteId) {
            params.set('siteId', siteId);
        }

        // Let Craft build the query string. When the CP runs without PATH_INFO
        // the action URL already carries a `?p=` param, so concatenating our
        // own '?' produced a second one and the request 404'd.
        fetch(Craft.getActionUrl('llm-ready/analytics/data', params.toString()), {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
        .then(function(response) { return response.json(); })
        .then(function(data) {
            currentData = data;
            updateDashboard(data);
        })
        .catch(function(err) {
            console.error('Failed to fetch analytics data:', err);
        });
    }

    function fetchFilteredTables() {
        var range = document.getElementById('dateRange').value;
        var siteSelect = document.getElementById('siteSelect');
        var siteId = siteSelect ? siteSelect.value : '';

        var params = new URLSearchParams({ range: range });
        if (siteId) {
            params.set('siteId', siteId);
        }

        if (filterType === 'bot') {
            params.set('botName', activeFilters.join(','));
        } else if (filterType === 'type') {
            params.set('requestType', activeFilters.join(','));
        }

        // Let Craft build the query string. When the CP runs without PATH_INFO
        // the action URL already carries a `?p=` param, so concatenating our
        // own '?' produced a second one and the request 404'd.
        fetch(Craft.getActionUrl('llm-ready/analytics/data', params.toString()), {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
        .then(function(response) { return response.json(); })
        .then(function(data) {
            // Update only tables and stats — chart stays as-is
            updateStats(data);
            updateBotTable(data.botBreakdown);
            updateTypeTable(data.requestTypeBreakdown);
            updatePagesTable(data.mostAccessedPages);
        })
        .catch(function(err) {
            console.error('Failed to fetch filtered data:', err);
        });
    }

    function restoreUnfilteredTables() {
        if (!currentData) return;
        updateStats(currentData);
        updateBotTable(currentData.botBreakdown);
        updateTypeTable(currentData.requestTypeBreakdown);
        updatePagesTable(currentData.mostAccessedPages);
        applyChartFilterStyles();
    }

    function updateDashboard(data) {
        updateStats(data);
        updateCloudFrontNotice(data);
        renderChart();
        updateBotTable(data.botBreakdown);
        updateTypeTable(data.requestTypeBreakdown);
        updatePagesTable(data.mostAccessedPages);
    }

    // The notice describes the whole date range, so it's refreshed with the
    // unfiltered data only and left alone while a legend filter is active.
    function updateCloudFrontNotice(data) {
        var el = document.getElementById('cloudfrontNotice');
        if (!el) return;

        var count = parseInt(data.cloudfrontRequests, 10) || 0;
        var countEl = document.getElementById('cloudfrontNoticeCount');
        if (countEl) {
            countEl.textContent = count.toLocaleString();
        }
        var nounEl = document.getElementById('cloudfrontNoticeNoun');
        if (nounEl) {
            nounEl.textContent = count === 1 ? 'request' : 'requests';
        }
        el.hidden = count === 0;
    }

    function updateStats(data) {
        var totalEl = document.getElementById('totalRequests');
        if (totalEl) {
            totalEl.textContent = data.totalRequests.toLocaleString();
        }
        var botsEl = document.getElementById('uniqueBots');
        if (botsEl) {
            botsEl.textContent = data.botBreakdown.length;
        }
        var typesEl = document.getElementById('contentTypes');
        if (typesEl) {
            typesEl.textContent = data.requestTypeBreakdown.length;
        }
    }

    function renderChart() {
        if (!currentData) return;
        var ctx = document.getElementById('requestsChart');
        if (!ctx) return;

        var chartConfig = buildChartConfig();

        if (chart) {
            chart.data = chartConfig.data;
            chart.options = chartConfig.options;
            chart.update();
        } else {
            chart = new Chart(ctx, chartConfig);
        }
    }

    function buildChartConfig() {
        if (currentView === 'total') {
            return buildTotalConfig();
        }

        var breakdownData = currentView === 'bot'
            ? currentData.requestsOverTimeByBot
            : currentData.requestsOverTimeByType;

        return buildStackedConfig(breakdownData);
    }

    function buildTotalConfig() {
        var labels = currentData.requestsOverTime.map(function(r) { return r.date; });
        var values = currentData.requestsOverTime.map(function(r) { return parseInt(r.count); });

        return {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Requests',
                    data: values,
                    backgroundColor: COLORS[0].bg,
                    borderColor: COLORS[0].border,
                    borderWidth: 1,
                    borderRadius: 3,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        stacked: false,
                        ticks: { precision: 0 },
                    },
                    x: {
                        stacked: false,
                        grid: { display: false },
                    },
                },
            },
        };
    }

    function buildStackedConfig(breakdownData) {
        // Collect all unique dates across all groups
        var dateSet = {};
        Object.keys(breakdownData).forEach(function(group) {
            breakdownData[group].forEach(function(row) {
                dateSet[row.date] = true;
            });
        });
        var labels = Object.keys(dateSet).sort();

        // Sort groups by total count descending so the largest is at the bottom
        var groups = Object.keys(breakdownData).sort(function(a, b) {
            var totalA = breakdownData[a].reduce(function(sum, r) { return sum + r.count; }, 0);
            var totalB = breakdownData[b].reduce(function(sum, r) { return sum + r.count; }, 0);
            return totalB - totalA;
        });

        var datasets = groups.map(function(group, i) {
            var countByDate = {};
            breakdownData[group].forEach(function(row) {
                countByDate[row.date] = row.count;
            });

            var color = COLORS[i % COLORS.length];
            var data = labels.map(function(date) { return countByDate[date] || 0; });
            var hasFilter = activeFilters.length > 0;
            var isSelected = !hasFilter || activeFilters.indexOf(group) > -1;

            return {
                label: group,
                data: isSelected ? data.slice() : data.map(function() { return 0; }),
                backgroundColor: isSelected ? (hasFilter ? color.border : color.bg) : GRAY.bg,
                borderColor: isSelected ? color.border : GRAY.border,
                _originalBg: color.bg,
                _originalBorder: color.border,
                _originalData: data,
                borderWidth: 1,
                borderRadius: 3,
            };
        });

        return {
            type: 'bar',
            data: {
                labels: labels,
                datasets: datasets,
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: true,
                        position: 'bottom',
                        onHover: function(event) {
                            event.native.target.style.cursor = 'pointer';
                        },
                        onLeave: function(event) {
                            event.native.target.style.cursor = 'default';
                        },
                        labels: {
                            usePointStyle: true,
                            pointStyle: 'rectRounded',
                            padding: 16,
                            font: { size: 11 },
                            generateLabels: function(chart) {
                                var datasets = chart.data.datasets;
                                return datasets.map(function(ds, i) {
                                    var isSelected = activeFilters.length === 0 || activeFilters.indexOf(ds.label) > -1;
                                    return {
                                        text: ds.label,
                                        fillStyle: isSelected ? ds._originalBg : GRAY.bg,
                                        strokeStyle: isSelected ? ds._originalBorder : GRAY.border,
                                        lineWidth: 1,
                                        hidden: false,
                                        datasetIndex: i,
                                        fontColor: isSelected ? '#3f4d5a' : 'rgba(150, 150, 150, 0.6)',
                                    };
                                });
                            },
                        },
                        onClick: function(e, legendItem) {
                            var clickedLabel = legendItem.text;
                            filterType = currentView;

                            var idx = activeFilters.indexOf(clickedLabel);
                            if (idx > -1) {
                                activeFilters.splice(idx, 1);
                            } else {
                                activeFilters.push(clickedLabel);
                            }

                            if (activeFilters.length === 0) {
                                filterType = null;
                            }

                            applyChartFilterStyles();
                            updateFilterIndicator();

                            if (activeFilters.length > 0) {
                                fetchFilteredTables();
                            } else {
                                restoreUnfilteredTables();
                            }
                        },
                    },
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        stacked: true,
                        ticks: { precision: 0 },
                    },
                    x: {
                        stacked: true,
                        grid: { display: false },
                    },
                },
            },
        };
    }

    function applyChartFilterStyles() {
        if (!chart || !chart.data || !chart.data.datasets) return;

        var hasFilter = activeFilters.length > 0;

        chart.data.datasets.forEach(function(ds) {
            var isSelected = !hasFilter || activeFilters.indexOf(ds.label) > -1;
            if (isSelected) {
                // Full opacity when actively filtered, normal when no filter
                ds.backgroundColor = hasFilter ? ds._originalBorder : ds._originalBg;
                ds.borderColor = ds._originalBorder;
                ds.data = ds._originalData.slice();
            } else {
                ds.backgroundColor = GRAY.bg;
                ds.borderColor = GRAY.border;
                ds.data = ds._originalData.map(function() { return 0; });
            }
        });

        chart.update();
    }

    function updateFilterIndicator() {
        var el = document.getElementById('activeFilter');
        var valueEl = document.getElementById('activeFilterValue');
        if (!el || !valueEl) return;

        if (activeFilters.length > 0) {
            valueEl.textContent = activeFilters.join(', ');
            el.style.display = '';
        } else {
            el.style.display = 'none';
        }
    }

    function clearElement(el) {
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    function createRow(cells) {
        var tr = document.createElement('tr');
        cells.forEach(function(cell) {
            var td = document.createElement('td');
            if (cell.element) {
                td.appendChild(cell.element);
            } else {
                td.textContent = cell.text || '';
            }
            if (cell.colspan) {
                td.setAttribute('colspan', cell.colspan);
                td.className = 'zilch';
            }
            tr.appendChild(td);
        });
        return tr;
    }

    function emptyRow(colspan, message) {
        return createRow([{ text: message || 'No data yet.', colspan: String(colspan) }]);
    }

    function updateBotTable(botBreakdown) {
        var tbody = document.getElementById('botTableBody');
        if (!tbody) return;
        clearElement(tbody);

        if (botBreakdown.length === 0) {
            tbody.appendChild(emptyRow(3));
            return;
        }

        botBreakdown.forEach(function(row) {
            var strong = document.createElement('strong');
            strong.textContent = row.botName;
            tbody.appendChild(createRow([
                { element: strong },
                { text: parseInt(row.count).toLocaleString() },
                { text: formatDate(row.lastSeen) },
            ]));
        });
    }

    function updateTypeTable(typeBreakdown) {
        var tbody = document.getElementById('typeTableBody');
        if (!tbody) return;
        clearElement(tbody);

        var total = typeBreakdown.reduce(function(sum, r) { return sum + parseInt(r.count); }, 0);

        if (typeBreakdown.length === 0) {
            tbody.appendChild(emptyRow(3));
            return;
        }

        typeBreakdown.forEach(function(row) {
            var pct = total > 0 ? Math.round((parseInt(row.count) / total) * 100) : 0;
            tbody.appendChild(createRow([
                { text: row.requestType },
                { text: parseInt(row.count).toLocaleString() },
                { text: pct + '%' },
            ]));
        });
    }

    function updatePagesTable(pages) {
        var tbody = document.getElementById('pagesTableBody');
        if (!tbody) return;
        clearElement(tbody);

        if (pages.length === 0) {
            tbody.appendChild(emptyRow(3));
            return;
        }

        var baseUrl = JSON.parse(document.getElementById('siteBaseUrl').textContent);

        pages.forEach(function(row) {
            var container = document.createElement('span');
            var mdLink = document.createElement('a');
            if (row.requestPath === '__home__') {
                mdLink.href = baseUrl;
                mdLink.textContent = 'Homepage';
            } else if (row.requestPath === 'llms.txt') {
                mdLink.href = baseUrl + row.requestPath;
                mdLink.textContent = row.requestPath;
            } else {
                mdLink.href = baseUrl + row.requestPath + '.md';
                mdLink.textContent = row.requestPath;
            }
            mdLink.target = '_blank';
            mdLink.rel = 'noopener';
            container.appendChild(mdLink);

            if (row.cpEditUrl) {
                var editLink = document.createElement('a');
                editLink.href = row.cpEditUrl;
                editLink.target = '_blank';
                editLink.rel = 'noopener';
                editLink.title = 'Edit entry';
                editLink.className = 'light';
                editLink.style.marginLeft = '4px';
                editLink.textContent = '\u270E';
                container.appendChild(editLink);
            }

            tbody.appendChild(createRow([
                { element: container },
                { text: row.requestType },
                { text: parseInt(row.count).toLocaleString() },
            ]));
        });
    }

    function formatDate(dateStr) {
        if (!dateStr) return '\u2014';
        var d = new Date(dateStr);
        return d.toLocaleDateString() + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    // Craft 5 renders the dashboard markup on the server, before this script
    // runs. Craft 6's control panel is an Inertia app: the page HTML arrives
    // as JSON and is mounted (and can be re-mounted) after registered asset
    // scripts have executed, so the canvas may not exist yet, and the one
    // we drew on may be replaced. Initialize for each new canvas that appears.
    var boundCanvas = null;

    function bindIfNeeded() {
        var canvas = document.getElementById('requestsChart');
        if (!canvas || canvas === boundCanvas) return;
        boundCanvas = canvas;
        if (chart) {
            chart.destroy();
            chart = null;
        }
        currentView = 'total';
        activeFilters = [];
        filterType = null;
        initDashboard();
    }

    function boot() {
        bindIfNeeded();
        new MutationObserver(bindIfNeeded)
            .observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
