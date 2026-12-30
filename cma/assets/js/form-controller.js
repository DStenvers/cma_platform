/**
 * CMA Form Controller
 *
 * Manages form interactions via AJAX:
 * - List data loading and rendering
 * - Record loading and form population
 * - Form submission
 * - Subform handling
 * - Loading animations
 */

// Guard against double-execution (can happen when loaded via both bundle and lazy-loader)
// Check CMA.FormController (the exported reference) to avoid TDZ error with class declaration
if (window.CMA && window.CMA.FormController) {
    (window.cmaLog || console).warn('[form-controller.js] Already loaded (CMA.FormController exists), skipping re-execution');
}

// CMA_DEBUG and cmaLog are now defined in cma-utils.js (loaded first)
// This guard ensures backwards compatibility if cma-utils.js hasn't loaded
if (typeof CMA_DEBUG === 'undefined') {
    var CMA_DEBUG = false;
    var cmaLog = { log: function(){}, warn: function(){}, error: console.error };
}

// =============================================================================
// UTILITY MODULES
// Defined inline; the typeof-guard lets a page-provided window.X win if a
// page ever pre-loads its own implementation
// =============================================================================

// cmaApiError - API error handler
if (typeof window.cmaApiError === 'undefined') {
    var cmaApiError = {
        extractPhpError: function(html) {
            return window.cmaErrorParser ? window.cmaErrorParser.extract(html) : null;
        },
        handleResponse: async function(response, context = 'API call') {
            if (!response.ok) {
                const contentType = response.headers.get('content-type') || '';
                if (contentType.includes('application/json')) {
                    try {
                        const errorData = await response.json();
                        const error = new Error(errorData.error || `HTTP ${response.status}`);
                        error.statusCode = response.status;
                        error.errorType = errorData.errorType;
                        error.debug = errorData.debug;
                        throw error;
                    } catch (parseError) {
                        if (parseError.statusCode) throw parseError;
                        throw new Error(`${context}: HTTP ${response.status} ${response.statusText}`);
                    }
                } else {
                    let responseText = '';
                    try { responseText = await response.text(); } catch (e) { responseText = '[Response body unreadable]'; }
                    const phpError = this.extractPhpError(responseText);
                    if (phpError) {
                        const error = new Error(phpError.message);
                        error.statusCode = response.status;
                        error.errorType = phpError.type;
                        error.debug = { file: phpError.file, line: phpError.line };
                        throw error;
                    }
                    const error = new Error(`${context}: HTTP ${response.status} ${response.statusText}`);
                    error.statusCode = response.status;
                    error.responseText = responseText;
                    throw error;
                }
            }
            const contentType = response.headers.get('content-type') || '';
            if (!contentType.includes('application/json')) {
                let responseText = '';
                try { responseText = await response.text(); } catch (e) { responseText = '[Response body unreadable]'; }
                const phpError = this.extractPhpError(responseText);
                if (phpError) {
                    const error = new Error(phpError.message);
                    error.statusCode = 200;
                    error.errorType = phpError.type;
                    error.debug = { file: phpError.file, line: phpError.line };
                    throw error;
                }
                const error = new Error(`${context}: Server returned non-JSON response`);
                error.responseText = responseText;
                throw error;
            }
            return response.json();
        },
        formatError: function(error) {
            let message = error.message || 'Onbekende fout';
            if (CMA_DEBUG && error.debug) {
                const debug = error.debug;
                let details = [];
                if (debug.file) {
                    const shortFile = debug.file.split(/[\/\\]/).slice(-3).join('/');
                    details.push(`Bestand: ${shortFile}:${debug.line || '?'}`);
                }
                if (debug.diagnostics && debug.diagnostics.likelyCauses && debug.diagnostics.likelyCauses.length > 0) {
                    details.push('Mogelijke oorzaak: ' + debug.diagnostics.likelyCauses[0]);
                }
                if (details.length > 0) message += '\n\n' + details.join('\n');
            }
            return message;
        },
        showError: function(error, context = '') {
            const formattedMessage = this.formatError(error);
            cmaLog.error(`[API Error] ${context}:`, error.message);
            if (error.debug) cmaLog.error('Debug info:', error.debug);
            if (error.responseText) cmaLog.error('Response text (first 500 chars):', error.responseText.substring(0, 500));
            libToast.error(formattedMessage);
            return formattedMessage;
        }
    };
} else {
    var cmaApiError = window.cmaApiError;
}

// cmaPerf - Performance monitoring
if (typeof window.cmaPerf === 'undefined') {
    var cmaPerf = (function() {
    // Storage for timers, counters, and metrics
    var timers = {};
    var counters = {};
    var gauges = {};
    var measurements = [];
    // Use CMA_CONSOLE_LOGGING (respects user preference cookie) instead of just CMA_DEBUG
    var enabled = typeof window.CMA_CONSOLE_LOGGING !== 'undefined' ? window.CMA_CONSOLE_LOGGING : CMA_DEBUG;

    // Performance color coding for console
    var colors = {
        fast: 'color: #28a745; font-weight: bold',      // < 100ms
        medium: 'color: #ffc107; font-weight: bold',    // 100-500ms
        slow: 'color: #dc3545; font-weight: bold',      // > 500ms
        label: 'color: #6c757d',
        value: 'color: #007bff; font-weight: bold',
        header: 'color: #fff; background: #343a40; padding: 2px 6px; border-radius: 3px',
        subheader: 'color: #495057; font-weight: bold; border-bottom: 1px solid #dee2e6'
    };

    function getSpeedColor(ms) {
        if (ms < 100) return colors.fast;
        if (ms < 500) return colors.medium;
        return colors.slow;
    }

    function formatMs(ms) {
        if (ms < 1) return ms.toFixed(3) + 'ms';
        if (ms < 1000) return ms.toFixed(1) + 'ms';
        return (ms / 1000).toFixed(2) + 's';
    }

    function getTimestamp() {
        return performance.now();
    }

    /**
     * Check if server-side performance logging is enabled via cookie
     * @returns {boolean}
     */
    function isServerLoggingEnabled() {
        return CMA.utils.getCookie('cma_perf_logging') === 'J';
    }

    return {
        /**
         * Check if performance monitoring is enabled
         */
        isEnabled: function() {
            return enabled;
        },

        /**
         * Enable/disable performance monitoring
         */
        setEnabled: function(value) {
            enabled = !!value;
            if (window.CMA_CONSOLE_LOGGING) {
                console.log('%c[CMA Perf] ' + (enabled ? 'Enabled' : 'Disabled'), colors.header);
            }
        },

        /**
         * Start a named timer
         * @param {string} label - Timer name
         * @param {object} meta - Optional metadata to attach
         */
        start: function(label, meta) {
            if (!enabled) return;
            timers[label] = {
                start: getTimestamp(),
                meta: meta || {}
            };
        },

        /**
         * End a named timer and log the duration
         * @param {string} label - Timer name
         * @param {object} extraMeta - Additional metadata to merge
         * @returns {number} Duration in milliseconds
         */
        end: function(label, extraMeta) {
            if (!enabled) return 0;
            var timer = timers[label];
            if (!timer) {
                cmaLog.warn('[CMA Perf] Timer not found:', label);
                return 0;
            }

            var duration = getTimestamp() - timer.start;
            var meta = Object.assign({}, timer.meta, extraMeta || {});

            // Store measurement
            measurements.push({
                label: label,
                duration: duration,
                meta: meta,
                timestamp: Date.now()
            });

            // Log with color coding
            var metaStr = Object.keys(meta).length > 0
                ? ' ' + JSON.stringify(meta)
                : '';
            console.log(
                '%c[Perf] %c' + label + '%c ' + formatMs(duration) + metaStr,
                colors.label,
                getSpeedColor(duration),
                colors.label
            );

            delete timers[label];
            return duration;
        },

        /**
         * Create a performance mark (uses Performance API)
         * @param {string} name - Mark name
         */
        mark: function(name) {
            if (!enabled) return;
            try {
                performance.mark('cma_' + name);
            } catch (e) {
                // Fallback for older browsers
                timers['mark_' + name] = { start: getTimestamp() };
            }
        },

        /**
         * Measure between two marks
         * @param {string} name - Measurement name
         * @param {string} startMark - Start mark name
         * @param {string} endMark - End mark name
         */
        measure: function(name, startMark, endMark) {
            if (!enabled) return;
            try {
                performance.measure('cma_' + name, 'cma_' + startMark, 'cma_' + endMark);
                var entries = performance.getEntriesByName('cma_' + name, 'measure');
                if (entries.length > 0) {
                    var duration = entries[entries.length - 1].duration;
                    console.log(
                        '%c[Perf] %c' + name + '%c ' + formatMs(duration),
                        colors.label,
                        getSpeedColor(duration),
                        colors.label
                    );
                }
            } catch (e) {
                // Fallback
                var start = timers['mark_' + startMark];
                var end = timers['mark_' + endMark];
                if (start && end) {
                    console.log('[Perf] ' + name + ': ' + formatMs(end.start - start.start));
                }
            }
        },

        /**
         * Increment a counter
         * @param {string} name - Counter name
         * @param {number} amount - Amount to increment (default 1)
         */
        count: function(name, amount) {
            if (!enabled) return;
            counters[name] = (counters[name] || 0) + (amount || 1);
        },

        /**
         * Set a gauge value
         * @param {string} name - Gauge name
         * @param {number} value - Value to set
         */
        gauge: function(name, value) {
            if (!enabled) return;
            gauges[name] = value;
        },

        /**
         * Log a group of related timing data
         * @param {string} groupName - Group name
         * @param {object} timings - Object with timing values in ms
         */
        group: function(groupName, timings) {
            if (!enabled) return;
            console.groupCollapsed('%c[Perf] ' + groupName, colors.header);
            for (var key in timings) {
                if (timings.hasOwnProperty(key)) {
                    var value = timings[key];
                    if (typeof value === 'number') {
                        console.log(
                            '%c  ' + key + ': %c' + formatMs(value),
                            colors.label,
                            getSpeedColor(value)
                        );
                    } else {
                        console.log('%c  ' + key + ': %c' + value, colors.label, colors.value);
                    }
                }
            }
            console.groupEnd();
        },

        /**
         * Log server timing from API response
         * @param {string} endpoint - API endpoint name
         * @param {object} timing - Server timing object
         */
        serverTiming: function(endpoint, timing) {
            if (!enabled || !timing) return;
            console.groupCollapsed('%c[Server] ' + endpoint, colors.header);
            if (timing.total !== undefined) {
                console.log('%c  Total: %c' + formatMs(timing.total), colors.label, getSpeedColor(timing.total));
            }
            if (timing.query !== undefined) {
                console.log('%c  Query: %c' + formatMs(timing.query), colors.label, getSpeedColor(timing.query));
            }
            if (timing.render !== undefined) {
                console.log('%c  Render: %c' + formatMs(timing.render), colors.label, getSpeedColor(timing.render));
            }
            if (timing.rows !== undefined) {
                console.log('%c  Rows: %c' + timing.rows, colors.label, colors.value);
            }
            if (timing.sql) {
                console.log('%c  SQL: %c' + timing.sql, colors.label, 'color: #6c757d; font-style: italic');
            }
            for (var key in timing) {
                if (!['total', 'query', 'render', 'rows', 'sql'].includes(key)) {
                    console.log('%c  ' + key + ': %c' + timing[key], colors.label, colors.value);
                }
            }
            console.groupEnd();
        },

        /**
         * Show summary of all collected metrics
         */
        summary: function() {
            console.log('%c═══════════════════════════════════════════════════════', colors.header);
            console.log('%c CMA Performance Summary', colors.header);
            console.log('%c═══════════════════════════════════════════════════════', colors.header);

            // Measurements summary
            if (measurements.length > 0) {
                console.log('%c\n📊 Recent Timings (' + measurements.length + ' measurements)', colors.subheader);

                // Group by label and calculate averages
                var byLabel = {};
                measurements.forEach(function(m) {
                    if (!byLabel[m.label]) {
                        byLabel[m.label] = { count: 0, total: 0, min: Infinity, max: 0 };
                    }
                    byLabel[m.label].count++;
                    byLabel[m.label].total += m.duration;
                    byLabel[m.label].min = Math.min(byLabel[m.label].min, m.duration);
                    byLabel[m.label].max = Math.max(byLabel[m.label].max, m.duration);
                });

                // Sort by total time descending
                var sorted = Object.keys(byLabel).sort(function(a, b) {
                    return byLabel[b].total - byLabel[a].total;
                });

                sorted.forEach(function(label) {
                    var stats = byLabel[label];
                    var avg = stats.total / stats.count;
                    console.log(
                        '%c  ' + label + ': %c' + formatMs(avg) + ' avg' +
                        '%c (min: ' + formatMs(stats.min) + ', max: ' + formatMs(stats.max) + ', count: ' + stats.count + ')',
                        colors.label,
                        getSpeedColor(avg),
                        colors.label
                    );
                });
            }

            // Counters
            if (Object.keys(counters).length > 0) {
                console.log('%c\n🔢 Counters', colors.subheader);
                for (var name in counters) {
                    console.log('%c  ' + name + ': %c' + counters[name], colors.label, colors.value);
                }
            }

            // Gauges
            if (Object.keys(gauges).length > 0) {
                console.log('%c\n📈 Gauges', colors.subheader);
                for (var name in gauges) {
                    console.log('%c  ' + name + ': %c' + gauges[name], colors.label, colors.value);
                }
            }

            // Active timers (possible leaks)
            var activeTimers = Object.keys(timers);
            if (activeTimers.length > 0) {
                console.log('%c\n⚠️ Active Timers (not ended)', 'color: #ffc107; font-weight: bold');
                activeTimers.forEach(function(label) {
                    var elapsed = getTimestamp() - timers[label].start;
                    console.log('%c  ' + label + ': %c' + formatMs(elapsed) + ' (running)', colors.label, colors.slow);
                });
            }

            console.log('%c\n═══════════════════════════════════════════════════════', colors.header);
        },

        /**
         * Clear all collected metrics
         */
        clear: function() {
            timers = {};
            counters = {};
            gauges = {};
            measurements = [];
            if (window.CMA_CONSOLE_LOGGING) {
                console.log('%c[CMA Perf] Metrics cleared', colors.header);
            }
        },

        /**
         * Get raw measurements data
         */
        getData: function() {
            return {
                measurements: measurements.slice(),
                counters: Object.assign({}, counters),
                gauges: Object.assign({}, gauges)
            };
        },

        /**
         * Send performance data to server for file logging
         * @param {boolean} clearAfterSend - Whether to clear metrics after sending
         * @returns {Promise} - Resolves when data is sent
         */
        sendToServer: function(clearAfterSend) {
            // Check if server-side logging is enabled
            if (!isServerLoggingEnabled()) {
                if (window.CMA_CONSOLE_LOGGING) {
                    console.log('%c[CMA Perf] Server logging disabled (enable in Preferences)', colors.label);
                }
                return Promise.resolve();
            }

            if (measurements.length === 0 && Object.keys(counters).length === 0 && Object.keys(gauges).length === 0) {
                if (window.CMA_CONSOLE_LOGGING) {
                    console.log('%c[CMA Perf] No data to send', colors.label);
                }
                return Promise.resolve();
            }

            var data = this.getData();
            data.page = window.location.pathname;
            data.timestamp = Date.now();
            data.userAgent = navigator.userAgent;

            var formData = new FormData();
            formData.append('action', 'logPerformance');
            formData.append('data', JSON.stringify(data));

            var self = this;
            return fetch('/cma/form_api.php', {
                method: 'POST',
                body: formData
            }).then(function(response) {
                if (response.ok) {
                    if (window.CMA_CONSOLE_LOGGING) {
                        console.log('%c[CMA Perf] Data sent to server (' + measurements.length + ' measurements)', colors.header);
                    }
                    if (clearAfterSend) {
                        self.clear();
                    }
                } else {
                    cmaLog.warn('[CMA Perf] Failed to send data:', response.status);
                }
                return response;
            }).catch(function(err) {
                cmaLog.warn('[CMA Perf] Error sending data:', err);
            });
        },

        /**
         * Auto-send performance data before page unload
         * Call this to enable automatic logging
         */
        enableAutoLog: function() {
            var self = this;
            window.addEventListener('beforeunload', function() {
                // Check if server-side logging is enabled
                if (!isServerLoggingEnabled()) {
                    return;
                }

                // Use sendBeacon for reliable delivery during unload
                if (navigator.sendBeacon && measurements.length > 0) {
                    var data = self.getData();
                    data.page = window.location.pathname;
                    data.timestamp = Date.now();
                    data.userAgent = navigator.userAgent;

                    var formData = new FormData();
                    formData.append('action', 'logPerformance');
                    formData.append('data', JSON.stringify(data));
                    navigator.sendBeacon('/cma/form_api.php', formData);
                }
            });
            if (window.CMA_CONSOLE_LOGGING) {
                console.log('%c[CMA Perf] Auto-logging enabled (sends on page unload)', colors.header);
            }
        }
    };
})();
} else {
    var cmaPerf = window.cmaPerf;
}

// cmaComboCache - Combo options cache
if (typeof window.cmaComboCache === 'undefined') {
    var cmaComboCache = (function() {
    var CACHE_PREFIX = 'cma_combo_';
    var CACHE_TTL = 5 * 60 * 1000; // 5 minutes in milliseconds
    var CACHE_VERSION_KEY = 'cma_combo_version';
    var CACHE_VERSION = '5'; // Increment to invalidate all caches

    /**
     * Check if sessionStorage is available
     */
    function isAvailable() {
        try {
            var test = '__cma_test__';
            sessionStorage.setItem(test, test);
            sessionStorage.removeItem(test);
            return true;
        } catch (e) {
            return false;
        }
    }

    /**
     * Clear all combo caches (internal function)
     */
    function clearCache() {
        if (!isAvailable()) return;

        var keysToRemove = [];
        for (var i = 0; i < sessionStorage.length; i++) {
            var key = sessionStorage.key(i);
            if (key && key.indexOf(CACHE_PREFIX) === 0) {
                keysToRemove.push(key);
            }
        }

        keysToRemove.forEach(function(key) {
            sessionStorage.removeItem(key);
        });

        // cmaLog.log('[ComboCache] Cleared all caches (' + keysToRemove.length + ' entries)');
    }

    /**
     * Check and clear cache if version changed
     */
    function checkVersion() {
        if (!isAvailable()) return;
        var storedVersion = sessionStorage.getItem(CACHE_VERSION_KEY);
        if (storedVersion !== CACHE_VERSION) {
            clearCache();
            sessionStorage.setItem(CACHE_VERSION_KEY, CACHE_VERSION);
        }
    }

    // Check version on load
    checkVersion();

    return {
        /**
         * Build cache key
         * @param {string} formId - Form ID
         * @param {string} field - Field name
         * @param {string|null} recordId - Optional record ID for record-dependent combos
         */
        buildKey: function(formId, field, recordId) {
            var key = CACHE_PREFIX + formId + '_' + field;
            if (recordId) {
                key += '_' + recordId;
            }
            return key;
        },

        /**
         * Get cached combo data
         * @param {string} formId - Form ID
         * @param {string} field - Field name
         * @param {string|null} recordId - Optional record ID for record-dependent combos
         * @returns {Array|null} - Cached options or null if not found/expired
         */
        get: function(formId, field, recordId) {
            if (!isAvailable()) return null;

            var key = this.buildKey(formId, field, recordId);
            try {
                var cached = sessionStorage.getItem(key);
                if (!cached) return null;

                var data = JSON.parse(cached);
                if (Date.now() > data.expires) {
                    sessionStorage.removeItem(key);
                    return null;
                }

                // cmaLog.log('[ComboCache] HIT:', field, recordId ? '(record:' + recordId + ')' : '');
                return data.options;
            } catch (e) {
                return null;
            }
        },

        /**
         * Get cached data for multiple fields
         * @param {string} formId - Form ID
         * @param {Array} fields - Array of field names
         * @param {string|null} recordId - Optional record ID for record-dependent combos
         * @returns {Object} - { cached: {fieldName: options}, uncached: [fieldName] }
         */
        getMultiple: function(formId, fields, recordId) {
            var result = { cached: {}, uncached: [] };

            for (var i = 0; i < fields.length; i++) {
                var field = fields[i];
                var options = this.get(formId, field, recordId);
                if (options !== null) {
                    result.cached[field] = options;
                } else {
                    result.uncached.push(field);
                }
            }

            if (Object.keys(result.cached).length > 0) {
                // cmaLog.log('[ComboCache] Batch hit:', Object.keys(result.cached).length, 'cached,', result.uncached.length, 'uncached');
            }

            return result;
        },

        /**
         * Store combo data in cache
         * @param {string} formId - Form ID
         * @param {string} field - Field name
         * @param {Array} options - Options array
         * @param {string|null} recordId - Optional record ID for record-dependent combos
         */
        set: function(formId, field, options, recordId) {
            if (!isAvailable()) return;
            // Never cache an empty list. The API answers with options:[] when a
            // combo still needs a search term (requires_search) or a record
            // context (requires_context), and form combos and search-panel combos
            // share this key: one cached [] blanked every combo for that field for
            // the next five minutes. An empty list is cheap to fetch again anyway.
            if (!Array.isArray(options) || options.length === 0) return;

            var key = this.buildKey(formId, field, recordId);
            try {
                var data = {
                    options: options,
                    expires: Date.now() + CACHE_TTL
                };
                sessionStorage.setItem(key, JSON.stringify(data));
                // cmaLog.log('[ComboCache] SET:', field, '(' + options.length + ' options)', recordId ? '(record:' + recordId + ')' : '');
            } catch (e) {
                // Storage full - clear old entries
                this.cleanup();
            }
        },

        /**
         * Store multiple combo data at once
         * @param {string} formId - Form ID
         * @param {Object} combos - { fieldName: options[] }
         * @param {string|null} recordId - Optional record ID for record-dependent combos
         */
        setMultiple: function(formId, combos, recordId) {
            for (var field in combos) {
                if (combos.hasOwnProperty(field)) {
                    this.set(formId, field, combos[field], recordId);
                }
            }
        },

        /**
         * Invalidate cache for a specific form
         * @param {string} formId - Form ID
         */
        invalidateForm: function(formId) {
            if (!isAvailable()) return;

            var prefix = CACHE_PREFIX + formId + '_';
            var keysToRemove = [];

            for (var i = 0; i < sessionStorage.length; i++) {
                var key = sessionStorage.key(i);
                if (key && key.indexOf(prefix) === 0) {
                    keysToRemove.push(key);
                }
            }

            keysToRemove.forEach(function(key) {
                sessionStorage.removeItem(key);
            });

            // cmaLog.log('[ComboCache] Invalidated form:', formId, '(' + keysToRemove.length + ' entries)');
        },

        /**
         * Clear all combo caches
         */
        clear: clearCache,

        /**
         * Remove expired entries to free up space
         */
        cleanup: function() {
            if (!isAvailable()) return;

            var now = Date.now();
            var keysToRemove = [];

            for (var i = 0; i < sessionStorage.length; i++) {
                var key = sessionStorage.key(i);
                if (key && key.indexOf(CACHE_PREFIX) === 0) {
                    try {
                        var data = JSON.parse(sessionStorage.getItem(key));
                        if (now > data.expires) {
                            keysToRemove.push(key);
                        }
                    } catch (e) {
                        keysToRemove.push(key);
                    }
                }
            }

            keysToRemove.forEach(function(key) {
                sessionStorage.removeItem(key);
            });

            if (keysToRemove.length > 0) {
                // cmaLog.log('[ComboCache] Cleanup removed', keysToRemove.length, 'expired entries');
            }
        },

        /**
         * Get cache statistics
         */
        stats: function() {
            if (!isAvailable()) return { entries: 0, size: 0 };

            var entries = 0;
            var size = 0;

            for (var i = 0; i < sessionStorage.length; i++) {
                var key = sessionStorage.key(i);
                if (key && key.indexOf(CACHE_PREFIX) === 0) {
                    entries++;
                    size += sessionStorage.getItem(key).length;
                }
            }

            return {
                entries: entries,
                size: Math.round(size / 1024) + 'KB'
            };
        }
    };
})();
} else {
    var cmaComboCache = window.cmaComboCache;
}

// cmaRequestCoalescer - Prevents duplicate in-flight requests
if (typeof window.cmaRequestCoalescer === 'undefined') {
    var cmaRequestCoalescer = (function() {
    // Map of URL -> { promise, timestamp }
    var inFlight = new Map();
    var MAX_AGE = 5000; // Max time to keep a coalesced request (5 seconds)

    return {
        /**
         * Fetch with request coalescing
         * @param {string} url - URL to fetch
         * @param {object} options - Fetch options (optional)
         * @returns {Promise<{response: Response, data: any}>} - Response with parsed data
         */
        fetch: function(url, options) {
            var key = url + (options ? JSON.stringify(options) : '');

            // Check if we have an in-flight request for this URL
            var existing = inFlight.get(key);
            if (existing && (Date.now() - existing.timestamp) < MAX_AGE) {
                // cmaLog.log('[Coalescer] Reusing in-flight request:', url.substring(0, 60));
                cmaPerf.count('requestCoalescer.coalesced');
                return existing.promise;
            }

            // Create new request with proper error handling
            var promise = fetch(url, options)
                .then(function(response) {
                    if (!response.ok) {
                        var error = new Error('[Coalescer] HTTP ' + response.status + ' ' + response.statusText);
                        error.statusCode = response.status;
                        throw error;
                    }
                    return response.json().then(function(data) {
                        return { response: response, data: data };
                    }).catch(function(parseError) {
                        cmaLog.error('[Coalescer] JSON parse error:', parseError.message);
                        throw new Error('[Coalescer] Invalid JSON response from server');
                    });
                })
                .catch(function(error) {
                    cmaLog.error('[Coalescer] Request failed:', url.substring(0, 60), error.message);
                    // Re-throw so callers can handle it
                    throw error;
                })
                .finally(function() {
                    // Remove from in-flight after short delay (allows for rapid sequential calls)
                    setTimeout(function() {
                        inFlight.delete(key);
                    }, 100);
                });

            inFlight.set(key, { promise: promise, timestamp: Date.now() });
            cmaPerf.count('requestCoalescer.newRequest');

            return promise;
        },

        /**
         * Clear all in-flight requests
         */
        clear: function() {
            inFlight.clear();
        },

        /**
         * Get stats
         */
        stats: function() {
            return { inFlight: inFlight.size };
        }
    };
})();
} else {
    var cmaRequestCoalescer = window.cmaRequestCoalescer;
}

/**
 * Capitalize first character of string
 * @param {string} str - Input string
 * @returns {string} String with first character capitalized
 */
function toFirstCaps(str) {
    if (!str) return str;
    return str.charAt(0).toUpperCase() + str.slice(1).toLowerCase();
}

// =============================================================================
// DOM STATE HELPERS
// All form state is stored in DOM data attributes - no instance properties
// =============================================================================

/**
 * Het formulier waar dit element bij hoort.
 *
 * Er is bewust GEEN terugval op document.querySelector('.form-layout'). Die
 * terugval was er wel, en dan pakte elke lees- en schrijfactie het eerste
 * formulier in het document — met een popup, een subformulier of een tweede
 * paneel erbij is dat willekeurig het verkeerde. Wie state wil, wijst aan van
 * welk formulier. Geen element is een programmeerfout, geen stille gok.
 *
 * @param {Element} element - Het .form-layout zelf of een element erbinnen
 * @returns {Element} Het .form-layout
 * @throws {Error} Als er geen element is meegegeven of het geen formulier is
 */
function cmaFormLayoutVan(element) {
    if (!element || typeof element.closest !== 'function') {
        throw new Error('cmaFormLayoutVan: geef het formulier mee (.form-layout of een element erbinnen)');
    }
    const formLayout = element.closest('.form-layout');
    if (!formLayout) {
        throw new Error('cmaFormLayoutVan: dit element zit niet in een .form-layout');
    }
    return formLayout;
}

/**
 * Een verzoek dat form.php al vóór de scriptbundel startte (window.cmaVooraf, alleen in een zijpaneel of popup): het record en de
 * deelformulieren beginnen zo ~40 ms eerder, terwijl de browser de bundel nog inleest. Eenmalig per URL; geen vooraf gestart
 * verzoek voor deze URL: null, en dan vraagt de aanroeper het zelf op.
 * @param {string} url - precies de URL die de aanroeper zou opvragen
 * @returns {Promise<Response>|null}
 */
function cmaNeemVooraf(url) {
    const vooraf = window.cmaVooraf;
    if (!vooraf || !vooraf[url]) return null;
    const antwoord = vooraf[url];
    delete vooraf[url];
    return antwoord;
}

/**
 * Get current record ID from DOM data attribute
 * @param {Element} element - The .form-layout or an element inside it
 * @returns {string|null} Record ID or null
 */
function cmaGetRecordId(element) {
    return cmaFormLayoutVan(element).dataset.recordId || null;
}

/**
 * Strip a "_resized<W>x<H>" variant suffix from an image name/URL so we show the
 * original image. The resize variants aren't always present on disk; the
 * original always is. Matches the front-end behaviour (filter.inc). Works on a
 * bare filename or a full URL, and keeps any ?query/#hash.
 * e.g. "IMG_4339_resized600x400.jpg" -> "IMG_4339.jpg"
 */
function cmaStripResize(url) {
    return typeof url === 'string'
        ? url.replace(/_resized\d+x\d+(\.[^.\/?#]+)(\?|#|$)/i, '$1$2')
        : url;
}

/**
 * Set current record ID in DOM data attribute
 * @param {string|number|null} value - Record ID to set
 * @param {Element} [element] - Optional element to scope to nearest .form-layout
 */
function cmaSetRecordId(value, element) {
    const formLayout = cmaFormLayoutVan(element);
    if (value !== null && value !== undefined && value !== '') {
        formLayout.dataset.recordId = String(value);
    } else {
        delete formLayout.dataset.recordId;
    }
}

/**
 * Check if form is dirty from DOM data attribute
 * @param {Element} [element] - Optional element to scope to nearest .form-layout
 * @returns {boolean} True if form has unsaved changes
 */
function cmaGetIsDirty(element) {
    return cmaFormLayoutVan(element).dataset.isdirty === 'true';
}

/**
 * Set dirty state in DOM data attribute and body class
 * @param {boolean} value - Dirty state
 * @param {Element} [element] - Optional element to scope to nearest .form-layout
 */
function cmaSetIsDirty(value, element) {
    const formLayout = cmaFormLayoutVan(element);
    formLayout.dataset.isdirty = value ? 'true' : 'false';
    formLayout.classList.toggle('is-dirty', !!value);
    // Geen tweede kopie op document.body. Die was er wel, en werd door
    // cmaCheckUnsavedChanges als terugval gelezen — een class die niet weet bij
    // welk formulier hij hoort. De opmaak selecteert nu vanaf .form-layout.
}

/**
 * Form web components that hold their own value: lib-combo, the pickers and the radio
 * group are form-associated only where the engine has ElementInternals,
 * and none of them is handled by the form.elements loop of buildChangelog(). Change
 * tracking (captureOriginalValues / getChangedFields / buildChangelog) reads these
 * by .value, the same way collectFormData() posts them.
 */
const CMA_VALUE_COMPONENTS = 'lib-combo[name], lib-datepicker[name], lib-timepicker[name], lib-radio-group[name]';

class CmaFormController {
    /**
     * @param {number} formId - Form ID
     * @param {object} config - Configuration from server
     */
    constructor(formId, config) {
        // Instance ID for debugging
        this._instanceId = 'ctrl_' + Date.now() + '_' + Math.random().toString(36).substr(2, 5);
        // cmaLog.log('[CmaFormController] new instance:', this._instanceId, 'formId:', formId);

        this.formId = formId;
        this.config = config || {};
        // Form-level "database trigger" page, posted after save/delete (see executeAfterPost)
        this.afterPostUrl = this.config.afterPostUrl || '';
        // NOTE: currentRecordId is now stored in DOM via getter/setter (see below)
        // NOTE: isDirty is now computed from DOM state (see getter below)
        // NOTE: originalValues are now stored as data-original-value on each field
        this.loadingTimeout = 1000; // ms before showing loader (1 second delay to avoid flicker on fast loads)
        this.loadingTimer = null;
        this.listLoadingTimer = null;
        this.listLoadingDelay = 300; // ms before showing list loading indicator

        // JSON form is REQUIRED - all forms must be JSON-defined now
        this.jsonForm = this.config.jsonForm || null;
        this.jsonFormName = this.jsonForm; // Alias for compatibility
        this.isJsonForm = !!this.jsonForm;

        if (!this.jsonForm) {
            cmaLog.error('CmaFormController: jsonForm is required in config. Got:', this.config);
        }

        // Read state from data attributes on form-layout (stateless - no window globals!)
        // Dit element IS het formulier: alle state-helpers krijgen hem mee, zodat
        // een tweede formulier op dezelfde pagina nooit de verkeerde raakt.
        const formLayout = document.querySelector('.form-layout');
        this.formLayout = formLayout;
        if (!formLayout) {
            // Zonder dit element heeft de controller geen formulier om state op te
            // bewaren, en dan gooit de eerste de beste state-helper — ergens diep in
            // een klikafhandeling, waar je het als "de knop doet niets" merkt. Eén
            // duidelijke melding hier is beter dan tien onvindbare verderop.
            cmaLog.error('CmaFormController: geen .form-layout gevonden — state-helpers zullen falen');
        }
        this.parentID = formLayout?.dataset.parentId || null;
        this.parentField = formLayout?.dataset.parentField || null;
        // The cached template carries empty __ParentField/__ParentValue inputs;
        // fill them from this request's data attributes (afterPostUrl posts them).
        if (this.parentField) {
            const pf = formLayout.querySelector('input[name="__ParentField"]');
            const pv = formLayout.querySelector('input[name="__ParentValue"]');
            if (pf) pf.value = this.parentField;
            if (pv) pv.value = this.parentID || '';
        }
        // True once anything in this form has been written to the server (save,
        // delete, inline subform edit, afterpost). closeForm() uses it to decide
        // whether the opener/parent list needs a refresh at all: a record that
        // was only viewed leaves the parent untouched.
        this._dataChanged = false;
        this._dataRecordId = formLayout?.dataset.recordId;
        this._dataCopyMode = formLayout?.dataset.copyMode === 'true';

        // DOM references (mainForm is now a getter, not cached)
        this.listPanel = document.getElementById('listPanel');
        this.listContent = document.getElementById('listContent');
        this.detailPanel = document.getElementById('detailPanel');
        this.detailContent = document.getElementById('detailContent');
        this.noDataMessage = document.getElementById('noDataMessage');
        // Note: mainForm is accessed via getter - always reads fresh from DOM
        this.loadingOverlay = document.getElementById('loadingOverlay');

        // State
        this.currentPage = 1;
        this.pageSize = 50;
        this.searchTerm = '';
        this.filters = {};
        this.searchFilters = {};  // Filters from the expandable search panel
        this.listData = null;
        this.combosLoaded = false;  // Track if combo options have been loaded
        this.pendingFormFields = null;  // Store fields to apply after combos load

        // List mode constants (matching PHP ListMode class)
        this.LIST_MODE = {
            DISPLAY_TREE: 1,
            DISPLAY_TABLE: 2,
            FILTER_NONE: 0,
            FILTER_USER_REQUESTED: 1,
            FILTER_TOO_MANY_RECORDS: 2,
            FILTER_REPOSITORY_FORCED: 3
        };

        // Load display mode from localStorage (default to table for JSON forms, tree for legacy forms)
        this.displayMode = this.loadDisplayMode();

        // Cleanup tracking - prevents memory leaks from accumulated event listeners and intervals
        this._abortController = null;           // AbortController for cancelling in-flight requests
        this._boundTreeHandler = null;          // Bound tree click handler for removal
        this._boundListItemHandler = null;      // Bound list item click handler for removal
        this._boundPaginationHandler = null;    // Bound pagination handler for removal
        this._trackedListeners = [];            // Tracked event listeners for cleanup

        // Store reference to this controller on the form-layout element
        // This is the ONLY place the controller is stored - NO GLOBALS
        // Note: formLayout already declared above in this constructor
        if (formLayout) {
            formLayout._cmaController = this;
        }

        // Initialize
        this.init();
    }

    /**
     * Get the CmaFormController instance from any element or context
     * Searches up the DOM tree to find the nearest .form-layout and returns its controller
     * @param {Element} [element] - Optional element to start search from
     * @returns {CmaFormController|null} The controller instance or null
     */
    static getController(element) {
        // If element provided, search up from there
        if (element) {
            const layout = element.closest('.form-layout');
            if (layout && layout._cmaController) {
                return layout._cmaController;
            }
        }
        // Zonder element: het formulier van dit venster. Elk formulier krijgt zijn
        // eigen document (popup en zijpaneel zijn iframes), dus normaal is dat er
        // precies één. Zijn het er meer, dan is "de eerste" een gok — en die
        // gokken zijn precies wat hier fout ging. Dan liever hard stuklopen.
        const alle = document.querySelectorAll('.form-layout');
        if (alle.length > 1) {
            throw new Error('getController(): ' + alle.length + ' formulieren in dit document — geef het element mee');
        }
        return alle[0]?._cmaController || null;
    }

    /**
     * Get record ID from the form-layout element
     * @param {Element} [element] - Optional element to start search from
     * @returns {string|number|null} The current record ID
     */
    static getRecordId(element) {
        const formLayout = element?.closest('.form-layout') || document.querySelector('.form-layout');
        return formLayout?.dataset.recordId || null;
    }

    // =========================================================================
    // IDENTITY INTEGRITY CHECK
    // Het .form-layout-element is de waarheid over de identiteit van dit
    // formulier (jsonForm, formId, recordId). this.jsonForm en this.formId zijn
    // kopieën die bij het bouwen uit de meegegeven config komen; deze controle
    // zet ze terug op wat het element zegt.
    //
    // window.CMA.formConfig wordt hier NIET meer gelezen, en dat is het punt.
    // main.js bewaart hele pagina's (cacheCurrentPage): een formulier wordt met
    // element én controller uit de DOM gehaald en later teruggezet. Intussen heb
    // je een ánder formulier bezocht, dus window.CMA.formConfig hoort dan bij dát
    // formulier. Deze methode vergeleek this.config met die globale en nam bij
    // verschil de globale over — waarmee een teruggezette pagina de rechten,
    // knoppen en filters van het laatst bezochte formulier kreeg. Ze schreef
    // bovendien in dat globale object terug.
    //
    // De config hoort bij het element, niet bij het venster. De controller houdt
    // de config die hij bij het bouwen kreeg; alleen de identiteit wordt tegen
    // het element gecontroleerd.
    // =========================================================================

    /**
     * Verify that this controller's identity matches the .form-layout DOM.
     *
     * @param {string} context - Caller name, used in log/telemetry payloads
     *                           (e.g. 'saveRecord', 'init', 'deleteRecord').
     * @returns {boolean} true if identity was consistent; false if it was
     *                    re-synced from the DOM. Callers should proceed
     *                    either way — false is informational, not fatal.
     */
    verifyIdentity(context = 'unknown') {
        const formLayout = document.querySelector('.form-layout');
        if (!formLayout) {
            cmaLog.warn(`[verifyIdentity:${context}] no .form-layout in DOM — cannot verify`);
            return false;
        }

        const dom = {
            jsonForm: formLayout.dataset.jsonForm || null,
            formId: formLayout.dataset.formId || null,
            recordId: formLayout.dataset.recordId || null,
        };
        const ctrl = {
            jsonForm: this.jsonForm || null,
            formId: this.formId != null ? String(this.formId) : null,
            directRecordId: this.directRecordId != null ? String(this.directRecordId) : null,
        };
        const mismatches = [];

        if (dom.jsonForm && ctrl.jsonForm !== dom.jsonForm) {
            mismatches.push({ field: 'jsonForm', controller: ctrl.jsonForm, dom: dom.jsonForm });
            this.jsonForm = dom.jsonForm;
            this.jsonFormName = dom.jsonForm;
            this.isJsonForm = true;
        }
        if (dom.formId && ctrl.formId !== dom.formId) {
            mismatches.push({ field: 'formId', controller: ctrl.formId, dom: dom.formId });
            const parsed = parseInt(dom.formId, 10);
            this.formId = Number.isNaN(parsed) ? dom.formId : parsed;
        }
        if (mismatches.length === 0) {
            return true;
        }

        const details = { context, instanceId: this._instanceId, dom, controller: ctrl, mismatches };
        cmaLog.warn(`[verifyIdentity:${context}] identity mismatch — DOM wins, controller re-synced`, details);

        // Telemetry — best effort, never throws.
        try {
            if (window.CMA && window.CMA.requestTracker && typeof window.CMA.requestTracker.recordEvent === 'function') {
                window.CMA.requestTracker.recordEvent('form_identity_mismatch', details);
            }
        } catch (e) { /* swallow — telemetry must never break the action */ }

        return false;
    }

    // =========================================================================
    // EVENT LISTENER MANAGEMENT
    // Track event listeners so they can be properly removed in destroy()
    // =========================================================================

    /**
     * Add an event listener and track it for cleanup
     * @param {EventTarget} element - The element to add the listener to
     * @param {string} event - The event name
     * @param {Function} handler - The event handler
     * @param {Object} options - Event listener options
     */
    addTrackedListener(element, event, handler, options = false) {
        element.addEventListener(event, handler, options);
        this._trackedListeners.push({ element, event, handler, options });
    }

    /**
     * Remove all tracked event listeners
     * Called during destroy() to prevent memory leaks
     */
    removeTrackedListeners() {
        for (const listener of this._trackedListeners) {
            try {
                listener.element.removeEventListener(
                    listener.event,
                    listener.handler,
                    listener.options
                );
            } catch (e) {
                cmaLog.warn('Failed to remove event listener:', listener.event, e);
            }
        }
        this._trackedListeners = [];
    }

    // =========================================================================
    // DOM-BASED STATE PROPERTIES
    // These getters/setters store state in DOM data attributes instead of
    // instance properties. This prevents stale state issues when navigating
    // between forms - the state automatically goes away with the DOM.
    // =========================================================================

    // NOTE: currentRecordId and isDirty have been removed from the class.
    // Use the module-level helper functions instead:
    // - cmaGetRecordId(this.formLayout) / cmaSetRecordId(value, this.formLayout) for record ID
    // - cmaGetIsDirty(this.formLayout) / cmaSetIsDirty(value, this.formLayout) for dirty state
    // These read/write DOM data attributes directly - no class properties needed.

    /**
     * Get original field values from DOM data attributes
     * @returns {Object} Map of field names to original values
     */
    get originalValues() {
        const values = {};
        const mainForm = document.getElementById('mainForm');
        if (!mainForm) return values;

        mainForm.querySelectorAll('[data-original-value]').forEach(field => {
            const name = field.name || field.dataset.field;
            if (name) {
                values[name] = field.dataset.originalValue;
            }
        });
        return values;
    }

    /**
     * Set original values - stores as data-original-value on each field
     * @param {Object} values - Map of field names to original values
     */
    set originalValues(values) {
        const mainForm = document.getElementById('mainForm');
        if (!mainForm) return;

        // Clear existing original values
        mainForm.querySelectorAll('[data-original-value]').forEach(field => {
            delete field.dataset.originalValue;
        });

        // Set new original values
        if (values && typeof values === 'object') {
            for (const [name, value] of Object.entries(values)) {
                const field = mainForm.querySelector(`[name="${name}"]`);
                if (field) {
                    field.dataset.originalValue = value ?? '';
                }
            }
        }
    }

    /**
     * Get reference to main form element (always from DOM, never cached)
     * @returns {HTMLFormElement|null}
     */
    get mainForm() {
        return document.getElementById('mainForm');
    }

    /**
     * Setter for mainForm - no-op since we always read from DOM
     * Exists for backwards compatibility with code that sets this.mainForm = null
     */
    set mainForm(value) {
        // No-op - mainForm is always read fresh from DOM
        // This setter exists only for backwards compatibility
    }

    // =========================================================================
    // END DOM-BASED STATE PROPERTIES
    // =========================================================================

    /**
     * Get the form parameter for API calls
     * Reads from: this.jsonForm, config, or data-json-form attribute on form-layout
     * @returns {string} URL parameter string like "form=inventarisatie"
     */
    getFormParam() {
        // Priority: instance property > config > DOM data attribute
        let formName = this.jsonForm || this.config?.jsonForm;
        if (!formName) {
            const formLayout = document.querySelector('.form-layout');
            formName = formLayout?.dataset.jsonForm;
        }
        if (formName) {
            return `form=${encodeURIComponent(formName)}`;
        }
        // This is a configuration error - form must be provided
        cmaLog.error('getFormParam: No form configured. Check CMA.formConfig or data-json-form attribute.');
        throw new Error('form is required but not configured');
    }

    /**
     * Build a map of fieldName → filterByField from combo elements with data-filter-by-field.
     * Used to pass cascading combo dependencies to inline-edit.
     */
    getFilterByFieldMap() {
        const map = {};
        if (!this.mainForm) return map;
        this.mainForm.querySelectorAll('lib-combo[data-filter-by-field]').forEach(function(combo) {
            const name = combo.getAttribute('name');
            const filterBy = combo.dataset.filterByField;
            if (name && filterBy) {
                map[name] = filterBy;
            }
        });
        return map;
    }

    /**
     * @deprecated Use getFormParam() instead
     */
    getFormIdParam() {
        return this.getFormParam();
    }

    /**
     * Initialize the controller
     */
    init() {
        // Store controller reference on the form-layout element for DOM-based lookup
        // This eliminates global state pollution - each form has its own controller reference
        const formLayout = document.querySelector('.form-layout');

        // Identity tripwire — must run BEFORE we write this.jsonForm onto the
        // div below. The constructor reads identity from CMA.formConfig, but
        // the server-rendered div is the canonical source. If they disagree
        // (e.g. a stale CMA.formConfig survived an AJAX page swap), DOM wins
        // and the controller is silently re-synced. Without this check, the
        // dataset.jsonForm = this.jsonForm line below would clobber the
        // correct value with the stale one and the drift would go undetected.
        this.verifyIdentity('init');

        if (formLayout) {
            // De controller staat op _cmaController (constructor). Hier stond hij
            // een tweede keer onder een andere naam, met FormTemplate en main.js op
            // de ene en getController() op de andere — twee namen voor één object.
            formLayout.dataset.jsonForm = this.jsonForm || '';
        }

        // loadRecord looks up controller from DOM via CMA.FormController.getController()
        // This is NOT a global controller reference - it finds the current form's controller
        window.loadRecord = function(recordId) {
            const controller = CMA.FormController.getController();
            if (controller) {
                controller.loadRecord(recordId);
            } else {
                cmaLog.error('loadRecord: No controller found on .form-layout element');
            }
        };

        // act() is a no-op kept for backwards compatibility
        window.act = function(element) {
            // No-op - active state is set by bindTreeEvents
        };

        // Global search functions - look up controller from DOM (data-driven)
        window.cmaHandleSearch = function() {
            const controller = CMA.FormController.getController();
            if (controller) controller.handleSearch();
        };
        window.cmaSearchAsYouType = function(value) {
            const controller = CMA.FormController.getController();
            if (controller) controller.searchAsYouType(value);
        };
        window.cmaApplySearchFilters = function() {
            const controller = CMA.FormController.getController();
            if (controller) controller.applySearchFilters();
        };
        window.cmaClearSearchFilters = function() {
            const controller = CMA.FormController.getController();
            if (controller) controller.clearSearchFilters();
        };
        window.cmaToggleSearchMore = function() {
            const controller = CMA.FormController.getController();
            if (controller) controller.toggleSearchMore();
        };
        // Legacy alias for isDirty check (reads from DOM data attribute).
        // Arrow function: een gewone function() zou `this` op window zetten en dan
        // is this.formLayout leeg — precies het soort gok dat we net weghalen.
        window.cmaIsDirty = () => cmaGetIsDirty(this.formLayout);

        // Add popup class if we're in a popup context
        // This ensures button texts are always visible in popups
        if (this.isInPopup()) {
            document.body.classList.add('popup');
        }

        // Calculate and apply label column width from field captions
        const labelWidth = this.calculateLabelWidth();
        const formEl = document.querySelector('.form-layout') || document.documentElement;
        formEl.style.setProperty('--label-column-width', labelWidth + 'px');

        this.bindEvents();
        this.initCombos();
        // Hide parent field when form is opened as a subform
        this.hideParentField();
        // Initialize groupbox collapse/expand state
        if (typeof grp_init === 'function') {
            grp_init(this.formId);
        }
        // HTML editors are initialized on-demand when detail panel is shown
        this.htmlEditorsInitialized = false;
        this.parseUrlParams();

        // Check for direct record mode (from data attributes on form-layout, NOT window globals)
        // cmaLog.log('init: data-record-id=', this._dataRecordId, 'data-copy-mode=', this._dataCopyMode, 'isInPopup=', this.isInPopup());

        // Check if view parameter was explicitly set (tree or table)
        const urlParams = new URLSearchParams(window.location.search);
        const hasExplicitView = urlParams.has('view');
        const explicitView = urlParams.get('view');

        if (this._dataRecordId !== undefined) {
            // Parse record ID: can be number or string (for GUIDs)
            this.directRecordId = this._dataRecordId === '' ? null :
                (isNaN(this._dataRecordId) ? this._dataRecordId : parseInt(this._dataRecordId, 10));

            // Direct record mode (form only, no list) is reserved for genuinely focused
            // contexts: copy mode and popup/sidepanel detail screens.
            // A plain record URL (/form/entity/id) keeps the master list visible and shows
            // the form alongside it, in the persisted view mode (tree/table). That mode is
            // read from a cookie that PHP also reads, so the body class is already correct
            // on first paint (no detail->tree flash).
            const useDirectMode = this._dataCopyMode || this.isInPopup();

            // cmaLog.log('init: directRecordId=', this.directRecordId, 'useDirectMode=', useDirectMode, 'hasExplicitView=', hasExplicitView);

            if (useDirectMode) {
                this.directRecordMode = true;
                this.initDirectRecordMode();
            } else if (this.directRecordId !== null) {
                // Record URL with the list visible: show tree/table (from ?view= or the
                // persisted cookie mode) and load the specific record.
                this.directRecordMode = false;
                const recordViewMode = hasExplicitView && !CMA.recordWindows?.[this.jsonForm]
                    ? (explicitView === 'table' ? 'table' : 'tree')
                    : (this.isTableMode() ? 'table' : 'tree');
                this.setDisplayModeClass(recordViewMode);
                this.loadToolbarFilter();
                // Capture record ID before async operation (in case it gets modified)
                const recordIdToLoad = this.directRecordId;
                // In tabelweergave opent het record in een zijpaneel met een eigen document,
                // dat het record zelf laadt. Het init-verzoek van deze pagina hoeft het dan
                // niet ook op te halen (met zijn deelformulieren) voor een verborgen detailpaneel.
                this._initZonderRecord = recordViewMode === 'table';
                // Hide form until data is loaded (PHP already sets this, ensure present for JS nav)
                document.body.classList.add('data-loading');
                // Use IIFE for clean async/await handling
                (async () => {
                    try {
                        // cmaLog.log('[FormController] Starting formInit...');
                        // Initialize form (loads list)
                        await this.formInit();
                        // cmaLog.log('[FormController] formInit completed, loading record:', recordIdToLoad);
                        // Show the specific record. In tree mode it loads into the
                        // detail panel beside the list. In table mode that panel is
                        // hidden (CSS: body.mode-table .detail-panel{display:none}),
                        // so open the record as a sidepanel — the same way clicking a
                        // table row does — otherwise the deep link stays invisible.
                        // Never null here, but it can be the number 0 (group "Iedereen").
                        if (recordViewMode === 'table') {
                            this.openFormPopup(recordIdToLoad);
                        } else {
                            await this.loadRecord(recordIdToLoad);
                        }
                        // cmaLog.log('[FormController] view+ID mode complete');
                        this.toonLaadtijd(performance.now());
                    } catch (err) {
                        cmaLog.error('[FormController] view+ID mode error:', err);
                    } finally {
                        document.body.classList.remove('data-loading');
                    }
                })();
            }
        } else if (document.body.classList.contains('is-creating')) {
            // New record mode (New=Y or add related) — show detail form only.
            // De lege vorm wordt hier door de server gerenderd, dus newRecord() draait
            // niet. Wat die functie doet en deze weg óók nodig heeft, moet hier dus
            // opnieuw staan. Waiting for formInit means the combos have their values,
            // so a field with a default stays out of it.
            this.directRecordMode = true;
            this.setDisplayModeClass('detail');
            this.formInit().then(async () => {
                // Startwaarden uit de definitie (data-default). newRecord() doet dit
                // meteen na clearForm(); langs deze weg werd het overgeslagen, en dan
                // opende /cma/form/<form>/new met een schakelaar op uit terwijl de
                // definitie "defaultValue": true zegt. Dat gaat vóór de parent- en
                // filterwaarden hieronder, zodat die een startwaarde kunnen overschrijven
                // en niet andersom — dezelfde volgorde als in newRecord().
                this.applyDefaultValues();

                // Opened with parent context (a subform's add button): the new
                // record must carry the link to its parent. That field is
                // normally required, so without this the save is refused.
                await this.setParentFieldValue();

                // Velden met een eigen renderer krijgen in de sjabloon alleen een
                // plaatshouder ("Laden..."), want bij het renderen is er nog geen
                // record-ID. Die plaatshouder wordt hier ingevuld. Gebeurde dat niet,
                // dan bleef er een draaiend molentje staan waar nooit iets komt —
                // gemeld op /cma/form/groups/new, dat er drie heeft
                // (group_menu_rights, group_report_rights, group_members) en dus met
                // drie molentjes bleef staan. Een bestaand record ging goed, want daar
                // loopt de weg via loadRecord().
                //
                // Leeg record-ID: de renderer krijgt niets te tonen maar wel de lege
                // besturing, en dat is precies wat een nieuw record nodig heeft. Zonder
                // die besturing kan collectFormData() de rechten ook niet meesturen bij
                // het opslaan.
                this.loadCustomRenderers('').catch(error => {
                    cmaLog.error('loadCustomRenderers error (nieuw record, directe URL):', error);
                });
                // onLoadJS also runs for a new record (recordId null), as details.asp did
                this.executeOnLoadJS(null);

                this.expandGroupboxesWithRequiredFields();
            });
        } else {
            // cmaLog.log('init: no data-record-id, calling formInit without record');
            this.directRecordMode = false;
            // Set initial display mode class
            this.setDisplayModeClass(this.isTableMode() ? 'table' : 'tree');
            // Load saved toolbar filter before loading list
            this.loadToolbarFilter();
            // Initialize form (loads list + combos in one request)
            this.formInit().then(() => this.toonLaadtijd(performance.now()));
        }

        // Watch for toolbar overflow and auto-compact when buttons don't fit
        this.initToolbarOverflow();

        // Watch for viewport changes to switch to table view on mobile
        this.initMobileViewportWatcher();

        // Update breadcrumb in parent frame (main.php) with form name
        this.updateBreadcrumb();

        // Initialize fold bars (vertical and horizontal)
        // Must be done after DOM elements exist
        if (typeof initFoldBar === 'function') {
            initFoldBar();
        }
        if (typeof initHorizontalFoldBar === 'function') {
            initHorizontalFoldBar();
        }

        // Convert PNG icons to SVG (assets/icons/[name].png -> assets/icons/[name].svg)
        this.convertPngIconsToSvg();

        // Show debug overlay if:
        // 1. ?debug=1 in URL, OR
        // 2. Developer preference enabled in Voorkeuren (localStorage)
        const debugUrlParam = window.location.search.includes('debug=1');
        const debugPreference = localStorage.getItem('cma_debug_overlay') === 'J';
        if (debugUrlParam || debugPreference) {
            this.showDebugOverlay();
        }

        // Re-sync toolbar filter when page is restored from bfcache (back/forward navigation)
        window.addEventListener('pageshow', (e) => {
            if (e.persisted) {
                this._checkToolbarFilterChanged();
            }
        });
    }

    /**
     * Show debug overlay with all form settings
     * - Persists in top window across sidepanel opens
     * - Has collapse/expand functionality
     * - Can be enabled via Voorkeuren (developer setting)
     */
    showDebugOverlay() {
        const self = this;
        // Use top window so overlay persists across sidepanel opens
        const topWin = window.top || window;
        const topDoc = topWin.document;

        // Check if overlay already exists in top window
        let overlay = topDoc.getElementById('formDebugOverlay');
        const isCollapsed = topWin._debugOverlayCollapsed || false;

        if (!overlay) {
            overlay = topDoc.createElement('div');
            overlay.id = 'formDebugOverlay';
            overlay.style.cssText = 'position:fixed;top:60px;right:10px;background:#000;color:#ffff00;padding:0;font-family:monospace;font-size:var(--font-size-xs);z-index:99999;border:2px solid #ffff00;border-radius:4px;box-shadow:0 4px 12px rgba(0,0,0,0.5);';
            topDoc.body.appendChild(overlay);
        }

        // Get current window/frame info
        const currentUrl = window.location.href;
        const urlParams = new URLSearchParams(window.location.search);
        const isSidepanel = window !== topWin;

        const info = {
            '=== CURRENT FRAME ===': isSidepanel ? 'Sidepanel' : 'Main',
            'URL': currentUrl.length > 60 ? currentUrl.substring(0, 60) + '...' : currentUrl,
            'form': urlParams.get('form'),
            'id': urlParams.get('id') || urlParams.get('ID'),
            'New': urlParams.get('New'),
            'copy': urlParams.get('copy'),
            'parentID': urlParams.get('parentID'),
            'parentField': urlParams.get('parentField'),
            '=== DATA ATTRIBUTES ===': '',
            'data-json-form': document.querySelector('.form-layout')?.dataset.jsonForm || 'N/A',
            'data-record-id': this._dataRecordId,
            'data-copy-mode': this._dataCopyMode,
            'data-parent-id': this.parentID,
            'data-parent-field': this.parentField,
            '=== CONTROLLER ===': '',
            'jsonForm': this.jsonForm,
            'currentRecordId': cmaGetRecordId(this.formLayout),
            'directRecordMode': this.directRecordMode,
            'isCopyMode': this.isCopyMode,
            '=== CONFIG ===': '',
            'config.formName': this.config?.formName,
            'config.sourceFormId': this.config?.sourceFormId
        };

        // Build header with collapse/expand (no close button - use Voorkeuren to disable)
        let html = `
            <div style="display:flex;justify-content:space-between;align-items:center;padding:8px 12px;background:#222;border-bottom:${isCollapsed ? 'none' : '1px solid #ffff00'};cursor:pointer;border-radius:${isCollapsed ? '2px' : '2px 2px 0 0'};" onclick="window._debugOverlayCollapsed=!window._debugOverlayCollapsed;document.getElementById('debugOverlayContent').style.display=window._debugOverlayCollapsed?'none':'block';this.style.borderBottom=window._debugOverlayCollapsed?'none':'1px solid #ffff00';this.style.borderRadius=window._debugOverlayCollapsed?'2px':'2px 2px 0 0';this.querySelector('.collapse-icon').textContent=window._debugOverlayCollapsed?'+':'-';">
                <span class="cma-js__strong" style="display:flex;align-items:center;gap:8px;">
                    <span class="collapse-icon" style="font-size:var(--font-size-md);width:14px;">${isCollapsed ? '+' : '-'}</span>
                    DEBUG
                </span>
            </div>
            <div id="debugOverlayContent" style="padding:12px;max-width:400px;max-height:70vh;overflow:auto;display:${isCollapsed ? 'none' : 'block'};color:white;">
        `;

        for (const [key, value] of Object.entries(info)) {
            if (key.startsWith('===')) {
                html += `<div style="margin-top:8px;color:#00ffff;font-weight:bold;">${key}</div>`;
            } else {
                const displayValue = value === undefined ? '<span style="color:#ff6666">undefined</span>' :
                                     value === null ? '<span style="color:#ff9999">null</span>' :
                                     value === '' ? '<span style="color:#999">(empty)</span>' : value;
                html += `<div><span style="color:#aaa">${key}:</span> ${displayValue}</div>`;
            }
        }

        html += '<div class="live-section"></div></div>';
        overlay.innerHTML = html;

        // Clear previous interval if exists
        if (topWin._debugOverlayInterval) {
            clearInterval(topWin._debugOverlayInterval);
        }

        // Use max safe z-index to always stay on top (avoids expensive getComputedStyle loop)
        overlay.style.zIndex = '2147483647';

        // Store previous values to detect changes (prevents flicker)
        topWin._debugOverlayLastValues = topWin._debugOverlayLastValues || {};

        // Update overlay every 1000ms to show live state changes (reduced from 500ms for performance)
        // Only polls when overlay is expanded to minimize CPU usage
        topWin._debugOverlayInterval = setInterval(() => {
            const currentOverlay = topDoc.getElementById('formDebugOverlay');
            if (!currentOverlay) {
                clearInterval(topWin._debugOverlayInterval);
                topWin._debugOverlayInterval = null;
                return;
            }

            // Skip polling if overlay is collapsed
            if (topWin._debugOverlayCollapsed) {
                return;
            }

            // Read data-record-id directly from DOM (single source of truth)
            const mainFormLayout = topDoc.querySelector('.form-layout');
            const sidepanel = topDoc.getElementById('sidepanel');
            const sidepanelIframe = sidepanel?.querySelector('iframe');
            const sidepanelFormLayout = sidepanelIframe?.contentDocument?.querySelector('.form-layout');

            const liveInfo = {
                'main data-record-id': mainFormLayout?.dataset.recordId || '(none)',
                'main data-isdirty': mainFormLayout?.dataset.isdirty || '(none)',
                'sidepanel data-record-id': sidepanelFormLayout?.dataset.recordId || '(none)',
                'sidepanel data-isdirty': sidepanelFormLayout?.dataset.isdirty || '(none)'
            };

            // Only update if values changed (prevents flicker)
            const liveInfoStr = JSON.stringify(liveInfo);
            if (topWin._debugOverlayLastValues.liveInfo === liveInfoStr) {
                return;
            }
            topWin._debugOverlayLastValues.liveInfo = liveInfoStr;

            let liveHtml = '<div style="margin-top:8px;color:#00ff00;font-weight:bold;">=== LIVE STATE ===</div>';
            for (const [key, value] of Object.entries(liveInfo)) {
                liveHtml += `<div><span style="color:#aaa">${key}:</span> ${value}</div>`;
            }
            const liveSection = currentOverlay.querySelector('.live-section');
            if (liveSection) {
                liveSection.innerHTML = liveHtml;
            }
        }, 1000);
    }

    /**
     * Convert PNG icons in the assets/icons/ folder to SVG format
     * This handles legacy icon references that point to .png files
     * when .svg versions are available
     */
    convertPngIconsToSvg() {
        // Find all img elements with src containing assets/icons/ and .png
        const pngIcons = document.querySelectorAll('img[src*="assets/icons/"][src$=".png"]');
        pngIcons.forEach(img => {
            const oldSrc = img.getAttribute('src');
            // Only convert icons in the assets/icons/ folder (not CKEditor plugins etc.)
            if (oldSrc && oldSrc.match(/assets\/icons\/\d{4}-[^/]+\.png$/)) {
                const newSrc = oldSrc.replace(/\.png$/, '.svg');
                img.setAttribute('src', newSrc);
                // cmaLog.log('Converted icon:', oldSrc, '->', newSrc);
            }
        });
    }

    /**
     * Update breadcrumb with form name
     * This ensures the breadcrumb shows the correct form name even after AJAX load
     * NOTE: Only updates when in main content area, NOT when in sidepanel/popup
     */
    updateBreadcrumb() {
        const formName = this.config?.formName || 'Form';

        try {
            // Skip breadcrumb update if we're in a sidepanel or popup (iframe context)
            // The breadcrumb should only reflect the main form, not subforms/panels
            if (window.parent && window.parent !== window) {
                // cmaLog.log('updateBreadcrumb: skipping - in iframe context (sidepanel/popup)');
                return;
            }

            // Also check if we're inside a sidepanel container (lib_sidepanel_container)
            // This catches cases where content is loaded directly without iframe
            if (lib_IsInSidePanel()) {
                // cmaLog.log('updateBreadcrumb: skipping - in sidepanel');
                return;
            }

            // Forms are loaded via AJAX into main.php's content area (same document)
            // The breadcrumb is in the main document
            const breadcrumb = document.getElementById('breadcrumb');
            if (breadcrumb) {
                breadcrumb.textContent = formName;
                // cmaLog.log('updateBreadcrumb: set to', formName);
            }
        } catch (e) {
            // Cross-origin or other error - silently ignore
            // cmaLog.log('updateBreadcrumb: error', e);
        }
    }

    /**
     * Initialize ResizeObserver on #detailToolbar to auto-compact when buttons overflow
     */
    initToolbarOverflow() {
        const toolbar = document.getElementById('detailToolbar');
        if (!toolbar) return;

        // Skip in popups - always show full text there
        if (this.isInPopup()) return;

        this._toolbarResizeObserver = new ResizeObserver(() => {
            this.checkToolbarOverflow();
        });
        this._toolbarResizeObserver.observe(toolbar);
    }

    /**
     * Check if toolbar buttons overflow and toggle compact mode (icon-only)
     */
    /**
     * Label column width. A form can set a fixed width (labelColumnWidth in its definition,
     * "Labelbreedte" in the form editor); otherwise it is calculated from the field captions:
     * (longestCaptionLength * 6.5) + 10, clamped 110–360px.
     */
    calculateLabelWidth() {
        const fixed = parseInt(this.config.labelColumnWidth, 10);
        if (fixed > 0) return Math.max(60, Math.min(800, fixed));

        // De server rekent de automatische breedte uit (er is hier geen veldenlijst)
        const auto = parseInt(this.config.labelColumnWidthAuto, 10);
        if (auto > 0) return auto;

        const fields = this.config.fields;
        if (!fields || !fields.length) return 150;

        let longest = 0;
        for (const f of fields) {
            if (f.type === 'groupseparator' || !f.caption) continue;
            // Split on <br> variants, strip HTML tags/entities
            const lines = f.caption.split(/<br\s*\/?>/i);
            for (const line of lines) {
                const clean = line.replace(/<[^>]+>/g, '')
                                  .replace(/&[^;]+;/g, ' ')
                                  .trim();
                if (clean.length > longest) longest = clean.length;
            }
        }
        if (longest === 0) return 150;
        return Math.round(Math.max(110, Math.min(360, longest * 6.5 + 10)));
    }

    checkToolbarOverflow() {
        const toolbar = document.getElementById('detailToolbar');
        if (!toolbar) return;
        const left = toolbar.querySelector('.toolbar-left');
        if (!left) return;

        // Remove compact to measure natural (full text) width
        toolbar.classList.remove('compact');
        void toolbar.offsetWidth;

        // toolbar-left has min-width:fit-content so it never shrinks.
        // Compare its natural width against the toolbar's available width.
        const toolbarWidth = toolbar.clientWidth;
        const leftWidth = left.scrollWidth;
        const right = toolbar.querySelector('.toolbar-right');
        const rightWidth = right ? right.scrollWidth : 0;

        if (leftWidth + rightWidth > toolbarWidth) {
            toolbar.classList.add('compact');
        }
    }

    /**
     * Initialize media query watcher to switch to table view when entering mobile breakpoint
     */
    initMobileViewportWatcher() {
        const mobileQuery = window.matchMedia('(max-width: 768px)');

        const handleViewportChange = (e) => {
            if (e.matches && document.body.classList.contains('mode-tree') && !document.body.classList.contains('has-record')) {
                // Switched to mobile while in tree view (no record open) - switch to table view
                this.displayMode = this.LIST_MODE.DISPLAY_TABLE;
                this.setDisplayModeClass('table');
                // Reload list in table mode
                this.loadList();
            }
        };

        // Use addEventListener for modern browsers, addListener for older ones
        if (mobileQuery.addEventListener) {
            mobileQuery.addEventListener('change', handleViewportChange);
        } else if (mobileQuery.addListener) {
            mobileQuery.addListener(handleViewportChange);
        }
    }

    /**
     * ═══════════════════════════════════════════════════════════════════════════
     * FORM INIT - Loads list + combos in ONE request for fast initial load
     * ═══════════════════════════════════════════════════════════════════════════
     */
    async formInit() {
        // Prevent duplicate formInit calls (returns in-flight promise if already running)
        if (this._formInitPromise) {
            cmaLog.warn('[formInit] Already running, returning in-flight promise');
            console.trace('[formInit] duplicate call stack');
            return this._formInitPromise;
        }
        this._formInitPromise = this._doFormInit();
        try {
            return await this._formInitPromise;
        } finally {
            this._formInitPromise = null;
        }
    }

    async _doFormInit() {
        const perfId = 'formInit_' + Date.now();
        cmaPerf.start(perfId, { formId: this.formId, mode: this.displayMode });
        // cmaLog.log('[Init] Starting form initialization');

        // Get uncached combo fields (client-side sessionStorage check)
        // Include recordId in cache key for record-dependent combos
        const comboFields = this.getComboFields();
        let cacheResult = { cached: {}, uncached: comboFields };
        if (cmaComboCache.getMultiple) {
            cacheResult = cmaComboCache.getMultiple(this.formId, comboFields, cmaGetRecordId(this.formLayout));
        }
        const uncachedFields = cacheResult.uncached || [];

        // Get uncached search panel combos
        const searchComboFields = this.getSearchPanelComboFields();
        let searchCacheResult = { cached: {}, uncached: searchComboFields };
        if (cmaComboCache.getMultiple) {
            searchCacheResult = cmaComboCache.getMultiple(this.formId, searchComboFields, cmaGetRecordId(this.formLayout));
        }
        const uncachedSearchFields = searchCacheResult.uncached || [];

        try {
            const params = new URLSearchParams({
                action: 'init',
                displayMode: this.displayMode,
            });

            // Add form identifier
            params.set('jsonForm', this.jsonForm);

            // Only request uncached combos
            if (uncachedFields.length > 0) {
                params.set('comboFields', uncachedFields.join(','));
            }
            if (uncachedSearchFields.length > 0) {
                params.set('searchComboFields', uncachedSearchFields.join(','));
            }

            // Add current record if set
            const recordIdForParams = cmaGetRecordId(this.formLayout);
            if (recordIdForParams && !this._initZonderRecord) {
                params.set('ID', recordIdForParams);
            }
            this._initZonderRecord = false;

            // Add parent context (for filtering list by parent record)
            if (this.parentID) {
                params.set('parentID', this.parentID);
            }
            if (this.parentField) {
                params.set('parentField', this.parentField);
            }

            // Add search filters
            if (this.searchFilters && Object.keys(this.searchFilters).length > 0) {
                params.set('filters', JSON.stringify(this.searchFilters));
            }
            // Deep link ?search=x (also how a search term follows the user from one
            // form to the next via the menu): filter on first load, not only fill the box
            if (this.searchTerm) {
                params.set('search', this.searchTerm);
            }

            const response = await fetch(`/cma/form_api.php?${params}`);
            if (!response.ok) {
                throw new Error(`[formInit] HTTP ${response.status} ${response.statusText}`);
            }
            const data = await response.json();


            // Process list result - handle various response structures
            let listLoaded = false;
            if (data.list && data.list.success && (data.list.html || data.list.treeData)) {
                // Debug: log table view debug info
                if (data.list._debugTable) {
                    // cmaLog.log('[TableDebug]', data.list._debugTable);
                }
                this.processListData(data.list);
                listLoaded = true;
            } else if (data.list && data.list.error) {
                // Een lijst die niet laadt is geen achtergrondweetje. Alleen in de
                // console loggen levert een leeg scherm zonder uitleg op: het
                // formulier staat er, de lijst blijft leeg, en niets vertelt dat
                // er iets is misgegaan. De fout hoort op het scherm.
                cmaLog.error('[Init] List load failed:', data.list.error);
                this._listLoadFailed = true;
                this.showListError(data.list.error);
            }

            // Cache combos from response
            if (data.combos) {
                this.cacheComboResults(data.combos);
            }
            if (data.searchCombos) {
                this.cacheComboResults(data.searchCombos);
            }

            // Apply cached combos (from sessionStorage + just loaded)
            // Merge cached data with freshly loaded combos
            const allCombos = { ...cacheResult.cached, ...data.combos };
            this.applyCachedCombos(comboFields, allCombos);
            this.loadSearchCombos();

            // Process record result if present
            let recordLoaded = false;
            if (data.record && data.record.success) {
                this.applyRecordData(data.record);
                recordLoaded = true;
            }

            cmaPerf.end(perfId, {
                listSuccess: listLoaded,
                combosLoaded: uncachedFields.length,
                combosFromCache: cacheResult.cached ? Object.keys(cacheResult.cached).length : 0
            });
            // cmaLog.log('[Init] Unified init complete:', data._initTiming || 'no timing');

            // If list didn't load via init, fall back to regular loadList
            // Pass skipRecordLoad=true if record was already loaded to prevent double-load
            if (!listLoaded) {
                // cmaLog.log('[Init] List not loaded via init, falling back to loadList, skipRecordLoad=', recordLoaded);
                await this.loadList(false, recordLoaded);
            }

            // Sync toolbar filter display with the filter value used in the query
            this._syncToolbarFilter();

        } catch (error) {
            cmaLog.error('[Init] Unified init failed, falling back:', error);
            cmaPerf.end(perfId, { error: error.message });
            // Fallback to regular sequential loading
            await this.loadList();
        }
    }

    /**
     * Apply record data from unified init response
     * This handles the same logic as loadRecord but without the fetch
     * @param {Object} data - Record data with fields, meta, etc.
     */
    async applyRecordData(data) {
        if (!data || !data.fields) {
            // cmaLog.log('applyRecordData: no fields in data');
            return;
        }

        const recordId = (data.id !== null && data.id !== undefined && data.id !== '') ? data.id : cmaGetRecordId(this.formLayout);
        // cmaLog.log('applyRecordData: applying record', recordId);

        // Hide detail content during population to prevent visible "painting"
        // Uses visibility:hidden to preserve layout calculations
        const detailContent = this.detailPanel?.querySelector('.detail-content');
        if (detailContent) {
            detailContent.style.visibility = 'hidden';
        }

        cmaSetRecordId(recordId, this.formLayout);
        this.saveLastRecordId(recordId);  // Remember for tree highlighting on mode switch

        // Mark data as loaded early (synchronously) to prevent duplicate loadRecord calls.
        // In view+ID mode, formInit() calls applyRecordData() without await, then loadRecord()
        // is called — the dataloaded flag must be set before the first await in this method.
        const formLayoutElEarly = document.querySelector('.form-layout');
        if (formLayoutElEarly) {
            formLayoutElEarly.dataset.dataloaded = 'true';
        }

        this.populateForm(data.fields);

        // Apply readonly and field states immediately after populateForm, BEFORE any await
        // This ensures per-field readonly (data-readonly) is enforced before Cypress or users
        // can interact with the populated form
        this.updateNewChangableOnlyFields(false);
        const canEdit = data.meta && data.meta.canEdit !== false;
        this.setFormReadonly(!canEdit);

        // Show detail panel and apply UI state immediately (before async loads)
        this.updateMeta(data.meta);
        this.showDetailPanel();
        // cmaLog.log('[applyRecordData] About to call initHtmlEditorsOnce, recordId:', recordId);
        this.initHtmlEditorsOnce();
        this.setDirty(false);
        // Initialize formval_nl input masking (digits-only for numbers, time formatting, etc.)
        if (form_init_container) {
            form_init_container(this.mainForm);
        }
        this.captureOriginalValues(); // Capture form values after population for change tracking
        this.applyFilteredComboReload(); // Reload dependent combos with filtered options
        this.selectListItem(recordId);
        this.updateUrl();

        // Show detail content after all data is applied (single repaint)
        if (detailContent) {
            // Use requestAnimationFrame to batch the visibility change with browser's next paint
            requestAnimationFrame(() => {
                detailContent.style.visibility = '';
                // De velden staan erin: het formulier mag in beeld (form.css verbergt #mainForm
                // tijdens data-loading). Deelformulieren, checklists en het opslaan wachten
                // niet hierop: isRecordLoading() kijkt ook naar _loadingRecordPromise.
                document.body.classList.remove('data-loading');
            });
        } else {
            document.body.classList.remove('data-loading');
        }

        // Update status text and sidepanel title. The classic "(beheer)" suffix is
        // gone: the beheer level still gates adminOnly fields, but it reads as noise
        // in the status text.
        this.updateSidepanelTitle(canEdit ? 'wijzigen' : 'bekijken');

        // Set filter value if filterIdName is configured
        // This allows other forms filtering on this field to pick up the selected value
        if (this.config.filterIdName && recordId) {
            try {
                const key = 'cma_filter_field_' + this.config.filterIdName;
                localStorage.setItem(key, recordId);
            } catch (e) {
                // cmaLog.log('[localStorage] Filter field storage unavailable:', e.message);
            }
        }

        // Store prefetched first subform data (piggybacked on record API response)
        if (data.firstSubform) {
            this._prefetchedFirstSubform = data.firstSubform;
            // cmaLog.log('applyRecordData: stored prefetched first subform');
        } else {
            this._prefetchedFirstSubform = null;
        }

        // Load checklists, custom renderers, and subforms concurrently
        const [checklistResult, , subformResult] = await Promise.allSettled([
            this.loadChecklists(recordId),
            this.loadCustomRenderers(recordId),
            this.loadSubforms(recordId),
        ]);
        if (checklistResult.status === 'rejected') cmaLog.error('Checklist load error:', checklistResult.reason);
        if (subformResult.status === 'rejected') cmaLog.error('Subform load error:', subformResult.reason);

        // Update toolbar - remove is-creating since we now have a record
        document.body.classList.add('has-record');
        document.body.classList.remove('is-creating');
        const formLayoutEl = document.querySelector('.form-layout');
        if (formLayoutEl) {
            formLayoutEl.classList.add('has-record');
            formLayoutEl.classList.remove('is-creating');

            // Set data attributes for ID/GUID/GUID2 for data-driven button URLs
            cmaSetRecordId(recordId, formLayoutEl);   // 0 is a record too (group "Iedereen")
            // Look for guid/guid2 in fields (case-insensitive)
            if (data.fields) {
                const fieldsLower = {};
                Object.keys(data.fields).forEach(k => fieldsLower[k.toLowerCase()] = data.fields[k]);
                formLayoutEl.dataset.recordGuid = fieldsLower.guid || fieldsLower.code || '';
                // [GUID2] was the record's "secret" column in the old toolbar
                formLayoutEl.dataset.recordGuid2 = fieldsLower.secret || fieldsLower.guid2 || '';
            }
        }

        // Update extra button URLs with resolved placeholders (after setting data attributes)
        this.updateExtraButtonUrls();

        // Re-check toolbar overflow (more buttons visible now)
        this.checkToolbarOverflow();

        // Memo heights follow the content (details.asp estimated them per record)
        this.sizeMemosToContent();

        // Execute onLoadJS from form definition (if configured)
        this.executeOnLoadJS(recordId);
    }

    /**
     * Size memo fields to their content: plain textareas grow with the text
     * (library.js autoGrow, the old details.asp did the same), rich-text editors
     * get a height estimated from the text length (35px + ~18px per 65 chars,
     * capped at 450px) like the old form did.
     */
    sizeMemosToContent() {
        if (!this.mainForm) return;
        try {
            if (typeof jQuery !== 'undefined' && jQuery.fn && typeof jQuery.fn.autoGrow === 'function') {
                this.mainForm.querySelectorAll('textarea[data-type="memo"]:not([data-allow-html="true"])').forEach(ta => {
                    const minHeight = Math.max(parseInt(ta.style.height, 10) || 0, 36);
                    jQuery(ta).autoGrow({ minHeight: minHeight });
                });
            }
        } catch (e) {
            cmaLog.warn('sizeMemosToContent (textarea):', e.message);
        }
        if (typeof CKEDITOR === 'undefined') return;
        this.mainForm.querySelectorAll('textarea[data-allow-html="true"]').forEach(ta => {
            const editor = CKEDITOR.instances[ta.name];
            if (!editor) return;
            const apply = () => {
                try {
                    const text = (editor.getData() || '').replace(/<[^>]*>/g, '');
                    const estimate = Math.min(450, Math.max(parseInt(ta.style.height, 10) || 90, 35 + Math.ceil(text.length / 65) * 18 + 60));
                    if (typeof editor.resize === 'function') editor.resize('100%', estimate);
                } catch (e) { /* editor not ready or destroyed */ }
            };
            if (editor.status === 'ready') apply(); else editor.once('instanceReady', apply);
        });
    }

    /**
     * Execute the onLoadJS callback defined in the form definition
     * Called after a record is loaded and all data has been applied
     * @param {string|number} recordId - The loaded record ID
     */
    executeOnLoadJS(recordId) {
        const onLoadJS = this.config?.onLoadJS || CMA?.formConfig?.onLoadJS;
        if (!onLoadJS || typeof onLoadJS !== 'string' || onLoadJS.trim() === '') {
            return;
        }

        try {
            // cmaLog.log('executeOnLoadJS: executing', onLoadJS, 'with recordId:', recordId);
            // Create a function that has recordId in scope
            const fn = new Function('recordId', onLoadJS);
            fn(recordId);
        } catch (e) {
            cmaLog.error('executeOnLoadJS error:', e, 'code:', onLoadJS);
            // Ook in het foutlog (JavaScript Errors): een fout in de onLoadJS van een formulier viel anders alleen in het debuglog
            window.CmaErrorHandler?.report('script', 'onLoadJS van formulier ' + (this.jsonForm || this.formId || '') + ': ' + e.message,
                { stack: e.stack || '', code: String(onLoadJS).slice(0, 500) });
        }
    }

    /**
     * Set form to readonly mode
     * - Hides save/cancel buttons
     * - Shows "Alleen lezen" indicator in toolbar
     * - Makes all form fields readonly
     * @param {boolean} readonly - True to set form as readonly
     */
    setFormReadonly(readonly) {
        // Store readonly state
        this._isReadonly = readonly;

        // Toggle body class for CSS styling
        document.body.classList.toggle('form-readonly', readonly);

        // Show/hide save and cancel buttons (CSS handles this via body.form-readonly)
        const saveBtn = document.getElementById('toolbar_save');
        const cancelBtn = document.getElementById('toolbar_cancel');
        if (saveBtn) saveBtn.style.display = readonly ? 'none' : '';
        if (cancelBtn) cancelBtn.style.display = readonly ? 'none' : '';

        // Show/hide the "Alleen lezen" indicator. In a sidepanel it goes centered
        // in the panel header (.lib_sidepanel_header); otherwise in the detail toolbar.
        if (readonly) {
            this._showReadonlyIndicator();
        } else {
            this._hideReadonlyIndicator();
        }

        // Make all form fields readonly
        if (this.mainForm) {
            const formElements = this.mainForm.querySelectorAll('input, textarea, select');
            formElements.forEach(el => {
                if (readonly) {
                    el.setAttribute('readonly', 'readonly');
                    el.setAttribute('disabled', 'disabled');
                    el.classList.add('is-readonly');
                } else {
                    // Only remove readonly if field doesn't have data-readonly="true"
                    if (el.dataset.readonly === 'true' || el.dataset.newChangableOnly === 'true') {
                        // Ensure per-field readonly stays enforced
                        // Use readonly (not disabled) so the value is still included in FormData
                        el.setAttribute('readonly', 'readonly');
                    } else {
                        el.removeAttribute('readonly');
                        el.removeAttribute('disabled');
                    }
                    el.classList.remove('is-readonly');
                }
            });

            // Disable CKEditor instances
            if (typeof CKEDITOR !== 'undefined' && CKEDITOR.instances && typeof CKEDITOR.instances === 'object') {
                Object.keys(CKEDITOR.instances).forEach(key => {
                    try {
                        const editor = CKEDITOR.instances[key];
                        // Check editor exists, is ready, and has setReadOnly method
                        if (editor && editor.status === 'ready' && typeof editor.setReadOnly === 'function') {
                            editor.setReadOnly(readonly);
                        }
                    } catch (e) {
                        cmaLog.warn('Error setting CKEditor read-only state for', key, ':', e);
                    }
                });
            }

            // Disable lib-switch components
            this.mainForm.querySelectorAll('lib-switch').forEach(sw => {
                if (readonly) {
                    sw.setAttribute('disabled', '');
                } else {
                    sw.removeAttribute('disabled');
                }
            });

            // Set readonly on lib-datepicker and lib-timepicker components
            this.mainForm.querySelectorAll('lib-datepicker, lib-timepicker').forEach(dp => {
                if (readonly) {
                    dp.setAttribute('readonly', '');
                } else {
                    // Only remove readonly if field doesn't have data-readonly="true"
                    if (dp.dataset.readonly !== 'true') {
                        dp.removeAttribute('readonly');
                    }
                }
            });

            // Set disabled on lib-combo components
            this.mainForm.querySelectorAll('lib-combo').forEach(combo => {
                if (readonly) {
                    combo.setAttribute('disabled', '');
                } else {
                    if (combo.dataset.readonly !== 'true') {
                        combo.removeAttribute('disabled');
                    }
                }
            });
        }
    }

    /**
     * Process list data from unified init or regular loadList
     */
    processListData(data) {
        // Refresh DOM reference
        this.listContent = document.getElementById('listContent');
        if (!this.listContent) return;

        // Hide loading indicator (lib-loader component)
        const loadingEl = document.getElementById('listLoader');
        if (loadingEl && loadingEl.hide) loadingEl.hide();

        // Check if filtering is required
        if (data.requiresFilter && data.filterMode === 2) {
            const panel = document.getElementById('searchPanel');
            const btn = document.getElementById('btn_search');
            if (panel) {
                panel.style.display = 'block';
                if (btn) btn.classList.add('active');
            }
        }


        // Update list content
        if (data.treeData && data.treeData.length > 0) {
            // Grouped tree — use cma-tree web component with JSON data
            cmaLog.log('processListData: using cma-tree with', data.treeData.length, 'root nodes');
            const storageKey = 'tree_' + (this.config.formName || this.formId);
            const formClass = this.config.formName ? this.config.formName.toLowerCase().replace(/ /g, '_') : '';
            this.listContent.innerHTML = '';
            this.listContent.style.display = 'block';

            var tree = this.listContent.querySelector('cma-tree');
            if (!tree) {
                tree = document.createElement('cma-tree');
                tree.setAttribute('storage-key', storageKey);
                if (formClass) tree.setAttribute('item-icon', formClass);
                tree.style.display = 'block';
                tree.style.height = '100%';
                this.listContent.appendChild(tree);
            }
            tree.setData(data.treeData);

            // Listen for item clicks — load the record
            if (!tree._formClickBound) {
                tree._formClickBound = true;
                const self = this;
                tree.addEventListener('item-click', function(e) {
                    const recordId = e.detail.id || e.detail.nodeId;
                    if (recordId) {
                        self.loadRecord(recordId);
                    }
                });
            }

            // Select active item if provided
            if (this._activeRecordId) {
                tree.selectById(String(this._activeRecordId));
            }
        } else if (data.html) {
            // Simple tree or table - just set HTML
            this.listContent.innerHTML = data.html;
            this.listContent.style.display = 'block';
        }

        // Initialize tree/table handlers
        if (this.displayMode === this.LIST_MODE.DISPLAY_TREE) {
            this.bindTreeEvents();
            this.highlightSearchTerm();
            // Store field info for field chooser even in tree mode
            if (data.fields && data.fields.length > 0) {
                this._allFields = data.fields.map(f => ({
                    name: f.name,
                    caption: f.caption || f.name,
                    visible: true
                }));
            }
        } else {
            this.initTableFeatures(data);
            this.highlightSearchTerm();
        }

        // Enable predictive prefetching for faster record loading
        this.enablePrefetch();

        // Update toolbar button visibility based on list data (hasGrouping, etc.)
        this.updateToolbarButtons(data);

        // Show status
        if (data.count !== undefined) {
            const statusEl = document.getElementById('listStatus');
            if (statusEl) {
                statusEl.textContent = data.count + ' item' + (data.count !== 1 ? 's' : '');
            }
        }
    }

    /**
     * Cache combo results to sessionStorage
     */
    cacheComboResults(combos) {
        for (const [fieldName, result] of Object.entries(combos)) {
            if (result.success && result.options) {
                cmaComboCache.set(this.formId, fieldName, result.options, cmaGetRecordId(this.formLayout));
            }
        }
    }

    /**
     * Apply cached combo options to form fields
     */
    applyCachedCombos(fieldNames, cachedData) {
        for (const fieldName of fieldNames) {
            let options = cachedData?.[fieldName];
            if (!options) {
                options = cmaComboCache.get(this.formId, fieldName, cmaGetRecordId(this.formLayout));
            }
            if (options) {
                this.applyComboOptions(fieldName, options);
            }
        }
        this.combosLoaded = true;
    }

    /**
     * Get list of combo field names from form
     */
    getComboFields() {
        const selects = document.querySelectorAll('#mainForm select[data-combo="true"], #mainForm select.combo');
        return Array.from(selects).map(s => s.name).filter(n => n);
    }

    /**
     * Get list of search panel combo field names
     */
    getSearchPanelComboFields() {
        const selects = document.querySelectorAll('#searchPanel select[data-combo="true"], #searchPanel select.combo');
        return Array.from(selects).map(s => s.name).filter(n => n);
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // PREDICTIVE PREFETCH - Preload record data on hover
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Prefetch cache - stores prefetched records
     */
    _prefetchCache = new Map();
    _prefetchInFlight = new Set();

    /**
     * Enable predictive prefetching on tree/table items
     * Called after list is rendered
     */
    enablePrefetch() {
        // Add hover handlers to tree items and table rows
        const items = document.querySelectorAll('.tree-item[data-id], .listtable tbody tr[data-id]');
        items.forEach(item => {
            item.addEventListener('mouseenter', (e) => this.handlePrefetchHover(e), { passive: true });
        });
    }

    /**
     * Handle hover for prefetch
     */
    handlePrefetchHover(event) {
        const target = event.currentTarget;
        const recordId = target.dataset.id;
        if (!recordId || recordId === cmaGetRecordId(this.formLayout)) return;

        // Don't prefetch if already in cache or in-flight
        if (this._prefetchCache.has(recordId) || this._prefetchInFlight.has(recordId)) return;

        // Delay prefetch slightly to avoid premature loads during quick scrolling
        setTimeout(() => {
            // Check if still hovering
            if (target.matches(':hover')) {
                this.prefetchRecord(recordId);
            }
        }, 150);
    }

    /**
     * Prefetch a record in the background
     */
    async prefetchRecord(recordId) {
        if (this._prefetchCache.has(recordId) || this._prefetchInFlight.has(recordId)) return;

        this._prefetchInFlight.add(recordId);

        try {
            const response = await fetch(`/cma/form_api.php?action=record&${this.getFormParam()}&id=${recordId}`);
            if (!response.ok) {
                throw new Error(`[prefetchRecord] HTTP ${response.status} ${response.statusText}`);
            }
            const data = await response.json();
            if (data.success) {
                this._prefetchCache.set(recordId, data);
                // Limit cache size to prevent memory issues
                if (this._prefetchCache.size > 20) {
                    const firstKey = this._prefetchCache.keys().next().value;
                    this._prefetchCache.delete(firstKey);
                }
            }
        } catch (error) {
            // cmaLog.log('[Prefetch] Failed for record', recordId);
        } finally {
            this._prefetchInFlight.delete(recordId);
        }
    }

    /**
     * Get prefetched record if available
     */
    getPrefetchedRecord(recordId) {
        return this._prefetchCache.get(recordId) || null;
    }

    /**
     * Initialize direct record mode (when ID parameter is provided)
     * - Hides the list panel
     * - Shows only the detail area
     * - For ID=0: Add mode without subforms
     * - For ID>0: Edit mode with subforms
     * - For copy mode: Load record but treat as new
     */
    initDirectRecordMode() {
        // cmaLog.log('initDirectRecordMode: directRecordId=', this.directRecordId, 'isCopyMode=', this.isCopyMode);
        // Set body class for detail mode - CSS handles all visibility
        this.setDisplayModeClass('detail');

        // Check for copy mode (from data attribute, not window global)
        this.isCopyMode = this._dataCopyMode;

        if (this.directRecordId === null || this.directRecordId === undefined || this.directRecordId === '') {
            // cmaLog.log('initDirectRecordMode: new record mode');
            // Add mode: show empty form, hide subforms
            this.newRecord();
            // Make sure subforms stay hidden for new records (via CSS class)
            document.body.classList.remove('has-subform');
        } else if (this.isCopyMode) {
            // cmaLog.log('initDirectRecordMode: copy mode');
            // Hide form until data is loaded (PHP already sets this, ensure present for JS nav)
            document.body.classList.add('data-loading');
            // Copy mode: load record data but treat as new
            this.loadRecordForCopy(this.directRecordId).finally(() => {
                document.body.classList.remove('data-loading');
            });
        } else {
            // cmaLog.log('initDirectRecordMode: edit mode, calling loadRecord', this.directRecordId);
            // PHP already adds has-record and data-loading classes to body
            // Ensure they're present (e.g. when loaded via JS navigation)
            document.body.classList.add('has-record');
            document.body.classList.add('data-loading');
            // Edit mode: load the specific record
            this.loadRecord(this.directRecordId).then(result => {
                // cmaLog.log('initDirectRecordMode: loadRecord completed, result=', result);
            }).catch(err => {
                cmaLog.error('initDirectRecordMode: loadRecord error:', err);
                // Remove has-record if load failed
                document.body.classList.remove('has-record');
            }).finally(() => {
                // data-loading is removed inside _doLoadRecord, but ensure cleanup for edge cases
                document.body.classList.remove('data-loading');
                // Signal DOM ready via data attribute on form-layout (NO GLOBALS)
                const formLayout = document.querySelector('.form-layout');
                if (formLayout) {
                    formLayout.dataset.ready = 'true';
                }
            });
        }
    }

    /**
     * Set display mode class on body element and update button active states
     * @param {string} mode - 'tree', 'table', or 'detail'
     */
    setDisplayModeClass(mode) {
        const targetClass = 'mode-' + mode;
        // Only modify if needed - avoid removing/re-adding same class which causes flash
        if (!document.body.classList.contains(targetClass)) {
            document.body.classList.remove('mode-tree', 'mode-table', 'mode-detail');
            document.body.classList.add(targetClass);
        }

        // Update button active states
        const btnTree = document.getElementById('btn_treeview');
        const btnTable = document.getElementById('btn_tableview');
        if (btnTree) btnTree.classList.toggle('active', mode === 'tree');
        if (btnTable) btnTable.classList.toggle('active', mode === 'table');
    }

    /**
     * Check if viewport is mobile-sized
     * @returns {boolean} True if mobile viewport
     */
    isMobileViewport() {
        return window.innerWidth < 768;
    }

    /**
     * Read a persisted view-mode cookie. Stored as a cookie (not localStorage) so PHP
     * can read the same value at render time and emit the correct body mode class.
     * @param {string} name Cookie name
     * @returns {?string} Cookie value, or null if unset/unavailable
     */
    _getViewCookie(name) {
        if (typeof CMA !== 'undefined' && CMA.utils && CMA.utils.getCookie) {
            const val = CMA.utils.getCookie(name);
            return (val === '' || val === undefined) ? null : val;
        }
        return null;
    }

    /**
     * Persist a view-mode value as a cookie (path=/, 1-year expiry via CMA.utils.setCookie),
     * replacing the former localStorage so the server can honour it on first paint.
     * @param {string} name Cookie name
     * @param {string} value Cookie value
     */
    _setViewCookie(name, value) {
        if (typeof CMA !== 'undefined' && CMA.utils && CMA.utils.setCookie) {
            CMA.utils.setCookie(name, value);
        }
    }

    /**
     * Load display mode from cookie (so the server can read the same preference)
     * On mobile, defaults to table view as tree is not suited for small screens
     * @returns {number} Display mode (DISPLAY_TREE=1 or DISPLAY_TABLE=2)
     */
    loadDisplayMode() {
        // Mobile always defaults to table mode - tree is not suited for small screens. A form with its own record window
        // (CMA.recordWindows) has no detail panel to show next to a tree.
        if (this.isMobileViewport() || CMA.recordWindows?.[this.jsonForm]) {
            return this.LIST_MODE.DISPLAY_TABLE;
        }

        const cookieKey = 'cma_listMode_' + this.jsonForm;

        // First, check for form-specific stored mode
        const stored = this._getViewCookie(cookieKey);
        if (stored !== null) {
            const mode = parseInt(stored, 10);
            if (mode === this.LIST_MODE.DISPLAY_TABLE || mode === this.LIST_MODE.DISPLAY_TREE) {
                return mode;
            }
        }

        // If no form-specific mode, fall back to global last-used view mode
        const globalMode = this._getViewCookie('cma_lastViewMode');
        if (globalMode !== null) {
            const mode = parseInt(globalMode, 10);
            if (mode === this.LIST_MODE.DISPLAY_TABLE || mode === this.LIST_MODE.DISPLAY_TREE) {
                return mode;
            }
        }

        // Default: table view (all forms are now JSON-based)
        return this.LIST_MODE.DISPLAY_TABLE;
    }

    /**
     * Save display mode to cookie (read by both JS and PHP)
     * @param {number} mode Display mode (DISPLAY_TREE=1 or DISPLAY_TABLE=2)
     */
    saveDisplayMode(mode) {
        const cookieKey = 'cma_listMode_' + this.jsonForm;

        // Save form-specific mode
        this._setViewCookie(cookieKey, mode.toString());
        // Also save as global last-used view mode (used as default for forms without saved preference)
        this._setViewCookie('cma_lastViewMode', mode.toString());
        this.displayMode = mode;
    }

    /**
     * Toggle display mode between tree and table
     */
    toggleDisplayMode() {
        const newMode = this.displayMode === this.LIST_MODE.DISPLAY_TREE
            ? this.LIST_MODE.DISPLAY_TABLE
            : this.LIST_MODE.DISPLAY_TREE;

        // Set mode class immediately to prevent flicker
        this.setDisplayModeClass(newMode === this.LIST_MODE.DISPLAY_TABLE ? 'table' : 'tree');

        // When switching to table mode, save last record ID and clear current selection
        if (newMode === this.LIST_MODE.DISPLAY_TABLE) {
            const currentId = cmaGetRecordId(this.formLayout);
            if (currentId) {
                this.saveLastRecordId(currentId);
            }
            cmaSetRecordId(null, this.formLayout);
            document.body.classList.remove('has-record');
        }

        this.saveDisplayMode(newMode);
        this.loadList();
    }

    /**
     * Save last selected record ID to localStorage
     * Used to restore tree highlighting when switching back to tree mode
     * @param {string|number} recordId - Record ID to save
     */
    saveLastRecordId(recordId) {
        const storageKey = 'cma_lastRecord_' + this.jsonForm;

        try {
            localStorage.setItem(storageKey, String(recordId));
        } catch (e) {
            // cmaLog.log('[localStorage] Last record ID save unavailable:', e.message);
        }
    }

    /**
     * Load last selected record ID from localStorage
     * @returns {string|null} Last record ID or null
     */
    loadLastRecordId() {
        const storageKey = 'cma_lastRecord_' + this.jsonForm;

        try {
            return localStorage.getItem(storageKey);
        } catch (e) {
            // cmaLog.log('[localStorage] Last record ID retrieval unavailable:', e.message);
            return null;
        }
    }

    /**
     * Clear last selected record ID from localStorage
     * Called after deleting a record to prevent loading a deleted record
     */
    clearLastRecordId() {
        const storageKey = 'cma_lastRecord_' + this.jsonForm;

        try {
            localStorage.removeItem(storageKey);
            // cmaLog.log('[localStorage] Cleared last record ID for', storageKey);
        } catch (e) {
            // cmaLog.log('[localStorage] Last record ID clear unavailable:', e.message);
        }
    }

    /**
     * Get current display mode
     * @returns {number} Current display mode
     */
    getDisplayMode() {
        return this.displayMode;
    }

    /**
     * Check if current mode is tree
     * @returns {boolean} True if tree mode
     */
    isTreeMode() {
        return this.displayMode === this.LIST_MODE.DISPLAY_TREE;
    }

    /**
     * Check if current mode is table
     * @returns {boolean} True if table mode
     */
    isTableMode() {
        return this.displayMode === this.LIST_MODE.DISPLAY_TABLE;
    }

    /**
     * Hide the parent field row when form is opened as a subform
     * The parent field (e.g., fkOpleiding) doesn't need to be shown when
     * the form is already filtered by that parent.
     * Note: Required fields are never hidden - they must remain visible for user input/verification.
     */
    hideParentField() {
        if (!this.parentField || !this.mainForm) {
            return;
        }

        // Find the form row for the parent field using data-field-row attribute
        // Try exact match first, then case-insensitive
        let parentRow = this.mainForm.querySelector('tr[data-field-row="' + this.parentField + '"]');

        // If not found, try case-insensitive search
        if (!parentRow) {
            const parentFieldLower = this.parentField.toLowerCase();
            const allRows = this.mainForm.querySelectorAll('tr[data-field-row]');
            for (const row of allRows) {
                if (row.dataset.fieldRow.toLowerCase() === parentFieldLower) {
                    parentRow = row;
                    break;
                }
            }
        }

        if (parentRow) {
            // The parent stays visible as a locked (readonly) field, as details.asp
            // showed it as a label: the user sees which parent the record belongs
            // to. setParentFieldValue() sets the value and the readonly attribute.
            parentRow.classList.add('parent-field-row');
            // cmaLog.log('hideParentField: parent row kept visible (locked) for field', this.parentField);
        } else {
            // cmaLog.log('hideParentField: row not found for field', this.parentField);
        }
    }

    /**
     * Set parent field value when creating a new record in subform context
     * This ensures the new record is linked to the parent record
     * For SELECT/combo fields, waits for combos to be loaded and fetches label if needed
     */
    async setParentFieldValue() {
        if (!this.parentField || !this.parentID || !this.mainForm) {
            return;
        }

        // Wait for combos to be loaded (they have the options we need)
        if (!this.combosLoaded) {
            // cmaLog.log('setParentFieldValue: waiting for combos to load...');
            // Poll for combosLoaded (max 5 seconds)
            let waited = 0;
            while (!this.combosLoaded && waited < 5000) {
                await new Promise(resolve => setTimeout(resolve, 100));
                waited += 100;
            }
            // cmaLog.log('setParentFieldValue: combos loaded after', waited, 'ms');
        }

        // Find the field by name (case-insensitive)
        const parentFieldLower = this.parentField.toLowerCase();
        let field = null;

        // Try direct name match first
        field = this.mainForm.querySelector('[name="' + this.parentField + '"]');

        // If not found, try case-insensitive search
        if (!field) {
            const allFields = this.mainForm.querySelectorAll('input, select, textarea');
            for (const f of allFields) {
                if (f.name && f.name.toLowerCase() === parentFieldLower) {
                    field = f;
                    break;
                }
            }
        }

        if (field) {
            if (field.tagName === 'LIB-COMBO') {
                // lib-combo - fetch label and add option
                try {
                    const url = `/cma/form_api.php?action=combo&${this.getFormParam()}&field=${encodeURIComponent(this.parentField)}&id=${encodeURIComponent(this.parentID)}`;
                    const response = await fetch(url);
                    if (response.ok) {
                        const data = await response.json();
                        if (data.success && data.options && data.options.length > 0) {
                            const label = data.options[0].text || data.label || ('ID: ' + this.parentID);
                            field.addOption(String(this.parentID), label);
                        } else if (data.success && data.label) {
                            field.addOption(String(this.parentID), data.label);
                        }
                    }
                } catch (err) {
                    cmaLog.warn('setParentFieldValue: error fetching label', err);
                }
                field.value = String(this.parentID);
            } else {
                // Regular field - just set value
                field.value = this.parentID;
            }
            // Added from a subform: the parent is given, not a choice (details.asp
            // showed it as a label). Readonly keeps the value in the submission.
            if (typeof field.setAttribute === 'function') {
                field.setAttribute('readonly', '');
                field.setAttribute('data-parent-locked', 'true');
            }
        } else {
            // cmaLog.log('setParentFieldValue: field not found for', this.parentField);
        }
    }

    /**
     * Set filter field value when creating a new record with an active toolbar filter
     * This ensures the new record gets the current filter context (e.g., same opleiding)
     */
    setFilterFieldValue(capturedValue = null) {
        if (!this.mainForm) {
            return;
        }

        // Welke filters mogen een leeg veld invullen? Voorop het eigen
        // toolbarfilter van dit formulier (het bestaande gedrag, inclusief de
        // waarde die van het vorige record is meegenomen), en daarna ELK
        // filter dat de opener via de URL meegaf en waarvan de naam een veld
        // op dit formulier is. Dat tweede is het geval "blok toevoegen terwijl
        // het opleidingsfilter aanstaat": het blok-formulier heeft zelf geen
        // filter met die naam, maar draagt wél een fkOpleiding-veld — en een
        // nieuw blok binnen een gefilterde lijst hoort bij díe opleiding.
        const kandidaten = [];
        const filterFieldName = this.config.filterFieldName;
        if (filterFieldName) {
            const eigen = this.searchFilters?.[filterFieldName] || capturedValue;
            if (eigen) {
                kandidaten.push([filterFieldName, eigen]);
            }
        }
        for (const [naam, waarde] of Object.entries(this.searchFilters || {})) {
            if (waarde && naam !== filterFieldName) {
                kandidaten.push([naam, waarde]);
            }
        }

        for (const [naam, waarde] of kandidaten) {
            // Find the field by name (case-insensitive)
            const naamLower = naam.toLowerCase();
            let field = this.mainForm.querySelector('[name="' + naam + '"]');
            if (!field) {
                const allFields = this.mainForm.querySelectorAll('input, select, textarea, lib-combo');
                for (const f of allFields) {
                    const fname = f.getAttribute('name');
                    if (fname && fname.toLowerCase() === naamLower) {
                        field = f;
                        break;
                    }
                }
            }
            // Een veld dat al een waarde draagt — de gekozen parent voorop —
            // wint altijd van het filter: het filter vult alleen stilte in.
            if (field && !field.value) {
                field.value = waarde;
            }
        }
    }

    /**
     * Initialize lib-combo elements and load their options
     * @param {number} retryCount - Number of retry attempts (internal use)
     * @returns {Promise} Resolves when all combo options are loaded
     */
    initCombos(retryCount = 0) {
        // Collect all combo fields that need loading
        const combosToLoad = [];
        const comboElements = {};
        // Track checklists separately (they need record ID for selection state)
        this.checklistElements = {};

        // Find all lib-combo elements in the form
        const comboEls = this.mainForm?.querySelectorAll('lib-combo') || [];

        comboEls.forEach(combo => {
            const name = combo.getAttribute('name');
            if (!name) return;
            const sourceTable = combo.dataset.sourceTable;
            const isDynamic = combo.dataset.dynamic === 'true';
            const isChecklist = name.startsWith('chklst_');
            const hasAjaxUrl = combo.hasAttribute('ajax-url');

            // Dynamic/AJAX combos are self-sufficient via ajax-url attribute
            // Static combos and checklists need options loaded from server
            if (hasAjaxUrl) {
                // AJAX combo - lib-combo handles search internally
                // Just track for value setting later
                comboElements[name] = combo;
            } else if (sourceTable || !isDynamic) {
                if (isChecklist) {
                    this.checklistElements[name] = combo;
                } else {
                    combosToLoad.push(name);
                    comboElements[name] = combo;
                }
            }
        });

        // Store combo elements reference for later use
        this.comboElements = comboElements;

        // Set up cascading combo filter dependencies (filterByField)
        this.setupComboFilterDependencies();

        // Batch load all combo options in a single request
        if (combosToLoad.length > 0) {
            return this.loadAllComboOptions(combosToLoad, comboElements);
        }

        this.combosLoaded = true;
        return Promise.resolve();
    }

    /**
     * Set up cascading combo filter dependencies.
     * When a combo has data-filter-by-field="fkOpleiding", listen for changes on the
     * fkOpleiding field and reload this combo with filtered options.
     */
    setupComboFilterDependencies() {
        if (!this.mainForm) return;

        this.comboFilterDeps = {}; // parentFieldName -> [{fieldName, combo}]

        this.mainForm.querySelectorAll('lib-combo[data-filter-by-field]').forEach(combo => {
            const fieldName = combo.getAttribute('name');
            const parentFieldName = combo.dataset.filterByField;
            if (!fieldName || !parentFieldName) return;

            if (!this.comboFilterDeps[parentFieldName]) {
                this.comboFilterDeps[parentFieldName] = [];
            }
            this.comboFilterDeps[parentFieldName].push({ fieldName, combo });

            // Listen for changes on the parent field (lib-combo or native input)
            const parentField = this.mainForm.querySelector('[name="' + parentFieldName + '"]');
            if (parentField) {
                parentField.addEventListener('change', () => {
                    const parentValue = parentField.value || '';
                    this.reloadFilteredCombo(fieldName, parentFieldName, parentValue);
                });
            }
        });
    }

    /**
     * Reload a combo's options filtered by a parent field's value.
     * Clears the dependent combo value, fetches filtered options from server,
     * and optionally preserves the current value if still in the filtered set.
     * @param {string} fieldName - The dependent combo field name
     * @param {string} filterByField - The parent field name to filter by
     * @param {string} filterValue - The parent field's current value
     * @param {string} [preserveValue] - Optional value to preserve if still in filtered options
     */
    async reloadFilteredCombo(fieldName, filterByField, filterValue, preserveValue) {
        const combo = this.comboElements?.[fieldName];
        if (!combo) return;

        // If no parent value, clear the combo
        if (!filterValue) {
            combo.value = '';
            combo.setOptions([]);
            return;
        }

        // Invalidate sessionStorage cache for this combo
        const cacheKey = 'combo_' + this.getCacheFormId() + '_' + fieldName;
        try { sessionStorage.removeItem(cacheKey); } catch (e) { /* ignore */ }

        // Fetch filtered options
        const url = '/cma/form_api.php?action=combo&' + this.getFormParam() +
            '&field=' + encodeURIComponent(fieldName) +
            '&filterField=' + encodeURIComponent(filterByField) +
            '&filterValue=' + encodeURIComponent(filterValue) +
            '&recordId=' + encodeURIComponent(cmaGetRecordId(this.formLayout) || '');

        try {
            const response = await fetch(url);
            const data = await response.json();
            if (data.success && data.requires_search) {
                // Too many rows to list: the combo searches through its ajax-url, and the server returns no options here.
                // Replacing the options with that empty list would drop the label of the selected value (the field then shows
                // the bare id). So keep the selected option(s), and make the search follow the parent value.
                const behouden = preserveValue
                    ? (combo.selectedOptions || []).map(function(o) { return { value: String(o.value), label: o.label, group: o.group || null }; })
                    : [];
                if (!preserveValue) {
                    combo.value = '';
                }
                combo.setOptions(behouden);
                const ajaxUrl = combo.getAttribute('ajax-url');
                if (ajaxUrl) {
                    const zoekUrl = new URL(ajaxUrl, window.location.origin);
                    zoekUrl.searchParams.set('filterField', filterByField);
                    zoekUrl.searchParams.set('filterValue', filterValue);
                    combo.setAttribute('ajax-url', zoekUrl.pathname + zoekUrl.search);
                }
                return;
            }
            if (data.success && data.options) {
                const options = data.options.map(function(o) {
                    return { value: String(o.id), label: o.text, group: o.group || null };
                });
                combo.setOptions(options);

                // Preserve value if it exists in filtered options
                if (preserveValue) {
                    const found = options.some(function(o) { return o.value === String(preserveValue); });
                    if (found) {
                        combo.value = String(preserveValue);
                    }
                }
            } else {
                combo.setOptions([]);
            }
        } catch (error) {
            cmaLog.error('reloadFilteredCombo failed for ' + fieldName + ':', error);
        }
    }

    /**
     * After form population, reload dependent combos with filtered options.
     * This ensures combos show only valid options based on the parent field's value.
     */
    applyFilteredComboReload() {
        if (!this.comboFilterDeps) return;

        const self = this;
        Object.keys(this.comboFilterDeps).forEach(function(parentFieldName) {
            const parentField = self.mainForm.querySelector('[name="' + parentFieldName + '"]');
            if (!parentField || !parentField.value) return;

            const parentValue = parentField.value;
            self.comboFilterDeps[parentFieldName].forEach(function(dep) {
                const currentValue = dep.combo.value || '';
                self.reloadFilteredCombo(dep.fieldName, parentFieldName, parentValue, currentValue);
            });
        });
    }

    /**
     * Get the form identifier for caching purposes
     * All forms are now JSON-based, so we always use the form name
     */
    getCacheFormId() {
        return this.jsonForm;
    }

    /**
     * Initialize a dynamic combo with AJAX-based search
     * Used for large tables (>1000 records) where all options cannot be preloaded
     * @param {HTMLSelectElement} selectElement - The select element
     * @param {string} fieldName - Field name for API calls
     */
    initDynamicCombo(comboElement, fieldName) {
        const minSearchLength = parseInt(comboElement.dataset.minSearchLength) || 3;
        const self = this;

        // Build AJAX URL with filter context from URL params
        const urlParams = new URLSearchParams(window.location.search);
        const filterField = urlParams.get('filterField') || '';
        const filterValue = urlParams.get('filterValue') || '';
        const parentID = urlParams.get('parentID') || '';
        const parentField = urlParams.get('parentField') || '';

        let ajaxUrl = `/cma/form_api.php?action=combo&form=${encodeURIComponent(self.jsonForm)}&field=${encodeURIComponent(fieldName)}&recordId=${encodeURIComponent(cmaGetRecordId(self.formLayout) || '')}`;
        if (filterField && filterValue) {
            ajaxUrl += `&filterField=${encodeURIComponent(filterField)}&filterValue=${encodeURIComponent(filterValue)}`;
        }
        if (parentID && parentField) {
            ajaxUrl += `&parentID=${encodeURIComponent(parentID)}&parentField=${encodeURIComponent(parentField)}`;
        }

        // Set AJAX attributes on lib-combo
        comboElement.setAttribute('ajax-url', ajaxUrl);
        comboElement.setAttribute('ajax-id', 'id');
        comboElement.setAttribute('ajax-text', 'text');
        comboElement.setAttribute('min-search', String(minSearchLength));

        // Check pending fields for value/label
        let currentValue = comboElement.value;
        let currentLabel = '';

        if (this.pendingFormFields) {
            const pendingValue = this.pendingFormFields[fieldName];
            const pendingLabel = this.pendingFormFields[fieldName + '__label'];
            if (pendingValue) {
                currentValue = pendingValue;
                currentLabel = pendingLabel || '';
            }
        }

        // If there's a current value, set it with label
        if (currentValue) {
            if (currentLabel) {
                comboElement.addOption(String(currentValue), currentLabel);
                comboElement.value = String(currentValue);
            } else {
                // Fetch label from API
                const apiUrl = `/cma/form_api.php?action=combo&form=${encodeURIComponent(self.jsonForm)}&field=${encodeURIComponent(fieldName)}&id=${encodeURIComponent(currentValue)}`;
                fetch(apiUrl)
                    .then(response => response.json())
                    .then(data => {
                        if (data.success && data.label) {
                            comboElement.addOption(String(currentValue), data.label);
                            comboElement.value = String(currentValue);
                        } else if (data.success && data.options && data.options.length > 0) {
                            const opt = data.options.find(o => o.id == currentValue) || data.options[0];
                            comboElement.addOption(String(opt.id), opt.text);
                            comboElement.value = String(opt.id);
                        } else if (data.success) {
                            cmaLog.error('initDynamicCombo:', `Combobox "${fieldName}": waarde "${currentValue}" niet gevonden in brontabel`, { apiUrl });
                            comboElement.addOption(String(currentValue), `[${currentValue}] - niet gevonden`);
                            comboElement.value = String(currentValue);
                        } else {
                            cmaLog.error('initDynamicCombo:', `Combobox "${fieldName}": ${data.error || 'onbekende fout'}`, { apiUrl, data });
                            comboElement.addOption(String(currentValue), `[${currentValue}] - fout`);
                            comboElement.value = String(currentValue);
                        }
                    })
                    .catch(err => {
                        cmaLog.error('initDynamicCombo:', `Combobox "${fieldName}": netwerk fout - ${err.message}`, { apiUrl });
                        comboElement.addOption(String(currentValue), `[${currentValue}] - laad fout`);
                        comboElement.value = String(currentValue);
                    });
            }
        }

        // Update our reference in comboElements
        if (this.comboElements) {
            this.comboElements[fieldName] = comboElement;
        }
    }

    /**
     * Load all combo options in a single batch request
     * Uses client-side sessionStorage cache to reduce server load
     */
    async loadAllComboOptions(fieldNames, comboElements) {
        // cmaLog.log('loadAllComboOptions: loading', fieldNames.length, 'combos for formId:', this.getCacheFormId());
        try {
            const cacheFormId = this.getCacheFormId();
            const recordId = cmaGetRecordId(this.formLayout);

            // Check cache first (include recordId for record-dependent combos)
            const cacheResult = cmaComboCache.getMultiple(cacheFormId, fieldNames, recordId);
            // cmaLog.log('loadAllComboOptions: cache result - cached:', Object.keys(cacheResult.cached), 'uncached:', cacheResult.uncached);

            // Apply cached options immediately
            for (const fieldName in cacheResult.cached) {
                const selectElement = comboElements[fieldName];
                if (selectElement) {
                    this.applyComboOptions(selectElement, cacheResult.cached[fieldName]);
                }
            }

            // Only fetch uncached fields from server
            if (cacheResult.uncached.length > 0) {
                // The record (ID) is for options that depend on it (combo SQL with [ID])
                const url = `/cma/form_api.php?action=combos&${this.getFormParam()}&fields=${encodeURIComponent(cacheResult.uncached.join(','))}`
                    + (recordId ? `&ID=${encodeURIComponent(recordId)}` : '');
                // cmaLog.log('loadAllComboOptions: fetching', url);
                const response = await fetch(url);
                if (!response.ok) {
                    throw new Error(`[loadAllComboOptions] HTTP ${response.status} ${response.statusText}`);
                }
                const data = await response.json();
                // cmaLog.log('loadAllComboOptions: response', data.success, data.error || '', 'combos:', data.combos ? Object.keys(data.combos) : 'none');

                // Report API-level errors (cmaLog.error auto-reports to error panel via lib-log.js)
                if (!data.success) {
                    cmaLog.error('loadAllComboOptions:', `Combo's laden mislukt: ${data.error || 'Onbekende fout'}`, { url, response: data });
                }

                if (data.success && data.combos) {
                    const toCache = {};

                    // Apply options to each combo
                    for (const fieldName of cacheResult.uncached) {
                        const comboData = data.combos[fieldName];
                        const selectElement = comboElements[fieldName];

                        // Report individual combo errors (cmaLog.error auto-reports to error panel)
                        if (comboData && !comboData.success) {
                            cmaLog.error('loadAllComboOptions:', `Combobox "${fieldName}": ${comboData.error || 'Laden mislukt'}`, { url, comboData });
                        }

                        if (comboData && comboData.success && selectElement) {
                            // Check if this combo requires dynamic search (large table)
                            if (comboData.requires_search) {
                                selectElement.dataset.requiresSearch = 'true';
                                selectElement.dataset.minSearchLength = comboData.min_search_length || 3;
                                this.initDynamicCombo(selectElement, fieldName);
                                // cmaLog.log('loadAllComboOptions: field requires search', fieldName, {
                                //     tableCount: comboData.table_count,
                                //     minSearchLength: comboData.min_search_length
                                // });
                            } else if (comboData.options) {
                                this.applyComboOptions(selectElement, comboData.options);
                                // Prepare for caching
                                toCache[fieldName] = comboData.options;
                            }
                        }
                    }

                    // Store in cache (include recordId for record-dependent combos)
                    cmaComboCache.setMultiple(cacheFormId, toCache, recordId);
                }
            }
        } catch (error) {
            // Build informative error message
            const errorMsg = error?.message || (error && String(error) !== '[object Object]' ? String(error) : null) || 'Network or parsing error';
            // Use warning (not error) since we'll try individual fallback
            cmaLog.warn('Batch combo load failed, trying individual requests:', errorMsg);
            // Fallback to individual requests if batch fails
            for (const fieldName of fieldNames) {
                await this.loadComboOptions(fieldName, comboElements[fieldName]);
            }
        } finally {
            this.combosLoaded = true;
            // Re-apply pending fields if record was loaded before combos
            if (this.pendingFormFields) {
                this.populateForm(this.pendingFormFields);
                this.pendingFormFields = null;
                // Reload dependent combos with filtered options after deferred populate
                this.applyFilteredComboReload();
            }
            // Re-apply filter field value after combos load (new record mode)
            // When setFilterFieldValue() runs before combo options are loaded,
            // the select has no matching <option> and the value is lost.
            if (document.body.classList.contains('is-creating')) {
                this.setFilterFieldValue();
            }
        }
    }

    /**
     * Apply options to a combo element
     */
    applyComboOptions(comboElement, options) {
        const fieldName = comboElement.getAttribute('name');

        // Set options on the lib-combo element
        comboElement.setOptions(options.map(opt => ({
            value: String(opt.id),
            label: opt.text
        })));

        // Restore value - either from current value or from pending form fields
        let valueToRestore = comboElement.value;
        let labelToUse = null;

        if (!valueToRestore && this.pendingFormFields) {
            // Case-insensitive lookup in pending fields
            const lowerFieldName = fieldName.toLowerCase();
            for (const [key, val] of Object.entries(this.pendingFormFields)) {
                if (key.toLowerCase() === lowerFieldName) {
                    valueToRestore = val;
                    break;
                }
            }
        }

        // Get label from __label field if available
        if (valueToRestore && this.pendingFormFields) {
            const labelFieldName = fieldName + '__label';
            for (const [key, val] of Object.entries(this.pendingFormFields)) {
                if (key.toLowerCase() === labelFieldName.toLowerCase()) {
                    labelToUse = val;
                    break;
                }
            }
        }

        // If value doesn't exist in options but we have a label, add a temporary option
        if (valueToRestore && labelToUse) {
            const valueExists = options.some(o => String(o.id) == String(valueToRestore));
            if (!valueExists) {
                comboElement.addOption(String(valueToRestore), labelToUse);
            }
        }

        if (valueToRestore) {
            comboElement.value = String(valueToRestore);
        }
    }

    /**
     * Load combo options from server (single combo - for dynamic refresh)
     * @param {string} fieldName - Field name
     * @param {HTMLElement} selectElement - Select element
     * @param {boolean} forceRefresh - Skip cache if true
     */
    async loadComboOptions(fieldName, selectElement, forceRefresh = false) {
        try {
            const cacheFormId = this.getCacheFormId();
            const recordId = cmaGetRecordId(this.formLayout);

            // Check cache first (unless forcing refresh)
            if (!forceRefresh) {
                const cachedOptions = cmaComboCache.get(cacheFormId, fieldName, recordId);
                if (cachedOptions) {
                    this.applyComboOptions(selectElement, cachedOptions);
                    return;
                }
            }

            const response = await fetch(`/cma/form_api.php?action=combo&${this.getFormParam()}&field=${encodeURIComponent(fieldName)}`);
            if (!response.ok) {
                throw new Error(`[loadComboOptions] HTTP ${response.status} ${response.statusText} for ${fieldName}`);
            }
            const data = await response.json();

            if (data.success) {
                // Check if this combo requires search (large table)
                if (data.requires_search) {
                    selectElement.dataset.requiresSearch = 'true';
                    selectElement.dataset.minSearchLength = data.min_search_length || 3;
                    // Reinitialize as dynamic AJAX combo
                    this.initDynamicCombo(selectElement, fieldName);
                    // cmaLog.log('loadComboOptions: field requires search', fieldName, {
                    //     tableCount: data.table_count,
                    //     minSearchLength: data.min_search_length
                    // });
                } else if (data.options) {
                    this.applyComboOptions(selectElement, data.options);
                    // Store in cache (include recordId for record-dependent combos)
                    cmaComboCache.set(cacheFormId, fieldName, data.options, recordId);
                }
            } else {
                // API returned success:false (cmaLog.error auto-reports to error panel)
                cmaLog.error('loadComboOptions:', `Combobox "${fieldName}": ${data.error || 'Laden mislukt'}`, { data });
            }
        } catch (error) {
            // Network/parsing error (cmaLog.error auto-reports to error panel)
            const errorMsg = error?.message || 'Network or parsing error';
            cmaLog.error('loadComboOptions:', `Combobox "${fieldName}": ${errorMsg}`, { originalError: error?.message, stack: error?.stack });
        }
    }

    /**
     * Load checklist options for all checklist fields
     * @param {string} recordId - The record ID to load selections for
     * @param {boolean} [copy] - Selections of the record a new one is copied from: they count as changes
     */
    async loadChecklists(recordId, copy = false) {
        if (!this.checklistElements || Object.keys(this.checklistElements).length === 0) {
            return;
        }

        for (const [fieldName, selectElement] of Object.entries(this.checklistElements)) {
            try {
                // Extract control ID from field name (chklst_XXX -> XXX)
                const controlId = selectElement.dataset.controlId || fieldName.replace('chklst_', '');
                const response = await fetch(`/cma/form_api.php?action=checklist&${this.getFormParam()}&controlId=${encodeURIComponent(controlId)}&id=${encodeURIComponent(recordId || '-1')}`);

                if (!response.ok) {
                    throw new Error(`[Checklist] HTTP ${response.status} ${response.statusText} for ${fieldName}`);
                }

                const data = await response.json();

                if (data.success && Array.isArray(data.options)) {
                    // Build options and selected values for lib-combo
                    const selectedIds = [];
                    const comboOptions = data.options.map(opt => {
                        if (opt.selected) {
                            selectedIds.push(String(opt.id));
                        }
                        return { value: String(opt.id), label: opt.text, group: opt.group || null };
                    });

                    selectElement.setOptions(comboOptions);
                    if (selectedIds.length > 0) {
                        selectElement.value = selectedIds;
                    }

                    // Update hidden fields for form submission
                    const allIds = data.options.map(o => o.id).join(',');
                    const infoField = this.mainForm.querySelector(`input[name="chklstinfo_${controlId}"]`);
                    const allField = this.mainForm.querySelector(`input[name="chklstall_${controlId}"]`);
                    if (infoField) infoField.value = data.options.length;
                    if (allField) allField.value = allIds;
                    // The options arrive after captureOriginalValues(): without this every save and every
                    // "unsaved changes" question listed all checklists as changed.
                    if (!copy) {
                        [selectElement, infoField, allField].forEach(field => {
                            if (field) field.dataset.originalValue = this.componentFieldValue(field);
                        });
                    }
                } else if (data.success && data.options && !Array.isArray(data.options)) {
                    cmaLog.error(`[Checklist] Invalid options format for ${fieldName}: expected array, got`, typeof data.options);
                }
            } catch (error) {
                cmaLog.error(`[Checklist] Error loading checklist ${fieldName}:`, error.message || error);
            }
        }
    }

    /**
     * Initialize HTML editors once (lazy initialization)
     * Only initializes on first call to avoid duplicate initialization
     * @returns {boolean} - true if initialization was triggered, false if skipped
     */
    initHtmlEditorsOnce() {
        // cmaLog.log('[initHtmlEditorsOnce] ENTRY - flag:', this.htmlEditorsInitialized, 'mainForm:', !!this.mainForm);

        if (this.htmlEditorsInitialized) {
            // cmaLog.log('[initHtmlEditorsOnce] SKIPPED - already initialized');
            return false;
        }
        this.htmlEditorsInitialized = true;
        // cmaLog.log('[initHtmlEditorsOnce] Flag set to true, registering jQuery ready handler');

        // Wrap in jQuery ready to ensure DOM is fully loaded
        try {
            jQuery(() => {
                // cmaLog.log('[initHtmlEditorsOnce] jQuery ready fired, document.readyState:', document.readyState);

                // Small delay to ensure all scripts have loaded
                setTimeout(() => {
                    // cmaLog.log('[initHtmlEditorsOnce] 50ms timeout fired, calling initHtmlEditors');
                    try {
                        const editorResult = this.initHtmlEditors();
                        // cmaLog.log('[initHtmlEditorsOnce] initHtmlEditors returned:', editorResult);
                    } catch (e) {
                        cmaLog.error('[initHtmlEditorsOnce] initHtmlEditors EXCEPTION:', e.message, e.stack);
                    }


                    // Initialize content block editing for fields with data-use-blockedit="true"
                    // blockedit_init() is provided by blockedit.js and looks for .blockedit containers
                    // cmaLog.log('[initHtmlEditorsOnce] blockedit_init available:', typeof blockedit_init === 'function');
                    if (typeof blockedit_init === 'function') {
                        // Wait for CKEditor instances to be created (longer delay for reliability)
                        setTimeout(() => {
                            // cmaLog.log('[initHtmlEditorsOnce] 300ms timeout fired, calling blockedit_init');
                            try {
                                blockedit_init();
                                // cmaLog.log('[initHtmlEditorsOnce] blockedit_init completed');
                            } catch (e) {
                                cmaLog.error('[initHtmlEditorsOnce] blockedit_init EXCEPTION:', e.message, e.stack);
                            }
                        }, 300);
                    }
                }, 50);
            });
            // cmaLog.log('[initHtmlEditorsOnce] jQuery ready handler registered successfully');
            return true;
        } catch (e) {
            cmaLog.error('[initHtmlEditorsOnce] EXCEPTION registering jQuery ready:', e.message, e.stack);
            return false;
        }
    }

    /**
     * Initialize HTML editors (CKEditor) for memo fields with allowHtml
     * @param {number} retryCount - Number of retry attempts (internal use)
     * @returns {string} - Status message describing what happened
     */
    initHtmlEditors(retryCount = 0) {
        // cmaLog.log('[initHtmlEditors] ENTRY - retryCount:', retryCount, 'mainForm:', !!this.mainForm);

        // Check if we have any textareas that need HTML editing
        const htmlTextareas = this.mainForm?.querySelectorAll('textarea[data-allow-html="true"]') || [];
        // cmaLog.log('[initHtmlEditors] Found textareas with data-allow-html="true":', htmlTextareas.length);

        if (htmlTextareas.length === 0) {
            // Also check for .blockedit containers
            const blockeditContainers = this.mainForm?.querySelectorAll('.blockedit') || [];
            // cmaLog.log('[initHtmlEditors] Found .blockedit containers:', blockeditContainers.length);
            // cmaLog.log('[initHtmlEditors] EXIT - no HTML textareas found');
            return 'no-textareas';
        }

        // Log each textarea found
        htmlTextareas.forEach((ta, i) => {
            // cmaLog.log('[initHtmlEditors] Textarea[' + i + ']:', {
            //     name: ta.name,
            //     id: ta.id,
            //     limitedHtml: ta.dataset.limitedHtml,
            //     noSpamJs: ta.dataset.noSpamJs,
            //     valueLength: ta.value?.length || 0,
            //     visible: ta.offsetParent !== null
            // });
        });

        // De editor-instellingen komen uit de config van DIT formulier, niet uit
        // window.CMA.formConfig. main.js bewaart hele pagina's (cacheCurrentPage) en
        // zet ze later terug; die globale hoort dan bij het formulier dat je intussen
        // bezocht. Voor de editor gaat dat over allowBR, customCSS en extraPlugins —
        // en die laatste bepaalt of de literatuur-plugin meekomt, wat per klant
        // verschilt. JSON-formulieren roepen SetFKEditorConfig niet aan; de config
        // zit in this.config.editorConfig.
        if (this.config?.editorConfig && typeof CMA.editor?.setConfig === 'function') {
            CMA.editor.setConfig(this.config.editorConfig);
        }

        // Check if CKEDITOR and CreateFKEditor function are available
        const ckeditorAvailable = typeof CKEDITOR !== 'undefined';
        const createFKEditorAvailable = typeof CreateFKEditor === 'function';
        // cmaLog.log('[initHtmlEditors] CKEDITOR available:', ckeditorAvailable, 'CreateFKEditor available:', createFKEditorAvailable);

        if (!ckeditorAvailable || !createFKEditorAvailable) {
            // Retry up to 10 times with 200ms delay (2 seconds total)
            if (retryCount < 10) {
                // cmaLog.log('[initHtmlEditors] Dependencies not ready, scheduling retry', retryCount + 1, 'in 200ms');
                setTimeout(() => this.initHtmlEditors(retryCount + 1), 200);
                return 'retry-scheduled-' + (retryCount + 1);
            }
            cmaLog.error('[initHtmlEditors] EXIT - CKEDITOR/CreateFKEditor not available after 10 retries');
            return 'dependencies-failed';
        }

        // Log existing CKEDITOR instances
        const existingInstances = Object.keys(CKEDITOR.instances || {});
        // cmaLog.log('[initHtmlEditors] Existing CKEDITOR instances:', existingInstances);

        // Register instanceReady listener once (if not already done)
        // This ensures textarea data is synced to CKEditor when it becomes ready
        if (!this._ckeditorListenerRegistered) {
            this._ckeditorListenerRegistered = true;
            // cmaLog.log('[initHtmlEditors] Registering CKEDITOR instanceReady listener');
            CKEDITOR.on('instanceReady', (evt) => {
                const editor = evt.editor;
                const editorName = editor.name;

                // cmaLog.log('[CKEditor] instanceReady:', editorName);

                // Sync textarea value to CKEditor when it becomes ready
                const textarea = this.mainForm?.querySelector(`textarea[name="${editorName}"]`);
                // cmaLog.log('[CKEditor] textarea found:', !!textarea, 'value length:', textarea?.value?.length || 0);

                if (textarea && textarea.value) {
                    const currentData = editor.getData();
                    // cmaLog.log('[CKEditor] editor current data length:', currentData?.length || 0);
                    if (!currentData || currentData.trim() === '') {
                        // cmaLog.log('[CKEditor] syncing textarea value to editor:', editorName, 'value:', textarea.value.substring(0, 50));
                        editor.setData(textarea.value);
                    } else {
                        // cmaLog.log('[CKEditor] editor already has data, not overwriting');
                    }
                }

                // Track changes
                editor.on('change', () => this.setDirty(true));
            });
        } else {
            // cmaLog.log('[initHtmlEditors] instanceReady listener already registered');
        }

        let created = 0;
        let skipped = 0;
        let errors = 0;

        // Fresh init pass: clear the per-field ready-watchdog attempt counters so a
        // field that gave up on a previous form gets a clean set of retries now.
        // (The watchdog's own recreate calls createEditorForField() directly, not
        // this method, so its running count is preserved.)
        this._editorWatchAttempts = {};

        htmlTextareas.forEach(textarea => {
            const name = textarea.name;

            // Skip if already initialized
            if (CKEDITOR.instances[name]) {
                // cmaLog.log('[initHtmlEditors] Skipping', name, '- already has CKEDITOR instance');
                skipped++;
                return;
            }

            if (this.createEditorForField(name)) {
                created++;
            } else {
                errors++;
            }
        });

        const result = 'created:' + created + ' skipped:' + skipped + ' errors:' + errors;
        // cmaLog.log('[initHtmlEditors] EXIT -', result);
        return result;
    }

    /**
     * Create the CKEditor for one memo field and arm the ready-watchdog.
     *
     * CKEDITOR.replace() (via CreateFKEditor) registers the instance synchronously
     * but builds the skin/iframe asynchronously; on this CMA's CKEditor 4.5.7 that
     * build can stall, leaving the instance stuck at status 'unloaded' with no
     * chrome and the source textarea hidden. watchEditorReady() recovers from that
     * exactly the way blockedit.js does for content-block editors: destroy the
     * half-built instance and create it again. Returns true if replace() was called.
     */
    createEditorForField(name) {
        const textarea = this.mainForm?.querySelector(`textarea[name="${name}"]`);
        if (!textarea) return false;

        const isSimple = textarea.dataset.limitedHtml === 'true';
        const noSpamJs = textarea.dataset.noSpamJs === 'true';
        // Use the textarea's height so CKEditor starts at the right size (avoids
        // flicker). offsetHeight works when visible; style.height works when in a
        // hidden panel; rows * 18 matches FormRenderer.php as the final fallback.
        const rows = parseInt(textarea.getAttribute('rows')) || 0;
        const editorHeight = textarea.offsetHeight || parseInt(textarea.style.height) || (rows > 0 ? rows * 18 : 300);

        try {
            // Signature: CreateFKEditor(fieldname, nSize, bSpamJS, nHeight, bSimple, bNoToolbar)
            CreateFKEditor(name, 0, noSpamJs, editorHeight, isSimple, false);
        } catch (e) {
            cmaLog.error('[createEditorForField] CreateFKEditor EXCEPTION for', name, ':', e.message, e.stack);
            return false;
        }

        const editor = CKEDITOR.instances[name];
        if (editor) {
            this.watchEditorReady(name, editor);
        }
        return true;
    }

    /**
     * Watchdog for the async part of CKEDITOR.replace(). The instance registers
     * synchronously, but the skin/iframe build is async and, on CKEditor 4.5.7, can
     * stall (instance stuck at 'unloaded', no chrome, textarea left hidden). If the
     * editor is not 'ready' after 1s, destroy the half-built instance and recreate
     * it — the same create/destroy recovery blockedit.js relies on. After 2 failed
     * attempts, give up and leave the raw textarea usable (visible, marked
     * .ckeditor-fallback) so the content is never lost behind a hidden field.
     */
    watchEditorReady(name, editor) {
        this._editorWatchAttempts = this._editorWatchAttempts || {};

        editor.on('instanceReady', () => {
            delete this._editorWatchAttempts[name];
        });

        setTimeout(() => {
            // Only act when this exact instance is still current and not ready.
            if (CKEDITOR.instances[name] !== editor || editor.status === 'ready') {
                return;
            }
            // Status 'loaded' = skin/plugins are initializing — the build is
            // PROGRESSING, just slow. Destroying it now makes its async plugin
            // init run against a destroyed editor (the ckeditor.js
            // "reading 'allow'" TypeError from fakeobjects). Give it one more
            // watchdog cycle instead; only a true stall (still 'unloaded')
            // warrants destroy+recreate.
            if (editor.status === 'loaded') {
                setTimeout(() => {
                    if (CKEDITOR.instances[name] === editor && editor.status !== 'ready') {
                        cmaLog.warn('[watchEditorReady] "' + name + '" stuck at loaded — destroying and recreating');
                        this.destroyStalledEditor(name, editor);
                        this.createEditorForField(name);
                    }
                }, 1000);
                return;
            }
            this._editorWatchAttempts[name] = (this._editorWatchAttempts[name] || 0) + 1;

            if (this._editorWatchAttempts[name] > 2) {
                cmaLog.error('[watchEditorReady] "' + name + '" not ready after ' +
                    this._editorWatchAttempts[name] + ' attempts — leaving the raw textarea usable.');
                this.destroyStalledEditor(name, editor);
                const textarea = this.mainForm?.querySelector(`textarea[name="${name}"]`);
                if (textarea) {
                    textarea.style.visibility = 'visible';
                    textarea.classList.add('ckeditor-fallback');
                }
                return;
            }

            cmaLog.warn('[watchEditorReady] "' + name + '" not ready after 1s — destroying and recreating (attempt ' +
                this._editorWatchAttempts[name] + ')');
            this.destroyStalledEditor(name, editor);
            this.createEditorForField(name);
        }, 1000);
    }

    /**
     * Destroy a (possibly half-built) CKEditor instance defensively. destroy(true)
     * (noUpdate — the textarea already holds the content) can throw on a stalled
     * instance; then deregister it by hand and remove any stray chrome so a
     * recreate can succeed.
     */
    destroyStalledEditor(name, editor) {
        try {
            editor.destroy(true); // true = do not update the source element
        } catch (e) {
            try { delete CKEDITOR.instances[name]; } catch (e2) { /* noop */ }
            const stray = document.getElementById('cke_' + name);
            if (stray && stray.parentNode) {
                stray.parentNode.removeChild(stray);
            }
        }
        // Async plugin-init callbacks queued before the destroy can still fire
        // against this instance (e.g. fakeobjects calls editor.filter.allow()
        // → "reading 'allow'" TypeError). Leave a no-op filter behind so those
        // late callbacks land harmlessly.
        if (!editor.filter) {
            const noop = function () { return false; };
            editor.filter = { allow: noop, disallow: noop, check: noop, addTransformations: noop, addFeature: noop, addContentForms: noop };
        }
    }

    /**
     * Bind DOM events
     */
    bindEvents() {
        // Search input (legacy quickSearch)
        const searchInput = document.getElementById('quickSearch');
        if (searchInput) {
            let searchTimeout;
            searchInput.addEventListener('input', (e) => {
                clearTimeout(searchTimeout);
                searchTimeout = setTimeout(() => {
                    this.searchTerm = e.target.value;
                    this.currentPage = 1;
                    this.loadList();
                }, 300);
            });
            // Prevent Enter from submitting form
            searchInput.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                }
            });
        }

        // lib-search-input component (toolbar search)
        const libSearchInput = document.getElementById('searchfor');
        if (libSearchInput && libSearchInput.tagName === 'LIB-SEARCH-INPUT') {
            // cmaLog.log('[FormController] Setting up lib-search-input event listeners');
            // Search as you type
            libSearchInput.addEventListener('input', (e) => {
                // Handle both custom event (e.detail.value) and native input event (e.target.value)
                const value = e.detail?.value ?? e.target?.value ?? '';
                // cmaLog.log('[FormController] lib-search-input input event, value:', value);
                this.searchAsYouType(value);
            });
            // Enter key triggers server-side search
            libSearchInput.addEventListener('search', () => {
                // cmaLog.log('[FormController] lib-search-input search event');
                this.handleSearch();
            });
            // Clear also triggers filter reset
            libSearchInput.addEventListener('clear', () => {
                // cmaLog.log('[FormController] lib-search-input clear event');
                this.searchAsYouType('');

                // Also clear lib-table filters if present
                const libTable = document.querySelector('lib-table');
                if (libTable && typeof libTable.clearFilters === 'function') {
                    libTable.clearFilters();
                }

                // Force show all rows (in case searchAsYouType didn't find them)
                document.querySelectorAll('table.listtable tbody tr.listrow').forEach(row => {
                    row.style.display = '';
                });
                // Also try within lib-table
                if (libTable) {
                    libTable.querySelectorAll('tbody tr.listrow').forEach(row => {
                        row.style.display = '';
                    });
                }
            });
        } else if (libSearchInput) {
            // cmaLog.log('[FormController] searchfor found but not lib-search-input, tagName:', libSearchInput.tagName);
        }

        // Toolbar buttons - only bind if not already bound (prevents duplicate handlers)
        // IMPORTANT: Scope to .toolbar and .detail-toolbar to avoid binding context menu items
        // (.cma-context-menu also uses data-action attributes)
        const actionButtons = document.querySelectorAll('.toolbar [data-action], .detail-toolbar [data-action], .form-layout [data-action], .no-data [data-action]');
        actionButtons.forEach(btn => {
            // Skip context menu items (they have their own handler in CmaInlineEdit)
            if (btn.closest('.cma-context-menu')) return;
            // Skip if already bound to prevent duplicate event handlers
            if (btn._cmaActionBound) return;
            btn._cmaActionBound = true;

            btn.addEventListener('click', (e) => {
                e.preventDefault();
                // A muted or disabled button does nothing, also for a click that
                // arrives without the pointer (keyboard, script): same as disabled.
                const tbBtn = btn.closest('.tb-btn');
                if (tbBtn && (tbBtn.classList.contains('muted') || tbBtn.classList.contains('disabled'))) return;
                this.handleToolbarAction(btn.dataset.action, btn.dataset);
            });
        });

        // Form change detection
        if (this.mainForm) {
            this.mainForm.addEventListener('change', () => this.setDirty(true));
            // Debounce input events to avoid excessive setDirty calls on every keystroke
            const debouncedSetDirty = cmaDebounce(() => this.setDirty(true), 150);
            this.mainForm.addEventListener('input', debouncedSetDirty);

            // lib-combo change events bubble, but listen explicitly for clarity
            this.mainForm.querySelectorAll('lib-combo').forEach(combo => {
                combo.addEventListener('change', () => this.setDirty(true));
            });

            // Note: CKEditor instanceReady listener is registered in initHtmlEditors()
            // where we know CKEDITOR is available (after retry logic succeeds)

            // Checkbox/switch clicks
            this.mainForm.querySelectorAll('.switch').forEach(sw => {
                sw.addEventListener('click', () => this.setDirty(true));
            });

            // URL input changes - enable/disable preview button based on value
            this.mainForm.addEventListener('input', (e) => {
                if (e.target.matches('.url-display-input')) {
                    const fieldName = e.target.name;
                    const urlPreviewBtn = this.mainForm.querySelector(`[data-url-link="${fieldName}"]`);
                    if (urlPreviewBtn) {
                        const hasValue = e.target.value.trim() !== '';
                        urlPreviewBtn.href = hasValue ? e.target.value : '#';
                        urlPreviewBtn.classList.toggle('disabled', !hasValue);
                    }
                }
            });

            // Datepicker changes - custom datepicker uses .datefield class
            // The datepicker calls element.onchange() directly, so we need to set the onchange handler
            this.mainForm.querySelectorAll('.datefield').forEach(input => {
                const originalOnChange = input.onchange;
                input.onchange = () => {
                    if (originalOnChange) originalOnChange.call(input);
                    this.setDirty(true);
                };
            });

            // Time field shortcuts - format shortcuts on blur
            // Examples: "8" -> "8:00", "14" -> "14:00", "830" -> "8:30", "1430" -> "14:30"
            this.mainForm.querySelectorAll('.timefield, [data-type="time"], [data-validation="time"]').forEach(input => {
                input.addEventListener('blur', () => {
                    const val = input.value.trim();
                    if (!val) return;

                    let formatted = null;

                    // Just a number 0-23: treat as hour
                    if (/^\d{1,2}$/.test(val)) {
                        const hour = parseInt(val, 10);
                        if (hour >= 0 && hour <= 23) {
                            formatted = String(hour).padStart(2, '0') + ':00';
                        }
                    }
                    // 3 digits: h:mm (e.g., 830 -> 8:30)
                    else if (/^\d{3}$/.test(val)) {
                        const hour = parseInt(val[0], 10);
                        const min = parseInt(val.substring(1), 10);
                        if (hour >= 0 && hour <= 9 && min >= 0 && min <= 59) {
                            formatted = '0' + hour + ':' + String(min).padStart(2, '0');
                        }
                    }
                    // 4 digits: hhmm (e.g., 1430 -> 14:30)
                    else if (/^\d{4}$/.test(val)) {
                        const hour = parseInt(val.substring(0, 2), 10);
                        const min = parseInt(val.substring(2), 10);
                        if (hour >= 0 && hour <= 23 && min >= 0 && min <= 59) {
                            formatted = String(hour).padStart(2, '0') + ':' + String(min).padStart(2, '0');
                        }
                    }
                    // h:m or hh:m or h:mm (normalize to hh:mm)
                    else if (/^\d{1,2}:\d{1,2}$/.test(val)) {
                        const parts = val.split(':');
                        const hour = parseInt(parts[0], 10);
                        const min = parseInt(parts[1], 10);
                        if (hour >= 0 && hour <= 23 && min >= 0 && min <= 59) {
                            formatted = String(hour).padStart(2, '0') + ':' + String(min).padStart(2, '0');
                        }
                    }

                    if (formatted && formatted !== val) {
                        input.value = formatted;
                        this.setDirty(true);
                    }
                });
            });
        }

        // Keyboard shortcuts - tracked for cleanup
        this.addTrackedListener(document, 'keydown', (e) => {
            if (e.ctrlKey || e.metaKey) {
                if (e.key === 's') {
                    e.preventDefault();
                    this.handleToolbarAction('save');
                }
            }
            // Delete key triggers record deletion when not in an editable field
            if (e.key === 'Delete' && !e.ctrlKey && !e.metaKey && !e.altKey) {
                const tag = e.target.tagName;
                const isEditable = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT'
                    || e.target.isContentEditable
                    || e.target.closest('lib-combo, lib-datepicker, lib-timepicker, cma-blockeditor');
                if (!isEditable && cmaGetRecordId(this.formLayout)) {
                    e.preventDefault();
                    this.handleToolbarAction('delete');
                }
            }
        });

        // Prevent accidental navigation when dirty - tracked for cleanup
        this.addTrackedListener(window, 'beforeunload', (e) => {
            if (cmaGetIsDirty(this.formLayout)) {
                e.preventDefault();
                e.returnValue = 'Je hebt niet-opgeslagen wijzigingen. De pagina verlaten?';
                return e.returnValue;
            }
        });

        // Subform tabs - listen for tab-select event from cma-tabs component
        const subformTabs = document.getElementById('subformTabs');
        if (subformTabs) {
            subformTabs.addEventListener('tab-select', (e) => {
                // The programmatic restore in loadSubforms sets `selected` itself and
                // drives its own load — skip here to avoid a duplicate load + cookie write.
                if (this._suppressSubformTabEvent) return;
                this.activateSubformTab(e.detail.index, true, e.detail.id);
                // Remember the active subform tab per form so it is restored on reload.
                this._setViewCookie('cma_subformTab_' + this.jsonForm, String(e.detail.index));
            });
        }

        // "Add related record" plus buttons next to comboboxes
        if (this.mainForm) {
            this.mainForm.addEventListener('click', (e) => {
                const addBtn = e.target.closest('.btn-add-related');
                if (!addBtn) return;
                e.preventDefault();
                e.stopPropagation();
                this.openAddRelatedPopup(addBtn);
            });

            // Password visibility toggle (pwd_view spans with data-toggle-field)
            this.mainForm.addEventListener('click', (e) => {
                const pwdToggle = e.target.closest('.pwd_view[data-toggle-field]');
                if (!pwdToggle) return;
                e.preventDefault();
                this.togglePasswordVisibility(pwdToggle);
            });

            // Image/file field controls - delegate to form level
            this.mainForm.addEventListener('click', (e) => {
                const target = e.target.closest('[data-select-field], [data-clear-field], [data-preview-field], [data-edit-field], [data-video-view]');
                if (!target) return;

                e.preventDefault();
                const fieldName = target.dataset.selectField || target.dataset.clearField ||
                                  target.dataset.previewField || target.dataset.editField ||
                                  target.dataset.videoView;

                if (target.dataset.selectField) {
                    this.openImageFileSelector(fieldName, target.dataset.path);
                } else if (target.dataset.editField) {
                    if (target.classList.contains('disabled')) return; // nothing to edit yet
                    this.openImageEditor(fieldName, target.dataset.path);
                } else if (target.dataset.clearField) {
                    this.clearImageFile(fieldName);
                } else if (target.dataset.previewField) {
                    if (target.classList.contains('disabled')) return; // no valid image to preview
                    this.showImagePreview(fieldName);
                } else if (target.dataset.videoView) {
                    if (target.classList.contains('disabled')) return; // no video chosen yet
                    this.showVideoPreview(fieldName);
                }
            });

            // The stand-alone image editor (opened by openImageEditor) posts its
            // result back with postMessage. It targets window.opener, which — even
            // when this form runs inside a sidepanel iframe — is exactly this
            // window (the popup was opened from here), so we listen on self. Bind
            // once per controller; the pending field is tracked in _imageEditField.
            if (!this._imageEditMsgBound) {
                this._imageEditMsgBound = true;
                window.addEventListener('message', (ev) => {
                    const d = ev.data || {};
                    if (d.type !== 'image-editor-complete' && d.type !== 'image-editor-cancel') return;
                    const fieldName = this._imageEditField;
                    if (!fieldName) return; // not our edit (another controller opened it)
                    this._imageEditField = null;
                    if (d.type === 'image-editor-complete' && d.file) {
                        this.setImageFileValue(fieldName, d.file, d.width, d.height);
                    }
                });
            }

            // URL preview button clicks - open URL in new tab
            this.mainForm.addEventListener('click', (e) => {
                const urlBtn = e.target.closest('.url-preview-btn');
                if (!urlBtn || urlBtn.classList.contains('disabled')) return;

                e.preventDefault();
                const url = urlBtn.href;
                if (url && url !== '#') {
                    window.open(url, '_blank');
                }
            });
        }
    }

    /**
     * Toggle password field visibility
     * Shows password for 3 seconds then hides it again
     * @param {HTMLElement} toggleEl The pwd_view span element
     */
    togglePasswordVisibility(toggleEl) {
        const fieldName = toggleEl.dataset.toggleField;
        if (!fieldName) return;

        const input = this.mainForm.querySelector('input[name="' + fieldName + '"]');
        if (!input) return;

        if (input.type === 'text') {
            // Already showing, hide immediately
            input.type = 'password';
            toggleEl.classList.remove('active');
        } else {
            // Show password
            input.type = 'text';
            toggleEl.classList.add('active');

            // Auto-hide after 3 seconds
            setTimeout(() => {
                input.type = 'password';
                toggleEl.classList.remove('active');
            }, 3000);
        }
    }

    // =========================================================================
    // Image/File Field Controls
    // =========================================================================

    /**
     * True when a value is already an absolute http(s) URL. Such values are
     * external references, not local upload filenames: the upload path/domain
     * must not be prepended to them, and the file browser can't pre-select
     * them from the upload directory.
     * @param {string} value
     * @returns {boolean}
     */
    isAbsoluteUrl(value) {
        return /^https?:\/\//i.test(value || '');
    }

    /**
     * Open the image/file selector popup
     * @param {string} fieldName - Name of the image/file field
     * @param {string} path - Upload path for the file
     */
    openImageFileSelector(fieldName, path) {
        const field = this.mainForm.querySelector(`[name="${fieldName}"]`);
        if (!field) {
            cmaLog.warn('Image field not found:', fieldName);
            return;
        }

        const isImage = field.dataset.type === 'image';
        const isVideo = field.dataset.type === 'video';
        // An absolute http(s) URL is an external reference, not a local upload:
        // don't seed the browser with it (it can't be found in the upload dir).
        const currentValue = this.isAbsoluteUrl(field.value) ? '' : (field.value || '');
        // Forward the field's resize rule (free/maximum/fixed + dimensions) so the
        // file browser and the stand-alone image editor enforce the field definition.
        const resizeVal = (suffix) => {
            const el = this.mainForm.querySelector(`[name="${fieldName}${suffix}"]`);
            return el ? (el.value || '0') : '0';
        };
        const resizeParams = isImage
            ? `&resizetype=${encodeURIComponent(resizeVal('_resizetype'))}&resizewidth=${encodeURIComponent(resizeVal('_resizewidth'))}&resizeheight=${encodeURIComponent(resizeVal('_resizeheight'))}`
            : '';
        const base = `wizards/file-browser.php?basepath=${encodeURIComponent(path || '')}&fieldname=${encodeURIComponent(fieldName)}&file=${encodeURIComponent(currentValue)}`;
        // layout=0 hides alignment/border/margin options (those are only for HTML editor)
        let popupUrl;
        if (isVideo) {
            popupUrl = `wizards/file-browser.php?video=1&layout=0&basepath=${encodeURIComponent(path || '')}&fieldname=${encodeURIComponent(fieldName)}&file=${encodeURIComponent(currentValue)}`;
        } else if (isImage) {
            popupUrl = `wizards/file-browser.php?image=1&layout=0&basepath=${encodeURIComponent(path || '')}&fieldname=${encodeURIComponent(fieldName)}&file=${encodeURIComponent(currentValue)}${resizeParams}`;
        } else {
            popupUrl = base;
        }

        // Store callback on form-layout element (NOT global)
        const formLayout = document.querySelector('.form-layout');
        if (formLayout) {
            formLayout._fileSelectCallback = (filename, width, height) => {
                this.setImageFileValue(fieldName, filename, width, height);
                delete formLayout._fileSelectCallback;
            };
            // Which field it is for: a file browser opened for another field (the link dialog of the text editor) leaves it alone
            formLayout._fileSelectCallback.fieldName = fieldName;
        }

        lib_OpenWindowCentered(popupUrl, 'fileSelect', 1100, 700, 'Bestand selecteren');
    }

    /**
     * Open the stand-alone image editor on the field's CURRENT image (rotate /
     * flip / crop / brightness / contrast …). On finish the editor posts
     * {type:'image-editor-complete', file, width, height}; the message handler in
     * setupEventListeners() applies it via setImageFileValue().
     * @param {string} fieldName - Name of the image field
     * @param {string} path - Upload path for the image (field's imagePath)
     */
    openImageEditor(fieldName, path) {
        const field = this.mainForm.querySelector(`[name="${fieldName}"]`);
        if (!field) {
            cmaLog.warn('Image field not found:', fieldName);
            return;
        }

        // Only a local upload can be edited in place. An absolute http(s) URL is
        // an external reference the editor can't resolve on our filesystem.
        const currentValue = field.value || '';
        if (!currentValue || this.isAbsoluteUrl(currentValue)) {
            libAlert('Er is nog geen (lokale) afbeelding om te bewerken.');
            return;
        }

        // Forward the field's resize rule so the editor enforces the same
        // free/maximum/fixed + dimensions the field was defined with.
        const resizeVal = (suffix) => {
            const el = this.mainForm.querySelector(`[name="${fieldName}${suffix}"]`);
            return el ? (el.value || '0') : '0';
        };
        const basePath = path || field.dataset.path || '';
        const url = 'image-editor.php'
            + '?basepath=' + encodeURIComponent(basePath)
            + '&file=' + encodeURIComponent(currentValue)
            + '&resizetype=' + encodeURIComponent(resizeVal('_resizetype'))
            + '&resizewidth=' + encodeURIComponent(resizeVal('_resizewidth'))
            + '&resizeheight=' + encodeURIComponent(resizeVal('_resizeheight'));

        // Mark which field this edit targets; the postMessage handler reads it.
        this._imageEditField = fieldName;

        lib_OpenWindowCentered(url, 'imageEdit', 1200, 820, 'Afbeelding bewerken');
    }

    /**
     * Clear the image/file field value
     * @param {string} fieldName - Name of the image/file field
     */
    async clearImageFile(fieldName) {
        const field = this.mainForm.querySelector(`[name="${fieldName}"]`);
        if (!field) return;

        // No confirmation needed - files are not actually deleted from disk,
        // just clearing the reference in the record

        // Clear the value
        field.value = '';
        this.setDirty(true);

        // Clear preview if it's an image
        const preview = this.mainForm.querySelector(`[data-image-preview="${fieldName}"]`);
        if (preview) {
            preview.src = '';
            preview.style.display = 'none';
        }

        // Disable preview, clear and edit buttons (select is NEVER disabled - it uploads new images)
        const previewBtn = this.mainForm.querySelector(`[data-preview-field="${fieldName}"]`);
        const clearBtn = this.mainForm.querySelector(`[data-clear-field="${fieldName}"]`);
        const editBtn = this.mainForm.querySelector(`[data-edit-field="${fieldName}"]`);
        if (previewBtn) previewBtn.classList.add('disabled');
        if (clearBtn) clearBtn.classList.add('disabled');
        if (editBtn) editBtn.classList.add('disabled');

        // Disable the video "view" link (video control type)
        this.updateVideoViewLink(fieldName, '', '');

        // Clear dimensions
        const widthField = this.mainForm.querySelector(`[data-image-width="${fieldName}"]`);
        const heightField = this.mainForm.querySelector(`[data-image-height="${fieldName}"]`);
        if (widthField) widthField.value = '';
        if (heightField) heightField.value = '';

        // Disable file view button and clear filename if it's a file field
        const fileViewBtn = this.mainForm.querySelector(`[data-file-link="${fieldName}"]`);
        const fileNameEl = this.mainForm.querySelector(`[data-file-name="${fieldName}"]`);
        const fileClearBtn = this.mainForm.querySelector(`[data-clear-field="${fieldName}"]`);
        if (fileViewBtn) fileViewBtn.classList.add('disabled');
        if (fileClearBtn) fileClearBtn.classList.add('disabled');
        if (fileNameEl) fileNameEl.textContent = '';
    }

    /**
     * Show image preview in a lightbox overlay
     * @param {string} fieldName - Name of the image field
     */
    showImagePreview(fieldName) {
        const field = this.mainForm.querySelector(`[name="${fieldName}"]`);
        if (!field || !field.value) return;

        // Get path from data-path attribute or from separate _path hidden input
        let path = field.dataset.path || '';
        if (!path) {
            const pathInput = this.mainForm.querySelector(`[name="${fieldName}_path"]`);
            if (pathInput) {
                path = pathInput.value || '';
            }
        }

        const imageUrl = cmaStripResize(this.isAbsoluteUrl(field.value) ? field.value : path + field.value);

        // Show the preview in the standard lib-dialog component rather than a
        // hand-rolled overlay: lib-dialog already handles the backdrop, Escape /
        // backdrop-to-close, and renders into the top window so it covers the
        // whole screen even when the form runs inside the sidepanel iframe.
        // Never stack previews: drop any dialog still open from a double-fire.
        document.querySelectorAll('lib-dialog.image-preview-dialog').forEach(el => el.remove());

        const caption = field.dataset.caption || 'Afbeelding';
        const dialog = document.createElement('lib-dialog');
        dialog.className = 'image-preview-dialog';
        dialog.setAttribute('heading', caption);
        dialog.setAttribute('size', 'large');

        const img = document.createElement('img');
        img.src = imageUrl;
        img.alt = caption;
        img.style.cssText = 'display:block;max-width:100%;max-height:78vh;margin:0 auto;object-fit:contain;cursor:zoom-out;';
        // Clicking the image closes the preview (like a lightbox).
        img.addEventListener('click', () => { if (typeof dialog.close === 'function') dialog.close(); else dialog.remove(); });
        dialog.appendChild(img);

        dialog.addEventListener('dialog-close', () => dialog.remove());
        document.body.appendChild(dialog);
        dialog.open();
    }

    /**
     * Show the selected video in a modal <video> player (same lib-dialog as the
     * image preview) instead of opening an ugly new browser tab.
     */
    showVideoPreview(fieldName) {
        const field = this.mainForm.querySelector(`[name="${fieldName}"]`);
        if (!field || !field.value) return;
        const path = field.dataset.path || '';
        const videoUrl = this.isAbsoluteUrl(field.value) ? field.value : path + field.value;

        document.querySelectorAll('lib-dialog.image-preview-dialog').forEach(el => el.remove());

        const caption = field.dataset.caption || 'Video';
        const dialog = document.createElement('lib-dialog');
        dialog.className = 'image-preview-dialog';
        dialog.setAttribute('heading', caption);
        dialog.setAttribute('size', 'large');

        const video = document.createElement('video');
        video.src = videoUrl;
        video.controls = true;
        video.style.cssText = 'display:block;max-width:100%;max-height:78vh;margin:0 auto;';
        dialog.appendChild(video);

        dialog.addEventListener('dialog-close', () => { try { video.pause(); } catch (e) {} dialog.remove(); });
        document.body.appendChild(dialog);
        dialog.open();
    }

    /**
     * Sync the video control's "view" link (data-video-view) with the current
     * value: point its href at the file and enable it, or disable when empty.
     * @param {string} fieldName
     * @param {string} filename
     * @param {string} path - the field's upload dir (data-path)
     */
    updateVideoViewLink(fieldName, filename, path) {
        const videoView = this.mainForm.querySelector(`[data-video-view="${fieldName}"]`);
        if (!videoView) return;
        if (filename) {
            const url = this.isAbsoluteUrl(filename) ? filename : (path || '') + filename;
            videoView.href = url;
            videoView.classList.remove('disabled');
            // A video has no thumbnail to trigger onerror, so probe its existence
            // and block the view button if the file 404s (same idea as the image).
            this._probeVideoExists(url, videoView);
        } else {
            videoView.removeAttribute('href');
            videoView.classList.add('disabled');
        }
    }

    /** HEAD-probe a video URL; disable its view button (+ "niet gevonden" tooltip) when missing. */
    _probeVideoExists(url, videoView) {
        fetch(url, { method: 'HEAD' })
            .then((r) => {
                if (!r.ok) {
                    videoView.classList.add('disabled');
                    const name = String(url).split('?')[0].split(/[\\/]/).pop();
                    videoView.setAttribute('data-tooltip', `Bestand '${name}' niet gevonden`);
                }
            })
            .catch(() => { videoView.classList.add('disabled'); });
    }

    /**
     * Set the value of an image/file field (called from selector popup)
     * @param {string} fieldName - Name of the field
     * @param {string} filename - Selected filename
     * @param {number} width - Image width (optional)
     * @param {number} height - Image height (optional)
     */
    /**
     * Mark an image/video preview as broken (the file 404'd): hide the thumbnail
     * and drop in a red cross with a "Bestand '<naam>' niet gevonden" tooltip, so
     * the user gets a clear error marker instead of an empty-looking preview.
     * .image-404 carries .lnr, so the tooltip system leaves its ::before cross
     * icon alone (see the :not(.lnr) tooltip rule in style.css).
     */
    _showImage404(previewImg, filename) {
        previewImg.style.display = 'none';
        previewImg.src = '';
        const box = previewImg.parentElement;
        if (!box) return;
        let icon = box.querySelector('.image-404');
        if (!icon) {
            icon = document.createElement('span');
            icon.className = 'image-404 lnr lnr-cross-circle';
            box.appendChild(icon);
        }
        const name = String(filename || '').split(/[\\/]/).pop();
        // Set data-tooltip directly — the global title→tooltip converter won't
        // overwrite an existing data-tooltip, so a re-error would keep a stale name.
        icon.setAttribute('data-tooltip', name ? `Bestand '${name}' niet gevonden` : 'Bestand niet gevonden');
        icon.removeAttribute('title');
        // Block the preview button — there's no valid image to open.
        const fieldName = previewImg.getAttribute('data-image-preview');
        if (fieldName) {
            const previewBtn = this.mainForm.querySelector(`[data-preview-field="${fieldName}"]`);
            if (previewBtn) previewBtn.classList.add('disabled');
        }
    }

    setImageFileValue(fieldName, filename, width, height) {
        const field = this.mainForm.querySelector(`[name="${fieldName}"]`);
        if (!field) return;

        field.value = filename;
        this.setDirty(true);

        const path = field.dataset.path || '';

        // Update preview if it's an image
        const preview = this.mainForm.querySelector(`[data-image-preview="${fieldName}"]`);
        if (preview) {
            const self = this;
            preview.onerror = function() { self._showImage404(this, filename); };
            const old404 = preview.parentElement.querySelector('.image-404');
            if (old404) old404.remove();
            preview.src = filename ? cmaStripResize(this.isAbsoluteUrl(filename) ? filename : path + filename) : '';
            preview.style.display = filename ? '' : 'none';
        }

        // Toggle disabled state on buttons based on whether image exists
        // Note: crop button is NEVER disabled - it's used to upload and crop new images
        const previewBtn = this.mainForm.querySelector(`[data-preview-field="${fieldName}"]`);
        const clearBtn = this.mainForm.querySelector(`[data-clear-field="${fieldName}"]`);
        const editBtn = this.mainForm.querySelector(`[data-edit-field="${fieldName}"]`);
        if (previewBtn) previewBtn.classList.toggle('disabled', !filename);
        if (clearBtn) clearBtn.classList.toggle('disabled', !filename);
        if (editBtn) editBtn.classList.toggle('disabled', !filename);

        // Video "view" link (video control type): point it at the selected file.
        this.updateVideoViewLink(fieldName, filename, path);

        // Update dimensions if provided
        if (width) {
            const widthField = this.mainForm.querySelector(`[data-image-width="${fieldName}"]`);
            if (widthField) widthField.value = width;
        }
        if (height) {
            const heightField = this.mainForm.querySelector(`[data-image-height="${fieldName}"]`);
            if (heightField) heightField.value = height;
        }

        // Update file link/name if it's a file field
        const fileViewBtn = this.mainForm.querySelector(`[data-file-link="${fieldName}"]`);
        const fileNameEl = this.mainForm.querySelector(`[data-file-name="${fieldName}"]`);
        const fileClearBtn = this.mainForm.querySelector(`[data-clear-field="${fieldName}"]`);
        if (fileViewBtn) {
            fileViewBtn.href = this.isAbsoluteUrl(filename) ? filename : path + filename;
            fileViewBtn.classList.toggle('disabled', !filename);
        }
        if (fileClearBtn) {
            fileClearBtn.classList.toggle('disabled', !filename);
        }
        if (fileNameEl) {
            fileNameEl.textContent = filename || '';
        }
    }

    /**
     * Open popup to add a related record (for combobox plus button)
     * @param {HTMLElement} btn The plus button element
     */
    openAddRelatedPopup(btn) {
        // Guard against double-opens (e.g., from duplicate event handlers or multiple controllers)
        if (btn.dataset.opening) return;
        btn.dataset.opening = '1';
        setTimeout(() => { delete btn.dataset.opening; }, 1000);

        const fieldName = btn.dataset.field;
        const formName = btn.dataset.formName;

        if (!formName || !fieldName) {
            cmaLog.warn('Missing data for add related popup', btn.dataset);
            return;
        }

        // Build the popup URL - include New=Y to open in add mode
        // formName is the JSON form name (e.g., "deelnemers")
        const popupUrl = CMA.url.toPageUrl({ form: formName, isNew: true }) + '&updatevalues=' + encodeURIComponent(fieldName);

        // Store reference to the field for later refresh
        this._pendingComboRefresh = fieldName;

        // Store callback on form-layout element (NOT global)
        const formLayout = document.querySelector('.form-layout');
        if (formLayout) {
            formLayout._addRelatedCallback = (newRecordId) => {
                this.refreshComboOptions(fieldName, newRecordId).catch(error => {
                    cmaLog.error('[refreshComboOptions] Error:', error);
                });
                this._pendingComboRefresh = null;
                delete formLayout._addRelatedCallback;
            };
        }

        // lib_OpenPanel honours the sidepanel/popup preference — but only with a
        // title, since the sidepanel needs one for its caption bar.
        lib_OpenPanel(popupUrl, 'addRelated', 800, 600, 'Toevoegen');
    }

    /**
     * Refresh combobox options after adding a related record
     * @param {string} fieldName Field name of the combobox
     * @param {string|null} newRecordId Optional ID of newly added record to select
     */
    refreshComboOptions(fieldName, newRecordId = null) {
        const combo = this.mainForm?.querySelector('[name="' + fieldName + '"]');
        if (!combo) {
            cmaLog.warn('[refreshComboOptions] Could not find combobox:', fieldName, 'in mainForm:', this.mainForm);
            return Promise.resolve();
        }

        cmaLog.log('[refreshComboOptions] START field:', fieldName, 'newRecordId:', newRecordId, 'combo tag:', combo.tagName, 'ajax:', combo.hasAttribute('ajax-url'));

        // Call API to get fresh options
        const params = new URLSearchParams();
        params.append('action', 'combo');
        params.append('field', fieldName);
        if (this.formId) params.append('formId', this.formId);
        if (this.jsonForm) params.append('jsonForm', this.jsonForm);
        params.append('_t', Date.now());

        const url = '/cma/form_api.php?' + params.toString();
        const isAjaxCombo = combo.tagName === 'LIB-COMBO' && combo.hasAttribute('ajax-url');

        return fetch(url, { cache: 'no-store' })
            .then(response => {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status + ' ' + response.statusText);
                }
                return response.json();
            })
            .then(data => {
                cmaLog.log('[refreshComboOptions] API response:', data.success, 'options count:', data.options?.length, 'isAjaxCombo:', isAjaxCombo);
                if (data.success && Array.isArray(data.options)) {
                    if (isAjaxCombo) {
                        // Dynamic/AJAX combo - just add and select the new option
                        if (newRecordId) {
                            const newOpt = data.options.find(opt =>
                                String(opt.id ?? opt.value ?? '') === String(newRecordId));
                            const label = newOpt
                                ? (newOpt.text || newOpt.label || String(newRecordId))
                                : ('ID: ' + newRecordId);
                            cmaLog.log('[refreshComboOptions] AJAX: addOption value:', String(newRecordId), 'label:', label);
                            combo.addOption(String(newRecordId), label);
                            combo.value = String(newRecordId);
                            cmaLog.log('[refreshComboOptions] AJAX: after set, combo.value:', combo.value);
                            setTimeout(() => { cmaLog.log('[refreshComboOptions] AJAX: 500ms later, combo.value:', combo.value, '_selectedValues:', combo._selectedValues); }, 500);
                            this.setDirty(true);
                        }
                    } else {
                        // Static combo - rebuild all options
                        const currentValue = combo.value;
                        const mappedOptions = data.options.map(opt => ({
                            value: String(opt.value ?? opt.id ?? ''),
                            label: opt.label || opt.text || String(opt.value ?? opt.id ?? '')
                        }));
                        cmaLog.log('[refreshComboOptions] Static: setting', mappedOptions.length, 'options, newRecordId:', newRecordId);
                        combo.setOptions(mappedOptions);

                        if (newRecordId) {
                            const targetValue = String(newRecordId);
                            const matchingOpt = mappedOptions.find(o => o.value === targetValue);
                            cmaLog.log('[refreshComboOptions] Static: setting value to', targetValue, 'matching option:', matchingOpt);
                            combo.value = targetValue;
                            cmaLog.log('[refreshComboOptions] Static: after set, combo.value:', combo.value, '_selectedValues:', combo._selectedValues);
                            setTimeout(() => { cmaLog.log('[refreshComboOptions] Static: 500ms later, combo.value:', combo.value, '_selectedValues:', combo._selectedValues); }, 500);
                            this.setDirty(true);
                        } else if (currentValue) {
                            combo.value = currentValue;
                        }
                    }
                } else if (!data.success) {
                    cmaLog.error('refreshCombobox:', 'Combobox "' + fieldName + '" vernieuwen mislukt: ' + (data.error || 'Onbekende fout'));
                }
            })
            .catch(err => {
                cmaLog.error('refreshCombobox:', 'Combobox "' + fieldName + '" vernieuwen mislukt: ' + err.message);
            });
    }

    /**
     * Parse URL parameters
     */
    parseUrlParams() {
        const params = new URLSearchParams(window.location.search);

        // Note: We do NOT set currentRecordId here - that would cause loadRecord to skip
        // loading because it thinks the record is already loaded. Let the actual load
        // (loadRecord or formInit) set currentRecordId after data is fetched.

        // If view parameter is present, override the stored display mode
        if (params.has('view')) {
            const view = params.get('view');
            if (view === 'tree') {
                this.displayMode = this.LIST_MODE.DISPLAY_TREE;
            } else if (view === 'table') {
                this.displayMode = this.LIST_MODE.DISPLAY_TABLE;
            }
        }

        if (params.has('search')) {
            this.searchTerm = params.get('search');
            const searchInput = document.getElementById('searchfor');
            if (searchInput) {
                searchInput.value = this.searchTerm;
            }
        }

        // Parse filter context passed from parent window (for new record popups)
        // This allows the filter field to be prefilled with the parent's toolbar filter value
        if (params.has('filterField') && params.has('filterValue')) {
            const filterField = params.get('filterField');
            const filterValue = params.get('filterValue');
            this.searchFilters[filterField] = filterValue;
        }
    }

    /**
     * Handle toolbar button actions
     */
    handleToolbarAction(action, dataset = {}) {
        // cmaLog.log('handleToolbarAction:', action, 'isTableMode:', this.isTableMode(), 'directRecordMode:', this.directRecordMode, 'currentRecordId:', cmaGetRecordId(this.formLayout));

        // In table mode, certain actions are disabled (handled by inline editing)
        // BUT: if we have a currentRecordId (viewing/editing a record), allow these actions
        // ALSO: In directRecordMode (popup/direct link), always allow these actions
        const tableDisabledActions = ['save', 'copy', 'delete', 'cancel'];
        if (this.isTableMode() && tableDisabledActions.includes(action) && !cmaGetRecordId(this.formLayout) && !this.directRecordMode) {
            // cmaLog.log('Action blocked - table mode without record');
            return; // Ignore these actions in table mode when no record is loaded
        }

        switch (action) {
            case 'add':
                this.handleAddAction();
                break;
            case 'addInline':
                // Always use inline form for adding (used by detail toolbar)
                this.newRecord();
                break;
            case 'save':
                // Plain save keeps the form (also in popups) open on the saved record,
                // so a parent can be added and its children edited without reopening.
                this.saveRecord(false).catch(error => {
                    cmaLog.error('[saveRecord] Error:', error);
                    this.showError('Opslaan mislukt: ' + error.message);
                });
                break;
            case 'saveClose':
                // "Bewaar en sluit": save and close the popup/sidepanel
                this.saveRecord(this.isInPopup()).catch(error => {
                    cmaLog.error('[saveRecord] Error:', error);
                    this.showError('Opslaan mislukt: ' + error.message);
                });
                break;
            case 'cancel':
                this.cancelChanges().catch(error => {
                    cmaLog.error('[cancelChanges] Error:', error);
                });
                break;
            case 'delete':
                this.deleteRecord().catch(error => {
                    cmaLog.error('[deleteRecord] Error:', error);
                    this.showError('Verwijderen mislukt: ' + error.message);
                });
                break;
            case 'copy':
                this.copyRecord();
                break;
            case 'close':
                this.closeForm();
                break;
            case 'preview':
                this.previewRecord();
                break;
            case 'search':
                this.showSearchDialog();
                break;
            case 'toggleSearch':
                this.toggleSearchPanel();
                break;
            case 'setlistmode':
                this.setListMode(dataset.mode);
                break;
            case 'selectColumns':
                this.showColumnSelector();
                break;
            case 'extra':
                // Handle extra buttons - url should be in dataset
                this.handleExtraButtonClick(dataset.url, dataset.title, dataset.openNewWindow === 'true');
                break;
        }
    }

    /**
     * Handle add action - in table mode shows popup, in tree mode shows inline form
     */
    handleAddAction() {
        if (this.isTableMode()) {
            // In table mode, open form.php in a popup for new record
            this.openFormPopup(null);
        } else {
            // In tree mode, use inline form
            this.newRecord();
        }
    }

    /**
     * Open form.php in a popup window using the unified openPopup function
     * @param {string|null} recordId - Record ID or null for new record
     */
    openFormPopup(recordId) {
        // All forms are now JSON-based
        const formIdentifier = this.config.jsonForm;
        const formName = this.config.formNameSingular || this.config.formName || 'Record';

        // Title suffix: shared helper (accessLevel 0/1 = readonly -> "bekijken")
        const title = CMA.utils.formActionTitle(formName, {
            recordId: recordId,
            canEdit: this.config.accessLevel >= 2
        });

        const self = this;
        this.openPopup({
            formId: formIdentifier,
            recordId: recordId,
            title: title,
            windowName: 'form_popup',
            cascadeOffset: false,
            onClose: function(dataChanged) {
                // Only viewed, nothing written: the list is still current.
                if (dataChanged === false) return;
                // Force-refresh (adds _t) so the reload bypasses the 60s list
                // cache — a popup edit/add just changed the data, and a plain
                // loadList() would otherwise serve the stale cached rows (e.g. an
                // edited date not showing up in the list after the popup closes).
                self.loadList(true);
            }
        });
    }

    /**
     * Open a form popup with standardized behavior.
     * Thin wrapper around the shared CMA.utils.openFormPopup (dedupe, URL
     * build, clean-URL sync, popup-style dispatch, close-watcher): injects
     * the toolbar filter context and title-cases the window title.
     *
     * @param {Object} options - See CMA.utils.openFormPopup
     */
    openPopup(options) {
        const opts = Object.assign({}, options);
        opts.title = toFirstCaps(opts.title || 'Form');

        // Pass current toolbar filter value to ALL popups (new AND edit)
        // This ensures the filter context is available when clicking "Add" from within the popup
        const filterFieldName = this.config.filterFieldName;
        if (filterFieldName && this.searchFilters && this.searchFilters[filterFieldName]) {
            opts.filterField = filterFieldName;
            opts.filterValue = this.searchFilters[filterFieldName];
        }

        CMA.utils.openFormPopup(opts);
    }

    /**
     * Set list display mode (1=tree, 2=table)
     */
    setListMode(mode) {
        const intMode = parseInt(mode, 10);
        // Set mode class immediately to prevent flicker
        this.setDisplayModeClass(intMode === this.LIST_MODE.DISPLAY_TABLE ? 'table' : 'tree');
        // Use the unified saveDisplayMode method
        this.saveDisplayMode(intMode);
        // Reload list with new mode
        this.loadList();
    }

    /**
     * Show column selector popup using lib_OpenWindowCentered
     * Allows user to choose which columns to display
     */
    async showColumnSelector() {
        // Guard against multiple rapid clicks
        if (this._columnSelectorLoading) {
            // cmaLog.log('showColumnSelector: already loading, ignoring click');
            return;
        }

        try {
            // Set loading flag immediately to prevent double-clicks
            this._columnSelectorLoading = true;

            // Close any existing column selector first to prevent duplicates
            const existingContent = document.getElementById('columnSelectorContent') ||
                                   (top !== window ? top.document.getElementById('columnSelectorContent') : null);
            if (existingContent) {
                // cmaLog.log('showColumnSelector: closing existing panel first');
                this.closeColumnSelector();
                // Wait for close animation
                await new Promise(resolve => setTimeout(resolve, 350));
            }

            // cmaLog.log('showColumnSelector: starting, isJsonForm:', this.isJsonForm, 'jsonForm:', this.jsonForm, 'formId:', this.formId);

            // Validate that we have a valid form identifier
            let formParam;
            try {
                formParam = this.getFormParam();
                // cmaLog.log('showColumnSelector: formParam:', formParam);
            } catch (e) {
                cmaLog.error('showColumnSelector: No valid form identifier', {jsonForm: this.jsonForm, config: this.config});
                this.showNotification('Geen geldig formulier ID beschikbaar', 'error');
                return;
            }

            // Fetch available columns from API
            const url = `/cma/form_api.php?action=columns&${this.getFormParam()}`;
            // cmaLog.log('showColumnSelector: fetching', url);
            const response = await fetch(url);
            if (!response.ok) {
                throw new Error(`[showColumnSelector] HTTP ${response.status} ${response.statusText}`);
            }
            const data = await response.json();
            // cmaLog.log('showColumnSelector: response:', data.success, 'columns count:', data.columns?.length, 'selected:', data.selected);

            if (!data.success) {
                cmaLog.error('showColumnSelector: API error:', data.error);
                this.showNotification(data.error || 'Fout bij laden kolommen', 'error');
                return;
            }

            // Build content HTML for lib_OpenWindowCentered
            const columns = data.columns || [];
            const selected = data.selected || [];
            // cmaLog.log('showColumnSelector: building popup with', columns.length, 'columns');

            // Get stored column order from localStorage
            const formId = this.jsonForm;
            let storedOrder = [];
            try {
                const prefs = JSON.parse(localStorage.getItem(`cma_v2_table_prefs_${formId}`) || '{}');
                storedOrder = prefs.columnOrder || [];
            } catch(e) {
                cmaLog.warn('[ColumnSelector] Corrupt localStorage preferences for form', formId, '- using defaults:', e.message);
            }

            // Sort columns by stored order, then alphabetically for remaining
            const orderedColumns = [...columns].sort((a, b) => {
                const aIndex = storedOrder.indexOf(a.name);
                const bIndex = storedOrder.indexOf(b.name);
                if (aIndex !== -1 && bIndex !== -1) return aIndex - bIndex;
                if (aIndex !== -1) return -1;
                if (bIndex !== -1) return 1;
                return 0;
            });

            // Map field types to Dutch names
            const typeMap = {
                'checkbox': 'vinkje',
                'bit': 'vinkje',
                'boolean': 'vinkje',
                'text': 'tekst',
                'textbox': 'tekst',
                'varchar': 'tekst',
                'nvarchar': 'tekst',
                'char': 'tekst',
                'select': 'lijst',
                'combobox': 'lijst',
                'dropdown': 'lijst',
                'combo': 'lijst',
                'memo': 'lange tekst',
                'textarea': 'lange tekst',
                'ntext': 'lange tekst',
                'int': 'tekst',
                'integer': 'tekst',
                'number': 'tekst',
                'decimal': 'tekst',
                'float': 'tekst',
                'date': 'tekst',
                'datetime': 'tekst'
            };

            let checkboxesHtml = '';
            orderedColumns.forEach(col => {
                const rawType = (col.type || '').toLowerCase();
                const typeDisplay = col.typeLabel || typeMap[rawType] || col.type || '';
                // Memo fields cannot be displayed in table view (Access ODBC limitation)
                const isMemo = ['memo', 'htmlstrip', 'textarea', 'ntext', 'lange tekst'].includes(rawType);
                const isDisabled = isMemo ? 'disabled' : '';
                const isChecked = (selected.includes(col.name) && !isMemo) ? 'checked' : '';
                const disabledClass = isMemo ? ' disabled' : '';
                const disabledTitle = isMemo ? ' data-tooltip="Lange tekst velden kunnen niet in tabelweergave worden getoond"' : '';
                checkboxesHtml += `
                    <div class="col-selector-item${disabledClass}" draggable="${!isMemo}" data-field="${col.name}"${disabledTitle}>
                        <span class="drag-handle">${isMemo ? '\u00A0' : '☰'}</span>
                        <label>
                            <input type="checkbox" name="col_${col.name}" value="${col.name}" ${isChecked} ${isDisabled}>
                            <span class="col-name">${this.escapeHtml(col.caption)}</span>
                            <span class="col-type">(${typeDisplay})</span>
                        </label>
                    </div>
                `;
            });

            const contentHtml = `
                <style>
                    .col-selector-toolbar { display:flex; align-items:center; gap:6px; padding:6px 8px; border-bottom:1px solid var(--border-color, #ddd); background:var(--bg-surface-alt, #f8f8f8); }
                    .col-selector-toolbar label { display:flex; align-items:center; margin:0; cursor:pointer; font-size:var(--font-size); }
                    .col-selector-toolbar label input { margin-right:6px; }
                    .col-selector-toolbar .toolbar-spacer { flex:1; }
                    .col-selector-list { height:calc(100% - 90px); overflow-y:auto; border:0; }
                    .col-selector-list:focus { outline:2px solid var(--color-primary, #007bff); outline-offset:-2px; }
                    .col-selector-item { display:flex; align-items:center; padding:5px 8px; border:1px solid transparent; border-bottom:1px solid #eee; cursor:grab; background:var(--bg-surface, #fff); }
                    .col-selector-item:hover { background:var(--bg-hover, #d0e8f8); }
                    .col-selector-item.focused { background:var(--bg-hover, #d0e8f8); border-color:var(--border-hover, #077ab2); }
                    .col-selector-item.dragging { opacity:0.5; }
                    .col-selector-item.drag-over { border-top:2px solid var(--color-primary, #007bff); }
                    .col-selector-item .drag-handle { color:#999; margin-right:8px; font-size:var(--font-size-md); }
                    .col-selector-item label { display:flex; align-items:center; flex:1; cursor:pointer; margin:0; }
                    .col-selector-item input { margin-right:8px; }
                    .col-selector-item .col-name { flex:1; }
                    .col-selector-item .col-type { color:#888; font-size:var(--font-size-xs); }
                    .col-selector-item.disabled { opacity:0.5; cursor:not-allowed; background:var(--bg-disabled, #f5f5f5); }
                    .col-selector-item.disabled:hover { background:var(--bg-disabled, #f5f5f5); border-color:transparent; }
                    .col-selector-item.disabled label { cursor:not-allowed; }
                    .col-selector-buttons { display:flex; justify-content:space-between; margin-top:10px; }
                </style>
                <div class="col-selector-toolbar">
                    <label>
                        <input type="checkbox" id="colSelectAll" checked>
                        Alles
                    </label>
                    <span class="toolbar-spacer"></span>
                    <a href="javascript:void(0)" id="colMoveUp" title="Omhoog"><span class="lnr lnr-chevron-up"></span></a>
                    <a href="javascript:void(0)" id="colMoveDown" title="Omlaag"><span class="lnr lnr-chevron-down"></span></a>
                </div>
                <div id="columnSelectorContent">
                    <div class="col-selector-list" tabindex="0">
                        ${checkboxesHtml}
                    </div>
                    <div class="col-selector-buttons">
                        <button type="button" id="colSelectorReset" class="btn-secondary">Standaard</button>
                        <button type="button" id="colSelectorApply" class="btn-primary">Toon gewijzigde lijst</button>
                    </div>
                </div>
            `;

            // lib_OpenPanel kiest zelf tussen zijpaneel en venster op basis van de
            // voorkeur van de gebruiker; dat stond hier met de hand nagebouwd.
            lib_OpenPanel('', 'columnSelector', 400, 450, 'Kolommen kiezen', contentHtml);

            // Initialize drag-drop after popup opens
            setTimeout(() => this.initColumnSelectorDragDrop(), 100);

        } catch (error) {
            cmaLog.error('Error showing column selector:', error);
            this.showNotification('Fout bij laden kolommen', 'error');
        } finally {
            // Reset loading flag
            this._columnSelectorLoading = false;
        }
    }

    /**
     * Close the column selector popup/sidepanel
     */
    closeColumnSelector() {
        // Closes the sidepanel or the popup, whichever is open
        lib_ClosePanel(true); // skipConfirm
    }

    /**
     * Initialize drag-drop and keyboard navigation for column selector items.
     * Keyboard: Arrow keys to navigate, Space to toggle, Ctrl+Up/Down to reorder.
     */
    initColumnSelectorDragDrop() {
        // Find the content div - may be in top document
        let contentDiv = document.getElementById('columnSelectorContent');
        if (!contentDiv) {
            try {
                contentDiv = top.document.getElementById('columnSelectorContent');
            } catch (e) {
                // Cross-origin frame access
            }
        }
        if (!contentDiv) return;

        // De knoppen hier aanhaken in plaats van met een inline onclick. Zo'n onclick
        // zoekt CMA op in het document waar de KNOP staat, en het paneel belandt (net als
        // columnSelectorContent hierboven) niet per se in het document van het formulier.
        // Stond daar geen controller, dan kapte de optionele aanroep het stil af:
        // "Toon gewijzigde lijst" deed niets, zonder fout in de console. Via deze binding
        // houdt elke knop de controller waar hij bij hoort.
        const applyBtn = contentDiv.querySelector('#colSelectorApply');
        if (applyBtn && !applyBtn.dataset.bound) {
            applyBtn.dataset.bound = '1';
            applyBtn.addEventListener('click', () => this.saveColumnSelection());
        }
        const resetBtn = contentDiv.querySelector('#colSelectorReset');
        if (resetBtn && !resetBtn.dataset.bound) {
            resetBtn.dataset.bound = '1';
            resetBtn.addEventListener('click', () => this.resetColumnPreferences());
        }

        const list = contentDiv.querySelector('.col-selector-list');
        if (!list) return;

        let dragItem = null;
        let focusedIndex = -1;
        const self = this;

        function getItems() {
            return Array.from(list.querySelectorAll('.col-selector-item'));
        }

        function setFocused(index) {
            const items = getItems();
            if (index < 0 || index >= items.length) return;
            items.forEach(function(el) { el.classList.remove('focused'); });
            focusedIndex = index;
            items[index].classList.add('focused');
            items[index].scrollIntoView({ block: 'nearest' });
        }

        function moveItem(fromIndex, toIndex) {
            const items = getItems();
            if (toIndex < 0 || toIndex >= items.length) return;
            if (items[fromIndex].classList.contains('disabled')) return;
            var item = items[fromIndex];
            if (fromIndex < toIndex) {
                list.insertBefore(item, items[toIndex].nextSibling);
            } else {
                list.insertBefore(item, items[toIndex]);
            }
            setFocused(toIndex);
        }

        // Toolbar is outside #columnSelectorContent — find in parent container
        var container = contentDiv.parentElement || contentDiv;

        // Select all checkbox
        var selectAll = container.querySelector('#colSelectAll');
        if (selectAll) {
            selectAll.addEventListener('change', function() {
                var checked = selectAll.checked;
                list.querySelectorAll('.col-selector-item:not(.disabled) input[type="checkbox"]').forEach(function(cb) {
                    cb.checked = checked;
                });
            });
        }

        // Move up/down buttons
        var btnUp = container.querySelector('#colMoveUp');
        var btnDown = container.querySelector('#colMoveDown');
        if (btnUp) {
            btnUp.addEventListener('click', function(e) {
                e.preventDefault();
                if (focusedIndex > 0) {
                    moveItem(focusedIndex, focusedIndex - 1);
                }
                list.focus();
            });
        }
        if (btnDown) {
            btnDown.addEventListener('click', function(e) {
                e.preventDefault();
                var items = getItems();
                if (focusedIndex >= 0 && focusedIndex < items.length - 1) {
                    moveItem(focusedIndex, focusedIndex + 1);
                }
                list.focus();
            });
        }

        // Click to focus item
        list.addEventListener('click', function(e) {
            var item = e.target.closest('.col-selector-item');
            if (!item) return;
            var items = getItems();
            var idx = items.indexOf(item);
            if (idx >= 0) setFocused(idx);
        });

        // Keyboard navigation on the list
        list.addEventListener('keydown', function(e) {
            var items = getItems();
            if (items.length === 0) return;

            switch (e.key) {
                case 'ArrowDown':
                    e.preventDefault();
                    if (e.ctrlKey && focusedIndex >= 0 && focusedIndex < items.length - 1) {
                        moveItem(focusedIndex, focusedIndex + 1);
                    } else {
                        setFocused(Math.min((focusedIndex < 0 ? 0 : focusedIndex + 1), items.length - 1));
                    }
                    break;
                case 'ArrowUp':
                    e.preventDefault();
                    if (e.ctrlKey && focusedIndex > 0) {
                        moveItem(focusedIndex, focusedIndex - 1);
                    } else {
                        setFocused(Math.max((focusedIndex < 0 ? 0 : focusedIndex - 1), 0));
                    }
                    break;
                case ' ':
                    e.preventDefault();
                    if (focusedIndex >= 0) {
                        var cb = items[focusedIndex].querySelector('input[type="checkbox"]:not(:disabled)');
                        if (cb) cb.checked = !cb.checked;
                    }
                    break;
                case 'Home':
                    e.preventDefault();
                    setFocused(0);
                    break;
                case 'End':
                    e.preventDefault();
                    setFocused(items.length - 1);
                    break;
                case 'a':
                    if (e.ctrlKey) {
                        e.preventDefault();
                        var allChecked = true;
                        items.forEach(function(it) {
                            var c = it.querySelector('input[type="checkbox"]:not(:disabled)');
                            if (c && !c.checked) allChecked = false;
                        });
                        items.forEach(function(it) {
                            var c = it.querySelector('input[type="checkbox"]:not(:disabled)');
                            if (c) c.checked = !allChecked;
                        });
                        if (selectAll) selectAll.checked = !allChecked;
                    }
                    break;
            }
        });

        // Focus list and select first item
        list.focus();
        if (getItems().length > 0) setFocused(0);

        // Drag-drop support (mouse)
        list.querySelectorAll('.col-selector-item').forEach(function(item) {
            item.addEventListener('mousedown', function(e) {
                e.stopPropagation();
            });

            item.addEventListener('dragstart', function(e) {
                e.stopPropagation();
                dragItem = item;
                item.classList.add('dragging');
                e.dataTransfer.effectAllowed = 'move';
            });

            item.addEventListener('dragend', function(e) {
                e.stopPropagation();
                if (dragItem) dragItem.classList.remove('dragging');
                dragItem = null;
                list.querySelectorAll('.drag-over').forEach(function(el) { el.classList.remove('drag-over'); });
            });

            item.addEventListener('dragover', function(e) {
                e.preventDefault();
                if (dragItem && dragItem !== item) {
                    item.classList.add('drag-over');
                }
            });

            item.addEventListener('dragleave', function() {
                item.classList.remove('drag-over');
            });

            item.addEventListener('drop', function(e) {
                e.preventDefault();
                item.classList.remove('drag-over');
                if (dragItem && dragItem !== item) {
                    var allItems = getItems();
                    var dragIndex = allItems.indexOf(dragItem);
                    var dropIndex = allItems.indexOf(item);
                    if (dragIndex < dropIndex) {
                        list.insertBefore(dragItem, item.nextSibling);
                    } else {
                        list.insertBefore(dragItem, item);
                    }
                    // Update focus to dragged item
                    setFocused(getItems().indexOf(dragItem));
                }
            });
        });
    }

    /**
     * Reset column preferences to default
     */
    resetColumnPreferences() {
        const formId = this.jsonForm;

        // Clear localStorage preferences
        try {
            localStorage.removeItem(`cma_v2_table_prefs_${formId}`);
        } catch(e) {
            cmaLog.warn('[ColumnSelector] Failed to clear localStorage preferences:', e.message);
        }

        // Close popup and reload
        this.closeColumnSelector();
        // Same rationale as saveColumnSelection: the field chooser is a table-view
        // feature, so reset must land in table mode too.
        this.ensureTableModeForColumns();
        this.loadList(true); // Force refresh
        this.showNotification('Kolominstellingen gereset', 'success');
    }

    /**
     * Force the list into table mode. Called by the field-chooser actions, whose
     * button is only ever shown in table mode — this keeps the controller's
     * displayMode (and the persisted cookie) in lock-step with that assumption so
     * the subsequent loadList() renders the table, not a tree.
     */
    ensureTableModeForColumns() {
        if (this.displayMode === this.LIST_MODE.DISPLAY_TABLE) return;
        this.setDisplayModeClass('table');
        this.saveDisplayMode(this.LIST_MODE.DISPLAY_TABLE);
    }

    /**
     * Save column selection and reload table
     */
    async saveColumnSelection() {
        // Look in top document where lib_OpenWindowCentered places the popup
        let contentDiv = document.getElementById('columnSelectorContent');
        if (!contentDiv) {
            try {
                contentDiv = top.document.getElementById('columnSelectorContent');
            } catch (e) {
                // cmaLog.log('[ColumnSelector] Cross-origin access to top.document:', e.message);
            }
        }
        if (!contentDiv) {
            cmaLog.error('columnSelectorContent not found');
            return;
        }

        // Collect selected columns in current order
        const selectedColumns = [];
        const columnOrder = [];
        contentDiv.querySelectorAll('.col-selector-item').forEach(item => {
            const fieldName = item.dataset.field;
            columnOrder.push(fieldName);
            const cb = item.querySelector('input[type="checkbox"]');
            if (cb && cb.checked) {
                selectedColumns.push(fieldName);
            }
        });

        if (selectedColumns.length === 0) {
            this.showNotification('Selecteer ten minste één kolom', 'error');
            return;
        }

        // Save column order to localStorage
        const formId = this.jsonForm;
        try {
            const prefs = JSON.parse(localStorage.getItem(`cma_v2_table_prefs_${formId}`) || '{}');
            prefs.columnOrder = columnOrder;
            prefs.version = 1;
            localStorage.setItem(`cma_v2_table_prefs_${formId}`, JSON.stringify(prefs));
        } catch(e) {
            cmaLog.warn('Failed to save column order to localStorage:', e);
        }

        try {
            // Save to server (which sets the cookie)
            const formData = new FormData();
            formData.append('action', 'saveColumns');
            formData.append('columns', selectedColumns.join(','));

            // Add form identifier
            formData.append('jsonForm', this.jsonForm);

            const response = await fetch('/cma/form_api.php', {
                method: 'POST',
                body: formData
            });
            if (!response.ok) {
                throw new Error(`[saveColumnSelection] HTTP ${response.status} ${response.statusText}`);
            }
            const data = await response.json();

            if (data.success) {
                this.closeColumnSelector();
                // The field chooser only exists for table view (its button is table-mode
                // only). Guarantee we land in table mode so the just-chosen columns are
                // actually shown — a desynced displayMode would otherwise reload as a tree.
                this.ensureTableModeForColumns();
                // Reload list to apply new columns
                this.loadList();
            } else {
                this.showNotification(data.error || 'Fout bij opslaan', 'error');
            }
        } catch (error) {
            cmaLog.error('Error saving column selection:', error);
            this.showNotification('Fout bij opslaan kolommen', 'error');
        }
    }

    /**
     * Escape HTML for safe display. Delegates to the canonical
     * CMA.utils.escapeHtml (cma-utils.js, loaded before this bundle) so quote
     * escaping stays consistent — a private copy here previously skipped it.
     */
    escapeHtml(str) {
        return window.escapeHtml(str);
    }

    /**
     * Show notification message (a toast via lib-toaster)
     * @param {string} message - Message to display
     * @param {string} type - Notification type: 'success', 'error', 'warning', 'info'
     */
    showNotification(message, type = 'info') {
        libToast.show(message, type);
    }

    /**
     * Update toolbar button enabled/disabled state based on list data
     * Note: Tree/table toggle visibility is handled by CSS via body.mode-* classes
     */
    updateToolbarButtons(data) {
        const btnExpand = document.getElementById('btn_expand');
        const btnCollapse = document.getElementById('btn_collapse');

        // Expand/collapse buttons should only be visible when:
        // 1. Form has grouping configured (data.hasGrouping from API)
        // 2. We're in tree mode
        // 3. There are actually expandable folders in the rendered tree
        const hasGrouping = data && data.hasGrouping === true;

        if (!hasGrouping) {
            // No grouping configured - always hide expand/collapse buttons
            if (btnExpand) btnExpand.style.display = 'none';
            if (btnCollapse) btnCollapse.style.display = 'none';
            return;
        }

        // Expand/collapse buttons are hidden in table mode via CSS
        // In tree mode, they should be hidden when tree has no expandable folders
        if (this.displayMode === this.LIST_MODE.DISPLAY_TREE) {
            const hasCmaTree = this.listContent && this.listContent.querySelector('cma-tree') !== null;
            const hasExpandableFolders = hasCmaTree || (this.listContent && (
                this.listContent.querySelector('.f_open, .f_closed') !== null ||
                this.listContent.querySelector('li.f_open, li.f_closed') !== null
            ));

            if (btnExpand) {
                btnExpand.style.display = hasExpandableFolders ? '' : 'none';
            }
            if (btnCollapse) {
                btnCollapse.style.display = hasExpandableFolders ? '' : 'none';
            }
        }
    }

    /**
     * Update layout based on display mode (tree shows list+detail, table shows full-width list)
     * Uses body class for CSS-based layout control
     */
    updateLayoutForDisplayMode() {
        cmaLog.log('[updateLayoutForDisplayMode] displayMode:', this.displayMode, 'DISPLAY_TABLE:', this.LIST_MODE.DISPLAY_TABLE);
        const isTableMode = this.displayMode === this.LIST_MODE.DISPLAY_TABLE;

        // Set body class - CSS handles visibility of list, fold, detail panels
        this.setDisplayModeClass(isTableMode ? 'table' : 'tree');

        // In table mode without a record, ensure full-width list display
        if (isTableMode && !cmaGetRecordId(this.formLayout)) {
            // Remove has-record class to hide detail panel and show full-width list
            document.body.classList.remove('has-record');
            document.body.classList.remove('has-subform');
        }
    }

    /**
     * Initialize table features (filtering, sorting, inline editing)
     * @param {Object} data Response data with fields and permissions
     */
    initTableFeatures(data) {
        const table = document.getElementById('listTable');
        if (!table) return;

        // Store table data for later use
        this._tableData = data;

        const rowCount = data.count || 0;
        const hasMore = data.hasMore === true;
        const totalCount = data.totalCount;

        // Display record count in toolbar
        this.updateRecordCount(rowCount, totalCount);

        // Always initialize filtering_init - it has its own threshold (MAX_FILTER_LENGTH=2500)
        // for skipping unique value checkboxes. This ensures we always have:
        // - Sorting (A-Z / Z-A)
        // - Search field in dropdown
        // - Export menu
        // Only unique value checkboxes are skipped for large datasets (>2500 rows)
        if (typeof window.filtering_init === 'function') {
            window.filtering_init(jQuery(table));
        }

        // Initialize sorting
        if (typeof window.sortables_initial === 'function') {
            window.sortables_initial(1); // Sort on first data column
        }
        if (typeof window.sortables_init === 'function') {
            window.sortables_init();
        }

        // Initialize inline editing
        if (typeof CmaInlineEdit !== 'undefined') {
            this.initInlineEdit(data);
        }

        // Initialize column manager (resize, reorder, preferences)
        this.initColumnManager(table, data);

        // Initialize infinite scroll only if there's more data
        if (hasMore) {
            // cmaLog.log('Initializing infinite scroll (hasMore:', hasMore, ', count:', rowCount, ')');
            this.initInfiniteScroll(data);

            // Auto-prefetch all remaining rows in background after initial render
            this._autoPrefetchRows();
        }
    }

    /**
     * Auto-prefetch remaining rows in the background, up to LIST_PREFETCH_MAX_ROWS
     * (Systeeminstellingen, window.CMA.settings.listPrefetchMaxRows).
     * Loads batches sequentially, updating the counter after each batch. When all
     * data is in, the counter is hidden (showing "1-X of X" is useless); at the cap
     * it stays, and scrolling loads the rest as before.
     *
     * The cap is not a nicety. Every appended batch costs more than the one before
     * (the row count check and the column-filter rebuild walk the whole table), so
     * on a 50,000-row list the prefetch kept the main thread busy for about six
     * minutes and grew the DOM to over a million nodes. The filter rebuild is
     * therefore also deferred to the end of the prefetch (see refreshFilters).
     */
    _autoPrefetchRows() {
        const scroller = this.infiniteScroll;
        if (!scroller || !scroller.hasMore) return;

        const maxRows = CmaFormController.prefetchMaxRows();
        if (scroller.currentCount >= maxRows) return;

        // Pause scroll-based loading to prevent race conditions with background fetches
        scroller.paused = true;

        const self = this;
        // Use setTimeout(0) to let the browser paint the initial batch first
        setTimeout(async function prefetchBatch() {
            if (!scroller.hasMore || scroller.destroyed || scroller.currentCount >= maxRows) {
                scroller.paused = false;
                if (!scroller.destroyed) scroller.refreshFilters();
                return;
            }
            try {
                await scroller.load();
            } catch (e) {
                // Don't swallow — a load() that ends below the total (or errors)
                // throws on purpose. Reset state, then re-throw so the rejection
                // reaches the global error handler (panel + server report) rather
                // than silently stopping the background prefetch with a wrong,
                // "complete"-looking count.
                scroller.paused = false;
                throw e;
            }
            if (scroller.hasMore && !scroller.destroyed && scroller.currentCount < maxRows) {
                // Background prefetch is gentle: the next batch waits until the browser
                // is idle (clicks and scrolling first; at most 200 ms), not a fixed gap.
                // A batch costs the server ~15 ms (persistent connection); the gap is
                // for the UI. Scroll-induced loads stay immediate (onScroll -> load()).
                // Back off longer before a retry so a transient failure recovers.
                if (scroller._loadRetries) {
                    setTimeout(prefetchBatch, 500);
                } else if (typeof window.requestIdleCallback === 'function') {
                    window.requestIdleCallback(() => prefetchBatch(), { timeout: 200 });
                } else {
                    setTimeout(prefetchBatch, 20);
                }
            } else {
                // Done (all data in, or the cap reached) — re-enable the scroll
                // handler, rebuild the column filters once for everything that
                // arrived, and update the counter (hidden when complete).
                // A destroyed scroller retired as stale (its list was re-rendered);
                // its counts belong to the previous list, so never write them to
                // the shared #recordCount element.
                scroller.paused = false;
                if (!scroller.destroyed) {
                    scroller.refreshFilters();
                    self.updateRecordCount(scroller.currentCount, scroller.totalCount);
                }
            }
        }, 0);
    }

    /** Rows up to which a list is fetched in the background (0 = never). */
    static prefetchMaxRows() {
        const s = window.CMA && window.CMA.settings;
        const n = s ? parseInt(s.listPrefetchMaxRows, 10) : NaN;
        return isNaN(n) ? 1000 : n;
    }

    /**
     * Initialize only the export menu for large tables (skip dropdown filters)
     * This provides export functionality without the performance overhead of
     * building filter dropdowns for all rows.
     * @param {HTMLTableElement} table The table element
     */
    _initExportMenuOnly(table) {
        if (!table) return;

        // Ensure table has an ID for export
        if (!table.id) {
            table.id = 'listTable_' + Math.round(Math.random() * 65000);
        }

        // Check for data rows
        const rowCount = table.querySelectorAll('tbody tr:not(.nodata)').length;
        if (rowCount === 0) return;

        // Check if export is disabled
        if (table.dataset.export === 'n' || table.dataset.export === 'N') return;

        const firstTh = table.querySelector('thead th');
        if (!firstTh) return;

        // Skip if export menu already exists
        if (table.querySelector(":scope > thead .menutrigger")) return;   // ook als lib-table hem naar een andere kolom schoof

        const tableName = table.dataset.name || table.id;

        // Limit: only CSV for large datasets (EXPORT_MAX_ROWS, Systeeminstellingen)
        const MAX_ROWS_FOR_FULL_EXPORT = (window.CMA && window.CMA.settings && parseInt(window.CMA.settings.exportMaxRows, 10)) || 15000;
        const csvOnly = rowCount > MAX_ROWS_FOR_FULL_EXPORT;

        // Create simplified export menu (same as filtering_init but without filters)
        const trigger = document.createElement('div');
        trigger.className = 'menutrigger';

        if (csvOnly) {
            trigger.innerHTML = `
                <div class="cma-context-menu export-menu">
                    <ul>
                        <li class="export-notice" style="padding: 8px; font-size: var(--font-size-xs); color: #666; border-bottom: 1px solid #eee; cursor: default;">Bij meer dan 15.000 records is alleen CSV export beschikbaar</li>
                        <li class="exportCSV"><span class="lnr lnr-file-add"></span> Export naar CSV</li>
                    </ul>
                </div>
            `;
        } else {
            trigger.innerHTML = `
                <div class="cma-context-menu export-menu">
                    <ul>
                        <li class="exportXLS"><span class="lnr lnr-file-add"></span> Export naar Excel</li>
                        <li class="exportCSV"><span class="lnr lnr-file-add"></span> Export naar CSV</li>
                    </ul>
                </div>
            `;
        }

        trigger.addEventListener('click', (e) => {
            e.stopPropagation();
            trigger.classList.toggle('open');
        });

        // Close menu when clicking outside - tracked for cleanup
        this.addTrackedListener(document, 'click', () => {
            trigger.classList.remove('open');
        });

        // Export handlers - close menu after selection
        if (!csvOnly) {
            trigger.querySelector('.exportXLS').addEventListener('click', () => {
                trigger.classList.remove('open');
                this._exportTable(table, 'xlsx', tableName);
            });
        }
        trigger.querySelector('.exportCSV').addEventListener('click', () => {
            trigger.classList.remove('open');
            this._exportTable(table, 'csv', tableName);
        });

        // Insert inside th-header-wrapper if it exists, otherwise as first child of th
        const headerWrapper = firstTh.querySelector('.th-header-wrapper');
        if (headerWrapper) {
            headerWrapper.insertBefore(trigger, headerWrapper.firstChild);
        } else {
            firstTh.insertBefore(trigger, firstTh.firstChild);
        }
    }

    /**
     * Export table to file format
     * @param {HTMLTableElement} table The table element
     * @param {string} format Export format (xlsx, csv)
     * @param {string} tableName Name for the exported file
     */
    _exportTable(table, format, tableName) {
        // Lazy load table_functions.js if needed
        if (typeof window.lib_LoadTableFunctions === 'function') {
            window.lib_LoadTableFunctions(() => {
                this._doExportTable(table, format, tableName);
            });
        } else {
            this._doExportTable(table, format, tableName);
        }
    }

    /**
     * Extract a cell's export value from its content.
     * Handles: <a href>, <input>, <select>, <lib-switch>, checkbox, and falls back to innerText.
     * @param {HTMLTableCellElement} cell
     * @returns {string}
     */
    _extractCellValue(cell) {
        // Link: export the href
        const link = cell.querySelector('a[href]');
        if (link) {
            const href = link.getAttribute('href');
            if (href && href !== '#' && href !== 'javascript:void(0)') {
                return href;
            }
        }

        // lib-switch: export checked state
        const libSwitch = cell.querySelector('lib-switch');
        if (libSwitch) {
            return libSwitch.checked ? (libSwitch.getAttribute('label-on') || 'Ja') : (libSwitch.getAttribute('label-off') || 'Nee');
        }

        // Checkbox
        const checkbox = cell.querySelector('input[type="checkbox"]');
        if (checkbox) {
            return checkbox.checked ? 'Ja' : 'Nee';
        }

        // Select
        const select = cell.querySelector('select');
        if (select) {
            const opt = select.options[select.selectedIndex];
            return opt ? opt.text : '';
        }

        // Input / textarea
        const input = cell.querySelector('input, textarea');
        if (input) {
            return input.value || '';
        }

        return cell.innerText.trim();
    }

    /**
     * Perform the actual table export
     */
    _doExportTable(table, format, tableName) {
        if (typeof window.TableExport === 'undefined') {
            cmaLog.error('TableExport library not available');
            return;
        }

        // Create clean copy of the table
        const clone = table.cloneNode(true);
        clone.id = 'export_' + Math.random().toString(36).substr(2, 9);

        // Remove UI elements that shouldn't be exported
        clone.querySelectorAll('.menutrigger, .dropdown-filter-dropdown, .column-resize-handle').forEach(function(el) { el.remove(); });
        // Remove hidden rows/cells
        clone.querySelectorAll('tr, th, td').forEach(function(el) {
            if (el.offsetParent === null && el.parentNode) {
                // Check via style since clone is not yet in DOM — check source element visibility
                const idx = Array.from(el.parentNode.children).indexOf(el);
                const tagName = el.tagName.toLowerCase();
                const sourceParent = tagName === 'tr'
                    ? table.querySelector(el.parentNode.tagName.toLowerCase())
                    : null;
                // For rows, check source visibility
                if (tagName === 'tr' && sourceParent) {
                    const sourceRow = sourceParent.children[idx];
                    if (sourceRow && sourceRow.style.display === 'none') {
                        el.remove();
                    }
                }
            }
        });
        clone.querySelectorAll('.clicker').forEach(function(el) { el.classList.remove('clicker'); });

        // Replace cell contents with extracted values (form controls, links, etc.)
        clone.querySelectorAll('td').forEach(function(td, tdIndex) {
            // Find the matching source td to read live DOM values
            const row = td.closest('tr');
            const tbody = row ? row.closest('tbody') : null;
            const rowIndex = row ? Array.from(row.parentNode.children).indexOf(row) : -1;
            const colIndex = Array.from(row.children).indexOf(td);

            let sourceCell = null;
            if (tbody && rowIndex >= 0) {
                const sourceTbody = table.querySelector('tbody');
                if (sourceTbody && sourceTbody.children[rowIndex]) {
                    sourceCell = sourceTbody.children[rowIndex].children[colIndex];
                }
            }

            const cellToRead = sourceCell || td;
            const hasControls = cellToRead.querySelector('a[href], input, select, textarea, lib-switch');
            if (hasControls) {
                td.textContent = this._extractCellValue(cellToRead);
            }
        }.bind(this));

        // Append to body for TableExport to read
        clone.style.position = 'absolute';
        clone.style.left = '-9999px';
        document.body.appendChild(clone);

        TableExport.prototype.charset = 'charset=utf-8';

        const formatMap = {
            'xlsx': 'xlsx',
            'csv': 'csv'
        };

        const instance = new TableExport(clone, {
            formats: [formatMap[format]],
            exportButtons: false,
            trimWhitespace: true
        });

        const formatKey = format === 'xlsx' ? 'XLSX' : 'CSV';
        const exportData = instance.getExportData()[clone.id][instance.CONSTANTS.FORMAT[formatKey]];

        clone.remove();
        instance.export2file(exportData.data, exportData.mimeType, tableName, exportData.fileExtension);
    }

    /**
     * Initialize column manager for resize and reorder
     * @param {HTMLTableElement} table The table element
     * @param {Object} data Response data
     */
    initColumnManager(table, data) {
        // Destroy existing instance
        if (this.columnManager) {
            this.columnManager.destroy();
        }

        // Check if CmaTableColumnManager is available
        if (typeof CmaTableColumnManager === 'undefined') {
            cmaLog.warn('CmaTableColumnManager not loaded');
            return;
        }

        const formId = this.jsonForm;
        this.columnManager = new CmaTableColumnManager(table, formId, {
            onReset: () => this.loadList(true) // Force refresh on reset
        });

        // lib-table rebuilds the header cells one frame later, and again on every
        // refresh() (after a background prefetch), which strips the handles we just
        // attached. Hang them back on each time it reports ready. One listener per
        // host; it asks the controller that rendered the list last.
        const host = table.closest('lib-table');
        if (host) {
            host._cmaColumnOwner = this;
            if (!host._cmaResizeListener) {
                host._cmaResizeListener = true;
                host.addEventListener('lib-table-ready', () => {
                    const owner = host._cmaColumnOwner;
                    if (owner && owner.columnManager) owner.columnManager.initResizeHandles();
                });
            }
        }

        // Store field info for field chooser
        this._allFields = (data.fields || []).map(f => ({
            name: f.name,
            caption: f.caption || f.name,
            visible: true
        }));
    }

    /**
     * The element that actually scrolls the list, found by asking the DOM which
     * ancestor has a scrolling overflow — not by counting steps up from
     * #listContent. Two things depend on the answer (the scroll listener that
     * fetches the next batch, and the "does this list overflow at all?" gate on
     * the record counter), and picking by DOM position gives them a different
     * answer the moment a wrapper is added or the list is rendered in another
     * layout: a listener on a container that never scrolls receives no scroll
     * event, so the list stops loading at the last prefetched batch.
     * @returns {HTMLElement|null} The scrolling ancestor, or null if none scrolls
     */
    getListScrollContainer() {
        let el = this.listContent || document.getElementById('listContent');
        while (el && el !== document.body) {
            const overflowY = getComputedStyle(el).overflowY;
            if (overflowY === 'auto' || overflowY === 'scroll') return el;
            el = el.parentElement;
        }
        return null;
    }

    /**
     * Initialize infinite scroll for table view
     * @param {Object} data Response data with pagination info
     */
    initInfiniteScroll(data) {
        // Destroy existing instance
        if (this.infiniteScroll) {
            this.infiniteScroll.destroy();
        }

        // Check if CmaInfiniteScroll is available
        if (typeof CmaInfiniteScroll === 'undefined') {
            cmaLog.warn('CmaInfiniteScroll not loaded');
            return;
        }

        const scrollContainer = this.getListScrollContainer();
        const table = document.getElementById('listTable');

        if (!scrollContainer || !table) {
            cmaLog.warn('initInfiniteScroll: scroll container or table not found');
            return;
        }

        // cmaLog.log('initInfiniteScroll: using container', scrollContainer.id || scrollContainer.className);

        const self = this;
        this.infiniteScroll = new CmaInfiniteScroll({
            container: scrollContainer,
            table: table,
            formId: this.jsonForm,
            // De eerste pagina is klein (200, gezet in form_api) zodat het
            // scherm snel staat; de vervolgstappen zijn LIST_SCROLL_BATCH
            // (Systeeminstellingen) — de lijst is er dan al en de
            // achtergrond-prefetch haalt gewoon minder vaak een grotere hap.
            // Niet data.pageSize overnemen: dat is die eerste 200.
            pageSize: (window.CMA && window.CMA.settings && parseInt(window.CMA.settings.listScrollBatch, 10)) || 500,
            loadMore: async (lastId, pageSize) => {
                return await self.loadMoreRows(lastId, pageSize);
            }
        });

        // Update from initial response
        this.infiniteScroll.updateFromResponse(data);
    }

    /**
     * Load more rows for infinite scroll
     * @param {string|number} lastId Last row ID from previous page
     * @param {number} pageSize Number of rows to fetch
     * @returns {Promise<Object>} Response with html, hasMore, lastId
     */
    async loadMoreRows(lastId, pageSize) {
        const params = new URLSearchParams({
            action: 'tree',
            displayMode: this.LIST_MODE.DISPLAY_TABLE,
            lastId: lastId,
            limit: pageSize
        });

        // Add form identifier
        params.set('jsonForm', this.jsonForm);

        // Pass through current search/filters
        if (this.searchTerm) {
            params.set('search', this.searchTerm);
        }
        if (this.searchFilters && Object.keys(this.searchFilters).length > 0) {
            params.set('filters', JSON.stringify(this.searchFilters));
        }

        // Hard timeout so a HUNG request can never park the scroller. A bare
        // fetch() has no timeout: if the last batch's connection stalls, the
        // promise never settles, load()'s finally never runs, isLoading sticks
        // true, and the auto-prefetch loop freezes on `await load()` — the
        // "records 1-N van M (laden…)" counter stuck forever. A stalled fetch
        // throws nothing, so it slips past every hasMore safety net. Aborting
        // turns it into the retriable failure the retry machinery already handles.
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(`/cma/form_api.php?${params}`, { signal: controller.signal });
            if (!response.ok) {
                throw new Error(`[loadMoreRows] HTTP ${response.status} ${response.statusText}`);
            }
            const data = await response.json();

            if (data.success) {
                return {
                    success: true,
                    html: data.html,
                    hasMore: data.hasMore,
                    lastId: data.lastId
                };
            }
            return { success: false, hasMore: false };
        } catch (error) {
            // Network/HTTP failure (including an aborted timeout) is RETRIABLE.
            // Never report hasMore:false here — the server is proven to hold all
            // rows, so a single transient blip mid-scroll would otherwise silently
            // end pagination below the total (the "records 1-1500 van 1796
            // (laden…)" stall). The scroller retries a few times before giving up.
            cmaLog.error('[loadMoreRows] Error:', error.message || error);
            return { success: false, retriable: true };
        } finally {
            clearTimeout(timeoutId);
        }
    }

    /**
     * Show field chooser modal
     */
    showFieldChooser() {
        // The field chooser is part of <lib-table> (library/webcomponents/lib-table.js).
        const lijst = document.getElementById('listTable');
        const tabel = lijst ? lijst.closest('lib-table') : document.querySelector('lib-table');
        if (tabel && typeof tabel.openFieldChooser === 'function') {
            tabel.openFieldChooser();
        } else {
            cmaLog.warn('showFieldChooser: no <lib-table> on the page');
        }
    }

    /**
     * Initialize inline editing for table view
     * @param {Object} data Response data with fields and permissions
     */
    initInlineEdit(data) {
        // Store afterPostUrl for form-controller save flow
        if (data.afterPostUrl) {
            this.afterPostUrl = data.afterPostUrl;
        }

        // Destroy existing instance if any to prevent memory leaks
        if (this.inlineEditor) {
            if (typeof this.inlineEditor.destroy === 'function') {
                this.inlineEditor.destroy();
            }
            this.inlineEditor = null;
        }

        const permissions = data.permissions || {};

        // Collect extra buttons from the detail toolbar
        const extraButtons = [];
        document.querySelectorAll('.extra-button').forEach(btn => {
            const link = btn.querySelector('a');
            if (link) {
                extraButtons.push({
                    url: link.dataset.urlTemplate || link.dataset.url || '',
                    title: link.getAttribute('title') || link.dataset.title || '',
                    icon: link.querySelector('span')?.className || '',
                    openInNewWindow: link.dataset.openNewWindow === 'true'
                });
            }
        });

        const config = {
            tableSelector: '#listTable',
            formId: this.formId,
            jsonForm: this.jsonForm,  // Pass JSON form name for popup URLs
            formName: this.config.formName || this.jsonForm || 'Form',  // Pass form name for popup titles
            formNameSingular: this.config.formNameSingular || this.config.formName || this.jsonForm || 'Form',  // Singular for action labels
            accessLevel: this.config.accessLevel || 0,
            canAdd: permissions.canAdd !== false,
            canEdit: permissions.canEdit !== false,
            canCopy: permissions.canCopy || false,
            canDelete: permissions.canDelete !== false,
            afterPostUrl: data.afterPostUrl || '',
            fields: data.fields || [],
            comboOptions: data.comboOptions || {}, // Pre-loaded combo options
            filterByFieldMap: this.getFilterByFieldMap(), // fieldName => parentFieldName for cascading combos
            addRelatedForms: data.addRelatedForms || {}, // fieldName => formName for plus buttons
            apiUrl: '/cma/form_api.php',
            extraButtons: extraButtons,
            // Callbacks for integration with form controller
            // Note: Don't set onRowClick - let CmaInlineEdit use its default behavior (openFormPopup)
            // Remember the selected row in localStorage (same store tree mode uses),
            // so a table→tree switch or a return to the list restores the selection.
            onRowSelect: (rowId) => {
                if (rowId !== null && rowId !== undefined && rowId !== '') {
                    this.saveLastRecordId(rowId);
                }
            },
            onSaveSuccess: (rowId, record) => {
                // Refresh the row data after save
                this._dataChanged = true;
                this.showNotification('Opgeslagen', 'success');
            },
            onDeleteSuccess: (rowId) => {
                this._dataChanged = true;
                this.showNotification('Verwijderd', 'success');
            }
        };

        // cmaLog.log('CmaInlineEdit: Initializing with', (config.fields || []).length, 'fields');
        this.inlineEditor = new CmaInlineEdit(config);
    }

    /**
     * Handle search form submission
     */
    handleSearch(e) {
        if (e && e.preventDefault) {
            e.preventDefault();
        }
        const searchInput = document.getElementById('searchfor');
        if (searchInput) {
            this.searchTerm = searchInput.value.trim();
            cmaLog.log('[handleSearch] displayMode:', this.displayMode, 'isTree:', this.isTreeMode(), 'searchTerm:', this.searchTerm);

            // In boomweergave filtert Enter dezelfde boom als het typen. Een
            // loadList() met zoekterm levert namelijk een platte lijst terug:
            // de boom verdwijnt, de weergave springt naar tabelmodus en er gaat
            // een record open — je raakt precies het overzicht kwijt waarin je
            // aan het zoeken was.
            const cmaTree = this.listContent ? this.listContent.querySelector('cma-tree') : null;
            if (cmaTree && typeof cmaTree.filter === 'function') {
                cmaTree.filter(this.searchTerm.toLowerCase());
                // De boom laadt maar een deel van de records (de lijstlimiet). Filteren alleen in de geladen
                // knopen vindt een record in een andere groep dan de eerste niet (bij Logins: Docenten staat na
                // Deelnemers). De server zoekt in alle records en geeft dezelfde groepen terug, alleen met de treffers.
                this._doServerSearch();
                return false;
            }

            this.loadList();
        }
        return false;
    }

    /**
     * Search as you type - client-side filtering with internal debounce
     */
    searchAsYouType(value) {
        // OPTIMIZATION: Internal debounce to prevent excessive DOM queries during fast typing
        clearTimeout(this._searchAsYouTypeTimer);
        this._searchAsYouTypeTimer = setTimeout(() => {
            this._doSearchAsYouType(value);
        }, 100); // 100ms debounce for responsive feel

        this._scheduleServerSearch();
    }

    /**
     * Na het typen ook op de SERVER zoeken, zodat een treffer die niet in de geladen rijen zit (de lijst laadt
     * maar een deel van de records) zonder Enter verschijnt. Debounce 300 ms, vanaf 2 tekens; wordt het veld leeg,
     * dan komt de volledige lijst terug. De client-side filtering hierboven blijft de directe reactie.
     *
     * Ook in de boomweergave: de boom laadt maar een deel van de records, dus filteren in de geladen knopen vindt
     * niet alles. De server geeft de boom terug met alleen de treffers.
     */
    _scheduleServerSearch() {
        clearTimeout(this._serverSearchTimer);
        if (!this.isTableMode() && !this.isTreeMode()) return;
        this._serverSearchTimer = setTimeout(() => this._doServerSearch(), 300);
    }

    async _doServerSearch() {
        const searchInput = document.getElementById('searchfor');
        if (!searchInput || (!this.isTableMode() && !this.isTreeMode())) return;
        const typed = (searchInput.value || '').trim();
        // Eén teken filtert alleen client-side; leeg of 2+ tekens gaat naar de server.
        if (typed.length === 1) return;
        // De lijst staat al op deze term (bijvoorbeeld na Enter of een eerdere zoekactie).
        if (typed === (this._lastListTerm || '')) return;
        this.searchTerm = typed;
        this.currentPage = 1;
        // skipRecordLoad: een geopend record blijft zoals het is. skipAutoSelect: bij één treffer opent er geen
        // record terwijl de gebruiker nog typt.
        await this.loadList(false, true, true);
    }

    /**
     * Internal search implementation (called after debounce)
     */
    _doSearchAsYouType(value) {
        // Client-side filtering - no SQL calls, just show/hide items
        let trimmedValue = (value || '').trim().toLowerCase();

        // Store search term for highlighting (case-sensitive for display)
        this.searchTerm = (value || '').trim();

        // Threshold scaled to the list size (old all.js): 3 characters above 2000
        // items, 2 above 1000, else 1 — a single letter on a big list hides
        // almost nothing and costs a full DOM pass per keystroke. Shorter input
        // leaves the list unfiltered until Enter.
        const listSize = (this.listContent?.querySelectorAll('a[data-id], tr.listrow, li') || []).length;
        const minLetters = listSize > 2000 ? 3 : (listSize > 1000 ? 2 : 1);
        if (trimmedValue !== '' && trimmedValue.length < minLetters) {
            trimmedValue = '';
        }

        // If cma-tree web component is present, use its built-in filter method
        const cmaTree = this.listContent ? this.listContent.querySelector('cma-tree') : null;
        if (cmaTree && cmaTree.filter) {
            cmaTree.filter(trimmedValue);
            return;
        }

        // Filter tree view items - check multiple possible structures:
        // 1. Simple tree: #simpletree a
        // 2. Complex tree: .complextree li (filter the li elements containing links)
        const simpleTreeItems = document.querySelectorAll('#simpletree > a');
        const complexTreeItems = document.querySelectorAll('.complextree li');
        const tableRows = document.querySelectorAll('table.listtable tbody tr.listrow');

        // If no data to filter, don't do anything
        if (simpleTreeItems.length === 0 && complexTreeItems.length === 0 && tableRows.length === 0) {
            return;
        }

        // cmaLog.log('[FormController] searchAsYouType: simpleTreeItems:', simpleTreeItems.length, 'complexTreeItems:', complexTreeItems.length, 'tableRows:', tableRows.length);

        // Filter simple tree items
        simpleTreeItems.forEach(item => {
            const text = item.textContent.toLowerCase();
            if (trimmedValue === '' || text.includes(trimmedValue)) {
                item.style.display = '';
            } else {
                item.style.display = 'none';
            }
        });

        // Filter complex tree items (li elements)
        complexTreeItems.forEach(item => {
            const text = item.textContent.toLowerCase();
            if (trimmedValue === '' || text.includes(trimmedValue)) {
                item.style.display = '';
            } else {
                item.style.display = 'none';
            }
        });

        // Filter table rows
        tableRows.forEach(row => {
            const text = row.textContent.toLowerCase();
            if (trimmedValue === '' || text.includes(trimmedValue)) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });

        // Apply search highlighting (only for terms > 3 characters)
        this.highlightSearchTerm();

        // Update pagination count to reflect visible rows after client-side filtering
        if (tableRows.length > 0) {
            const visibleCount = Array.from(tableRows).filter(r => r.style.display !== 'none').length;
            if (trimmedValue === '') {
                // Search cleared - restore original count from server
                const totalCount = this._tableData?.totalCount;
                this.updateRecordCount(tableRows.length, totalCount);
            } else if (visibleCount === 0) {
                // No matches - say nothing rather than "0 van N"
                CMA.utils.setRecordCount(null);
            } else {
                // Show filtered count
                CMA.utils.setRecordCount(`${visibleCount} van ${tableRows.length} records`);
            }
        }

        // Count visible DATA items (excluding group headers) and auto-select if exactly one
        if (trimmedValue !== '') {
            this._autoSelectSingleVisibleItem(simpleTreeItems, complexTreeItems, tableRows);
        }
    }

    /**
     * Auto-select if exactly one visible data item after filtering
     * Only selects when there's a single match - doesn't select first of many
     */
    _autoSelectSingleVisibleItem(simpleTreeItems, complexTreeItems, tableRows) {
        let visibleDataItems = [];

        // Count visible simple tree items (these are all data items)
        for (const item of simpleTreeItems) {
            if (item.style.display !== 'none') {
                visibleDataItems.push({ type: 'simple', element: item });
            }
        }

        // Count visible complex tree DATA items (must have DIRECT child link with target="R")
        // Use :scope > to only match direct children, not descendants in nested tree structures
        for (const item of complexTreeItems) {
            if (item.style.display !== 'none') {
                // Only count as data item if it has a DIRECT child record link (not a group header)
                // Group headers contain nested <ul><li> with data links, so checking descendants would be wrong
                const link = item.querySelector(':scope > a[target="R"], :scope > a[data-id]');
                if (link) {
                    visibleDataItems.push({ type: 'complex', element: item, link: link });
                }
            }
        }

        // Count visible table rows
        for (const row of tableRows) {
            if (row.style.display !== 'none') {
                visibleDataItems.push({ type: 'table', element: row });
            }
        }

        // cmaLog.log('searchAsYouType: visible data items =', visibleDataItems.length);

        // Only auto-select if EXACTLY ONE visible data item
        if (visibleDataItems.length === 1) {
            const item = visibleDataItems[0];
            // cmaLog.log('searchAsYouType: auto-selecting single result');

            if (item.type === 'simple') {
                item.element.classList.add('selected', 'active');
                item.element.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                // Load the record
                const recordId = item.element.dataset.id || this._extractIdFromHref(item.element.href);
                if (recordId) {
                    this.loadRecord(recordId);
                }
            } else if (item.type === 'complex') {
                item.link.classList.add('selected', 'active');
                item.element.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                // Load the record
                const recordId = item.link.dataset.id || this._extractIdFromHref(item.link.href);
                if (recordId) {
                    this.loadRecord(recordId);
                }
            } else if (item.type === 'table') {
                item.element.classList.add('selected', 'active');
                item.element.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                // Load the record
                const recordId = item.element.dataset.id;
                if (recordId) {
                    this.loadRecord(recordId);
                }
            }
        }
    }

    /**
     * Extract record ID from href like "javascript:loadRecord('123')" or "#123"
     */
    _extractIdFromHref(href) {
        if (!href) return null;
        // Try loadRecord('123') pattern
        const loadRecordMatch = href.match(/loadRecord\(['"]?([^'")\s]+)/);
        if (loadRecordMatch) return loadRecordMatch[1];
        // Try #123 pattern
        const hashMatch = href.match(/#(\d+)/);
        if (hashMatch) return hashMatch[1];
        return null;
    }

    /**
     * Enable/disable search input based on data availability
     * Also restores the current search term to the input field
     */
    updateSearchInputState(count) {
        const searchInput = document.getElementById('searchfor');
        if (searchInput) {
            if (count > 0) {
                searchInput.disabled = false;
                // Keep the server's "Zoeken in '<formulier>'..." placeholder
                // Restore search term if we have one (important when switching views)
                // Niet terwijl de gebruiker in het veld typt: een antwoord van de server voor een eerdere term
                // zou anders de net getypte tekens overschrijven.
                if (this.searchTerm && searchInput.value !== this.searchTerm && !searchInput.contains(document.activeElement)) {
                    searchInput.value = this.searchTerm;
                }
                // Focus search input if visible and no search term active
                if (searchInput.offsetParent !== null && !this.searchTerm) {
                    searchInput.focus();
                }
            } else if (this.searchTerm) {
                // A search without matches: keep the field enabled and filled, or the user can neither
                // see what was searched for nor correct it.
                searchInput.disabled = false;
                if (searchInput.value !== this.searchTerm && !searchInput.contains(document.activeElement)) {
                    searchInput.value = this.searchTerm;
                }
            } else {
                searchInput.disabled = true;
                searchInput.placeholder = 'Geen gegevens';
                searchInput.value = '';
            }
        }
    }

    /**
     * Update record count display in toolbar
     * Shows "records 1-X van Y" format when total count is available
     * Only shows when the list is scrollable (has overflow)
     * @param {number} currentCount Current number of loaded records
     * @param {number|null} totalCount Total records in dataset (null if unknown)
     */
    updateRecordCount(currentCount, totalCount) {
        // Only report in table mode
        if (!this.isTableMode()) {
            CMA.utils.setRecordCount(null);
            return;
        }

        // Nothing to report while search panel filters are active
        if (this.searchFilters && Object.keys(this.searchFilters).length > 0) {
            CMA.utils.setRecordCount(null);
            return;
        }

        // A list that fits on screen has nothing to count down. Measure the
        // element that really scrolls — the same one the scroller listens on.
        const scrollContainer = this.getListScrollContainer();
        if (scrollContainer && scrollContainer.scrollHeight <= scrollContainer.clientHeight) {
            CMA.utils.setRecordCount(null);
            return;
        }

        // Shared formatter (cma-utils) — no "(laden...)" here; this path is the
        // non-scroll / final render, the infinite-scroll path passes hasMore.
        CMA.utils.setRecordCount(CMA.utils.formatRecordCount(currentCount, totalCount, false));
    }

    /**
     * Clear search highlights from list content
     */
    clearSearchHighlights() {
        const container = this.listContent;
        if (!container) {
            return;
        }

        // Find all mark elements with search-highlight class and unwrap them
        const marks = container.querySelectorAll('mark.search-highlight');
        marks.forEach(mark => {
            const parent = mark.parentNode;
            while (mark.firstChild) {
                parent.insertBefore(mark.firstChild, mark);
            }
            parent.removeChild(mark);
        });
    }

    /**
     * Highlight search term in list content (tree or table)
     * Only highlights if search term is >= 3 characters
     */
    highlightSearchTerm() {
        // First clear existing highlights
        this.clearSearchHighlights();

        const term = this.searchTerm;
        // cmaLog.log('[highlight] searchTerm =', term, 'length =', term?.length);

        if (!term || term.length < 3) {
            // cmaLog.log('[highlight] skipping - term too short or empty');
            return;
        }

        const container = this.listContent;
        if (!container) {
            // cmaLog.log('[highlight] skipping - no container');
            return;
        }

        // cmaLog.log('[highlight] applying highlights for term:', term);

        // Escape regex special characters
        const escapedTerm = term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const regex = new RegExp('(' + escapedTerm + ')', 'gi');

        // Walk text nodes and wrap matches in <mark> tags
        const walker = document.createTreeWalker(
            container,
            NodeFilter.SHOW_TEXT,
            {
                acceptNode: function(node) {
                    // Skip script tags and already highlighted content
                    const parent = node.parentNode;
                    if (parent.tagName === 'SCRIPT' || parent.tagName === 'STYLE' || parent.tagName === 'MARK') {
                        return NodeFilter.FILTER_REJECT;
                    }
                    // Only process nodes with matching text
                    if (regex.test(node.textContent)) {
                        regex.lastIndex = 0; // Reset regex state
                        return NodeFilter.FILTER_ACCEPT;
                    }
                    return NodeFilter.FILTER_REJECT;
                }
            }
        );

        const nodesToReplace = [];
        let node;
        while (node = walker.nextNode()) {
            nodesToReplace.push(node);
        }

        // Replace text nodes with highlighted HTML
        nodesToReplace.forEach(function(textNode) {
            const text = textNode.textContent;
            const parts = text.split(regex);
            if (parts.length <= 1) return;

            const fragment = document.createDocumentFragment();
            parts.forEach(function(part) {
                // Reset lastIndex BEFORE test (critical for global regex state)
                regex.lastIndex = 0;
                if (regex.test(part)) {
                    const mark = document.createElement('mark');
                    mark.className = 'search-highlight';
                    mark.textContent = part;
                    fragment.appendChild(mark);
                } else if (part) {
                    fragment.appendChild(document.createTextNode(part));
                }
            });

            textNode.parentNode.replaceChild(fragment, textNode);
        });
    }

    /**
     * Show advanced search dialog
     */
    showSearchDialog() {
        // For now just focus the search input
        const searchInput = document.getElementById('searchfor');
        if (searchInput) {
            searchInput.focus();
            searchInput.select();
        }
    }

    /**
     * Toggle the expandable search panel
     */
    toggleSearchPanel() {
        const panel = document.getElementById('searchPanel');
        const btn = document.getElementById('btn_search');

        if (!panel) return;

        const isVisible = panel.style.display !== 'none';

        if (isVisible) {
            panel.style.display = 'none';
            if (btn) btn.classList.remove('active');
        } else {
            panel.style.display = 'block';
            if (btn) btn.classList.add('active');
            // Load lazy combo options
            this.loadSearchCombos();
            // Focus first search input
            const firstInput = panel.querySelector('.search-input');
            if (firstInput) {
                firstInput.focus();
            }
            // Initialize datepickers if jQuery UI is available
            this.initSearchDatepickers();
            // Bind Enter key to search
            this.bindSearchEnterKey();
            this.bindSearchFieldFinder();
        }
    }

    /**
     * "Veld zoeken" in het zoekpaneel: toont alleen de zoekvelden waarvan het label de ingetypte tekst bevat. Daarbij worden ook de velden achter
     * "Meer velden" doorzocht; zonder tekst staat alles weer zoals "Meer velden" / "Minder velden" het had.
     */
    bindSearchFieldFinder() {
        const finder = document.getElementById('searchFieldFinder');
        if (!finder || finder.dataset.bound) return;
        finder.dataset.bound = '1';
        finder.addEventListener('input', () => this.applySearchFieldFilter());
        finder.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && finder.value !== '') {
                finder.value = '';
                this.applySearchFieldFilter();
                e.stopPropagation();
            }
        });
    }

    applySearchFieldFilter() {
        const finder = document.getElementById('searchFieldFinder');
        const panel = document.getElementById('searchPanel');
        if (!finder || !panel) return;
        const q = finder.value.trim().toLowerCase();
        panel.querySelectorAll('.search-field').forEach(f => {
            const label = (f.querySelector('label')?.textContent || '').toLowerCase();
            f.style.display = (q === '' || label.includes(q)) ? '' : 'none';
        });
        const extra = document.getElementById('searchFieldsExtra');
        const more = document.getElementById('searchMoreBtn');
        if (extra) {
            // Zoeken kijkt ook in de verborgen velden; zonder tekst bepaalt de knop weer of ze zichtbaar zijn
            extra.style.display = (q !== '' || (more && more.classList.contains('expanded'))) ? 'grid' : 'none';
        }
    }

    /**
     * Bind Enter key to trigger search in search panel
     */
    bindSearchEnterKey() {
        const panel = document.getElementById('searchPanel');
        if (!panel || panel.dataset.enterBound) return;

        panel.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                this.applySearchFilters();
            }
        });
        panel.dataset.enterBound = 'true';
    }

    /**
     * Load options for lazy-loaded search combos
     * Uses client-side cache to reduce server requests
     */
    async loadSearchCombos() {
        const lazyCombos = [...document.querySelectorAll('.search-combo-lazy:not(.loaded)')].filter(combo => combo.dataset.field);
        if (lazyCombos.length === 0) return;

        const cacheFormId = this.getCacheFormId();
        const recordId = cmaGetRecordId(this.formLayout);

        // Options per field: from the cache, the rest in one request (action=combos) instead of one per combo
        const optiesPerVeld = {};
        const ophalen = [];
        for (const combo of lazyCombos) {
            const fieldName = combo.dataset.field;
            const cachedOptions = cmaComboCache.get(cacheFormId, fieldName, recordId);
            if (cachedOptions) {
                optiesPerVeld[fieldName] = cachedOptions;
            } else if (!ophalen.includes(fieldName)) {
                ophalen.push(fieldName);
            }
        }
        if (ophalen.length) {
            try {
                const response = await fetch(`/cma/form_api.php?action=combos&${this.getFormParam()}&fields=${encodeURIComponent(ophalen.join(','))}`);
                if (!response.ok) {
                    throw new Error(`[loadSearchCombos] HTTP ${response.status} ${response.statusText} for ${ophalen.join(',')}`);
                }
                const data = await response.json();
                for (const fieldName of ophalen) {
                    const result = data && data.combos ? data.combos[fieldName] : null;
                    if (!result || !result.success || !result.options) continue;
                    optiesPerVeld[fieldName] = result.options;
                    if (!result.requires_search && !result.requires_context) {
                        cmaComboCache.set(cacheFormId, fieldName, result.options, recordId);
                    } // special answer: use, don't cache
                }
            } catch (e) {
                cmaLog.error('Failed to load search combo options:', ophalen.join(','), e);
            }
        }

        for (const combo of lazyCombos) {
            const options = optiesPerVeld[combo.dataset.field];
            if (!options) continue;
            const currentValue = combo.value;

            // For lib-combo: build options array including the "-- Alle --" empty option
            const allOptions = [{ value: '', label: '-- Alle --' }];
            options.forEach(opt => {
                allOptions.push({ value: String(opt.id), label: opt.text, group: opt.group || null });
            });
            combo.setOptions(allOptions);

            // Restore selected value if any
            if (currentValue) {
                combo.value = currentValue;
            }

            // Only mark loaded once options are actually applied. A
            // transient empty/failed first attempt (e.g. at init) then
            // gets retried the next time the search panel opens
            // (toggleSearchPanel re-runs loadSearchCombos) — this is what
            // makes the table-view search combo fill the same as the tree.
            combo.classList.add('loaded');
        }
    }

    /**
     * Initialize datepickers in search panel
     * Note: Now uses <lib-datepicker> web component which self-initializes
     */
    initSearchDatepickers() {
        // No-op: lib-datepicker web component initializes automatically
        // Kept for backwards compatibility in case called from other code
    }

    /**
     * Apply search filters from the search panel
     */
    async applySearchFilters() {
        cmaLog.log('[applySearchFilters] displayMode before search:', this.displayMode, 'isTreeMode:', this.displayMode === this.LIST_MODE.DISPLAY_TREE);
        const panel = document.getElementById('searchPanel');
        if (!panel) return;

        // Collect all filter values
        const filters = {};
        // lib-radio-group (Ja/Nee-velden) zet zelf de class van zijn host en verliest daarmee .search-input: apart meenemen
        const inputs = panel.querySelectorAll('.search-input, lib-radio-group');

        inputs.forEach(input => {
            const name = input.name || input.getAttribute('name');
            const value = (input.value || '').trim();

            if (name && value) {
                // Remove 'search_' prefix for the actual field name
                const fieldName = name.replace(/^search_/, '').replace(/_from$|_to$/, '');
                const suffix = name.endsWith('_from') ? '_from' : (name.endsWith('_to') ? '_to' : '');

                if (suffix) {
                    // Date/number range field
                    if (!filters[fieldName] || typeof filters[fieldName] !== 'object') {
                        filters[fieldName] = {};
                    }
                    const key = suffix.replace('_', '');
                    filters[fieldName][key] = value;
                } else {
                    filters[fieldName] = value;
                }
            }
        });

        // Preserve toolbar filter if set (forms with FilterFieldName), unless the
        // user asked to search all records (old NoAutoFilter=Y)
        const filterFieldName = this.config.filterFieldName;
        const searchAll = !!panel.querySelector('#searchAllRecords:checked');
        if (filterFieldName && !searchAll && this.searchFilters && this.searchFilters[filterFieldName]) {
            // Keep the toolbar filter value
            filters[filterFieldName] = this.searchFilters[filterFieldName];
        }
        if (searchAll && filterFieldName) {
            delete filters[filterFieldName];
        }

        // Store filters and reload list (showLoading is called by loadList)
        this.searchFilters = filters;
        this.updateSearchPanelState();

        // If on a detail view, switch back to list view
        if (document.body.classList.contains('has-record')) {
            this.hideDetailPanel();
            // Update URL to remove record ID
            if (typeof cmaUrlManager !== 'undefined') {
                cmaUrlManager.navigateTo(this.formId);
            }
        }

        await this.loadList();
    }

    /**
     * Apply toolbar filter (for forms with FilterFieldName)
     * @param {string} value - Selected filter value
     */
    applyToolbarFilter(value) {
        const filterFieldName = this.config.filterFieldName;
        if (!filterFieldName) return;

        // Save to localStorage
        this.saveToolbarFilter(value);

        // Update the toolbar filter while preserving other search filters
        if (value) {
            this.searchFilters = { ...this.searchFilters, [filterFieldName]: value };
        } else {
            const { [filterFieldName]: removed, ...rest } = this.searchFilters || {};
            this.searchFilters = rest;
        }

        // In tree view a filter switch invalidates the record on the right —
        // it belongs to the previous filter selection. Reset the detail pane
        // to the "Selecteer een record" state instead of leaving it up.
        if (this.isTreeMode() && cmaGetRecordId(this.formLayout)) {
            cmaSetRecordId(null, this.formLayout);
            this._activeRecordId = null;
            document.body.classList.remove('has-record', 'is-creating');
            const formLayout = document.querySelector('.form-layout');
            if (formLayout) {
                formLayout.classList.remove('has-record', 'is-creating');
            }
            this.updateUrl();
        }

        this.loadList();
    }

    /**
     * Save toolbar filter value to localStorage
     * Uses filterFieldName as key so the same filter field shares values across forms
     */
    saveToolbarFilter(value) {
        try {
            const filterFieldName = this.config.filterFieldName;
            if (!filterFieldName) return;

            const key = 'cma_filter_field_' + filterFieldName;
            if (value) {
                localStorage.setItem(key, value);
            }
        } catch (e) {
            // cmaLog.log('[localStorage] Filter value storage unavailable:', e.message);
        }
    }

    /**
     * Load toolbar filter value from localStorage and apply it
     * Uses filterFieldName as key so the same filter field shares values across forms
     */
    loadToolbarFilter() {
        const combo = document.getElementById('toolbarFilter');
        if (!combo) return;

        const self = this;
        const filterFieldName = this.config.filterFieldName;

        // Bind change event on lib-combo
        combo.addEventListener('change', function() {
            self.applyToolbarFilter(this.value);
        });

        // Load saved value from localStorage and add to searchFilters for the API call
        if (!filterFieldName) return;

        try {
            const key = 'cma_filter_field_' + filterFieldName;
            const savedValue = localStorage.getItem(key);
            if (savedValue) {
                // Always trust localStorage — the option may not be in the DOM yet
                // (web component upgrade timing). _syncToolbarFilter will set the display later.
                this.searchFilters = { ...this.searchFilters, [filterFieldName]: savedValue };
            }
        } catch (e) {
            // localStorage unavailable
        }
    }

    /**
     * Sync toolbar filter combo display with current searchFilters value.
     * Called after formInit completes. Retries until the web component has its
     * options populated (handles upgrade timing race condition).
     */
    _syncToolbarFilter() {
        const combo = document.getElementById('toolbarFilter');
        if (!combo) return;

        const filterFieldName = this.config.filterFieldName;
        if (!filterFieldName) return;

        const filterValue = (this.searchFilters || {})[filterFieldName] || '';
        this._applyToolbarFilterDisplay(combo, filterValue, 0);
    }

    /**
     * Apply the filter value to the combo display, retrying if the component
     * hasn't loaded its options yet. Max 10 attempts over ~1s.
     */
    _applyToolbarFilterDisplay(combo, filterValue, attempt) {
        const maxAttempts = 10;
        const comboReady = combo._options && combo._options.length > 0;

        if (!comboReady && attempt < maxAttempts) {
            // Combo not ready yet — retry after a frame
            setTimeout(() => this._applyToolbarFilterDisplay(combo, filterValue, attempt + 1), 100);
            return;
        }

        if (filterValue) {
            // Check if value exists in the combo's options
            const hasOption = comboReady && combo._options.some(o => String(o.value) === String(filterValue));
            if (hasOption) {
                $('#toolbarFilter').val(filterValue);
            } else if (comboReady) {
                // Saved value no longer exists in the options (e.g. deleted record).
                // Clear stale filter so the list shows unfiltered data.
                const filterFieldName = this.config.filterFieldName;
                if (filterFieldName) {
                    cmaLog.warn('[Filter] Stale filter value', filterValue, 'not found in', filterFieldName, '- clearing');
                    const { [filterFieldName]: removed, ...rest } = this.searchFilters || {};
                    this.searchFilters = rest;
                    try {
                        localStorage.removeItem('cma_filter_field_' + filterFieldName);
                    } catch (e) {}
                    // Reload list without the stale filter
                    this.loadList();
                }
            }
        } else if (combo._open) {
            // Auto-open if no filter is selected
            combo._open();
        }
    }

    /**
     * Save record ID as a cross-form filter value when the form has filterIdName.
     * e.g. Opleidingen form has filterIdName="fkOpleiding" — opening opleiding 38
     * saves localStorage key cma_filter_field_fkOpleiding = 38, so rooster auto-filters.
     */
    _saveFilterId(recordId) {
        const filterIdName = this.config.filterIdName;
        if (!filterIdName || recordId === null || recordId === undefined || recordId === '') return;

        try {
            const key = 'cma_filter_field_' + filterIdName;
            localStorage.setItem(key, recordId);
        } catch (e) {}
    }

    /**
     * Check if toolbar filter changed in localStorage (e.g. from another form instance)
     * and refresh combo + data if needed. Called on pageshow (bfcache restore).
     */
    _checkToolbarFilterChanged() {
        const filterFieldName = this.config.filterFieldName;
        if (!filterFieldName) return;

        try {
            const key = 'cma_filter_field_' + filterFieldName;
            const storedValue = localStorage.getItem(key) || '';
            const currentValue = (this.searchFilters || {})[filterFieldName] || '';

            if (storedValue !== currentValue) {
                // Value changed — update combo and reload data
                if (storedValue) {
                    this.searchFilters = { ...this.searchFilters, [filterFieldName]: storedValue };
                } else {
                    const { [filterFieldName]: removed, ...rest } = this.searchFilters || {};
                    this.searchFilters = rest;
                }
                $('#toolbarFilter').val(storedValue);
                this.loadList();
            }
        } catch (e) {}
    }

    /**
     * Clear all search filters
     */
    clearSearchFilters() {
        const panel = document.getElementById('searchPanel');
        if (!panel) return;

        // Clear all inputs (both primary and extra fields)
        // lib-radio-group (Ja/Nee-velden) zet zelf de class van zijn host en verliest daarmee .search-input: apart meenemen
        const inputs = panel.querySelectorAll('.search-input, lib-radio-group');
        inputs.forEach(input => {
            if (input.tagName === 'LIB-COMBO') {
                input.value = '';
            } else if (input.tagName === 'SELECT') {
                input.selectedIndex = 0;
            } else {
                input.value = '';
            }
        });

        // Veld zoeken weer leeg
        const fieldFinder = document.getElementById('searchFieldFinder');
        if (fieldFinder && fieldFinder.value !== '') {
            fieldFinder.value = '';
            this.applySearchFieldFilter();
        }

        // Clear quick search too
        const searchInput = document.getElementById('searchfor');
        if (searchInput) {
            searchInput.value = '';
        }

        // Clear stored filters and reload
        this.searchFilters = {};
        this.searchTerm = '';
        this.updateSearchPanelState();
        this.loadList();
    }

    /**
     * Toggle showing more search fields
     */
    toggleSearchMore() {
        const extraFields = document.getElementById('searchFieldsExtra');
        const btn = document.getElementById('searchMoreBtn');
        if (!extraFields || !btn) return;

        const isVisible = extraFields.style.display !== 'none';
        if (isVisible) {
            extraFields.style.display = 'none';
            btn.classList.remove('expanded');
            btn.innerHTML = '<span class="lnr lnr-chevron-down"></span> Meer velden';
        } else {
            extraFields.style.display = 'grid';
            btn.classList.add('expanded');
            btn.innerHTML = '<span class="lnr lnr-chevron-down"></span> Minder velden';
        }
    }

    /**
     * Update search panel visual state (show if filters active)
     */
    updateSearchPanelState() {
        const panel = document.getElementById('searchPanel');
        if (!panel) return;

        const hasFilters = this.searchFilters && Object.keys(this.searchFilters).length > 0;
        panel.classList.toggle('has-filters', hasFilters);

        // Show/hide reset button
        const resetBtn = document.getElementById('searchResetBtn');
        if (resetBtn) {
            resetBtn.style.display = hasFilters ? '' : 'none';
        }

        // A count over the full list says nothing while filters narrow it down.
        // When filters are cleared, updateRecordCount() writes it again on the
        // next list load.
        if (hasFilters) {
            CMA.utils.setRecordCount(null);
        }
    }

    // =========================================================================
    // List Operations
    // =========================================================================

    /**
     * Load list data via AJAX - uses tree HTML from form_api.php
     * Uses AbortController to cancel in-flight requests and prevent race conditions
     * @param {boolean} forceRefresh - If true, bypass cache with timestamp parameter
     */
    async loadList(forceRefresh = false, skipRecordLoad = false, skipAutoSelect = false) {
        // Performance tracking
        const perfId = 'loadList_' + Date.now();
        cmaPerf.start(perfId, { formId: this.formId, mode: this.displayMode });
        cmaPerf.count('loadList.calls');

        // Refresh DOM references in case they became stale (e.g., after AJAX reload)
        this.listContent = document.getElementById('listContent');
        if (!this.listContent) {
            cmaLog.error('loadList: listContent element not found');
            cmaPerf.end(perfId, { error: 'listContent not found' });
            return;
        }

        this.showLoading('loadList');

        // Cancel any in-flight request to prevent race conditions
        if (this._abortController) {
            this._abortController.abort();
            cmaPerf.count('loadList.aborted');
        }
        this._abortController = new AbortController();
        const signal = this._abortController.signal;

        // Show list loading indicator (lib-loader has built-in delay)
        const loadingEl = document.getElementById('listLoader');
        if (loadingEl && loadingEl.show) loadingEl.show();

        cmaPerf.mark('loadList_fetchStart');

        try {
            cmaLog.log('[loadList] displayMode:', this.displayMode, 'isTreeMode:', this.displayMode === this.LIST_MODE.DISPLAY_TREE, 'filters:', this.searchFilters);
            const params = new URLSearchParams({
                action: 'tree',
                displayMode: this.displayMode,
            });

            // Add form identifier
            params.set('jsonForm', this.jsonForm);

            // Pass through nocache parameter if present in URL, or if forceRefresh is true
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.has('nocache') || forceRefresh) {
                params.set('_t', Date.now()); // Cache busting timestamp
            }

            const currentRecordIdForParams = cmaGetRecordId(this.formLayout);
            if (currentRecordIdForParams) {
                params.set('ID', currentRecordIdForParams);
            }

            // Add parent context (for filtering list by parent record)
            if (this.parentID) {
                params.set('parentID', this.parentID);
            }
            if (this.parentField) {
                params.set('parentField', this.parentField);
            }

            if (this.searchTerm) {
                params.set('search', this.searchTerm);
                // cmaLog.log('loadList: searchTerm =', this.searchTerm);
            }
            // Onthouden waarop de lijst nu staat, zodat zoeken tijdens het typen niet dezelfde term nog eens laadt.
            this._lastListTerm = this.searchTerm || '';

            // Add search panel filters
            if (this.searchFilters && Object.keys(this.searchFilters).length > 0) {
                params.set('filters', JSON.stringify(this.searchFilters));
                // cmaLog.log('loadList: searchFilters =', this.searchFilters);
            } else {
                // cmaLog.log('loadList: NO searchFilters (empty or not set)');
            }

            const url = `/cma/form_api.php?${params}`;
            // cmaLog.log('loadList: fetching', url);
            const response = await fetch(url, { signal });
            cmaPerf.mark('loadList_fetchEnd');
            cmaPerf.measure('loadList.network', 'loadList_fetchStart', 'loadList_fetchEnd');

            cmaPerf.mark('loadList_parseStart');
            let data;

            // Use improved API error handler for better error display
            try {
                data = await cmaApiError.handleResponse(response, 'Lijst laden');
            } catch (apiError) {
                // cmaApiError provides detailed error info
                cmaLog.error('loadList API error:', apiError);
                if (apiError.debug) {
                    cmaLog.error('Debug info:', apiError.debug);
                }
                throw apiError;
            }
            cmaPerf.mark('loadList_parseEnd');
            cmaPerf.measure('loadList.jsonParse', 'loadList_parseStart', 'loadList_parseEnd');

            if (data.success) {
                cmaPerf.mark('loadList_renderStart');

                // Hide the loading indicator
                clearTimeout(this.listLoadingTimer);
                if (loadingEl) {
                    loadingEl.style.display = 'none';
                }

                // DISABLED: With infinite scrolling, we no longer need to auto-open search for large datasets
                // Check if filtering is required - auto-open search panel only for TOO_MANY_RECORDS (filterMode=2)
                // Don't auto-open for REPOSITORY_FORCED (filterMode=3) since that uses toolbar filter
                // if (data.requiresFilter && data.filterMode === 2) {
                //     cmaLog.log('loadList: too many records, opening search panel');
                //     const panel = document.getElementById('searchPanel');
                //     const btn = document.getElementById('btn_search');
                //     if (panel) {
                //         panel.style.display = 'block';
                //         if (btn) btn.classList.add('active');
                //         this.initSearchDatepickers();
                //         this.bindSearchEnterKey();
                //         // Focus first input
                //         const firstInput = panel.querySelector('.search-input');
                //         if (firstInput) firstInput.focus();
                //     }
                // }

                // Insert tree HTML directly
                if (this.listContent) {
                    // cma-tree web component for grouped trees (new path)
                    if (data.treeData && data.treeData.length > 0) {
                        cmaLog.log('loadList: using cma-tree with', data.treeData.length, 'root nodes');
                        const storageKey = 'tree_' + (this.config.formName || this.formId);
                        const formClass = this.config.formName ? this.config.formName.toLowerCase().replace(/ /g, '_') : '';
                        this.listContent.innerHTML = '';
                        this.listContent.style.display = 'block';

                        var tree = this.listContent.querySelector('cma-tree');
                        if (!tree) {
                            tree = document.createElement('cma-tree');
                            tree.setAttribute('storage-key', storageKey);
                            if (formClass) tree.setAttribute('item-icon', formClass);
                            tree.style.display = 'block';
                            tree.style.height = '100%';
                            this.listContent.appendChild(tree);
                        }
                        tree.setData(data.treeData);

                        if (!tree._formClickBound) {
                            tree._formClickBound = true;
                            const self = this;
                            tree.addEventListener('item-click', function(e) {
                                const recordId = e.detail.id || e.detail.nodeId;
                                if (recordId) {
                                    self.loadRecord(recordId);
                                }
                            });
                        }

                        if (this._activeRecordId) {
                            tree.selectById(String(this._activeRecordId));
                        }
                    } else {
                        // Simple tree or table - just set HTML
                        // cmaLog.log('loadList: setting simple tree/table HTML, length:', data.html?.length);
                        this.listContent.innerHTML = data.html;
                        this.listContent.style.display = 'block';
                        // cmaLog.log('loadList: listContent updated, childElementCount:', this.listContent.childElementCount);

                        // Initialize table features for table view
                        if (this.isTableMode()) {
                            this.initTableFeatures(data);
                        } else if (data.fields && data.fields.length > 0) {
                            // Store field info for field chooser even in tree mode
                            this._allFields = data.fields.map(f => ({
                                name: f.name,
                                caption: f.caption || f.name,
                                visible: true
                            }));
                        }
                    }
                }

                // FK display values are resolved server-side in getTableHtml

                // Update count
                const countEl = document.getElementById('listCount');
                if (countEl) {
                    countEl.textContent = (data.count || 0) + ' items';
                }

                // Enable/disable search-as-you-type based on data availability
                this.updateSearchInputState(data.count || 0);

                // Bind click events to tree items
                this.bindTreeEvents();

                // Highlight search term in results (if > 3 chars)
                this.highlightSearchTerm();

                // Enable predictive prefetching for faster record loading
                this.enablePrefetch();

                // Update toolbar button visibility based on list type
                this.updateToolbarButtons(data);

                // Show/hide detail panel based on display mode
                this.updateLayoutForDisplayMode();

                // Load record if specified in URL (for popups opened with ID parameter)
                // Skip if skipRecordLoad is true (e.g., after save - form already has the data)
                const currentRecordIdForLoad = cmaGetRecordId(this.formLayout);
                if (currentRecordIdForLoad && !skipRecordLoad) {
                    // cmaLog.log('loadList: currentRecordId is set, calling loadRecord:', currentRecordIdForLoad, 'forceRefresh:', forceRefresh);
                    await this.loadRecord(currentRecordIdForLoad, forceRefresh);
                    // cmaLog.log('loadList: loadRecord completed');
                    // Highlight the selected item in tree/list
                    this.selectListItem(currentRecordIdForLoad);
                    // A deep link names the record, so the record wins: if the
                    // remembered toolbar filter hides it, follow the record.
                    await this._syncFilterToRecord(currentRecordIdForLoad);
                } else if (currentRecordIdForLoad && skipRecordLoad) {
                    // cmaLog.log('loadList: skipping loadRecord (skipRecordLoad=true), just selecting item in list');
                    this.selectListItem(currentRecordIdForLoad);
                }
                // Auto-select single record: if only 1 result and no record selected yet
                else if (data.count === 1 && !skipAutoSelect) {
                    // cmaLog.log('Auto-select: count=1, isTableMode=', this.isTableMode(), 'currentRecordId=', this.currentRecordId);

                    if (!this.isTableMode()) {
                        // Tree mode: find the single record link
                        const singleLink = this.listContent?.querySelector('a[target="R"][data-id]');
                        // cmaLog.log('Auto-select tree: singleLink=', singleLink);
                        if (singleLink) {
                            // Use data-id attribute directly (more reliable than parsing href)
                            const recordId = singleLink.dataset.id;
                            if (recordId) {
                                // cmaLog.log('Auto-selecting single record (tree):', recordId);
                                const success = await this.loadRecord(recordId);
                                if (success) {
                                    // Use selectListItem for consistent styling (same as click)
                                    this.selectListItem(recordId);
                                    // Also ensure the link itself has active class
                                    singleLink.classList.add('active');
                                }
                            }
                        } else {
                            // cmaLog.log('Auto-select tree: no link found with a[target="R"][data-id]');
                        }
                    } else {
                        // Table mode: find the single row
                        const singleRow = this.listContent?.querySelector('tr.listrow[data-id]');
                        // cmaLog.log('Auto-select table: singleRow=', singleRow);
                        if (singleRow) {
                            const recordId = singleRow.dataset.id;
                            if (recordId) {
                                // cmaLog.log('Auto-selecting single record (table):', recordId);
                                await this.loadRecord(recordId);
                                // Use selectListItem for consistent styling (same as click)
                                this.selectListItem(recordId);
                                singleRow.classList.add('active');
                            }
                        } else {
                            // cmaLog.log('Auto-select table: no row found with tr.listrow[data-id]');
                        }
                    }
                }
                // Tree mode: load and highlight last selected record
                // This shows the last viewed record when returning to tree mode —
                // but only when that record is in the list we just rendered. The
                // remembered id is per form, not per filter, so after switching a
                // toolbar filter (or on a list that is now empty) it can point at
                // a record belonging to a completely different parent. Loading it
                // anyway put a stranger in the detail panel and rewrote the URL to
                // its id, while the tree showed nothing or something else.
                // Deliberately NOT cleared: switching the filter back must restore
                // it again.
                else if (!this.isTableMode() && !cmaGetRecordId(this.formLayout)) {
                    const lastRecordId = this.loadLastRecordId();
                    if (lastRecordId && this.isRecordInList(lastRecordId)) {
                        // cmaLog.log('Tree mode: loading last selected record:', lastRecordId);
                        // Load the record and highlight it in the list
                        const success = await this.loadRecord(lastRecordId);
                        if (success) {
                            this.selectListItem(lastRecordId);
                        }
                    }
                }

                cmaPerf.mark('loadList_renderEnd');
                cmaPerf.measure('loadList.render', 'loadList_renderStart', 'loadList_renderEnd');
                cmaPerf.end(perfId, { rows: data.count || 0, success: true });
                cmaPerf.count('loadList.success');
            } else {
                // Hide loading, show error in list content
                clearTimeout(this.listLoadingTimer);
                if (loadingEl) {
                    loadingEl.style.display = 'none';
                }
                if (this.listContent) {
                    // Format error message - convert newlines to <br>
                    let errorMsg = data.error || 'Laden mislukt';
                    errorMsg = errorMsg.replace(/\n/g, '<br>');
                    this.listContent.innerHTML = '<lib-message type="error" style="margin: 20px;">' + errorMsg + '</lib-message>';
                    this.listContent.style.display = 'block';
                }
                cmaPerf.end(perfId, { error: data.error, success: false });
                cmaPerf.count('loadList.errors');
            }
        } catch (error) {
            // Ignore abort errors - they're intentional when a new request supersedes an old one
            if (error.name === 'AbortError') {
                // cmaLog.log('loadList: request aborted (superseded by newer request)');
                cmaPerf.count('loadList.aborted');
                return; // Don't show error or update UI for aborted requests
            }
            cmaLog.error('List load error:', error.message, error.stack);

            // Use improved error formatter for detailed error display
            const errorMsg = cmaApiError.formatError(error);
            this.showError(errorMsg);

            // Show error in list content using lib-message
            if (this.listContent) {
                let errorHtml = errorMsg;
                // Convert newlines to <br>
                errorHtml = errorHtml.replace(/\n/g, '<br>');
                // Show file/line in a debug environment OR for an admin/supervisor
                // (formConfig.showDetails) — the whole point is that an elevated
                // user can act on it instead of seeing a bare "HTTP 500".
                if ((CMA_DEBUG || window.CMA?.formConfig?.showDetails) && error.debug) {
                    const debug = error.debug;
                    if (debug.file) {
                        const shortFile = debug.file.split(/[\/\\]/).slice(-3).join('/');
                        errorHtml += '<br><small class="error-debug">Bestand: ' + this.escapeHtml(shortFile) + ':' + (debug.line || '?') + '</small>';
                    }
                }
                this.listContent.innerHTML = '<lib-message type="error" style="margin: 20px;">' + errorHtml + '</lib-message>';
                this.listContent.style.display = 'block';
            }
            cmaPerf.end(perfId, { error: error.message });
            cmaPerf.count('loadList.networkErrors');
        } finally {
            // Always hide loaders (lib-loader component)
            const listLoader = document.getElementById('listLoader');
            if (listLoader && listLoader.hide) listLoader.hide();
            this.hideLoading('loadList-finally');
        }
    }

    /**
     * Refresh a single row in the list after edit
     * More efficient than reloading the entire list
     * @param {string} recordId - The record ID to refresh
     */
    async refreshRow(recordId) {
        if (recordId === null || recordId === undefined || recordId === '') {
            cmaLog.warn('refreshRow: no recordId provided, falling back to loadList');
            return this.loadList();
        }

        try {
            // Collect current columns from table headers
            const table = document.getElementById('listTable');
            const currentColumns = [];
            if (table) {
                const thead = table.querySelector('thead');
                if (thead) {
                    thead.querySelectorAll('th[data-field]').forEach(th => {
                        const field = th.dataset.field;
                        if (field) currentColumns.push(field);
                    });
                }
            }

            // Fetch updated row data from server
            const params = new URLSearchParams({
                action: 'getRow',
                ID: recordId,
                displayMode: this.displayMode,
            });

            params.set('jsonForm', this.jsonForm);

            // Pass current columns so server returns matching columns
            if (currentColumns.length > 0) {
                params.set('columns', currentColumns.join(','));
            }

            const response = await fetch(`/cma/form_api.php?${params}`);
            if (!response.ok) {
                throw new Error(`[refreshRow] HTTP ${response.status} ${response.statusText}`);
            }
            const data = await response.json();

            if (data.success && data.rowHtml) {
                // Find the row in the table and replace it
                const table = document.getElementById('listTable');
                if (table) {
                    const existingRow = table.querySelector(`tr[data-id="${recordId}"]`);
                    if (existingRow) {
                        // Create temp element to parse HTML
                        const temp = document.createElement('tbody');
                        temp.innerHTML = data.rowHtml;
                        const newRow = temp.querySelector('tr');
                        if (newRow) {
                            existingRow.replaceWith(newRow);
                            // cmaLog.log('refreshRow: row replaced successfully');
                            return;
                        }
                    }
                }

                // Also try tree view - find node by ID
                const treeNode = document.querySelector(`#listContent a[id="${recordId}"], #listContent a[data-id="${recordId}"]`);
                if (treeNode && data.displayText !== undefined) {
                    // Unchanged label: the node (incl. its thumbnail) can stay as it is.
                    // Changed label: reload the list so the item is re-sorted and
                    // re-grouped (the old list.asp reloaded after every save); just
                    // overwriting textContent wiped the thumbnail and kept the old order.
                    if (treeNode.textContent.trim() === String(data.displayText).trim()) {
                        return;
                    }
                    await this.loadList(true, true);
                    this.selectListItem(recordId);
                    return;
                }
            }

            // Fallback: reload entire list
            // cmaLog.log('refreshRow: could not find row, falling back to loadList');
            await this.loadList();
        } catch (error) {
            cmaLog.error('refreshRow error:', error);
            // Fallback to full reload
            await this.loadList();
        }
    }

    /**
     * Remove a row from the list after delete
     * @param {string} recordId - The record ID to remove
     */
    removeRowFromList(recordId) {
        if (recordId === null || recordId === undefined || recordId === '') {
            cmaLog.warn('removeRowFromList: no recordId provided');
            return;
        }

        // Try main table view first
        const table = document.getElementById('listTable');
        if (table) {
            const row = table.querySelector(`tr[data-id="${recordId}"]`);
            if (row) {
                row.remove();
                // cmaLog.log('removeRowFromList: row removed from table');
                // Update record count display
                this.adjustRecordCountByDelta(-1);
                return;
            }
        }

        // Try tree view - find and remove the node
        const treeNode = document.querySelector(`#listContent a[id="${recordId}"], #listContent a[data-id="${recordId}"]`);
        if (treeNode) {
            // Remove the entire tree item (li element or node container)
            const nodeContainer = treeNode.closest('div.clip, li');
            if (nodeContainer) {
                nodeContainer.remove();
                // cmaLog.log('removeRowFromList: tree node removed');
                // Update record count display
                this.adjustRecordCountByDelta(-1);
                return;
            }
        }

        // Try subform tables - find and remove row from any subform table
        const subformRow = document.querySelector(`.subform-table tr[data-id="${recordId}"], .subform-list tr[data-id="${recordId}"]`);
        if (subformRow) {
            subformRow.remove();
            // cmaLog.log('removeRowFromList: row removed from subform table');
            // Update subform count badge
            const subformTable = subformRow.closest('.subform-table, table');
            if (subformTable) {
                const pane = subformTable.closest('[id^="subform"]');
                if (pane) {
                    const index = pane.id.replace('subform', '');
                    const tabsComponent = document.getElementById('subformTabs');
                    if (tabsComponent && typeof tabsComponent.updateCount === 'function') {
                        const currentCount = parseInt(tabsComponent.tabs[index]?.count || '0', 10);
                        tabsComponent.updateCount(parseInt(index, 10), Math.max(0, currentCount - 1));
                    }
                }
            }
            return;
        }

        // If row not found anywhere, reload current record to refresh subforms
        const currentRecordId = cmaGetRecordId(this.formLayout);
        if (currentRecordId) {
            // cmaLog.log('removeRowFromList: row not found, reloading current record to refresh subforms');
            this.loadRecord(currentRecordId);
        } else {
            // No current record - just reload the list
            // cmaLog.log('removeRowFromList: could not find row, reloading list');
            this.loadList();
        }
    }

    /**
     * Adjust the record count display by a delta value
     * @param {number} delta - Change in count (positive or negative)
     */
    adjustRecordCountByDelta(delta) {
        const countEl = document.getElementById('recordCount');
        if (!countEl) return;

        // Match the "records 1-X van Y" format
        const match = countEl.textContent.match(/records 1-(\d+) van (\d+)/);
        if (!match) return;

        const newEnd = Math.max(0, parseInt(match[1], 10) + delta);
        const newTotal = Math.max(0, parseInt(match[2], 10) + delta);
        CMA.utils.setRecordCount(CMA.utils.formatRecordCount(newEnd, newTotal, false));
    }

    /**
     * Wait for jQuery to be available, then execute callback
     * Retries every 50ms for up to 5 seconds
     */
    waitForJQuery(callback, maxAttempts = 100) {
        let attempts = 0;
        const checkJQuery = () => {
            attempts++;
            // Check if jQuery is loaded AND has the required methods (not just a shim)
            if (typeof jQuery !== 'undefined' && typeof jQuery.fn !== 'undefined') {
                callback();
            } else if (attempts < maxAttempts) {
                setTimeout(checkJQuery, 50);
            } else {
                cmaLog.error('jQuery failed to load after ' + (maxAttempts * 50) + 'ms. jQuery type:', typeof jQuery);
                if (this.listContent) {
                    this.listContent.innerHTML = '<div class="list-error">jQuery niet geladen (Ctrl+F5 om te verversen). <a href="javascript:location.reload(true)">Opnieuw laden</a></div>';
                }
            }
        };
        checkJQuery();
    }

    /**
     * Bind click events to tree items using event delegation (prevents memory leaks)
     * Uses a single listener on listContent instead of per-element listeners
     * Uses addTrackedListener to ensure cleanup when controller is destroyed
     */
    bindTreeEvents() {
        if (!this.listContent) return;

        // Skip if using cma-tree web component (events are bound on the component directly)
        if (this.listContent.querySelector('cma-tree')) return;

        // Use event delegation - only bind once to the container
        // Check if we've already bound the delegated handler
        if (this._treeEventsBound) {
            // cmaLog.log('[bindTreeEvents] already bound, skipping');
            return;
        }
        this._treeEventsBound = true;
        // cmaLog.log('[bindTreeEvents] binding click handler to listContent:', this.listContent.id);

        const self = this;

        // Prevent <details> toggle when clicking <a> links inside <summary>
        // (toggle should only happen when clicking the arrow, not the form name)
        this.listContent.addEventListener('click', function(e) {
            const summary = e.target.closest('summary');
            if (summary && e.target.closest('a[target="R"]')) {
                e.preventDefault();
            }
        }, true); // Use capture phase to run before the default toggle

        // Create named click handler for proper cleanup
        this._treeClickHandler = async function(e) {
            try {
                // Find the clicked tree link (traverse up in case click was on child element)
                const link = e.target.closest('a[target="R"]');
                if (!link) return;

                // cmaLog.log('[bindTreeEvents] click captured, link href:', link.getAttribute('href'), 'target:', e.target.tagName, 'currentTarget:', e.currentTarget?.id, 'eventPhase:', e.eventPhase, 'isTrusted:', e.isTrusted);

                // Check if we already handled this exact click (use timestamp to detect duplicate events)
                const now = Date.now();
                if (link._lastClickTime && (now - link._lastClickTime) < 100) {
                    // cmaLog.log('[bindTreeEvents] DUPLICATE CLICK DETECTED, skipping (delta:', now - link._lastClickTime, 'ms)');
                    e.preventDefault();
                    e.stopPropagation();
                    return;
                }
                link._lastClickTime = now;

                e.preventDefault();
                e.stopPropagation(); // Prevent event from bubbling further
                e.stopImmediatePropagation(); // Prevent other listeners on the same element

                // Extract ID from multiple sources:
                // 1. data-id attribute (simple trees)
                // 2. href URL format: ID=xxx
                // 3. href javascript format: loadRecord(xxx)
                // 4. href as raw ID (grouped trees: href='123')
                let recordId = null;

                // Try data-id attribute first (simple trees use this)
                recordId = link.getAttribute('data-id');

                // Try URL format: ID=xxx
                if (!recordId) {
                    const href = link.getAttribute('href') || '';
                    let match = href.match(/ID=([^&]+)/);
                    if (match) {
                        recordId = decodeURIComponent(match[1]);
                    }

                    // Try javascript format: loadRecord(xxx) or loadRecord('xxx')
                    if (!recordId) {
                        match = href.match(/loadRecord\(['"]?([^'")\s]+)['"]?\)/);
                        if (match) {
                            recordId = match[1];
                        }
                    }

                    // Try raw ID format (grouped trees use href='123' or href='guid')
                    // Match alphanumeric IDs, GUIDs, or numeric IDs
                    if (!recordId && href) {
                        // Remove surrounding quotes if present (href='123' becomes '123' after getAttribute)
                        const cleanHref = href.replace(/^['"]|['"]$/g, '');
                        // Check if it looks like an ID (number, GUID, or alphanumeric code)
                        if (/^[a-zA-Z0-9_-]+$/.test(cleanHref) && !cleanHref.includes(':')) {
                            recordId = cleanHref;
                        }
                    }
                }

                if (recordId) {
                    // Highlight at once (old ftiens4 did), so the click has visible
                    // feedback during the fetch; put the previous item back on failure
                    const previous = self.listContent.querySelector('a.active');
                    self.listContent.querySelectorAll('a.active').forEach(a => a.classList.remove('active'));
                    link.classList.add('active');
                    const success = await self.loadRecord(recordId);
                    if (!success) {
                        link.classList.remove('active');
                        if (previous) previous.classList.add('active');
                    }
                } else {
                    cmaLog.warn('Could not extract ID from href:', link.getAttribute('href'));
                }
            } catch (error) {
                cmaLog.error('[treeListClick] Error handling click:', error);
            }
        };

        // Create named dblclick handler for proper cleanup
        this._treeDblclickHandler = function(e) {
            const link = e.target.closest('a[target="R"]');
            if (!link) return;

            e.preventDefault();
            e.stopPropagation();

            // Extract record ID (same logic as click handler)
            let recordId = link.getAttribute('data-id');
            if (!recordId) {
                const href = link.getAttribute('href') || '';
                let match = href.match(/ID=([^&]+)/);
                if (match) {
                    recordId = decodeURIComponent(match[1]);
                }
                if (!recordId) {
                    match = href.match(/loadRecord\(['"]?([^'")\s]+)['"]?\)/);
                    if (match) {
                        recordId = match[1];
                    }
                }
                if (!recordId && href && /^[a-zA-Z0-9_-]+$/.test(href.replace(/^['"]|['"]$/g, ''))) {
                    recordId = href.replace(/^['"]|['"]$/g, '');
                }
            }

            if (recordId) {
                // cmaLog.log('[bindTreeEvents] dblclick, opening in popup:', recordId);
                self.openFormPopup(recordId);
            }
        };

        // Use addTrackedListener for proper cleanup when controller is destroyed
        this.addTrackedListener(this.listContent, 'click', this._treeClickHandler);
        this.addTrackedListener(this.listContent, 'dblclick', this._treeDblclickHandler);
    }

    /**
     * Render list items using event delegation (prevents memory leaks)
     */
    renderList(data) {
        if (!data.items || data.items.length === 0) {
            this.listContent.innerHTML = '<div class="list-loading">Geen records gevonden</div>';
            return;
        }

        let html = '';

        for (const item of data.items) {
            const id = item._id || item.ID || item.id;
            const isSelected = String(id) === String(cmaGetRecordId(this.formLayout));

            // Get display columns (first 2-3 non-ID columns)
            const columns = Object.keys(item).filter(k => !k.startsWith('_') && k.toLowerCase() !== 'id');
            const title = item[columns[0]] || '';
            const subtitle = item[columns[1]] || '';
            const meta = item[columns[2]] || '';

            html += `
                <div class="list-item${isSelected ? ' selected' : ''}" data-id="${this.escapeHtml(id)}">
                    <div class="list-item-title">${this.escapeHtml(title)}</div>
                    ${subtitle ? `<div class="list-item-subtitle">${this.escapeHtml(subtitle)}</div>` : ''}
                    ${meta ? `<div class="list-item-meta">${this.escapeHtml(meta)}</div>` : ''}
                </div>
            `;
        }

        this.listContent.innerHTML = html;

        // Use event delegation for list items - bind once to container
        this.bindListItemEvents();
    }

    /**
     * Bind list item click events using event delegation (prevents memory leaks)
     */
    bindListItemEvents() {
        // Only bind once using event delegation
        if (this._listItemEventsBound) return;
        this._listItemEventsBound = true;

        const self = this;
        // Create named handler for proper cleanup
        this._listItemClickHandler = function(e) {
            const listItem = e.target.closest('.list-item[data-id]');
            if (!listItem) return;

            const id = listItem.dataset.id;
            self.selectListItem(id);
            self.loadRecord(id);
        };
        // Use addTrackedListener for proper cleanup when controller is destroyed
        this.addTrackedListener(this.listContent, 'click', this._listItemClickHandler);
    }

    /**
     * Point the toolbar filter at the parent of a record the list does not show.
     *
     * applyToolbarFilter() already drops the open record when the operator picks
     * another filter value — the filter wins there. The reverse case is a deep
     * link: /cma/form/toetsen/124 names the record, so there the record wins and
     * the filter moves to its parent. Either way the tree and the detail panel
     * end up describing the same thing.
     *
     * One shot per page load, so a record that stays out of the list (paging, or
     * a value the filter combo does not offer) cannot start a reload loop.
     *
     * @returns {Promise<boolean>} true when the filter moved and the list reloaded
     */
    async _syncFilterToRecord(recordId) {
        const filterFieldName = this.config.filterFieldName;
        if (!filterFieldName || this._filterSyncedToRecord) return false;
        if (this.isRecordInList(recordId)) return false;

        const value = this._readFormFieldValue(filterFieldName);
        if (!value) return false;

        const current = (this.searchFilters || {})[filterFieldName] || '';
        if (String(current) === String(value)) return false; // filter is right; the record just isn't listed

        this._filterSyncedToRecord = true;
        this.searchFilters = { ...this.searchFilters, [filterFieldName]: String(value) };
        this.saveToolbarFilter(String(value));
        await this.loadList(false, true); // skipRecordLoad: the record is already open
        this._syncToolbarFilter();
        this.selectListItem(recordId);
        return true;
    }

    /**
     * Read a value from the loaded record's form by field name, case-insensitively
     * (JSON definitions and database columns disagree on casing often enough).
     */
    _readFormFieldValue(fieldName) {
        if (!this.mainForm || !fieldName) return '';

        let field = this.mainForm.querySelector('[name="' + fieldName + '"]');
        if (!field) {
            const wanted = fieldName.toLowerCase();
            for (const candidate of this.mainForm.querySelectorAll('input, select, textarea, lib-combo')) {
                const name = candidate.getAttribute('name');
                if (name && name.toLowerCase() === wanted) {
                    field = candidate;
                    break;
                }
            }
        }
        return field ? String(field.value ?? '') : '';
    }

    /**
     * Is this record present in the list as it is rendered right now?
     *
     * The detail panel must never show a record the tree/list does not contain:
     * a form with a required filter (e.g. toetsen filtered on fkOpleiding) would
     * otherwise show a record belonging to a different parent than the one
     * selected, which reads as data from nowhere.
     *
     * Mirrors the lookup strategies of selectListItem(), so "found" here means
     * "selectable there".
     */
    isRecordInList(id) {
        if (id === null || id === undefined || id === '') return false;
        const wanted = String(id);

        if (!this.listContent) return false;

        if (this.listContent.querySelector(`.list-item[data-id="${wanted}"]`)) return true;
        if (this.listContent.querySelector(`a[data-id="${wanted}"]`)) return true;
        if (this.listContent.querySelector(`tr.listrow[data-id="${wanted}"]`)) return true;

        // Grouped/legacy trees carry the id in the href instead of data-id.
        for (const link of this.listContent.querySelectorAll('a[target="R"]')) {
            const href = link.getAttribute('href') || '';
            if (href.includes(`loadRecord(${wanted})`)
                || href.includes(`loadRecord('${wanted}')`)
                || href.includes(`loadRecord("${wanted}")`)
                || href === wanted) {
                return true;
            }
        }
        return false;
    }

    /**
     * Select a list item
     */
    selectListItem(id) {
        // cmaLog.log('selectListItem: selecting id=', id, 'type=', typeof id);

        // Remove previous selection (tree mode)
        this.listContent.querySelectorAll('.list-item.selected').forEach(item => {
            item.classList.remove('selected');
        });

        // Select new item
        const item = this.listContent.querySelector(`.list-item[data-id="${id}"]`);
        // cmaLog.log('selectListItem: .list-item[data-id] found=', !!item);
        if (item) {
            item.classList.add('selected');
            item.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        // Also handle tree links with active class
        this.listContent.querySelectorAll('a.active').forEach(a => {
            a.classList.remove('active');
        });
        // Try data-id attribute first (preferred), then href patterns
        let link = this.listContent.querySelector(`a[data-id="${id}"]`);
        if (!link) {
            // Fallback to href patterns for older code (grouped trees use javascript:loadRecord(ID))
            // Handle numeric IDs, quoted IDs, and GUID IDs
            const escapedId = CSS.escape(String(id));
            link = this.listContent.querySelector(`a[href*="loadRecord(${id})"], a[href*="loadRecord('${id}')"], a[href*='loadRecord("${id}")']`);
            // Also try finding by searching all tree links if selectors don't match
            if (!link) {
                const allTreeLinks = this.listContent.querySelectorAll('a[target="R"]');
                for (const treeLink of allTreeLinks) {
                    const href = treeLink.getAttribute('href') || '';
                    // Match loadRecord(123), loadRecord('123'), loadRecord("123"), or raw href='123'
                    if (href.includes(`loadRecord(${id})`) ||
                        href.includes(`loadRecord('${id}')`) ||
                        href.includes(`loadRecord("${id}")`) ||
                        href === String(id)) {
                        link = treeLink;
                        break;
                    }
                }
            }
        }
        // cmaLog.log('selectListItem: tree link found=', !!link);
        if (link) {
            link.classList.add('active');

            // For grouped trees (complex trees), expand parent folders to make link visible
            this._expandTreeParentFolders(link);

            // Scroll tree link into view
            link.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }

    /**
     * Expand parent folders in a complex tree to make an item visible
     * Complex trees use li.f_closed for collapsed folders
     * @param {HTMLElement} link The tree item link element
     */
    _expandTreeParentFolders(link) {
        if (!link) return;

        let parent = link.parentElement;
        while (parent && parent !== this.listContent) {
            // Check if we're inside a collapsed folder (ul with f_closed class)
            if (parent.tagName === 'UL' && parent.classList.contains('f_closed')) {
                // Find the parent li.f_closed and expand it
                const parentLi = parent.closest('li.f_closed');
                if (parentLi) {
                    parentLi.classList.remove('f_closed');
                    parentLi.classList.add('f_open');
                    // Also expand the child UL
                    parent.classList.remove('f_closed');
                    parent.classList.add('f_open');
                }
            }
            parent = parent.parentElement;
        }
    }

    /**
     * Update pagination controls using event delegation (prevents memory leaks)
     */
    updatePagination(data) {
        const footer = document.getElementById('listFooter');
        const countEl = document.getElementById('listCount');
        const paginationEl = document.getElementById('listPagination');

        if (!footer) return;

        // Update count
        if (countEl) {
            const start = (data.page - 1) * data.pageSize + 1;
            const end = Math.min(data.page * data.pageSize, data.total);
            countEl.textContent = `${start}-${end} van ${data.total}`;
        }

        // Update pagination buttons
        if (paginationEl && data.pageCount > 1) {
            let html = '';

            // Previous button
            html += `<button class="btn" ${data.page <= 1 ? 'disabled' : ''} data-page="${data.page - 1}">&laquo;</button>`;

            // Page numbers
            const startPage = Math.max(1, data.page - 2);
            const endPage = Math.min(data.pageCount, data.page + 2);

            for (let p = startPage; p <= endPage; p++) {
                html += `<button class="btn${p === data.page ? ' active' : ''}" data-page="${p}">${p}</button>`;
            }

            // Next button
            html += `<button class="btn" ${data.page >= data.pageCount ? 'disabled' : ''} data-page="${data.page + 1}">&raquo;</button>`;

            paginationEl.innerHTML = html;

            // Use event delegation - bind once to pagination container
            this.bindPaginationEvents(paginationEl);
        } else if (paginationEl) {
            paginationEl.innerHTML = '';
        }
    }

    /**
     * Bind pagination click events using event delegation (prevents memory leaks)
     */
    bindPaginationEvents(paginationEl) {
        // Only bind once using event delegation
        if (this._paginationEventsBound) return;
        this._paginationEventsBound = true;

        const self = this;
        paginationEl.addEventListener('click', function(e) {
            const btn = e.target.closest('button[data-page]');
            if (!btn || btn.disabled) return;

            self.currentPage = parseInt(btn.dataset.page, 10);
            self.loadList();
        });
    }

    // =========================================================================
    // Record Operations
    // =========================================================================

    /**
     * Load record data via AJAX
     */
    async loadRecord(recordId, forceRefresh = false) {
        this.verifyIdentity('loadRecord');
        const currentRecordIdCheck = cmaGetRecordId(this.formLayout);
        const formLayout = document.querySelector('.form-layout');
        const dataLoaded = formLayout?.dataset.dataloaded === 'true';
        // cmaLog.log('loadRecord: [' + this._instanceId + '] called with recordId=', recordId, '(type:', typeof recordId, ') forceRefresh=', forceRefresh, 'currentRecordId=', currentRecordIdCheck, 'dataLoaded=', dataLoaded);
        // cmaLog.log('loadRecord: [' + this._instanceId + '] _loadingRecordId=', this._loadingRecordId, '(type:', typeof this._loadingRecordId, ') hasPromise=', !!this._loadingRecordPromise);

        // Prevent duplicate concurrent calls for the same record
        // If already loading this record, return the in-flight promise
        // Use String comparison to handle both string and number IDs
        if (String(this._loadingRecordId) === String(recordId) && this._loadingRecordPromise) {
            // cmaLog.log('loadRecord: already loading this record, returning in-flight promise');
            return this._loadingRecordPromise;
        }

        // Ignore if already the current record AND data has been loaded (unless force refresh)
        if (!forceRefresh && currentRecordIdCheck == recordId && dataLoaded) {
            // cmaLog.log('loadRecord: early return - already current record and data loaded');
            return true;
        }

        // Mark this record as being loaded and create promise for deduplication
        this._loadingRecordId = recordId;
        const self = this;

        // Store the actual loading promise
        this._loadingRecordPromise = (async () => {
            try {
                // Clear data-loaded flag since we're loading new/different data
                if (formLayout) {
                    delete formLayout.dataset.dataloaded;
                }

                return await self._doLoadRecord(recordId, forceRefresh, formLayout);
            } finally {
                // Clear the in-flight tracking when done
                if (self._loadingRecordId === recordId) {
                    self._loadingRecordId = null;
                    self._loadingRecordPromise = null;
                }
            }
        })();

        return this._loadingRecordPromise;
    }

    /**
     * Internal record loading implementation
     * @private
     */
    /**
     * Highlight the active record in the tree pane. _activeRecordId is read by
     * the two tree-render paths (setData + selectById after render), which
     * covers "list renders after the record"; this helper covers the reverse
     * order ("record loads after the list") — e.g. a first load where the URL
     * record and the restored filter load concurrently and the tree used to
     * stay unhighlighted because nothing ever assigned _activeRecordId.
     */
    _syncTreeSelection() {
        if (!this._activeRecordId) return;
        const tree = this.listContent && this.listContent.querySelector('cma-tree');
        if (tree && typeof tree.selectById === 'function') {
            tree.selectById(String(this._activeRecordId));
        }
    }

    async _doLoadRecord(recordId, forceRefresh, formLayout) {
        // Track the active record for tree-pane highlighting and sync the
        // tree now (covers the record-loads-after-list ordering).
        this._activeRecordId = recordId;
        this._syncTreeSelection();

        // Clean up subform editors when loading a new record
        // They will be recreated when subforms are rendered
        this.destroySubformEditors();

        // Laadtijd (test en lokaal): het eerste record vanaf het openen van de pagina, een volgend vanaf hier
        const laadStart = this._laadtijdGetoond ? performance.now() : 0;

        // Performance tracking
        const perfId = 'loadRecord_' + Date.now();
        cmaPerf.start(perfId, { recordId: recordId, formId: this.formId, forceRefresh: forceRefresh });
        cmaPerf.count('loadRecord.calls');

        if (this.hasUnsavedChanges()) {
            const changeSummary = this.formatChangeSummary();
            const confirmed = await libConfirm('Je hebt niet-opgeslagen wijzigingen.' + changeSummary, {
                title: 'Niet-opgeslagen wijzigingen',
                confirmText: 'Scherm verlaten',
                cancelText: 'Annuleren',
                type: 'warning',
                html: true
            });
            if (!confirmed) {
                cmaPerf.end(perfId, { cancelled: true });
                return false;
            }
        }

        this.showLoading('loadRecord');
        this._subformsVooraf(recordId);
        // Note: We intentionally do NOT add 'data-loading' here for record switches.
        // The old record stays visible during the ~200ms fetch, then gets swapped atomically
        // in applyRecordData() using visibility:hidden + requestAnimationFrame.

        // Check for prefetched data first (instant load if available)
        const prefetched = this.getPrefetchedRecord(recordId);
        let data;

        // Skip prefetch cache if forceRefresh is set (e.g., after save)
        if (!forceRefresh && prefetched) {
            cmaPerf.count('loadRecord.prefetchHit');
            // cmaLog.log('[Prefetch] Using prefetched data for record', recordId);
            data = prefetched;
            // Remove from prefetch cache since we're now using it
            this._prefetchCache.delete(recordId);
        } else {
            // Clear any prefetched data for this record when forcing refresh
            if (forceRefresh && prefetched) {
                this._prefetchCache.delete(recordId);
                // cmaLog.log('[Prefetch] Cleared stale prefetch data for record', recordId);
            }

            cmaPerf.mark('loadRecord_fetchStart');

            // Retry configuration
            const maxRetries = 3;
            const baseDelay = 200; // ms
            let lastError = null;

            for (let attempt = 1; attempt <= maxRetries; attempt++) {
                try {
                    // Add cache-busting timestamp when forcing refresh or on retry
                    const cacheBuster = (forceRefresh || attempt > 1) ? `&_t=${Date.now()}` : '';
                    const url = `/cma/form_api.php?action=record&${this.getFormParam()}&id=${recordId}${cacheBuster}`;

                    if (attempt > 1) {
                        cmaLog.warn(`[RETRY] loadRecord: attempt ${attempt}/${maxRetries} for record ${recordId}`);
                    } else {
                        // cmaLog.log('loadRecord: fetching URL:', url);
                    }

                    const response = await ((attempt === 1 && !cacheBuster && cmaNeemVooraf(url)) || fetch(url));
                    cmaPerf.mark('loadRecord_fetchEnd');
                    cmaPerf.measure('loadRecord.network', 'loadRecord_fetchStart', 'loadRecord_fetchEnd');

                    cmaPerf.mark('loadRecord_parseStart');
                    // Use improved API error handler for better error display
                    data = await cmaApiError.handleResponse(response, 'Record laden');

                    // Check if we got valid data - if not, this might warrant a retry
                    if (!data || (!data.success && !data.error)) {
                        throw new Error('Empty or invalid response received');
                    }

                    // cmaLog.log('loadRecord: API response:', data);
                    cmaPerf.mark('loadRecord_parseEnd');
                    cmaPerf.measure('loadRecord.jsonParse', 'loadRecord_parseStart', 'loadRecord_parseEnd');

                    // Success - break out of retry loop
                    if (attempt > 1) {
                        // cmaLog.log(`loadRecord: succeeded on attempt ${attempt}`);
                        cmaPerf.count('loadRecord.retrySuccess');
                    }
                    break;

                } catch (error) {
                    lastError = error;
                    cmaLog.warn(`loadRecord: attempt ${attempt}/${maxRetries} failed:`, error.message);

                    if (attempt < maxRetries) {
                        // Exponential backoff: 200ms, 400ms, 800ms
                        const delay = baseDelay * Math.pow(2, attempt - 1);
                        // cmaLog.log(`loadRecord: waiting ${delay}ms before retry...`);
                        cmaPerf.count('loadRecord.retries');
                        await new Promise(resolve => setTimeout(resolve, delay));
                    } else {
                        // All retries exhausted
                        cmaLog.error('loadRecord: all retries exhausted, last error:', error);
                        const errorMessage = cmaApiError.formatError(error);
                        this.showError(errorMessage);
                        this.hideLoading();
                        cmaPerf.end(perfId, { error: error.message, retries: maxRetries });
                        cmaPerf.count('loadRecord.retryExhausted');
                        return false;
                    }
                }
            }
        }

        try {
            if (data.success) {
                // Use shared applyRecordData for core logic
                data.id = recordId; // Ensure ID is set
                await this.applyRecordData(data);
                this.toonLaadtijd(performance.now() - laadStart); // met de deelformulieren erbij

                // If form defines filterIdName, save the record ID as a cross-form filter
                // e.g. opleidingen has filterIdName="fkOpleiding" → opening opleiding 38
                // saves fkOpleiding=38 so rooster auto-filters to that opleiding
                this._saveFilterId(recordId);

                // Mark data as loaded to prevent duplicate loads
                const formLayoutForLoaded = document.querySelector('.form-layout');
                if (formLayoutForLoaded) {
                    formLayoutForLoaded.dataset.dataloaded = 'true';
                }

                cmaPerf.end(perfId, { success: true, fields: Object.keys(data.fields || {}).length });
                cmaPerf.count('loadRecord.success');
                return true;
            } else {
                cmaLog.error('Record load failed:', data.error);
                this.showError(data.error || 'Record laden mislukt');
                cmaPerf.end(perfId, { success: false, error: data.error });
                cmaPerf.count('loadRecord.errors');
                return false;
            }
        } catch (error) {
            cmaLog.error('Record load error:', error);
            // cmaLog.log('Error stack:', error.stack);
            this.showError('Fout bij laden record: ' + error.message);
            cmaPerf.end(perfId, { error: error.message });
            cmaPerf.count('loadRecord.networkErrors');
            return false;
        } finally {
            this.hideLoading('loadRecord-finally');
        }
    }

    /**
     * Load record for copy/duplicate mode
     * - Loads the record data
     * - Clears the ID field
     * - Hides subforms
     * - Sets changelog type to 'add'
     * - Sets copy tracking fields
     */
    async loadRecordForCopy(sourceRecordId) {
        // cmaLog.log('loadRecordForCopy: starting for ID:', sourceRecordId);
        this.showLoading('loadRecordForCopy');

        try {
            const response = await fetch(`/cma/form_api.php?action=record&${this.getFormParam()}&id=${sourceRecordId}`);
            if (!response.ok) {
                throw new Error(`[loadRecordForCopy] HTTP ${response.status} ${response.statusText}`);
            }
            const data = await response.json();

            // cmaLog.log('Record API response for copy:', data);
            if (data.success) {
                // Clear the record ID - this is a new record
                cmaSetRecordId(null, this.formLayout);
                this.copySourceId = sourceRecordId;

                // Populate form with the source data
                this.populateForm(data.fields);

                // Set parent field value for subform context (override copied value if parent context differs)
                this.setParentFieldValue();
                // Set filter field value from toolbar filter context (override copied value if filter differs)
                this.setFilterFieldValue();

                // Clear ID and GUID fields to prevent duplicate key errors
                const fieldsToEmpty = ['ID', 'GUID', 'guid', 'Guid', 'guid2', 'Guid2', 'GUID2', 'UniqueID', 'uniqueid', 'UUID', 'uuid'];
                fieldsToEmpty.forEach(name => {
                    const field = this.mainForm.querySelector(`[name="${name}"]`);
                    if (field) {
                        field.value = '';
                    }
                });

                // Set changelog fields for copy tracking
                const changelogType = document.getElementById('_changelog_type');
                if (changelogType) {
                    changelogType.value = 'add';
                }

                // Set copy tracking fields (if they exist)
                const changelogCopy = document.getElementById('_changelog_copy');
                if (changelogCopy) {
                    changelogCopy.value = 'J';
                }
                const changelogCopyId = document.getElementById('_changelog_copy_id');
                if (changelogCopyId) {
                    changelogCopyId.value = sourceRecordId;
                }

                // Hide subforms - they don't apply to new records (via CSS class)
                document.body.classList.remove('has-subform');

                // Make "new changable only" fields editable (this is a new record)
                this.updateNewChangableOnlyFields(true);

                // Load custom renderers (security_groups, group_menu_rights, etc.) for copied records
                this.loadCustomRenderers('').catch(error => {
                    cmaLog.error('loadCustomRenderers error (copy):', error);
                });
                // Checklist selections of the source record come along with the copy
                // (details.asp copied them; they were lost here)
                this.loadChecklists(sourceRecordId, true).catch(error => {
                    cmaLog.error('loadChecklists error (copy):', error);
                });

                // Update status and toolbar
                // Copy mode is treated as creating a new record
                document.body.classList.remove('has-record');
                document.body.classList.add('is-creating');
                const formLayout = document.querySelector('.form-layout');
                if (formLayout) {
                    formLayout.classList.remove('has-record');
                    formLayout.classList.add('is-creating');
                }
                // Initialize formval_nl input masking for copied record form
                if (form_init_container) {
                    form_init_container(this.mainForm);
                }
                this.setDirty(true); // Mark as dirty since we have data to save

                return true;
            } else {
                cmaLog.error('Record load for copy failed:', data.error);
                this.showError(data.error || 'Record laden voor kopie mislukt');
                return false;
            }
        } catch (error) {
            cmaLog.error('Record load for copy error:', error);
            this.showError('Fout bij laden record voor kopie: ' + error.message);
            return false;
        } finally {
            this.hideLoading('loadRecordForCopy-finally');
            // Remove loading state - reveal form with data
            document.body.classList.remove('data-loading');
            // Signal DOM ready via data attribute (NO GLOBALS)
            const formLayoutReady = document.querySelector('.form-layout');
            if (formLayoutReady) {
                formLayoutReady.dataset.ready = 'true';
            }
        }
    }

    /**
     * Populate form fields with data
     */
    populateForm(fields) {
        // cmaLog.log('populateForm: called', {
        //     hasMainForm: !!this.mainForm,
        //     mainFormId: this.mainForm?.id,
        //     mainFormAction: this.mainForm?.action,
        //     fieldsCount: fields ? Object.keys(fields).length : 0,
        //     fieldNames: fields ? Object.keys(fields) : [],
        //     combosLoaded: this.combosLoaded,
        //     jsonForm: this.options?.jsonForm
        // });
        if (!this.mainForm || !fields) return;

        // Reset validation indicators from any previous validation
        this.mainForm.querySelectorAll('.invalid').forEach(el => {
            el.classList.remove('invalid');
        });
        this.mainForm.querySelectorAll('.validation-error').forEach(el => {
            el.remove();
        });

        // If combos aren't loaded yet, store fields to apply later
        if (!this.combosLoaded) {
            this.pendingFormFields = fields;
            // Still populate non-combo fields immediately
        }

        // Build case-insensitive lookup map of form fields (single pass)
        // Priority: data-field containers (for radiogroups) > name attributes
        const fieldMap = {};

        this.mainForm.querySelectorAll('[data-field], [name]').forEach(el => {
            // Skip anchors, buttons, and elements with btn- classes (UI controls, not form fields)
            if (el.tagName === 'A' || el.tagName === 'BUTTON' || el.classList.contains('btn-add-related')) {
                return;
            }

            const dataField = el.dataset?.field;
            const elName = el.name || el.getAttribute('name');

            if (dataField) {
                // data-field always wins
                fieldMap[dataField.toLowerCase()] = el;
            } else if (elName) {
                const nameLower = elName.toLowerCase();
                // Skip radio inputs if their parent radio-group container is already mapped
                if (el.type === 'radio') {
                    const container = el.closest('.radio-group');
                    if (container && container.dataset.field?.toLowerCase() === nameLower) {
                        return;
                    }
                }
                if (!fieldMap[nameLower]) {
                    fieldMap[nameLower] = el;
                }
            }
        });

        // Debug: log all field names from API response vs fieldMap for fk fields
        const apiFieldNames = Object.keys(fields);
        const mapFieldNames = Object.keys(fieldMap);
        const fkApiFields = apiFieldNames.filter(n => n.toLowerCase().startsWith('fk'));
        if (fkApiFields.length > 0) {
            // cmaLog.log('populateForm: fk fields from API:', fkApiFields);
            // cmaLog.log('populateForm: fieldMap has keys:', mapFieldNames.length, 'sample:', mapFieldNames.slice(0, 10));
            fkApiFields.forEach(fkName => {
                const inMap = fieldMap[fkName.toLowerCase()];
                // cmaLog.log('populateForm: fk field', fkName, 'found in fieldMap?', !!inMap, inMap ? 'tagName=' + inMap.tagName + ', name=' + inMap.name + ', type=' + inMap.type + ', data-type=' + inMap.dataset?.type : 'NOT FOUND');
            });
        }

        for (const [name, value] of Object.entries(fields)) {
            // Sortlists come as srtlst_{controlId} item arrays (FormDataProvider::volgordelijsten)
            // and populate a cma-sortlist component instead of a plain form field
            if (name.toLowerCase().startsWith('srtlst_') && Array.isArray(value)) {
                this.populateSortlist(name, value);
                continue;
            }

            // Case-insensitive field lookup
            const field = fieldMap[name.toLowerCase()];
            if (!field) continue;

            // Determine field type - also check tagName for web components
            let type = field.dataset.type || field.type;
            // lib-switch is always a checkbox, even if data-type is missing
            if (field.tagName === 'LIB-SWITCH') {
                type = 'checkbox';
            }
            // lib-combo is always a combobox
            if (field.tagName === 'LIB-COMBO') {
                type = 'combobox';
            }

            switch (type) {
                case 'checkbox':
                    // Eén waarheid, gedeeld met de tabelweergave: zie CMA.utils.isAangevinkt.
                    const isChecked = CMA.utils.isAangevinkt(value);
                    // Handle lib-switch web component
                    if (field.tagName === 'LIB-SWITCH') {
                        field.checked = isChecked;
                    } else {
                        field.checked = isChecked;
                        // Update visual state for legacy switch
                        const switchEl = field.closest('.switch');
                        if (switchEl) {
                            switchEl.classList.toggle('checked', field.checked);
                        }
                    }
                    break;

                case 'select-one':
                case 'combobox': {
                    const labelFieldName = name + '__label';
                    const labelValue = fields[labelFieldName];
                    const hasError = fields[name + '__error'] === true;

                    // Handle lib-combo web component
                    if (field.tagName === 'LIB-COMBO') {
                        if (value && labelValue) {
                            const displayText = hasError ? '⚠ ' + labelValue : labelValue;
                            const existingOption = field._options?.find(o => String(o.value) === String(value));
                            if (!existingOption) {
                                field.addOption(String(value), displayText);
                            }
                        }
                        field.value = value ? String(value) : '';
                        break;
                    }

                    // Plain select fallback
                    field.value = value;
                    break;
                }

                case 'select-multiple':
                case 'checklist':
                    if (Array.isArray(value)) {
                        if (field.tagName === 'LIB-COMBO') {
                            field.value = value;
                        } else {
                            Array.from(field.options).forEach(opt => {
                                opt.selected = value.includes(opt.value);
                            });
                        }
                    }
                    break;

                case 'image':
                    field.value = value || '';
                    const preview = this.mainForm.querySelector(`[name="${name}_preview"]`);
                    const previewBtn = this.mainForm.querySelector(`[data-preview-field="${name}"]`);
                    const clearBtn = this.mainForm.querySelector(`[data-clear-field="${name}"]`);
                    // Note: crop button is NEVER disabled - it's used to upload new images
                    if (preview && value) {
                        const path = field.dataset.path || '';
                        const self = this;
                        preview.onerror = function() { self._showImage404(this, value); };
                        // Remove previous 404 icon if re-loading
                        const old404 = preview.parentElement.querySelector('.image-404');
                        if (old404) old404.remove();
                        preview.src = cmaStripResize(this.isAbsoluteUrl(value) ? value : path + value);
                        preview.style.display = '';
                    } else if (preview) {
                        preview.src = '';
                        preview.style.display = 'none';
                        const old404 = preview.parentElement.querySelector('.image-404');
                        if (old404) old404.remove();
                    }
                    // Toggle disabled state on buttons based on whether image exists
                    // Note: select button is NEVER disabled - it's used to upload new images
                    if (previewBtn) {
                        previewBtn.classList.toggle('disabled', !value);
                    }
                    if (clearBtn) {
                        clearBtn.classList.toggle('disabled', !value);
                    }
                    // Edit acts on the current image, so it's only usable when one exists
                    const editBtn = this.mainForm.querySelector(`[data-edit-field="${name}"]`);
                    if (editBtn) {
                        editBtn.classList.toggle('disabled', !value);
                    }
                    break;

                case 'video':
                    field.value = value || '';
                    const vClearBtn = this.mainForm.querySelector(`[data-clear-field="${name}"]`);
                    if (vClearBtn) vClearBtn.classList.toggle('disabled', !value);
                    this.updateVideoViewLink(name, value || '', field.dataset.path || '');
                    break;

                case 'file':
                    // Set the hidden input value
                    field.value = value || '';
                    // Update file display (link and filename)
                    const filePath = field.dataset.path || '';
                    const fileViewBtn = this.mainForm.querySelector(`[data-file-link="${name}"]`);
                    const fileNameEl = this.mainForm.querySelector(`[data-file-name="${name}"]`);
                    const fileClearBtn = this.mainForm.querySelector(`[data-clear-field="${name}"]`);
                    if (fileViewBtn) {
                        fileViewBtn.href = value ? (this.isAbsoluteUrl(value) ? value : filePath + value) : '';
                        fileViewBtn.classList.toggle('disabled', !value);
                    }
                    if (fileClearBtn) {
                        fileClearBtn.classList.toggle('disabled', !value);
                    }
                    if (fileNameEl) {
                        fileNameEl.textContent = value || '';
                    }
                    break;

                case 'url':
                    // Set the URL input value
                    field.value = value || '';
                    // Update URL preview button state
                    const urlPreviewBtn = this.mainForm.querySelector(`[data-url-link="${name}"]`);
                    if (urlPreviewBtn) {
                        urlPreviewBtn.href = value || '#';
                        urlPreviewBtn.classList.toggle('disabled', !value);
                    }
                    break;

                case 'datetime':
                    // Handle datetime values in either format:
                    // - European: dd-mm-yyyy hh:mm(:ss)
                    // - ISO: yyyy-mm-dd hh:mm(:ss)
                    // Set date in the main field (European format), time in companion _time field
                    if (value) {
                        let day, month, year, hours, minutes;

                        // Try European format first: dd-mm-yyyy hh:mm(:ss)
                        const euMatch = value.match(/^(\d{2})-(\d{2})-(\d{4})\s+(\d{2}):(\d{2})(?::\d{2})?$/);
                        if (euMatch) {
                            [, day, month, year, hours, minutes] = euMatch;
                        } else {
                            // Try ISO format: yyyy-mm-dd hh:mm(:ss)
                            const isoMatch = value.match(/^(\d{4})-(\d{2})-(\d{2})\s+(\d{2}):(\d{2})(?::\d{2})?$/);
                            if (isoMatch) {
                                [, year, month, day, hours, minutes] = isoMatch;
                            }
                        }

                        if (day && month && year) {
                            // Set date part in European format
                            field.value = `${day}-${month}-${year}`;
                            // Set time part in companion field (if time is not 00:00)
                            const timeField = this.mainForm.querySelector(`[name="${name}_time"]`);
                            if (timeField) {
                                if (hours !== '00' || minutes !== '00') {
                                    timeField.value = `${hours}:${minutes}`;
                                } else {
                                    timeField.value = '';
                                }
                            }
                        } else {
                            // No match, use value as-is
                            field.value = value;
                        }
                    } else {
                        field.value = '';
                        // Clear companion time field too
                        const timeField = this.mainForm.querySelector(`[name="${name}_time"]`);
                        if (timeField) {
                            timeField.value = '';
                        }
                    }
                    break;

                case 'date':
                    // Handle date/time values: dd-mm-yyyy hh:mm:ss
                    // If year is 1899, it's a time-only field → show hh:mm
                    // Otherwise, strip time part → show dd-mm-yyyy
                    if (value) {
                        const dateMatch = value.match(/^(\d{2})-(\d{2})-(\d{4})\s+(\d{2}):(\d{2})(?::\d{2})?$/);
                        if (dateMatch) {
                            const [, day, month, year, hours, minutes] = dateMatch;
                            if (year === '1899') {
                                // Time-only field
                                field.value = `${hours}:${minutes}`;
                            } else {
                                // Date field - strip time
                                field.value = `${day}-${month}-${year}`;
                            }
                        } else {
                            // No match, use value as-is (might already be formatted)
                            field.value = value;
                        }
                    } else {
                        field.value = '';
                    }
                    break;

                case 'time':
                    // Handle time values that may come with dummy date (30-12-1899 hh:mm:ss)
                    if (value) {
                        const timeMatch = value.match(/^\d{2}-\d{2}-1899\s+(\d{2}):(\d{2})(?::\d{2})?$/);
                        if (timeMatch) {
                            // Extract just the time part
                            field.value = `${timeMatch[1]}:${timeMatch[2]}`;
                        } else if (value.match(/^\d{2}:\d{2}(:\d{2})?$/)) {
                            // Already in hh:mm or hh:mm:ss format - strip seconds if present
                            field.value = value.substring(0, 5);
                        } else {
                            field.value = value;
                        }
                    } else {
                        field.value = '';
                    }
                    break;

                case 'radiogroup': {
                    // Convert value to string, handling null/undefined.
                    // If empty/null, fall back to data-default.
                    let radioValue = (value !== null && value !== undefined && value !== '') ? String(value) : '';
                    if (radioValue === '' && field.dataset.default) {
                        radioValue = field.dataset.default;
                    }
                    // FormRenderer now emits <lib-radio-group> for this type;
                    // older/legacy markup may still use a <div> wrapping
                    // <input type="radio"> children — handle both.
                    if (field.tagName && field.tagName.toLowerCase() === 'lib-radio-group') {
                        field.value = radioValue;
                    } else {
                        const radioGroup = field.querySelectorAll('input[type="radio"]');
                        radioGroup.forEach(radio => {
                            radio.checked = radio.value === radioValue;
                        });
                    }
                    break;
                }

                default:
                    if (field.tagName === 'TEXTAREA') {
                        // Debug: Log CKEditor field population
                        const isHtmlField = field.dataset.allowHtml === 'true';
                        // cmaLog.log('[populateForm] TEXTAREA', name,
                        //     'isHtmlField=', isHtmlField,
                        //     'valueLength=', (value || '').length,
                        //     'valuePreview=', (value || '').substring(0, 100));

                        field.value = value || '';

                        // Re-initialize CKEditor if needed
                        if (isHtmlField && typeof CKEDITOR !== 'undefined') {
                            const editorInstance = CKEDITOR.instances[name];
                            if (editorInstance) {
                                // setData() takes an undo snapshot, and that reads the
                                // selection from the editor's own window. Before
                                // instanceReady there is no such window and CKEditor
                                // throws "Cannot read properties of undefined (reading
                                // 'getSelection')" — which would abort the record load
                                // and leave every field after this one empty. The value
                                // is already in the textarea, so hand it to the editor
                                // once it exists, and never let the editor break the load.
                                const applyEditorData = () => {
                                    try {
                                        editorInstance.setData(value || '');
                                    } catch (e) {
                                        cmaLog.error('[populateForm] CKEditor setData failed for', name, ':', e.message);
                                    }
                                };
                                if (editorInstance.status === 'ready') {
                                    applyEditorData();
                                } else {
                                    editorInstance.once('instanceReady', applyEditorData);
                                }
                            } else {
                                // cmaLog.log('[populateForm] CKEditor instance not found for', name, 'available instances=', Object.keys(CKEDITOR.instances));
                            }
                        }
                    } else if (field.tagName === 'DIV' || field.tagName === 'SPAN') {
                        // Read-only display fields (div/span with data-field)
                        // Use innerHTML for HTML fields to preserve formatting
                        if (field.dataset.allowHtml === 'true' || field.dataset.html === 'true') {
                            field.innerHTML = value || '';
                        } else {
                            // Format boolean values as Ja/Nee for better readability
                            // Check: data-type is checkbox/boolean, OR dataType is 11 (Access Yes/No), OR value looks boolean
                            let displayValue = value || '';
                            const isBooleanField = field.dataset.type === 'checkbox' ||
                                                   field.dataset.type === 'boolean' ||
                                                   field.dataset.datatype === '11';
                            const looksBoolean = value === true || value === false ||
                                                 value === 'True' || value === 'False' ||
                                                 value === '1' || value === '0' ||
                                                 value === 1 || value === 0 ||
                                                 value === -1 || value === '-1';

                            if (isBooleanField || looksBoolean) {
                                const isTrue = value === true || value === 'true' || value === '1' || value === 'True' || value === 1 || value === -1 || value === '-1';
                                const isFalse = value === false || value === 'false' || value === '0' || value === 'False' || value === 0 || value === '' || value === null;
                                if (isTrue) {
                                    displayValue = 'Ja';
                                } else if (isFalse) {
                                    displayValue = 'Nee';
                                }
                            }
                            field.textContent = displayValue;
                        }
                    } else if (field.value !== undefined) {
                        let v = value || '';
                        if (field.dataset.validationType === 'number') {
                            v = String(v);
                            if (/^-?\d+\.0+$/.test(v)) {
                                // All-zero fraction -> integer (5.0 / 5.00 -> 5):
                                // nothing useful after the decimal.
                                v = v.replace(/\.0+$/, '');
                            } else if (v.indexOf('.') !== -1) {
                                // Show the Dutch decimal comma (5.5 -> 5,5). Saving
                                // normalises it back (numericBindValue / normalizeDecimal),
                                // and number validation already accepts a comma.
                                v = v.replace('.', ',');
                            }
                        }
                        field.value = v;
                    }
            }

            // Populate _old_ field for passOnToPost tracking (notifications/changelog)
            const oldField = this.mainForm.querySelector(`[name="_old_${name}"]`);
            if (oldField && oldField.dataset.trackOriginal === 'true') {
                oldField.value = value || '';
            }
        }
    }

    /**
     * Populate a sortlist control from record data.
     * FormDataProvider::volgordelijsten supplies srtlst_{controlId} as
     * [{id, name, sortOrder}] in current order; the cma-sortlist component
     * handles reordering and the hidden srtlst_{controlId}_info input carries
     * the comma-separated id order that FormDataProvider::gekozenIds reads.
     * @param {string} key - Field key, e.g. "srtlst_12"
     * @param {Array} items - Items in current sort order
     */
    populateSortlist(key, items) {
        const controlId = key.substring('srtlst_'.length);
        const container = this.mainForm.querySelector(
            '.sortlist-container[data-control-id="' + CSS.escape(controlId) + '"]');
        if (!container) {
            cmaLog.warn('populateSortlist: no sortlist container for', key);
            return;
        }
        const list = container.querySelector('cma-sortlist');
        const info = container.querySelector('input[data-sortlist-value]');
        if (!list || !info || typeof list.setItems !== 'function') {
            cmaLog.warn('populateSortlist: cma-sortlist not available for', key);
            return;
        }

        list.setItems(items.map(item => ({ value: item.id, label: item.name })));
        info.value = list.value.join(',');

        if (!list._cmaInfoBound) {
            list._cmaInfoBound = true;
            list.addEventListener('change', () => {
                info.value = list.value.join(',');
            });
        }
    }

    /**
     * Load custom renderers for fields that have them
     * @param {string} recordId - Record ID to load renderers for
     */
    async loadCustomRenderers(recordId) {
        // cmaLog.log('[loadCustomRenderers] ENTRY recordId=', recordId);
        const renderers = document.querySelectorAll('.custom-renderer');
        // cmaLog.log('[loadCustomRenderers] Found', renderers.length, 'custom renderer(s)');
        if (renderers.length === 0) return;

        for (const container of renderers) {
            const renderer = container.dataset.renderer;
            const fieldName = container.dataset.field;
            // cmaLog.log('[loadCustomRenderers] Processing renderer:', renderer, 'field:', fieldName);

            try {
                const url = `/cma/form_api.php?action=renderer&renderer=${encodeURIComponent(renderer)}&field=${encodeURIComponent(fieldName)}&id=${encodeURIComponent(recordId)}&${this.getFormParam()}`;
                // cmaLog.log('[loadCustomRenderers] Fetching URL:', url);
                const response = await fetch(url);
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status} ${response.statusText}`);
                }
                const data = await response.json();
                // cmaLog.log('[loadCustomRenderers] Response for', renderer, ':', data.success ? 'success' : 'failed', 'html length:', (data.html || '').length);

                if (data.success && data.html) {
                    container.innerHTML = data.html;
                    // Initialize rights-matrix if loaded
                    this.initRightsMatrix(container);
                    // cmaLog.log('[loadCustomRenderers] Renderer', renderer, 'loaded successfully');
                } else {
                    cmaLog.warn('[loadCustomRenderers] Renderer', renderer, 'failed:', data.error);
                    container.innerHTML = '<lib-message type="error">Laden mislukt: ' + (data.error || 'Onbekende fout') + '</lib-message>';
                }
            } catch (error) {
                cmaLog.error('[loadCustomRenderers] Error loading custom renderer:', renderer, error);
                container.innerHTML = '<lib-message type="error">Laden mislukt: ' + error.message + '</lib-message>';
            }
        }
        // cmaLog.log('[loadCustomRenderers] EXIT');
    }

    /**
     * Initialize rights-matrix event handlers
     * Called after custom renderer content is loaded via AJAX
     */
    initRightsMatrix(container) {
        const matrix = container.querySelector('.rights-matrix');
        if (!matrix) return;

        // Helper function to get selected access level for a row
        function getRowAccessLevel(row) {
            const checkedRadio = row.querySelector('input[type="radio"]:checked');
            return checkedRadio ? parseInt(checkedRadio.value) : 0;
        }

        // Helper function to update checkbox states based on access level
        function updateRowCheckboxes(row, accessLevel) {
            row.querySelectorAll('input[type="checkbox"]').forEach(function(cb) {
                cb.disabled = accessLevel === 0;
                if (accessLevel === 0) cb.checked = false;
            });
        }

        // Helper function to find child rows (using data-parent reverse lookup)
        function findChildRows(parentRowId) {
            return matrix.querySelectorAll('tr[data-parent="' + parentRowId + '"]');
        }

        // Helper function to recursively process subforms when parent access changes
        function processSubforms(parentRowId, parentDisabled) {
            const childRows = findChildRows(parentRowId);
            childRows.forEach(function(subRow) {
                const subRadios = subRow.querySelectorAll('input[type="radio"]');
                const subCheckboxes = subRow.querySelectorAll('input[type="checkbox"]');

                if (parentDisabled) {
                    // Parent disabled: disable all inputs and set to no access
                    subRadios.forEach(function(r) {
                        r.disabled = true;
                        if (r.value === '0') r.checked = true;
                    });
                    subCheckboxes.forEach(function(cb) {
                        cb.disabled = true;
                        cb.checked = false;
                    });
                } else {
                    // Parent enabled: re-enable radios, re-evaluate checkboxes
                    subRadios.forEach(function(r) { r.disabled = false; });
                    const subAccessLevel = getRowAccessLevel(subRow);
                    updateRowCheckboxes(subRow, subAccessLevel);
                }

                // Recursively process nested subforms
                const subRowId = subRow.dataset.rowId;
                if (subRowId) {
                    processSubforms(subRowId, parentDisabled || getRowAccessLevel(subRow) === 0);
                }
            });
        }

        // Cascade access level to all child rows (set same value recursively)
        function cascadeAccessToChildren(parentRowId, accessLevel) {
            const childRows = findChildRows(parentRowId);
            childRows.forEach(function(subRow) {
                // Find and select the radio with matching value
                const radio = subRow.querySelector('input[type="radio"][value="' + accessLevel + '"]');
                if (radio) {
                    radio.disabled = false; // Enable first
                    radio.checked = true;
                    // Update checkboxes for this row
                    updateRowCheckboxes(subRow, accessLevel);
                }

                // Recursively cascade to nested children
                const subRowId = subRow.dataset.rowId;
                if (subRowId) {
                    cascadeAccessToChildren(subRowId, accessLevel);
                }
            });
        }

        // Helper function to ensure parent has at least read access
        function ensureParentAccess(row) {
            const parentRowId = row.dataset.parent;
            if (!parentRowId) return;

            const parentRow = document.querySelector('tr[data-row-id="' + parentRowId + '"]');
            if (!parentRow) return;

            const parentAccessLevel = getRowAccessLevel(parentRow);
            if (parentAccessLevel === 0) {
                // Set parent to read access (value 1)
                const readRadio = parentRow.querySelector('input[type="radio"][value="1"]');
                if (readRadio) {
                    readRadio.checked = true;
                    // Trigger change event to update checkboxes
                    readRadio.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }

            // Recursively ensure grandparent has access too
            ensureParentAccess(parentRow);
        }

        // Attach change handlers to radio buttons
        matrix.querySelectorAll('input[type="radio"]').forEach(function(radio) {
            radio.addEventListener('change', function() {
                const row = this.closest('tr');
                const accessLevel = parseInt(this.value);

                // Enable/disable button checkboxes based on access level
                updateRowCheckboxes(row, accessLevel);

                // If setting access on a subform, ensure parent has at least read access
                if (accessLevel > 0) {
                    ensureParentAccess(row);
                }

                // Cascade access level to all child rows (they inherit parent's value)
                const rowId = row.dataset.rowId;
                if (rowId) {
                    cascadeAccessToChildren(rowId, accessLevel);
                }
            });
        });

        // Initialize checkbox states based on current access levels
        matrix.querySelectorAll('tr').forEach(function(row) {
            const accessLevel = getRowAccessLevel(row);
            updateRowCheckboxes(row, accessLevel);
        });

        // Initialize subform disabled state based on parent access levels
        matrix.querySelectorAll('tr[data-parent]').forEach(function(subRow) {
            const parentRowId = subRow.dataset.parent;
            const parentRow = document.querySelector('tr[data-row-id="' + parentRowId + '"]');
            if (parentRow) {
                const parentAccessLevel = getRowAccessLevel(parentRow);
                if (parentAccessLevel === 0) {
                    // Disable subform inputs if parent has no access
                    const subRadios = subRow.querySelectorAll('input[type="radio"]');
                    const subCheckboxes = subRow.querySelectorAll('input[type="checkbox"]');
                    subRadios.forEach(function(r) {
                        r.disabled = true;
                    });
                    subCheckboxes.forEach(function(cb) {
                        cb.disabled = true;
                    });
                }
            }
        });

        // Handle header radio buttons for bulk group selection
        matrix.querySelectorAll('.header-radio').forEach(function(headerRadio) {
            headerRadio.addEventListener('change', function() {
                const groupId = this.dataset.group;
                const newValue = this.dataset.value;

                // Find the section header row
                const headerRow = this.closest('tr.section-header');
                if (!headerRow) return;

                // Find all rows between this header and the next header (or end of table)
                // Update ALL rows including subforms
                let currentRow = headerRow.nextElementSibling;
                while (currentRow && !currentRow.classList.contains('section-header')) {
                    // Find the radio button with the matching value and select it
                    const radio = currentRow.querySelector('input[type="radio"][value="' + newValue + '"]');
                    if (radio) {
                        radio.disabled = false; // Enable first (might be disabled)
                        radio.checked = true;
                        // Update checkboxes for this row based on new access level
                        updateRowCheckboxes(currentRow, parseInt(newValue));
                    }
                    currentRow = currentRow.nextElementSibling;
                }

                // cmaLog.log('initRightsMatrix: Bulk set group', groupId, 'to value', newValue);
            });
        });

        // cmaLog.log('initRightsMatrix: Initialized', matrix.querySelectorAll('input[type="radio"]').length, 'radio buttons,',
        //     matrix.querySelectorAll('input[type="checkbox"]').length, 'checkboxes,',
        //     matrix.querySelectorAll('.header-radio').length, 'header radios');
    }

    /**
     * Update meta info display
     */
    updateMeta(meta) {
        if (!meta) return;

        const lastModified = document.getElementById('lastModified');
        if (lastModified && meta.lastModifiedUser) {
            const modifiedUser = document.getElementById('modifiedUser');
            const modifiedDate = document.getElementById('modifiedDate');
            if (modifiedUser) modifiedUser.textContent = meta.lastModifiedUser;
            if (modifiedDate) modifiedDate.textContent = meta.lastModifiedDate || '';
            lastModified.style.display = 'block';
        }
    }

    /**
     * Create new record
     */
    async newRecord() {
        this.verifyIdentity('newRecord');
        if (this.hasUnsavedChanges()) {
            const changeSummary = this.formatChangeSummary();
            const confirmed = await libConfirm('Je hebt niet-opgeslagen wijzigingen.' + changeSummary, {
                title: 'Niet-opgeslagen wijzigingen',
                confirmText: 'Scherm verlaten',
                cancelText: 'Annuleren',
                type: 'warning',
                html: true
            });
            if (!confirmed) {
                return;
            }
        }

        cmaSetRecordId(null, this.formLayout);

        // Capture filter field value from current record BEFORE clearing the form
        // This allows new records to inherit the filter context from the record being viewed
        const filterFieldName = this.config.filterFieldName;
        let capturedFilterValue = null;
        if (filterFieldName && this.mainForm) {
            const filterField = this.mainForm.querySelector('[name="' + filterFieldName + '"]');
            if (filterField && filterField.value) {
                capturedFilterValue = filterField.value;
            }
        }

        // cmaLog.log('[newRecord] Calling clearForm');
        this.clearForm();
        this.applyDefaultValues(); // Apply default values from field definitions
        this.setParentFieldValue(); // Set parent field value for subform context
        this.setFilterFieldValue(capturedFilterValue); // Set filter field value from toolbar filter context or captured value
        this.showDetailPanel();
        // cmaLog.log('[newRecord] About to call initHtmlEditorsOnce (new record mode)');
        this.initHtmlEditorsOnce();
        this.setDirty(false);
        // Initialize formval_nl input masking for new record form
        if (form_init_container) {
            form_init_container(this.mainForm);
        }
        this.captureOriginalValues(); // Capture default values as original for change tracking

        // Clear list selection
        this.listContent.querySelectorAll('.list-item.selected').forEach(item => {
            item.classList.remove('selected');
        });

        // Hide subforms for new records (via CSS class)
        document.body.classList.remove('has-subform');

        // Update toolbar - add is-creating class to show save/cancel buttons
        document.body.classList.remove('has-record');
        document.body.classList.add('is-creating');
        const formLayout = document.querySelector('.form-layout');
        if (formLayout) {
            formLayout.classList.remove('has-record');
            formLayout.classList.add('is-creating');
        }
        this.updateUrl();

        // Re-check toolbar overflow (fewer buttons visible in create mode)
        this.checkToolbarOverflow();

        // onLoadJS also runs for a new record (recordId null), as details.asp did
        this.executeOnLoadJS(null);

        // Enable "new changable only" fields for new records
        this.updateNewChangableOnlyFields(true);

        // Load custom renderers (security_groups, group_menu_rights, etc.) for new records
        // cmaLog.log('[newRecord] About to call loadCustomRenderers');
        this.loadCustomRenderers('').catch(error => {
            cmaLog.error('loadCustomRenderers error (new record):', error);
        });

        // Expand groupboxes that contain empty required fields
        this.expandGroupboxesWithRequiredFields();

        // Validate that all required fields are visible and editable
        // This catches configuration errors where required fields are hidden or readonly in add mode
        this.validateRequiredFieldsAccessible();

        // Update sidepanel title if we're inside one
        this.updateSidepanelTitle('toevoegen');

        // Focus first editable field
        this.focusFirstEditableField();
    }

    /**
     * Focus the first editable (non-readonly, non-disabled, visible) field in the form
     */
    focusFirstEditableField() {
        if (!this.mainForm) return;

        // Find all input-like elements in form order
        const fields = this.mainForm.querySelectorAll(
            'input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]), ' +
            'select, textarea, lib-datepicker, lib-combo'
        );

        for (const field of fields) {
            // Skip readonly and disabled fields
            if (field.readOnly || field.disabled) continue;
            if (field.hasAttribute('readonly') || field.hasAttribute('disabled')) continue;

            // Skip invisible fields (hidden sections, display:none, etc.)
            if (field.offsetParent === null && field.tagName !== 'INPUT') continue;

            // For web components, focus the internal input
            if (field.tagName === 'LIB-DATEPICKER' || field.tagName === 'CMA-COMBO') {
                const inner = field.shadowRoot?.querySelector('input, select');
                if (inner) {
                    setTimeout(() => inner.focus(), 50);
                    return;
                }
                continue;
            }

            // Use setTimeout to ensure DOM is fully settled (e.g., after combo init)
            setTimeout(() => field.focus(), 50);
            return;
        }
    }

    /**
     * Update sidepanel title suffix (toevoegen/wijzigen)
     * @param {string} suffix - 'toevoegen' or 'wijzigen'
     */
    /**
     * Find the sidepanel container in the top document whose iframe hosts THIS
     * form (returns null when not running inside a sidepanel).
     */
    _findSidepanelForThisFrame() {
        try {
            if (self === top) return null;
            const panels = top.document.querySelectorAll('.lib_sidepanel_container');
            for (let i = panels.length - 1; i >= 0; i--) {
                const iframe = panels[i].querySelector('iframe');
                if (iframe && iframe.contentWindow === window) return panels[i];
            }
        } catch (e) { /* cross-origin — ignore */ }
        return null;
    }

    /**
     * Show the "Alleen lezen" indicator. Prefer the sidepanel header (centered);
     * fall back to the in-form detail toolbar when not in a sidepanel.
     */
    _showReadonlyIndicator() {
        const panel = this._findSidepanelForThisFrame();
        if (panel) {
            const header = panel.querySelector('.lib_sidepanel_header');
            if (header) {
                let badge = header.querySelector('.lib_sidepanel_readonly');
                if (!badge) {
                    badge = top.document.createElement('span');
                    badge.className = 'toolbar-readonly-indicator lib_sidepanel_readonly';
                    badge.innerHTML = '<span class="lnr lnr-lock"></span> Alleen lezen';
                    badge.title = 'Alleen lezen';
                    header.appendChild(badge);
                }
                badge.style.display = '';
                const inForm = document.getElementById('readonlyIndicator');
                if (inForm) inForm.style.display = 'none';
                return;
            }
        }
        // Fallback: in-form detail toolbar.
        let ri = document.getElementById('readonlyIndicator');
        if (!ri) {
            ri = document.createElement('span');
            ri.id = 'readonlyIndicator';
            ri.className = 'toolbar-readonly-indicator';
            ri.innerHTML = '<span class="lnr lnr-lock"></span> Alleen lezen';
            ri.dataset.tooltip = 'Alleen lezen';
            const toolbarLeft = document.querySelector('#detailToolbar .toolbar-left');
            if (toolbarLeft) toolbarLeft.appendChild(ri);
        }
        ri.style.display = '';
    }

    /** Hide the readonly indicator in both the toolbar and the sidepanel header. */
    _hideReadonlyIndicator() {
        const inForm = document.getElementById('readonlyIndicator');
        if (inForm) inForm.style.display = 'none';
        const panel = this._findSidepanelForThisFrame();
        if (panel) {
            const badge = panel.querySelector('.lib_sidepanel_header .lib_sidepanel_readonly');
            if (badge) badge.style.display = 'none';
        }
    }

    updateSidepanelTitle(suffix) {
        try {
            // Check if we're inside a sidepanel iframe
            if (self === top) return;

            const topDoc = top.document;
            const panels = topDoc.querySelectorAll('.lib_sidepanel_container');
            if (!panels || panels.length === 0) return;

            // Find our panel (the one containing our iframe)
            for (let i = panels.length - 1; i >= 0; i--) {
                const panel = panels[i];
                const iframe = panel.querySelector('iframe');
                if (iframe && iframe.contentWindow === window) {
                    const titleEl = panel.querySelector('.lib_sidepanel_title');
                    if (titleEl) {
                        // Use singular form name for action labels (e.g., "Opleiding toevoegen")
                        const formName = this.config.formNameSingular || this.config.formName || 'Record';
                        const titel = CMA.utils.titelMetActie(formName, suffix);
                        titleEl.textContent = titel;
                        // Also update browser title
                        topDoc.title = titel + ' - CMA';
                    }
                    break;
                }
            }
        } catch (e) {
            // cmaLog.log('[updateTitle] Cross-origin frame access:', e.message);
        }
    }

    /**
     * Clear form fields
     */
    clearForm() {
        // cmaLog.log('[clearForm] ENTRY - mainForm:', !!this.mainForm, 'htmlEditorsInitialized:', this.htmlEditorsInitialized);
        if (!this.mainForm) {
            // cmaLog.log('[clearForm] EXIT - no mainForm');
            return;
        }

        this.mainForm.reset();

        // Clear validation state
        this.mainForm.querySelectorAll('.invalid').forEach(el => {
            el.classList.remove('invalid');
        });
        this.mainForm.querySelectorAll('.validation-error').forEach(el => {
            el.remove();
        });

        // Clear DIV/SPAN elements with data-field (read-only label fields, including GUID)
        // These are populated via textContent in populateForm() and not reset by form.reset()
        // IMPORTANT: Skip radiocontrolgroup containers - textContent='' destroys their radio buttons
        this.mainForm.querySelectorAll('div[data-field], span[data-field]').forEach(el => {
            if (el.classList.contains('radiocontrolgroup')) return;
            el.textContent = '';
        });

        // Clear date inputs explicitly (datepickers may not reset properly)
        this.mainForm.querySelectorAll('input[data-type="date"], input[type="date"]').forEach(input => {
            input.value = '';
        });

        // Clear lib-datepicker web components (Shadow DOM, not reached by input selectors)
        this.mainForm.querySelectorAll('lib-datepicker').forEach(dp => {
            dp.value = '';
        });

        // Clear time inputs explicitly
        this.mainForm.querySelectorAll('input[data-type="time"], input[type="time"]').forEach(input => {
            input.value = '';
        });

        // Clear lib-timepicker web components (Shadow DOM)
        this.mainForm.querySelectorAll('lib-timepicker').forEach(tp => {
            tp.value = '';
        });

        // Reset lib-combo dropdowns
        this.mainForm.querySelectorAll('lib-combo').forEach(combo => {
            combo.value = '';
        });

        // Reset switches
        this.mainForm.querySelectorAll('.switch').forEach(sw => {
            sw.classList.remove('checked');
        });

        // Reset image previews
        this.mainForm.querySelectorAll('[data-image-preview]').forEach(img => {
            img.src = '';
        });

        // Clear CKEditor instances
        if (typeof CKEDITOR !== 'undefined') {
            const instanceNames = Object.keys(CKEDITOR.instances);
            // cmaLog.log('[clearForm] Clearing CKEDITOR instances:', instanceNames);
            for (const name in CKEDITOR.instances) {
                if (CKEDITOR.instances.hasOwnProperty(name)) {
                    try {
                        CKEDITOR.instances[name].setData('');
                        // cmaLog.log('[clearForm] Cleared CKEditor:', name);
                    } catch (e) {
                        cmaLog.error('[clearForm] Error clearing CKEditor', name, ':', e.message);
                    }
                }
            }
        } else {
            // cmaLog.log('[clearForm] CKEDITOR not available');
        }

        // Clear blockedit containers (content blocks)
        // cmaLog.log('[clearForm] blockedit_clear available:', typeof blockedit_clear === 'function');
        if (typeof blockedit_clear === 'function') {
            blockedit_clear();
        }

        // Reset HTML editors initialization flag so they can be re-initialized for new records
        // cmaLog.log('[clearForm] Resetting htmlEditorsInitialized flag from', this.htmlEditorsInitialized, 'to false');
        this.htmlEditorsInitialized = false;

        // Hide last modified
        const lastModified = document.getElementById('lastModified');
        if (lastModified) {
            lastModified.style.display = 'none';
        }

        // Reset extra button URLs to templates
        this.resetExtraButtonUrls();
    }

    /**
     * Apply default values to form fields for new records
     * Reads data-default attributes from fields and sets their values
     */
    /**
     * Turn a date default expression into an ISO date (yyyy-mm-dd) for lib-datepicker.
     */
    resolveDateDefault(expr) {
        const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
        const v = String(expr || '').trim();
        const lower = v.toLowerCase().replace(/[()\s]/g, '');
        if (['today', 'now', 'date', 'getdate', 'current_date_stamp', 'vandaag'].includes(lower)) {
            return iso(new Date());
        }
        const rel = v.match(/^([+-]\d+)$/);
        if (rel) {
            const d = new Date();
            d.setDate(d.getDate() + parseInt(rel[1], 10));
            return iso(d);
        }
        const nl = v.match(/^(\d{1,2})-(\d{1,2})-(\d{4})$/);
        if (nl) {
            return `${nl[3]}-${nl[2].padStart(2, '0')}-${nl[1].padStart(2, '0')}`;
        }
        return v; // already ISO or unknown: pass through
    }

    applyDefaultValues() {
        if (!this.mainForm) return;

        // Find all elements with data-default attribute
        this.mainForm.querySelectorAll('[data-default]').forEach(field => {
            const defaultValue = field.getAttribute('data-default');
            if (defaultValue === '' || defaultValue === null) return;

            const fieldType = field.getAttribute('data-type');
            const fieldName = field.getAttribute('name') || field.getAttribute('data-field');

            // Handle different field types
            if (fieldType === 'checkbox' || field.tagName === 'LIB-SWITCH') {
                // Checkbox/switch: default is 'True', 'checked', or 'true'
                const isChecked = defaultValue === 'True' || defaultValue === 'checked' || defaultValue === 'true' || defaultValue === '1';
                if (field.tagName === 'LIB-SWITCH') {
                    field.checked = isChecked;
                } else if (field.type === 'checkbox') {
                    field.checked = isChecked;
                }
            } else if (fieldType === 'radiogroup') {
                if (field.tagName === 'LIB-RADIO-GROUP') {
                    // Web component exposes its value as a property.
                    field.value = defaultValue;
                } else {
                    // Legacy radio group: find the radio with the default value.
                    const container = field.closest('.radio-group') || field;
                    const radios = container.querySelectorAll('input[type="radio"]');
                    radios.forEach(radio => {
                        if (radio.value === defaultValue) {
                            radio.checked = true;
                        }
                    });
                }
            } else if (field.tagName === 'LIB-COMBO') {
                // lib-combo dropdowns; "currentUser" = the logged-in CMA user (userlist)
                field.value = defaultValue === 'currentUser'
                    ? String(this.formLayout?.dataset.currentUserId || '')
                    : defaultValue;
            } else if (field.tagName === 'LIB-DATEPICKER') {
                // Date defaults: "today"/"Date()"/"Now()", "+14" (days from today)
                // or a fixed dd-mm-yyyy — the old details.asp evaluated such expressions
                field.value = this.resolveDateDefault(defaultValue);
            } else if (field.tagName === 'INPUT' || field.tagName === 'TEXTAREA') {
                // Text inputs and textareas
                field.value = defaultValue;
            } else if (field.tagName === 'SELECT') {
                // Select dropdowns
                field.value = defaultValue;
            }

            // cmaLog.log('[applyDefaultValues] Set', fieldName, '=', defaultValue);
        });

        // Also handle lib-switch elements that may have data-default on their container
        this.mainForm.querySelectorAll('lib-switch[data-default]').forEach(sw => {
            const defaultValue = sw.getAttribute('data-default');
            const isChecked = defaultValue === 'True' || defaultValue === 'true' || defaultValue === '1';
            sw.checked = isChecked;
        });
    }

    /**
     * Update field readonly state for "new changable only" fields
     * These fields are editable when adding new records, but readonly when editing existing records
     * @param {boolean} isNewRecord - True if adding new record, false if editing existing
     */
    updateNewChangableOnlyFields(isNewRecord) {
        if (!this.mainForm) return;

        // Find all fields with data-new-changable-only attribute
        this.mainForm.querySelectorAll('[data-new-changable-only="true"]').forEach(field => {
            const shouldBeReadonly = !isNewRecord;

            // Update the data-readonly attribute
            field.dataset.readonly = shouldBeReadonly ? 'true' : 'false';

            // Update required status - newChangableOnly fields should only be required for new records
            // Store original required status on first call
            if (field.dataset.originalRequired === undefined) {
                field.dataset.originalRequired = field.dataset.required || 'false';
            }
            if (shouldBeReadonly) {
                // Editing existing record - not required
                field.dataset.required = 'false';
            } else {
                // New record - restore original required status
                field.dataset.required = field.dataset.originalRequired;
            }

            // Handle input/textarea elements
            if (field.tagName === 'INPUT' || field.tagName === 'TEXTAREA') {
                field.readOnly = shouldBeReadonly;
                if (shouldBeReadonly) {
                    field.setAttribute('readonly', 'readonly');
                } else {
                    field.removeAttribute('readonly');
                }
            }

            // Handle select elements
            if (field.tagName === 'SELECT') {
                field.disabled = shouldBeReadonly;
            }

            // Handle checkboxes/switches
            if (field.type === 'checkbox') {
                field.disabled = shouldBeReadonly;
                const switchEl = field.closest('.switch');
                if (switchEl) {
                    switchEl.classList.toggle('disabled', shouldBeReadonly);
                }
            }

            // Handle lib-switch web components
            if (field.tagName === 'LIB-SWITCH') {
                field.disabled = shouldBeReadonly;
            }

            // Handle lib-combo elements
            if (field.tagName === 'LIB-COMBO') {
                if (shouldBeReadonly) {
                    field.setAttribute('disabled', '');
                } else {
                    field.removeAttribute('disabled');
                }
            }

            // Handle lib-timepicker and lib-datepicker web components
            if (field.tagName === 'LIB-TIMEPICKER' || field.tagName === 'LIB-DATEPICKER') {
                if (shouldBeReadonly) {
                    field.setAttribute('readonly', '');
                } else {
                    field.removeAttribute('readonly');
                }
            }
        });
    }

    /**
     * True while an existing record is being loaded into the form: the initial load
     * (body.data-loading, set by form.php and the direct-record paths; never in add
     * mode) or a loadRecord() still in flight. The fields are empty or stale then.
     *
     * @returns {boolean}
     */
    /**
     * Laadtijd linksonder, alleen op test en lokaal (body.toont-laadtijd, gezet door form.php): zoals list.asp en
     * subform.asp het deden, maar gemeten in de browser, want lijst, record en deelformulieren komen hier uit losse
     * verzoeken. Eerste keer: vanaf het openen van de pagina (performance.now()); daarna per gewisseld record.
     * Klik erop en hij is weg (tot het volgende record).
     * @param {number} ms
     */
    toonLaadtijd(ms) {
        const body = document.body;
        if (!body || !body.classList.contains('toont-laadtijd') || !isFinite(ms)) return;
        let vak = document.getElementById('cmaLaadtijd');
        if (!vak) {
            vak = document.createElement('div');
            vak.id = 'cmaLaadtijd';
            vak.className = 'cma-laadtijd';
            vak.title = 'Laadtijd; klik om te verwijderen';
            vak.addEventListener('click', () => vak.remove());
            body.appendChild(vak);
        }
        vak.innerHTML = `${Math.round(ms)}<span class="cma-laadtijd__eenheid"> ms</span>`;
        this._laadtijdGetoond = true;
    }

    isRecordLoading() {
        if (this._loadingRecordPromise) return true;
        const body = document.body;
        return !!body && body.classList.contains('data-loading') && !body.classList.contains('is-creating');
    }

    /**
     * Save record via AJAX
     * @param {boolean} closeAfter - If true, close form after save
     */
    async saveRecord(closeAfter = false) {
        // Tripwire: bail out before doing anything if the controller's idea
        // of which form/record we're on disagrees with the .form-layout DOM.
        // verifyIdentity() does NOT abort — it re-syncs from DOM and continues
        // — so the rest of saveRecord uses the corrected identity below.
        this.verifyIdentity('saveRecord');

        // While an existing record is still loading the fields are not filled yet:
        // validating now reports the required combos as empty ("Vul alle verplichte
        // velden in: Opleiding, Deelnemer") although they show their value a moment
        // later, and whatever was picked in the meantime is overwritten when the
        // record lands. The form is inert during the load (form.css, body.data-loading);
        // a Save that still gets through (toolbar, Ctrl+S) waits instead of acting.
        if (this.isRecordLoading()) {
            this.showTopNotification('Het record wordt nog geladen; probeer het zo opnieuw.', 'info');
            return;
        }

        // Performance tracking
        const perfId = 'saveRecord_' + Date.now();
        const currentId = cmaGetRecordId(this.formLayout);
        const isNew = currentId === null || currentId === undefined || currentId === '';
        cmaPerf.start(perfId, { formId: this.formId, isNew: isNew });
        cmaPerf.count('saveRecord.calls');

        // cmaLog.log('saveRecord called, mainForm:', this.mainForm, 'currentRecordId:', cmaGetRecordId(this.formLayout));

        if (!this.mainForm) {
            cmaLog.error('saveRecord: mainForm is null');
            cmaPerf.end(perfId, { error: 'mainForm is null' });
            return;
        }

        // Validate
        cmaPerf.mark('saveRecord_validateStart');
        if (!this.validateForm()) {
            // cmaLog.log('saveRecord: validation failed');
            cmaPerf.end(perfId, { error: 'validation failed' });
            cmaPerf.count('saveRecord.validationErrors');
            return;
        }
        cmaPerf.mark('saveRecord_validateEnd');
        cmaPerf.measure('saveRecord.validate', 'saveRecord_validateStart', 'saveRecord_validateEnd');

        this.showLoading();

        try {
            // Collect form data
            cmaPerf.mark('saveRecord_collectStart');
            const formData = this.collectFormData();
            cmaPerf.mark('saveRecord_collectEnd');
            cmaPerf.measure('saveRecord.collectData', 'saveRecord_collectStart', 'saveRecord_collectEnd');
            cmaPerf.gauge('saveRecord.fieldCount', Object.keys(formData).length);

            // Nothing changed on an existing record: no write, no audit row, no
            // afterPostUrl trigger (the old all.js did the same). collectFormData()
            // has just synced the rich-text editors, so the comparison is complete.
            if (!isNew && !this._dataCopyMode && this.getChangedFields().length === 0) {
                this.hideLoading();
                this.setDirty(false);
                cmaPerf.end(perfId, { unchanged: true });
                cmaPerf.count('saveRecord.unchanged');
                if (closeAfter) {
                    this.closeForm(currentId, false);
                } else {
                    this.showSuccess('Geen wijzigingen om op te slaan');
                }
                return;
            }

            // Debug: Log complete form data being saved
            // cmaLog.log('[FormController] saveRecord: Complete form data:', formData);

            // Build form data for POST
            const postData = new FormData();
            postData.append('action', 'save');
            postData.append('jsonForm', this.jsonForm);
            const currentRecordIdForSave = cmaGetRecordId(this.formLayout);
            if (currentRecordIdForSave) {
                postData.append('ID', currentRecordIdForSave);
            }
            for (const [key, value] of Object.entries(formData)) {
                // Handle array fields (e.g., user_groups[]) - append each value separately
                if (Array.isArray(value)) {
                    for (const item of value) {
                        postData.append(key, item);
                    }
                } else {
                    postData.append(key, value);
                }
            }

            // cmaLog.log('saveRecord POST data:', 'formId=', this.formId, 'isJsonForm=', this.isJsonForm, 'currentRecordId=', cmaGetRecordId(this.formLayout));

            cmaPerf.mark('saveRecord_fetchStart');
            const response = await fetch(`/cma/form_api.php`, {
                method: 'POST',
                body: postData,
            });
            cmaPerf.mark('saveRecord_fetchEnd');
            cmaPerf.measure('saveRecord.network', 'saveRecord_fetchStart', 'saveRecord_fetchEnd');

            if (!response.ok) {
                throw new Error(`[saveRecord] HTTP ${response.status} ${response.statusText}`);
            }

            // Get response as text first to check if it's JSON
            const responseText = await response.text();
            let result;

            try {
                result = JSON.parse(responseText);
            } catch (e) {
                // Non-JSON response - show in popup
                // cmaLog.log('saveRecord: non-JSON response, showing in popup');
                this.showHtmlResponsePopup(responseText, 'Resultaat');
                cmaPerf.end(perfId, { htmlResponse: true });
                return;
            }

            if (result.success) {
                this._dataChanged = true;
                // cmaLog.log('saveRecord: SUCCESS, id=', result.id, 'isNew=', result.isNew, 'message=', result.message);
                // Invalidate combo dropdown caches — the saved record may have
                // added/changed a value that other forms' combos depend on.
                // 5-min TTL was masking this; explicit clear ensures combos
                // refetch on next render.
                if (typeof cmaComboCache.clear === 'function') {
                    cmaComboCache.clear();
                }
                cmaSetRecordId(result.id, this.formLayout);
                this.setDirty(false);
                // De vergelijkingsbasis moet mee: data-original-value stond nog op de
                // waarden van vóór het bewerken. Zonder dit meldt het formulier later
                // opnieuw "niet-opgeslagen wijzigingen" en somt het precies de velden
                // op die je zojuist hebt bewaard — de vlag gaat namelijk vanzelf weer
                // aan zodra lib-combo of lib-switch bij het verversen een change
                // uitstuurt, en dan wordt er tegen die oude waarden vergeleken.
                this.captureOriginalValues();
                if (result.lastModifiedUser) {
                    this.updateMeta({ lastModifiedUser: result.lastModifiedUser, lastModifiedDate: result.lastModifiedDate || '' });
                }

                // Update URL first
                this.updateUrl();

                // Show subforms if new record was saved (via CSS class)
                if (result.isNew) {
                    document.body.classList.add('has-subform');
                    document.body.classList.add('has-record');
                    document.body.classList.remove('is-creating');
                    this.updateFormLayoutState({ isCreating: false, hasRecord: true });
                }

                this.showSuccess(result.message || 'Record opgeslagen');
                this.showWarnings(result.warnings);

                // Execute afterpost URL if configured
                if (this.afterPostUrl) {
                    await this.executeAfterPost(result.id, result.isNew ? 'add' : 'edit');
                }

                // Close form if requested (popup mode)
                if (closeAfter) {
                    // Pass record ID for targeted row refresh in parent
                    this.closeForm(cmaGetRecordId(this.formLayout), false);
                } else if (this.directRecordMode) {
                    // Popup/sidepanel without a list: stay on the saved record and
                    // let the opener's (sub)list pick up the change.
                    this.refreshParentSubformList();
                    this.setDirty(false);
                } else {
                    // Opened from a subform list: refresh that list now, so the
                    // change shows up without having to close this popup first.
                    this.refreshParentSubformList();

                    // For existing records, refresh just the changed row (more reliable)
                    // For new records, reload entire list to include the new item
                    if (result.isNew) {
                        // cmaLog.log('saveRecord: new record, id=', result.id, ', calling loadList(true, true)');
                        await this.loadList(true, true);
                        // cmaLog.log('saveRecord: loadList completed, now selecting item with id=', cmaGetRecordId(this.formLayout));
                    } else {
                        // cmaLog.log('saveRecord: existing record, calling refreshRow');
                        await this.refreshRow(cmaGetRecordId(this.formLayout));
                    }
                    // cmaLog.log('saveRecord: list refresh completed');

                    // Mark form as clean since save succeeded
                    this.setDirty(false);

                    // Ensure row is selected in list
                    const selectRecordId = cmaGetRecordId(this.formLayout);
                    // cmaLog.log('saveRecord: selectListItem with id=', selectRecordId);
                    this.selectListItem(selectRecordId);

                    // Debug: Check if item was found in list
                    const foundItem = this.listContent?.querySelector(`[data-id="${selectRecordId}"], a[href*="loadRecord(${selectRecordId})"], a[href*="loadRecord('${selectRecordId}')"]`);
                    // cmaLog.log('saveRecord: item found in list=', !!foundItem, foundItem);
                }

                cmaPerf.end(perfId, { success: true, isNew: result.isNew, recordId: result.id });
                cmaPerf.count('saveRecord.success');
            } else {
                // SAVE FAILED - Log prominently for developer visibility
                const errorMsg = result.error || 'Opslaan mislukt (geen foutmelding van server)';
                cmaLog.error('SAVE FAILED:', errorMsg, {
                    form: this.jsonForm,
                    recordId: cmaGetRecordId(this.formLayout),
                    serverResponse: result,
                    formData: formData
                });

                // Show error to user; server-side validation also names the fields,
                // and a rejected input is the user's to fix, not a fault to log
                const isValidation = result.validation && typeof result.validation === 'object';
                this.showError(errorMsg, isValidation ? { level: 'warning' } : false);
                if (isValidation) {
                    this.markServerValidationErrors(result.validation);
                }
                cmaPerf.end(perfId, { success: false, error: result.error });
                cmaPerf.count('saveRecord.errors');
            }
        } catch (error) {
            // NETWORK/PARSE ERROR - Log prominently
            cmaLog.error('SAVE NETWORK ERROR:', error.message, {
                form: this.jsonForm,
                recordId: cmaGetRecordId(this.formLayout),
                stack: error.stack
            });

            this.showError('Netwerkfout bij opslaan: ' + error.message);
            cmaPerf.end(perfId, { error: error.message });
            cmaPerf.count('saveRecord.networkErrors');
        } finally {
            this.hideLoading();
        }
    }

    /**
     * Cancel changes and reload the current record
     * - If editing existing record: reloads the record
     * - If creating new record: clears the form and returns to empty state
     * - If in popup: closes the popup window
     */
    async cancelChanges() {
        const isCreating = document.body.classList.contains('is-creating');

        // Only ask for confirmation if form has actual changes
        if (this.hasUnsavedChanges()) {
            const changeSummary = this.formatChangeSummary();
            const confirmed = await libConfirm('De wijzigingen ongedaan maken?' + changeSummary, {
                title: 'Wijzigingen ongedaan maken',
                confirmText: 'Ongedaan maken',
                cancelText: 'Annuleren',
                type: 'warning',
                html: true
            });
            if (!confirmed) {
                return;
            }
        }

        // Reset dirty state
        this.setDirty(false);

        // If in popup, close the window
        if (this.isInPopup()) {
            this.closeForm(null, false);  // null recordId, not deleted
            return;
        }

        // Reload the current record to revert changes
        const currentRecordIdForCancel = cmaGetRecordId(this.formLayout);
        if (currentRecordIdForCancel && !isCreating) {
            this.loadRecord(currentRecordIdForCancel);
        } else {
            // Creating new record or no record loaded - return to empty state
            cmaSetRecordId(null, this.formLayout);
            document.body.classList.remove('is-creating');
            document.body.classList.remove('has-record');
            this.updateFormLayoutState({ isCreating: false, hasRecord: false });
            this.hideDetailPanel();
            this.updateUrl();  // Remove ID from URL
        }
    }

    /**
     * Collect form data for submission
     */
    collectFormData() {
        const data = {};

        if (!this.mainForm) return data;

        // Step 1: Collect content blocks and put them into CKEditor containers
        // This must happen BEFORE syncing CKEditor to textareas
        if (typeof blockedit_collect_htmls === 'function') {
            try {
                blockedit_collect_htmls();
                // cmaLog.log('collectFormData: blockedit_collect_htmls completed');
            } catch (e) {
                cmaLog.warn('blockedit_collect_htmls failed:', e);
            }
        }

        // Step 2: Sync CKEditor instances to their textareas
        // This must happen AFTER content blocks are collected
        if (typeof CKEDITOR !== 'undefined') {
            for (const name in CKEDITOR.instances) {
                if (CKEDITOR.instances.hasOwnProperty(name)) {
                    try {
                        CKEDITOR.instances[name].updateElement();
                    } catch (e) {
                        cmaLog.warn('CKEditor updateElement failed for', name, e);
                    }
                }
            }
        }

        // Build changelog before collecting data
        this.buildChangelog();

        // Debug: Check _changelog value after building
        const changelogEl = document.getElementById('_changelog');
        // cmaLog.log('[collectFormData] _changelog after buildChangelog:', changelogEl ? changelogEl.value.length : 'element not found', 'chars');
        // Always log changelog status for debugging Notificatie issue
        // console.info('[collectFormData] _changelog length:', changelogEl ? changelogEl.value.length : 'element not found');

        // Debug: Check if rights-matrix exists and is inside the form
        const rightsMatrix = document.querySelector('.rights-matrix');
        const customRenderer = document.querySelector('.custom-renderer[data-field="group_menu_rights"]');
        // cmaLog.log('[collectFormData] Rights matrix exists:', !!rightsMatrix);
        // cmaLog.log('[collectFormData] Custom renderer exists:', !!customRenderer);
        if (customRenderer) {
            const isInsideForm = this.mainForm.contains(customRenderer);
            // cmaLog.log('[collectFormData] Custom renderer inside mainForm:', isInsideForm);
        }

        // Debug: Count all inputs in rights-matrix before FormData
        const allRightsInputs = document.querySelectorAll('.rights-matrix input');
        // cmaLog.log('[collectFormData] Total rights-matrix inputs in DOM:', allRightsInputs.length);
        if (allRightsInputs.length > 0) {
            const radioInputs = Array.from(allRightsInputs).filter(i => i.type === 'radio');
            const checkboxInputs = Array.from(allRightsInputs).filter(i => i.type === 'checkbox');
            // cmaLog.log('[collectFormData] Radio inputs:', radioInputs.length, ', Checkbox inputs:', checkboxInputs.length);
            // cmaLog.log('[collectFormData] First 3 radio names:', radioInputs.slice(0, 3).map(i => ({ name: i.name, value: i.value, checked: i.checked })));
        }

        // Get all form fields
        const formData = new FormData(this.mainForm);

        // Debug: Log rights-matrix fields from FormData
        const rightsFields = [];
        for (const [name, value] of formData.entries()) {
            if (name.startsWith('group_menu_rights') || name.startsWith('group_report_rights')) {
                rightsFields.push({ name, value });
            }
        }
        if (rightsFields.length > 0) {
            // cmaLog.log('[collectFormData] Found', rightsFields.length, 'rights fields in FormData:', rightsFields.slice(0, 10));
        } else {
            // cmaLog.log('[collectFormData] WARNING: No rights fields found in FormData');
            // Check if they exist in DOM but not in FormData (possibly outside form element)
            if (allRightsInputs.length > 0) {
                // cmaLog.log('[collectFormData] Rights inputs exist in DOM but NOT in FormData - check if they are inside <form>');
                // Verify each input is inside the form
                const insideForm = Array.from(allRightsInputs).filter(i => this.mainForm.contains(i)).length;
                // cmaLog.log('[collectFormData] Rights inputs inside form element:', insideForm, 'of', allRightsInputs.length);
            }
        }

        // Allowed underscore fields (changelog fields that need to be sent)
        const allowedUnderscoreFields = [
            '_changelog', '_changelog_flds', '_changelog_type', '_changelog_email',
            '_changelog_user', '_changelog_form', '_changelog_formname', '_changelog_copy', '_changelog_copy_id',
            '__fully_loaded'
        ];

        for (const [name, value] of formData.entries()) {
            // Skip action fields
            if (name.startsWith('action')) continue;

            // Allow specific underscore fields, skip others
            if (name.startsWith('_') && !allowedUnderscoreFields.includes(name)) continue;

            // Handle array fields (e.g., user_groups[]) - collect multiple values into array
            if (name.endsWith('[]')) {
                if (!data[name]) {
                    data[name] = [];
                }
                data[name].push(value);
            } else {
                data[name] = value;
            }
        }

        // Debug: Log radio group values
        const radioGroups = this.mainForm.querySelectorAll('.radio-group');
        radioGroups.forEach(rg => {
            const fieldName = rg.dataset.field;
            const checkedRadio = rg.querySelector('input[type="radio"]:checked');
            // cmaLog.log('collectFormData: Radio group', fieldName, 'checked value:', checkedRadio ? checkedRadio.value : 'NONE');
            // Ensure radio value is in data
            if (checkedRadio && fieldName && !data[fieldName]) {
                cmaLog.warn('collectFormData: Radio group', fieldName, 'value was missing, adding:', checkedRadio.value);
                data[fieldName] = checkedRadio.value;
            }
        });

        // Handle checkboxes (unchecked ones aren't in FormData)
        // Skip array fields (e.g., user_groups[]) - they're handled by FormData iteration above
        this.mainForm.querySelectorAll('input[type="checkbox"]').forEach(cb => {
            if (!cb.name.startsWith('_') && !cb.name.endsWith('[]')) {
                data[cb.name] = cb.checked ? 'True' : 'False';
            }
        });

        // Explicitly collect inputs from rights-matrix (FormData might miss them if outside form)
        // This ensures rights-matrix access levels and button checkboxes are captured
        const rightsMatrixRadios = document.querySelectorAll('.rights-matrix input[type="radio"]:checked');
        // cmaLog.log('[collectFormData] Found', rightsMatrixRadios.length, 'checked rights-matrix radios');
        rightsMatrixRadios.forEach(radio => {
            if (radio.name && !data[radio.name]) {
                data[radio.name] = radio.value;
                // Log first 10 rights radios for debugging
                if (radio.name.indexOf('group_menu_rights') === 0) {
                    // cmaLog.log('[collectFormData] Rights radio:', radio.name, '=', radio.value);
                }
            }
        });
        const rightsMatrixCheckboxes = document.querySelectorAll('.rights-matrix input[type="checkbox"]');
        // cmaLog.log('[collectFormData] Found', rightsMatrixCheckboxes.length, 'rights-matrix checkboxes');
        rightsMatrixCheckboxes.forEach(cb => {
            if (cb.name && !cb.name.startsWith('_')) {
                // Override any existing value - rights-matrix checkboxes need explicit handling
                data[cb.name] = cb.checked ? 'True' : 'False';
            }
        });

        // Explicitly collect inputs from checklist-inline (group_report_rights uses this class)
        // Same document-level query to capture checkboxes that might be loaded via AJAX
        const checklistInlineInputs = document.querySelectorAll('.checklist-inline input[type="checkbox"]');
        // cmaLog.log('[collectFormData] Found', checklistInlineInputs.length, 'checklist-inline checkboxes');
        checklistInlineInputs.forEach(cb => {
            if (cb.name && !cb.name.startsWith('_') && !cb.name.endsWith('[]')) {
                data[cb.name] = cb.checked ? 'True' : 'False';
                // cmaLog.log('[collectFormData] Checklist-inline checkbox:', cb.name, '=', data[cb.name]);
            }
        });

        // Handle lib-switch web components
        this.mainForm.querySelectorAll('lib-switch[name]').forEach(sw => {
            if (!sw.getAttribute('name').startsWith('_')) {
                data[sw.getAttribute('name')] = sw.checked ? 'True' : 'False';
            }
        });

        // Handle lib-combo web components
        this.mainForm.querySelectorAll('lib-combo[name]').forEach(combo => {
            const comboName = combo.getAttribute('name');
            if (comboName && !comboName.startsWith('_')) {
                // Multi-select combos (checklists) return an array. The save POST is
                // multipart/form-data and the field name has no `[]` suffix, so the
                // array-append path below would post the key repeatedly and PHP $_POST
                // keeps only the LAST value — losing every selection but one. Join to a
                // comma string, matching the chklstall_ format and the server contract
                // (FormDataProvider::saveChecklistFields explode(',', ...)).
                const comboValue = combo.value;
                data[comboName] = Array.isArray(comboValue) ? comboValue.join(',') : comboValue;
            }
        });

        // Handle lib-datepicker / lib-timepicker web components.
        // Their value lives on the component (date as YYYY-MM-DD, time as HH:MM)
        // and is mirrored only into a SHADOW-DOM hidden input, which
        // new FormData(form) cannot reach — so without this the picked date was
        // never sent and the column was saved NULL ("date wordt niet opgeslagen",
        // values silently emptied). Read .value straight off the element so the
        // value always reaches the server (which formats it per driver — see
        // FormDataProvider::formatDateValueForSql).
        this.mainForm.querySelectorAll('lib-datepicker[name], lib-timepicker[name]').forEach(dp => {
            const dpName = dp.getAttribute('name');
            if (dpName && !dpName.startsWith('_')) {
                data[dpName] = (dp.value === null || dp.value === undefined) ? '' : dp.value;
            }
        });

        // Handle CKEditor content
        if (typeof CKEDITOR !== 'undefined') {
            // cmaLog.log('collectFormData: CKEDITOR available, instances:', Object.keys(CKEDITOR.instances));
            for (const name in CKEDITOR.instances) {
                if (CKEDITOR.instances.hasOwnProperty(name)) {
                    const editorData = CKEDITOR.instances[name].getData();
                    // cmaLog.log('collectFormData: CKEditor field', name, 'data length:', editorData.length);
                    data[name] = editorData;
                }
            }
        } else {
            // cmaLog.log('collectFormData: CKEDITOR not available');
            // Check if there are HTML textareas that should have CKEditor
            const htmlTextareas = this.mainForm?.querySelectorAll('textarea[data-allow-html="true"]') || [];
            if (htmlTextareas.length > 0) {
                cmaLog.warn('collectFormData: Found', htmlTextareas.length, 'HTML textareas but CKEDITOR is not available');
                // Fallback: use textarea values directly
                htmlTextareas.forEach(ta => {
                    if (ta.name && ta.value) {
                        // cmaLog.log('collectFormData: Using textarea value for', ta.name);
                        data[ta.name] = ta.value;
                    }
                });
            }
        }

        // Debug: Check if _changelog made it into data - log content as well
        if (data['_changelog']) {
            // cmaLog.log('[collectFormData] _changelog in data:', data['_changelog'].length + ' chars');
            // cmaLog.log('[collectFormData] _changelog CONTENT:', data['_changelog']);
        } else {
            // cmaLog.log('[collectFormData] _changelog: NOT FOUND');
        }

        // Debug: Final count of rights fields in data object
        const finalRightsKeys = Object.keys(data).filter(k => k.startsWith('group_menu_rights') || k.startsWith('group_report_rights'));
        // cmaLog.log('[collectFormData] FINAL rights fields in data:', finalRightsKeys.length);
        if (finalRightsKeys.length > 0) {
            // cmaLog.log('[collectFormData] First 5 rights fields:', finalRightsKeys.slice(0, 5).map(k => ({ key: k, value: data[k] })));
        }

        return data;
    }

    /**
     * Build changelog for tracking changes
     * Based on formval.js implementation
     */
    buildChangelog() {
        if (!this.mainForm) {
            // cmaLog.log('[buildChangelog] mainForm is null, exiting');
            return false;
        }

        // Initialize changelog elements
        const frm_changelog = document.getElementById('_changelog');
        const frm_changelog_flds = document.getElementById('_changelog_flds');
        const frm_changelog_type = document.getElementById('_changelog_type');
        const frm_action = document.getElementById('actie') || document.getElementById('action');

        if (!frm_changelog) {
            cmaLog.warn('[buildChangelog] _changelog element not found, exiting');
            return false;
        }
        // cmaLog.log('[buildChangelog] started, isAdd:', !cmaGetRecordId(this.formLayout), 'form elements:', this.mainForm.elements.length);

        // Set changelog type
        const isAdd = !cmaGetRecordId(this.formLayout);
        if (frm_changelog_type) {
            frm_changelog_type.value = isAdd ? 'add' : 'edit';
        }

        // Show all fields for add mode
        const bShowAll = frm_changelog && frm_changelog_type && frm_changelog_type.value === 'add';

        // Clear changelog
        frm_changelog.value = '';
        if (frm_changelog_flds) frm_changelog_flds.value = '';

        let blnRetval = false;

        // Track processed array fields to avoid duplicates in changelog_flds
        const processedArrayFields = new Set();

        // Iterate through all form elements
        for (let tel = 0; tel < this.mainForm.elements.length; tel++) {
            const objfield = this.mainForm.elements[tel];

            if (objfield.name) {
                // Skip certain field types
                if (objfield.name.substr(0, 10) === '_changelog' ||
                    objfield.name.substr(objfield.name.length - 7) === '__label' ||
                    objfield.name.substr(objfield.name.length - 6) === '_width' ||
                    objfield.name.substr(objfield.name.length - 7) === '_height' ||
                    objfield.name.substr(objfield.name.length - 5) === '_path' ||
                    objfield.name.substr(objfield.name.length - 11) === '_resizetype' ||
                    objfield.name.substr(objfield.name.length - 13) === '_resizeheight' ||
                    objfield.name.substr(objfield.name.length - 12) === '_resizewidth' ||
                    objfield.name.substr(0, 10) === 'blockedit_' ||
                    objfield.name.substr(0, 5) === '_old_') {
                    continue;
                }

                if (objfield.type === 'text' || objfield.type === 'file' || objfield.type === 'password' || objfield.type === 'textarea' || objfield.type === 'hidden') {
                    // Use data-original-value (captured after AJAX load) for comparison,
                    // fall back to empty string for AJAX forms (defaultValue is unreliable)
                    const originalValue = objfield.dataset.originalValue ?? objfield.defaultValue ?? '';
                    // Debug first few fields
                    if (tel < 5) {
                        // cmaLog.log('[buildChangelog] field:', objfield.name, 'type:', objfield.type, 'current:', objfield.value.substring(0, 30), 'original:', String(originalValue).substring(0, 30), 'hasDataOrig:', !!objfield.dataset.originalValue, 'bShowAll:', bShowAll);
                    }
                    if (objfield.value !== originalValue || bShowAll) {
                        // Trim values - use data-original-value for AJAX-loaded forms
                        const trimmedValue = this.specTrim(objfield.value);
                        const trimmedDefault = this.specTrim(objfield.dataset.originalValue ?? objfield.defaultValue ?? '');

                        const sOld = this.specCharReplace(trimmedDefault);
                        const sNew = trimmedValue;

                        // For ADD mode (bShowAll), only include fields that have a value
                        // For EDIT mode, include if value changed (even if now empty)
                        const hasNewValue = sNew !== '' && sNew !== null && sNew !== undefined;
                        const valueChanged = sNew !== sOld;

                        if (objfield.name && (valueChanged || (bShowAll && hasNewValue))) {
                            // cmaLog.log('[buildChangelog] CHANGE detected:', objfield.name, 'from:', String(sOld).substring(0, 30), 'to:', String(sNew).substring(0, 30));
                            // console.info('[buildChangelog] CHANGE:', objfield.name, 'old:', String(sOld).substring(0, 50), 'new:', String(sNew).substring(0, 50));
                            this.formChangeAdd(objfield, sOld, sNew, frm_changelog, frm_changelog_flds, frm_changelog_type, frm_action);
                            blnRetval = true;
                        }
                    }
                } else if (objfield.type === 'select-one' || objfield.type === 'select' || objfield.type === 'select-multiple') {
                    let sNewSel = '';
                    let sOldSel = '';

                    for (let opt = 0; opt < objfield.options.length; opt++) {
                        if (objfield.options[opt].defaultSelected) {
                            sOldSel = (sOldSel === '' ? '' : sOldSel + ';') + objfield.options[opt].text;
                        }
                        if (objfield.options[opt].selected) {
                            sNewSel = (sNewSel === '' ? '' : sNewSel + ';') + objfield.options[opt].text;
                        }
                    }

                    if ((sOldSel !== sNewSel) || bShowAll) {
                        this.formChangeAdd(objfield, sOldSel, sNewSel, frm_changelog, frm_changelog_flds, frm_changelog_type, frm_action);
                        blnRetval = true;
                    }
                } else if (objfield.type === 'checkbox' || objfield.type === 'radio') {
                    // For array fields (checkboxes with name ending in []), only add once to changelog_flds
                    const isArrayField = objfield.name.endsWith('[]');
                    if (isArrayField && processedArrayFields.has(objfield.name)) {
                        continue; // Skip - already processed this array field
                    }

                    // Check data-default attribute first
                    const sAttrValue = objfield.getAttribute('data-default');
                    let bDefaultValue;
                    if (sAttrValue !== null && sAttrValue !== '') {
                        bDefaultValue = (sAttrValue === 'checked');
                    } else {
                        bDefaultValue = objfield.defaultChecked;
                    }

                    if ((objfield.checked !== bDefaultValue) || bShowAll) {
                        this.formChangeAdd(objfield, bDefaultValue ? 'Aan' : 'Uit', objfield.checked ? 'Aan' : 'Uit', frm_changelog, frm_changelog_flds, frm_changelog_type, frm_action);
                        blnRetval = true;
                        if (isArrayField) {
                            processedArrayFields.add(objfield.name);
                        }
                    }
                }
            }
        }

        // Handle lib-switch web components (not in form.elements collection)
        this.mainForm.querySelectorAll('lib-switch[name]').forEach(sw => {
            const name = sw.getAttribute('name');
            if (name && !name.startsWith('_')) {
                const sAttrValue = sw.getAttribute('data-default');
                let bDefaultValue = false;
                if (sAttrValue !== null && sAttrValue !== '') {
                    bDefaultValue = (sAttrValue.toLowerCase() === 'true' || sAttrValue === '1');
                }

                if ((sw.checked !== bDefaultValue) || bShowAll) {
                    // Create a mock field object for formChangeAdd
                    const mockField = { name: name };
                    this.formChangeAdd(mockField, bDefaultValue ? 'Aan' : 'Uit', sw.checked ? 'Aan' : 'Uit', frm_changelog, frm_changelog_flds, frm_changelog_type, frm_action);
                    blnRetval = true;
                }
            }
        });

        // Value components (CMA_VALUE_COMPONENTS): lib-combo is not in form.elements,
        // and the pickers / radio group report a type ('date', 'time', none) the loop
        // above has no branch for. Without this a changed dropdown never reached
        // _changelog / _changelog_flds, so afterpost logic that checks "was field X
        // changed" missed it.
        this.mainForm.querySelectorAll(CMA_VALUE_COMPONENTS).forEach(field => {
            const name = field.getAttribute('name');
            if (!name || name.startsWith('_')) return;
            const sOldValue = field.dataset.originalValue ?? '';
            const sNewValue = this.componentFieldValue(field);
            if (sNewValue !== sOldValue || (bShowAll && sNewValue !== '')) {
                const sOld = sOldValue === '' ? '' : (field.dataset.originalLabel || sOldValue);
                const sNew = sNewValue === '' ? '' : this.componentFieldLabel(field);
                this.formChangeAdd({ name: name }, sOld, sNew, frm_changelog, frm_changelog_flds, frm_changelog_type, frm_action);
                blnRetval = true;
            }
        });

        // Close changelog table
        if (frm_changelog && frm_changelog.value !== '') {
            frm_changelog.value = frm_changelog.value + '\r\n</table>';
        }

        // Debug: Log changelog result
        // cmaLog.log('[buildChangelog] result:', blnRetval ? 'changes detected' : 'no changes', 'changelog length:', frm_changelog ? frm_changelog.value.length : 0);
        // Always log for debugging Notificatie issue
        // console.info('[buildChangelog] result:', blnRetval ? 'changes detected' : 'no changes', 'changelog length:', frm_changelog ? frm_changelog.value.length : 0, 'fields processed:', this.mainForm ? this.mainForm.elements.length : 0);

        return blnRetval;
    }

    /**
     * Add entry to changelog
     */
    formChangeAdd(oFld, sOld, sNew, frm_changelog, frm_changelog_flds, frm_changelog_type, frm_action) {
        if (!frm_changelog) return;

        const blnChange = frm_changelog_type && (frm_changelog_type.value === 'edit') && (!frm_action || frm_action.value !== 'delete');
        const thstyle = 'style="font-weight:normal;background-color:#002350;color:white;text-align:left"';

        // Initialize table header if empty
        if (frm_changelog.value === '') {
            let sHead = '<table cellspacing="0" cellpadding="3"><tr><th ' + thstyle + '>Veld</th>';
            if (blnChange) {
                sHead += '<th ' + thstyle + '>was</th><th ' + thstyle + '>gewijzigd in</th></tr>';
            } else {
                sHead += '<th ' + thstyle + '>Inhoud</th></tr>';
            }
            frm_changelog.value = sHead;
        }

        // Try to find matching label
        let sFld;
        const labelField = this.mainForm.elements[oFld.name + '__label'];
        if (labelField) {
            sFld = labelField.value;
        } else {
            sFld = oFld.name;
        }

        // Build table row
        let sLine = '\r\n<TR id="' + sFld + '" vAlign="Top"><TD style="border-bottom:1px solid #003366;border-left:1px solid #003366">' + sFld + '</TD>';
        if (blnChange) {
            sLine += '<TD style="border-bottom:1px solid #003366">' + sOld + '&nbsp;</TD>';
        }
        sLine += '<TD style="border-bottom:1px solid #003366;border-right:1px solid #003366">' + sNew + '&nbsp;</TD></TR>';

        frm_changelog.value = frm_changelog.value + sLine;

        // Add to comma-delimited list of changed fields
        if (frm_changelog_flds) {
            frm_changelog_flds.value = (frm_changelog_flds.value !== '' ? frm_changelog_flds.value + ',' : '') + oFld.name;
        }
    }

    /**
     * Trim whitespace, newlines from start and end
     */
    specTrim(strValue) {
        if (!strValue) return '';
        // Trim end
        while (strValue.length > 0 && (strValue.charCodeAt(strValue.length - 1) === 32 || strValue.charCodeAt(strValue.length - 1) === 10 || strValue.charCodeAt(strValue.length - 1) === 13)) {
            strValue = strValue.substr(0, strValue.length - 1);
        }
        // Trim start
        while (strValue.length > 0 && (strValue.charCodeAt(0) === 32 || strValue.charCodeAt(0) === 10 || strValue.charCodeAt(0) === 13)) {
            strValue = strValue.substr(1, strValue.length - 1);
        }
        return strValue;
    }

    /**
     * Replace special characters (Greek letters)
     */
    specCharReplace(stext) {
        if (!stext) return '';
        stext = stext.split('&#916;').join(String.fromCharCode(916));
        stext = stext.split('&#969;').join(String.fromCharCode(969));
        return stext;
    }

    /**
     * Validate form
     */
    validateForm() {
        if (!this.mainForm) return true;

        let isValid = true;
        const missingFields = [];

        // Clear previous validation states
        this.mainForm.querySelectorAll('.invalid').forEach(el => {
            el.classList.remove('invalid');
        });
        this.mainForm.querySelectorAll('.validation-error').forEach(el => {
            el.remove();
        });

        // Check required fields
        this.mainForm.querySelectorAll('[data-required="true"]').forEach(field => {
            let value = field.value;
            const fieldType = field.dataset.type || field.type;

            // Handle checkboxes
            if (field.type === 'checkbox') {
                value = field.checked ? 'checked' : '';
            }

            // Handle radio groups: <lib-radio-group> exposes its value as a
            // property; legacy markup wraps <input type="radio"> children.
            if (fieldType === 'radiogroup') {
                if (field.tagName === 'LIB-RADIO-GROUP') {
                    value = field.value;
                } else {
                    const checkedRadio = field.querySelector('input[type="radio"]:checked');
                    value = checkedRadio ? checkedRadio.value : '';
                }
            }

            // Handle lib-combo
            if (field.tagName === 'LIB-COMBO') {
                value = field.value;
            }

            if (!value || value === '') {
                field.classList.add('invalid');
                isValid = false;
                // Get field label
                const fieldName = this.getFieldLabel(field);
                if (fieldName) {
                    missingFields.push(fieldName);
                }
            }
        });

        // Format validation via formval_nl.js (email, postcode, telefoon, url, etc.)
        const formatErrors = [];
        if (typeof form_valid_field === 'function') {
            this.mainForm.querySelectorAll('[data-validation-type]').forEach(field => {
                if (!field.value || field.value === '') return; // skip empty (required check above handles that)
                // Clear previous error state
                field.setAttribute('data-error', '');
                field.setAttribute('data-error-short', '');
                if (!form_valid_field(field)) {
                    const errorMsg = field.getAttribute('data-error-short');
                    if (errorMsg) {
                        field.classList.add('invalid');
                        const fieldName = this.getFieldLabel(field);
                        formatErrors.push(fieldName ? fieldName + ': ' + errorMsg : errorMsg);
                    }
                    isValid = false;
                }
            });
        }

        if (!isValid) {
            const parts = [];
            if (missingFields.length > 0) {
                parts.push('Vul alle verplichte velden in: ' + missingFields.join(', '));
            }
            if (formatErrors.length > 0) {
                parts.push(formatErrors.join(', '));
            }
            this.showError(parts.join('. ') || 'Vul alle verplichte velden in', { level: 'warning' });
            // Take the user to the first problem (old formval_nl focused it), opening
            // a collapsed group box if it sits in one
            const first = this.mainForm.querySelector('.invalid');
            if (first) this.focusInvalidField(first);
        }

        return isValid;
    }

    /**
     * Open the group box around an invalid field, focus and scroll to it.
     */
    focusInvalidField(field) {
        try {
            const row = field.closest('tr[data-group-row]');
            if (row) {
                const groupbox = document.querySelector(`cma-groupbox[group-id="${row.dataset.groupRow}"]`);
                if (groupbox && !groupbox.isOpen && typeof groupbox.open === 'function') groupbox.open(false);
            }
        } catch (e) { /* no group boxes */ }
        const target = field.matches('input, textarea, select') ? field
            : (field.querySelector('input, textarea, select') || field);
        if (typeof target.focus === 'function') target.focus();
        if (typeof field.scrollIntoView === 'function') field.scrollIntoView({ block: 'center' });
    }

    /**
     * Expand groupboxes that contain empty required fields.
     *
     * Called in add mode so every field that still needs attention is visible in
     * one glance, whatever the user last collapsed. The opening is deliberately
     * not persisted: it is a property of this empty record, not a preference, so
     * the stored open/closed state survives untouched for the next record.
     */
    expandGroupboxesWithRequiredFields() {
        if (!this.mainForm) return;

        const requiredFields = this.mainForm.querySelectorAll('[data-required="true"]');
        const expandedGroups = new Set();

        requiredFields.forEach(field => {
            // Check if field is empty
            const value = field.value || '';
            if (value !== '') return;

            // Find the parent row with group info
            const parentRow = field.closest('tr[id^="_g"]');
            if (!parentRow) return;

            const match = parentRow.id.match(/^_g(\d+)_/);
            if (!match) return;

            const groupId = match[1];
            if (expandedGroups.has(groupId)) return;

            // Find the groupbox and open it if collapsed
            const groupbox = document.querySelector(`cma-groupbox[group-id="${groupId}"]`);
            if (groupbox && !groupbox.isOpen) {
                groupbox.open(false);
                expandedGroups.add(groupId);
            }
        });
    }

    /**
     * Ensure all required fields are visible and editable in Add mode.
     * Auto-fixes hidden/readonly required fields instead of blocking.
     */
    validateRequiredFieldsAccessible() {
        if (!this.mainForm) return;

        const requiredFields = this.mainForm.querySelectorAll('[data-required="true"]');

        // Get parent field info - if we have parentID and parentField, that field will be auto-filled
        const parentField = this.parentField || '';
        const parentID = this.parentID || '';
        const hasParentContext = parentField && parentID;
        const fixed = [];

        requiredFields.forEach(field => {
            const fieldName = field.name || field.id || 'unknown';
            const fieldLabel = this.getFieldLabel(field) || fieldName;

            // Check if this is the parent field that will be auto-filled
            const isParentField = hasParentContext && fieldName.toLowerCase() === parentField.toLowerCase();
            if (isParentField) return;

            // Auto-show hidden required fields
            const isHidden = this.isFieldHidden(field);
            if (isHidden) {
                // Make the field and its parent row visible
                const parentRow = field.closest('tr, .form-group, .field-row, .control-group');
                if (parentRow && window.getComputedStyle(parentRow).display === 'none') {
                    parentRow.style.display = '';
                }
                if (field.type === 'hidden') {
                    // Cannot auto-fix type=hidden - log warning
                    cmaLog.warn('validateRequiredFieldsAccessible: required field is type=hidden:', fieldName);
                } else {
                    field.style.display = '';
                    field.style.visibility = '';
                    fixed.push(fieldLabel);
                }
            }

            // Auto-fix readonly/disabled required fields for add mode
            const isReadonly = field.hasAttribute('readonly') || field.readOnly;
            const isDisabled = field.hasAttribute('disabled') || field.disabled;

            if (isReadonly || isDisabled) {
                field.removeAttribute('readonly');
                field.readOnly = false;
                field.removeAttribute('disabled');
                field.disabled = false;
                if (!fixed.includes(fieldLabel)) {
                    fixed.push(fieldLabel);
                }
            }
        });

        if (fixed.length > 0) {
            // cmaLog.log('validateRequiredFieldsAccessible: auto-fixed fields:', fixed.join(', '));
        }

        return true;
    }

    /**
     * Check if a field is hidden (not visible to the user)
     * Checks the field itself and its parent row/container
     */
    isFieldHidden(field) {
        // Check if field itself is hidden
        if (field.type === 'hidden') {
            // Hidden inputs are expected - but if they're required, that's a problem
            // unless they have a value set programmatically (like parent field)
            // Check if it's a parent field that gets set automatically
            if (field.dataset.parentField === 'true' || field.name === this.parentField) {
                return false; // Parent fields are set automatically, not a problem
            }
            return true;
        }

        // FIRST: Check if inside a collapsed groupbox - fields in collapsed groups are still accessible
        // The user can expand the groupbox to fill in the field
        // We need to check this BEFORE checking parent row visibility because
        // rows inside collapsed groupboxes have display:none
        const parentRow = field.closest('tr[id^="_g"]');
        if (parentRow && parentRow.id) {
            // Row id format is _g{groupId}_{rowNum} - extract groupId
            const match = parentRow.id.match(/^_g(\d+)_/);
            if (match) {
                const groupId = match[1];
                const groupbox = document.querySelector(`cma-groupbox[group-id="${groupId}"]`);
                if (groupbox) {
                    // Check if groupbox itself is visible (not display:none)
                    const groupboxStyle = window.getComputedStyle(groupbox);
                    if (groupboxStyle.display !== 'none') {
                        // Groupbox is visible (even if collapsed), field is accessible
                        return false;
                    }
                }
            }
        }

        const style = window.getComputedStyle(field);
        if (style.display === 'none' || style.visibility === 'hidden') {
            // lib-combo uses Shadow DOM - check host element visibility
            if (field.tagName === 'LIB-COMBO') {
                const comboStyle = window.getComputedStyle(field);
                if (comboStyle.display !== 'none' && comboStyle.visibility !== 'hidden') {
                    return false;
                }
            }
            return true;
        }

        // Check parent row (table row or form-group)
        // This catches truly hidden fields (not inside a groupbox)
        const anyParentRow = field.closest('tr, .form-group, .field-row, .control-group');
        if (anyParentRow) {
            const parentStyle = window.getComputedStyle(anyParentRow);
            if (parentStyle.display === 'none' || parentStyle.visibility === 'hidden') {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the label for a field element
     */
    getFieldLabel(field) {
        // Try data-label attribute first
        if (field.dataset.label) {
            return field.dataset.label;
        }
        // Try associated label element
        const id = field.id || field.name;
        if (id) {
            const label = this.mainForm.querySelector(`label[for="${id}"]`);
            if (label) {
                return label.textContent.replace(/[*:]/g, '').trim();
            }
        }
        // Try parent form-group label
        const formGroup = field.closest('.form-group, .control-group, .field-row');
        if (formGroup) {
            const label = formGroup.querySelector('label');
            if (label) {
                return label.textContent.replace(/[*:]/g, '').trim();
            }
        }
        // Fallback to field name or placeholder
        return field.placeholder || field.name || null;
    }

    /**
     * Delete record
     */
    async deleteRecord() {
        this.verifyIdentity('deleteRecord');
        if (!cmaGetRecordId(this.formLayout)) {
            this.showTopNotification('Er staat geen opgeslagen record open, dus er is niets verwijderd.', 'info');
            return;
        }

        const confirmed = await libConfirm('Wil je dit record verwijderen?', {
            title: 'Verwijderen',
            confirmText: 'Verwijderen',
            cancelText: 'Annuleren',
            type: 'danger'
        });

        if (!confirmed) {
            return;
        }

        this.showLoading();
        // Field values as they were, for the afterPostUrl (the form is cleared below)
        const afterPostSnapshot = (this.afterPostUrl && this.mainForm) ? this.afterPostFormData() : null;

        try {
            const response = await fetch(`/cma/form_api.php?action=delete&${this.getFormParam()}&id=${cmaGetRecordId(this.formLayout)}`);
            // Body één keer als tekst lezen: bij een HTTP-fout of ongeldige JSON willen we
            // zien WAT de server stuurde, niet alleen dat het misging.
            const text = await response.text();
            const begin = text.trim().replace(/\s+/g, ' ').substring(0, 150);
            if (!response.ok) {
                throw new Error(`HTTP ${response.status} ${response.statusText}${begin ? ': "' + begin + '"' : ''}`);
            }
            let result;
            try {
                result = JSON.parse(text);
            } catch (parseError) {
                throw new Error(`geen geldige JSON van de server: "${begin}"`);
            }

            if (result.success) {
                // Het record is weg. Gaat hierna iets mis in het bijwerken van het scherm,
                // dan mag de melding niet suggereren dat het verwijderen zelf mislukte.
                try {
                    this._dataChanged = true;
                    // Invalidate combo caches — a deleted row may have been an
                    // option in some other form's combo. See saveRecord for the
                    // matching call.
                    if (typeof cmaComboCache.clear === 'function') {
                        cmaComboCache.clear();
                    }
                    const deletedRecordId = cmaGetRecordId(this.formLayout);
                    if (this.afterPostUrl) {
                        await this.executeAfterPost(deletedRecordId, 'delete', afterPostSnapshot);
                    }
                    cmaSetRecordId(null, this.formLayout);
                    this.setDirty(false);  // Clear dirty state before closing

                    // Clear last record ID to prevent loading deleted record on next list reload
                    this.clearLastRecordId();

                    // If in popup, close and refresh parent
                    if (this.isInPopup()) {
                        this.closeForm(deletedRecordId, true);  // Pass deleted=true
                        return;
                    }

                    // Not in popup - update local UI
                    cmaSetRecordId(null, this.formLayout);  // Clear record ID
                    this.clearForm();  // Clear form fields to avoid stale data
                    this.hideDetailPanel();
                    this.updateUrl();  // Remove ID from URL
                    document.body.classList.remove('is-creating');  // Ensure creating state is cleared
                    this.updateFormLayoutState({ isCreating: false, hasRecord: false });
                    this.showSuccess(result.message || 'Record verwijderd');
                    this.showWarnings(result.warnings);

                    // Remove deleted row from list (preserves search/filter state)
                    // cmaLog.log('deleteRecord: removing row from list for id', deletedRecordId);
                    this.removeRowFromList(deletedRecordId);
                } catch (uiError) {
                    cmaLog.error('Delete: record removed, UI update failed:', uiError);
                    this.showError('Record is verwijderd, maar het scherm bijwerken mislukte: ' + uiError.message,
                        { details: uiError.stack || '' });
                }
            } else {
                this.showError(result.error || 'Verwijderen mislukt');
            }
        } catch (error) {
            cmaLog.error('Delete error:', error);
            const netwerk = error instanceof TypeError && /fetch|network/i.test(error.message);
            this.showError((netwerk ? 'Netwerkfout bij verwijderen: ' : 'Verwijderen mislukt: ') + error.message,
                { details: error.stack || '' });
        } finally {
            this.hideLoading();
        }
    }

    /**
     * Copy record (load as new)
     */
    copyRecord() {
        this.verifyIdentity('copyRecord');
        if (!cmaGetRecordId(this.formLayout)) {
            this.showTopNotification('Er staat geen opgeslagen record open, dus er is niets gekopieerd.', 'info');
            return;
        }

        // Keep data but clear ID - this creates a new record with copied data
        cmaSetRecordId(null, this.formLayout);

        // Clear ID and GUID fields to prevent duplicate key errors
        const fieldsToEmpty = ['ID', 'GUID', 'guid', 'Guid', 'guid2', 'Guid2', 'GUID2', 'UniqueID', 'uniqueid', 'UUID', 'uuid'];
        fieldsToEmpty.forEach(name => {
            const field = this.mainForm?.querySelector(`[name="${name}"]`);
            if (field) {
                field.value = '';
            }
        });

        document.body.classList.remove('has-record');
        document.body.classList.add('is-creating');
        this.setDirty(true);
    }

    /**
     * Preview record
     */
    previewRecord() {
        const currentRecordIdForPreview = cmaGetRecordId(this.formLayout);
        if (!currentRecordIdForPreview || !this.config.previewUrl) return;

        let url = this.config.previewUrl;
        url = url.replace(/\[ID\]/gi, currentRecordIdForPreview);

        // Generic placeholder substitution — every `[fieldname]` left
        // in the template is looked up as the value of an input with
        // that name attribute.  Previously this method had hardcoded
        // branches for `[code]` and `[guid]` only, so adding `[slug]`
        // (and any future field) needed a code change here.  Now any
        // field a form exposes is usable in the previewUrl template.
        const placeholders = url.match(/\[[a-z_][a-z0-9_]*\]/gi) || [];
        for (const ph of placeholders) {
            const name = ph.slice(1, -1);
            const field = this.mainForm.querySelector('[name="' + name + '"]');
            if (field) {
                url = url.split(ph).join(encodeURIComponent(field.value || ''));
            }
        }

        window.open(url, '_blank');
    }

    /**
     * Update extra button URLs with placeholders replaced by actual record IDs
     * Called after loading a record to enable buttons that require a record ID
     * Uses data attributes on .form-layout for ID/GUID values (data-driven approach)
     */
    updateExtraButtonUrls() {
        const extraButtons = document.querySelectorAll('.extra-button');

        // Get values from .form-layout data attributes (data-driven, no globals)
        const formLayout = document.querySelector('.form-layout');
        const recordId = formLayout?.dataset.recordId || cmaGetRecordId(this.formLayout) || '';
        const recordGuid = formLayout?.dataset.recordGuid || '';
        const recordGuid2 = formLayout?.dataset.recordGuid2 || '';

        extraButtons.forEach(btn => {
            const link = btn.querySelector('a[data-url-template]');
            if (!link) return;

            let url = link.dataset.urlTemplate || '';

            // Replace [id] placeholder
            if (recordId) {
                url = url.replace(/\[id\]/gi, recordId);
            }

            // Replace [guid] placeholder
            if (recordGuid) {
                url = url.replace(/\[guid\]/gi, recordGuid);
            }

            // Replace [guid2] placeholder
            if (recordGuid2) {
                url = url.replace(/\[guid2\]/gi, recordGuid2);
            }

            // Replace [domein] placeholder with the current host — hostname AND
            // port (window.location.host), so links keep working on a non-standard
            // port (e.g. a dev site on :8090). On ports 80/443 host === hostname.
            url = url.replace(/\[domein\]/gi, window.location.host);

            // [omgeving]: test / acceptatie / www from the environment (old toolbar.inc)
            if (/\[omgeving\]/i.test(url)) {
                const env = { T: 'test', A: 'acceptatie', P: 'www' }[(this.config.environment || 'P').toUpperCase()] || 'www';
                url = url.replace(/\[omgeving\]/gi, env);
            }

            // Generic field-based substitution — any remaining `[fieldname]`
            // placeholder is looked up as the value of a form input with
            // that name attribute. Lets a URL template reference e.g.
            // [slug] without needing a hardcoded branch here. Matches the
            // pattern used by previewRecord() above.
            if (this.mainForm) {
                const placeholders = url.match(/\[[a-z_][a-z0-9_]*\]/gi) || [];
                for (const ph of placeholders) {
                    const name = ph.slice(1, -1);
                    const field = this.mainForm.querySelector('[name="' + name + '"]');
                    if (field) {
                        url = url.split(ph).join(encodeURIComponent(field.value || ''));
                    }
                }
            }

            // Match protocol to current page (avoid https on localhost/IP)
            if (window.location.protocol === 'http:') {
                url = url.replace(/^https:\/\//i, 'http://');
            }

            // Update the data-url attribute with resolved URL
            link.dataset.url = url;
        });
    }

    /**
     * Reset extra button URLs to their templates (when clearing record)
     * Also clears the data attributes on .form-layout
     */
    resetExtraButtonUrls() {
        const extraButtons = document.querySelectorAll('.extra-button');

        extraButtons.forEach(btn => {
            const link = btn.querySelector('a[data-url-template]');
            if (!link) return;

            // Reset to template URL
            link.dataset.url = link.dataset.urlTemplate || '';
        });

        // Clear data attributes on .form-layout
        const formLayout = document.querySelector('.form-layout');
        if (formLayout) {
            delete formLayout.dataset.recordId;
            delete formLayout.dataset.recordGuid;
            delete formLayout.dataset.recordGuid2;
        }
    }

    /**
     * Handle extra toolbar button click
     */
    handleExtraButtonClick(url, title, openInNewWindow) {
        if (!url) return;

        // Record, guid en guid2 van dít formulier. Hier stond een tweede lezing als
        // "fallback" via cmaGetRecordId(), maar die haalt exact hetzelfde attribuut
        // van hetzelfde element — dubbel werk dat sinds de helper een ontbrekend
        // element afkeurt ook nog kon gooien. Eén lezing, en die faalt niet stil.
        const formLayout = this.formLayout || document.querySelector('.form-layout');
        const id = formLayout ? (formLayout.dataset.recordId || '') : '';
        const recordGuid = formLayout ? (formLayout.dataset.recordGuid || '') : '';
        const recordGuid2 = formLayout ? (formLayout.dataset.recordGuid2 || '') : '';

        // Try to resolve placeholders using current record data
        if (/\[(id|guid|guid2)\]/i.test(url)) {

            if (!id) {
                this.showError('Selecteer eerst een record', { level: 'warning' });
                return;
            }

            // Replace placeholders
            url = url.replace(/\[id\]/gi, id);
            url = url.replace(/\[guid\]/gi, recordGuid);
            url = url.replace(/\[guid2\]/gi, recordGuid2);
        }

        // Replace [domein] placeholder with the current host — hostname AND port
        // (window.location.host), so links keep working on a non-standard port
        // (e.g. a dev site on :8090). On ports 80/443 host === hostname.
        url = url.replace(/\[domein\]/gi, window.location.host);

        // A variable that never got a value must not travel: while adding a
        // record the CSS already disables these buttons, but pointer-events is
        // no guarantee (keyboard, programmatic click), and opening
        // "…?email=[Email]" hands a literal placeholder to the target page.
        // (javascript:-knoppen niet: daar is [x] gewoon arraysyntax.)
        const onopgelost = url.startsWith('javascript:') ? null : url.match(/\[[a-z_][a-z0-9_]*\]/i);
        if (onopgelost) {
            this.showError('Deze knop gebruikt ' + onopgelost[0] + ' en werkt pas als het record is opgeslagen', { level: 'warning' });
            return;
        }

        // Match protocol to current page (avoid https on localhost/IP)
        if (window.location.protocol === 'http:') {
            url = url.replace(/^https:\/\//i, 'http://');
        }

        // Handle javascript: URLs - execute as code
        if (url.startsWith('javascript:')) {
            try {
                const code = url.substring(11); // Remove 'javascript:' prefix
                // cmaLog.log('handleExtraButtonClick: executing JS:', code);
                // Create function with recordId in scope
                const fn = new Function('recordId', 'guid', 'guid2', code);
                fn(id, recordGuid, recordGuid2);
            } catch (e) {
                cmaLog.error('handleExtraButtonClick JS error:', e);
                window.CmaErrorHandler?.report('script', 'Knop (javascript:): ' + e.message, { stack: e.stack || '', code: url.slice(0, 500) });
                this.showError('Fout bij uitvoeren actie: ' + e.message);
            }
            return;
        }

        // Open URL in new tab, or in the panel/window the user prefers. Hier stond
        // lib_OpenWindowCentered: dat is altijd een venster, ook voor wie in zijn
        // voorkeuren het zijpaneel heeft gekozen. lib_OpenPanel kiest tussen die twee.
        if (openInNewWindow) {
            window.open(url, '_blank');
        } else {
            lib_OpenPanel(url, 'extra_action', 900, 700, title || 'Extra');
        }
    }

    // =========================================================================
    // Subform Operations
    // =========================================================================

    /**
     * Get or create a subform pane element
     * Creates the pane div structure on demand if it doesn't exist
     * @param {number} index - Tab index
     * @param {string} subformId - Subform ID from tab data attribute
     * @returns {HTMLElement} The pane element
     */
    getOrCreateSubformPane(index, subformId) {
        let pane = document.getElementById('subform' + index);
        if (!pane) {
            const container = document.getElementById('subformContent');
            if (!container) return null;

            pane = document.createElement('div');
            pane.className = 'tab-pane';
            pane.id = 'subform' + index;
            pane.dataset.subformId = subformId;
            pane.style.display = 'none';

            const toolbar = document.createElement('div');
            toolbar.className = 'toolbar';
            toolbar.id = 'subformToolbar' + index;
            pane.appendChild(toolbar);

            const list = document.createElement('div');
            list.className = 'subform-list';
            list.id = 'subformList' + index;
            pane.appendChild(list);

            container.appendChild(pane);
        }
        return pane;
    }

    /**
     * Update subform tab count badge
     * @param {number} index - Tab index
     * @param {number|string} count - Count to display (or '!' for error, '?' for unknown)
     */
    setSubformCount(index, count) {
        const tabsComponent = document.getElementById('subformTabs');
        if (tabsComponent && typeof tabsComponent.setCount === 'function') {
            tabsComponent.setCount(index, count);
        }
    }

    /**
     * Get the name/label of a subform tab by index
     * @param {number} index - Tab index
     * @returns {string} Tab name or fallback like "Subform 3"
     */
    getSubformName(index) {
        const tabsComponent = document.getElementById('subformTabs');
        if (tabsComponent) {
            const tabs = tabsComponent.tabs;
            if (tabs && tabs[index]) {
                return tabs[index].label || tabs[index].id || `Subform ${index + 1}`;
            }
        }
        return `Subform ${index + 1}`;
    }

    /**
     * Log a subform error with styled console output
     * @param {number} index - Tab index
     * @param {string} errorHtml - Error message (may contain HTML)
     */
    logSubformError(index, errorHtml) {
        const name = this.getSubformName(index);

        // Extract key info from HTML error message
        let fieldName = '';
        let tableName = '';
        const fieldMatch = errorHtml.match(/<code>([^<]+)<\/code>/);
        if (fieldMatch) fieldName = fieldMatch[1];
        const tableMatch = errorHtml.match(/Tabel:<\/b>\s*<code>([^<]+)<\/code>/i);
        if (tableMatch) tableName = tableMatch[1];

        // Styled console output
        const styles = {
            title: 'color: #d32f2f; font-weight: bold; font-size: var(--font-size);',
            label: 'color: #666; font-weight: normal;',
            value: 'color: #1976d2; font-weight: bold;',
            field: 'color: #d32f2f; font-weight: bold; background: #ffebee; padding: 2px 6px; border-radius: 3px;',
            table: 'color: #7b1fa2; font-weight: bold;'
        };

        if (fieldName && tableName) {
            cmaLog.error(
                '%c⚠ Subform fout: %c%s%c\n  Veld: %c%s%c niet gevonden in tabel %c%s',
                styles.title,
                styles.value, name,
                styles.label,
                styles.field, fieldName,
                styles.label,
                styles.table, tableName
            );
        } else {
            // Fallback: strip HTML tags for plain text output
            const plainError = errorHtml.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
            cmaLog.error(
                '%c⚠ Subform fout: %c%s%c\n  %s',
                styles.title,
                styles.value, name,
                styles.label,
                plainError
            );
        }
    }

    /**
     * Load all subforms for current record - smart loading:
     * 1. Load visible (first) tab immediately
     * 2. Batch load all remaining tabs in a single request
     */
    /**
     * Start het ophalen van de deelformulieren (tab 1 en verder) tegelijk met het record.
     * Tab 0 komt met het record mee (firstSubform); de rest vroeg loadSubforms() pas op als het
     * record binnen en ingevuld was: een extra rondgang van een paar honderd ms. loadSubformsBatch()
     * neemt dit antwoord over als het om hetzelfde record en dezelfde tabbladen gaat.
     */
    _subformsVooraf(recordId) {
        this._vroegeSubforms = null;
        if (recordId === null || recordId === undefined || recordId === '' || this.isCopyMode) return;
        const aantal = document.querySelectorAll('#subformTabs tab-item').length;
        if (aantal < 2) return;
        const indices = [];
        for (let i = 1; i < aantal; i++) indices.push(i);
        const url = `/cma/form_api.php?action=subforms&${this.getFormParam()}&ParentID=${recordId}&indices=${indices.join(',')}`;
        const antwoord = (cmaNeemVooraf(url) || fetch(url)).then(async (response) => {
            if (!response.ok) {
                throw new Error(`[loadSubformsBatch] HTTP ${response.status} ${response.statusText}`);
            }
            return { status: response.status, data: await response.json() };
        });
        antwoord.catch(() => {}); // wie het antwoord gebruikt, krijgt de fout; ongebruikt geen melding
        this._vroegeSubforms = { parentId: String(recordId), indices, url, antwoord };
    }

    /** Het vooraf gestarte antwoord voor deze deelformulieren, of null (eenmalig te gebruiken). */
    _neemVroegeSubforms(parentId, indices) {
        const vroeg = this._vroegeSubforms;
        if (!vroeg || vroeg.parentId !== String(parentId) || !indices.every(i => vroeg.indices.includes(i))) {
            return null;
        }
        this._vroegeSubforms = null;
        return vroeg;
    }

    async loadSubforms(parentId) {
        const subformSection = document.getElementById('subformSection');
        if (!subformSection) {
            // This is normal for forms without subforms - not an error
            // cmaLog.log('loadSubforms: no subformSection element found');
            return;
        }

        // Add class to body so CSS controls visibility via !important rule
        // This ensures consistent display: flex for proper flex layout
        document.body.classList.add('has-subform');

        // Get tabs from cma-tabs component
        const tabsComponent = document.getElementById('subformTabs');
        if (!tabsComponent) {
            // cmaLog.log('loadSubforms: no subformTabs element found');
            return;
        }

        // Wait for custom element to be upgraded and initialized
        // This handles race condition where loadSubforms is called before connectedCallback runs
        // cmaLog.log('loadSubforms: checking cma-tabs state, tagName:', tabsComponent.tagName, 'constructor:', tabsComponent.constructor.name);

        // Wait for custom element definition if not yet defined
        if (typeof customElements !== 'undefined') {
            const isDefined = customElements.get('cma-tabs');
            // cmaLog.log('loadSubforms: cma-tabs isDefined:', !!isDefined);
            if (!isDefined) {
                // cmaLog.log('loadSubforms: waiting for cma-tabs to be defined...');
                await customElements.whenDefined('cma-tabs');
                // cmaLog.log('loadSubforms: cma-tabs now defined');
            }
            // Force upgrade the element if needed
            if (tabsComponent.constructor.name === 'HTMLElement') {
                // cmaLog.log('loadSubforms: forcing upgrade of cma-tabs element');
                customElements.upgrade(tabsComponent);
            }
        }

        // Wait for connectedCallback to run
        let waitAttempts = 0;
        while (!tabsComponent._initialized && waitAttempts < 20) {
            // cmaLog.log('loadSubforms: waiting for connectedCallback, attempt:', waitAttempts);
            await new Promise(resolve => setTimeout(resolve, 50));
            waitAttempts++;
        }

        // Final fallback: manually initialize if still not done
        if (!tabsComponent._initialized && typeof tabsComponent._parseTabItems === 'function') {
            // cmaLog.log('loadSubforms: manually initializing cma-tabs after wait');
            tabsComponent._parseTabItems();
            tabsComponent._render();
            tabsComponent._setupResponsive();
            tabsComponent._initialized = true;
        }

        // cmaLog.log('loadSubforms: final state - _initialized:', tabsComponent._initialized);

        let tabs = tabsComponent.tabs;
        if (tabs.length === 0) {
            // Retry: component may have initialized before children were parsed
            const retryAttempts = 3;
            for (let retry = 0; retry < retryAttempts && tabs.length === 0; retry++) {
                await new Promise(resolve => setTimeout(resolve, 200));
                // Re-parse children regardless of _initialized state —
                // it may have been set to true before tab-item children were available
                if (typeof tabsComponent._parseTabItems === 'function') {
                    tabsComponent._parseTabItems();
                    if (tabsComponent._tabs && tabsComponent._tabs.length > 0) {
                        tabsComponent._render();
                        tabsComponent._setupResponsive();
                    }
                }
                tabs = tabsComponent.tabs;
            }
            if (tabs.length === 0) {
                console.warn('[SUBFORM_TRACE] EMPTY TABS after retries - subformTabs component has 0 tabs.',
                    'tabsComponent._initialized:', tabsComponent._initialized,
                    'innerHTML length:', tabsComponent.innerHTML.length);
                subformSection.innerHTML = '<lib-message type="warning" style="margin:10px;">Subformulieren niet geladen (geen tabs gevonden)</lib-message>';
                return;
            }
        }

        // Determine which tab to start on: restore the last-active subform tab from a
        // cookie (saved on user tab-select), else tab 0. Activating it BEFORE any data
        // load avoids the flicker of showing tab 0 first and then switching.
        let startIdx = 0;
        const savedTab = parseInt(this._getViewCookie('cma_subformTab_' + this.jsonForm), 10);
        if (!isNaN(savedTab) && savedTab > 0 && savedTab < tabs.length) {
            startIdx = savedTab;
        }
        const startTab = tabs[startIdx];

        // Highlight the start tab in the header up front. Suppress the select event so it
        // doesn't kick off its own (duplicate) load — loading is driven below.
        if (startIdx !== 0) {
            const tc = document.getElementById('subformTabs');
            if (tc) {
                this._suppressSubformTabEvent = true;
                tc.setAttribute('selected', String(startIdx));
                this._suppressSubformTabEvent = false;
            }
        }
        this.getOrCreateSubformPane(startIdx, startTab.id);
        this.activateSubformTab(startIdx, false, startTab.id); // visual only, no reload yet

        // Render the prefetched FIRST subform (always tab 0) into pane 0 whether or not it
        // is the active tab — so switching to it later is instant and the prefetch isn't
        // wasted.
        const prefetchedFirst = this._prefetchedFirstSubform;
        this._prefetchedFirstSubform = null; // consume it
        let tab0Rendered = false;
        if (prefetchedFirst && prefetchedFirst.success) {
            this.getOrCreateSubformPane(0, tabs[0].id);
            const pane0 = document.getElementById('subform0');
            if (pane0) {
                pane0.classList.add('loading');
                pane0.classList.remove('loaded');
                const listEl = pane0.querySelector('.subform-list');
                if (listEl) {
                    this.renderSubformList(listEl, prefetchedFirst);
                }
                const count = prefetchedFirst.count || prefetchedFirst.total || (prefetchedFirst.items ? prefetchedFirst.items.length : 0);
                this.setSubformCount(0, count);
                this.renderSubformToolbar(pane0, 0, prefetchedFirst);
                pane0.classList.remove('loading');
                pane0.classList.add('loaded');
                tab0Rendered = true;
            }
        }

        // Load the active start tab's data first (unless it's tab 0 already rendered above,
        // or it is part of the batch that _subformsVooraf() already started with the record).
        const vroeg = this._vroegeSubforms;
        const startInBatch = startIdx !== 0 && !!vroeg && vroeg.parentId === String(parentId) && vroeg.indices.includes(startIdx);
        if (!(startIdx === 0 && tab0Rendered) && !startInBatch) {
            await this.loadSubformData(startIdx, parentId);
        }

        // Batch load the remaining tabs (exclude the start tab and tab 0 when prefetched).
        const remainingIndices = [];
        tabs.forEach((tab, index) => {
            if (index === startIdx && !startInBatch) return;
            if (index === 0 && tab0Rendered) return;
            remainingIndices.push(index);
            // Create pane on demand and show loading state
            const pane = this.getOrCreateSubformPane(index, tab.id);
            if (pane) {
                const listEl = pane.querySelector('.subform-list');
                if (listEl) {
                    listEl.innerHTML = '<div class="list-loading">...</div>';
                }
            }
        });
        if (remainingIndices.length) {
            await this.loadSubformsBatch(parentId, remainingIndices);
        }
    }

    /**
     * Batch load multiple subforms in a single request
     */
    async loadSubformsBatch(parentId, indices) {
        if (indices.length === 0) return;

        // Set loading state on all panes
        for (const index of indices) {
            const pane = document.getElementById('subform' + index);
            if (pane) {
                pane.classList.add('loading');
                pane.classList.remove('loaded');
            }
        }

        const vroeg = this._neemVroegeSubforms(parentId, indices);
        const url = vroeg ? vroeg.url : `/cma/form_api.php?action=subforms&${this.getFormParam()}&ParentID=${parentId}&indices=${indices.join(',')}`;
        const requestId = window.CMA?.requestTracker?.start(url, 'GET', 'loadSubformsBatch') || null;

        try {
            let data;
            let response;
            if (vroeg) {
                // Al onderweg sinds het record gevraagd werd (zie _subformsVooraf)
                const antwoord = await vroeg.antwoord;
                response = { status: antwoord.status };
                data = antwoord.data;
            } else {
                response = await fetch(url);
                if (!response.ok) {
                    const error = `HTTP ${response.status} ${response.statusText}`;
                    if (requestId) window.CMA.requestTracker.end(requestId, false, { httpStatus: response.status, error: error });
                    throw new Error(`[loadSubformsBatch] ${error}`);
                }
                data = await response.json();
            }

            // Check for login required
            if (this.checkRequireLogin(data)) {
                return;
            }

            if (data.success && data.subforms) {
                // Track successful completion
                if (requestId) {
                    window.CMA.requestTracker.end(requestId, true, {
                        httpStatus: response.status,
                        responseSize: JSON.stringify(data).length
                    });
                }

                // Process each subform result
                for (const [indexStr, result] of Object.entries(data.subforms)) {
                    const index = parseInt(indexStr);
                    if (!indices.includes(index)) continue; // vooraf opgehaald, maar hier niet gevraagd
                    const pane = document.getElementById('subform' + index);
                    if (!pane) continue;

                    const listEl = pane.querySelector('.subform-list');
                    if (!listEl) continue;

                    if (result.success) {
                        this.renderSubformList(listEl, result);

                        // Update count badge via cma-tabs component
                        const count = result.count || result.total || (result.items ? result.items.length : 0);
                        this.setSubformCount(index, count);

                        // Populate subform toolbar (was missing in batch load!)
                        this.renderSubformToolbar(pane, index, result);
                    } else {
                        // Display error with proper error styling
                        const errorMsg = result.error || 'Laden mislukt';
                        // Don't escape if it contains HTML (has <div or <details tags)
                        const hasHtml = /<div\s|<details\s|<span\s|<strong\s/i.test(errorMsg);
                        const displayMsg = hasHtml ? errorMsg : this.escapeHtml(errorMsg);
                        listEl.innerHTML = `<lib-message type="error" style="margin: 10px;">${displayMsg}</lib-message>`;
                        this.setSubformCount(index, '!');
                        this.logSubformError(index, errorMsg);
                    }

                    // Remove loading state for this pane
                    pane.classList.remove('loading');
                    pane.classList.add('loaded');
                }
            } else {
                // API returned success:false or no subforms
                if (requestId) {
                    window.CMA.requestTracker.end(requestId, false, {
                        httpStatus: response.status,
                        error: data.error || 'No subforms in response'
                    });
                }
                cmaLog.error('[SUBFORM_TRACE] Batch response not successful:', data.error || 'No subforms');
            }
        } catch (error) {
            cmaLog.error('[SUBFORM_TRACE] Batch request FAILED:', error.message || error);
            if (requestId) {
                window.CMA.requestTracker.end(requestId, false, { error: error.message || String(error) });
            }
            cmaLog.error('Batch subform load error:', error);
            // Show error in each pane and remove badge loading state
            for (const index of indices) {
                const pane = document.getElementById('subform' + index);
                if (pane) {
                    const listEl = pane.querySelector('.subform-list');
                    if (listEl) {
                        // Display network error with proper error styling
                        listEl.innerHTML = '<lib-message type="error" style="margin: 10px;">Netwerkfout bij laden subformulier</lib-message>';
                    }
                    pane.classList.remove('loading');
                    pane.classList.add('loaded');
                }
                this.setSubformCount(index, '!');
            }
        } finally {
            // Ensure all panes have loading state removed even if response was malformed
            for (const index of indices) {
                const pane = document.getElementById('subform' + index);
                if (pane && pane.classList.contains('loading')) {
                    pane.classList.remove('loading');
                    pane.classList.add('loaded');
                }
            }
        }
    }

    /**
     * Load subform data, update count badge and toolbar
     * @param {number} index - Subform tab index
     * @param {string|number} [parentId] - Parent record id (defaults to the current record)
     */
    async loadSubformData(index, parentId = null) {
        const pane = document.getElementById('subform' + index);
        if (!pane) {
            console.warn('[SUBFORM_TRACE] loadSubformData: pane not found for index', index);
            return;
        }

        // Add loading state (fade effect)
        pane.classList.add('loading');
        pane.classList.remove('loaded');

        const listEl = pane.querySelector('.subform-list');
        if (listEl) {
            listEl.innerHTML = '<div class="list-loading">...</div>';
        }

        const effectiveParentId = parentId != null ? parentId : cmaGetRecordId(this.formLayout);
        const url = `/cma/form_api.php?action=subform&${this.getFormParam()}&ParentID=${effectiveParentId}&SubformIndex=${index}`;
        const requestId = window.CMA?.requestTracker?.start(url, 'GET', 'loadSubformData[' + index + ']') || null;

        try {
            const response = await fetch(url);
            if (!response.ok) {
                const error = `HTTP ${response.status} ${response.statusText}`;
                if (requestId) window.CMA.requestTracker.end(requestId, false, { httpStatus: response.status, error: error });
                throw new Error(`[loadSubformData] ${error}`);
            }
            const data = await response.json();

            // Check for login required
            if (this.checkRequireLogin(data)) {
                if (listEl) {
                    listEl.innerHTML = '<div class="list-loading">Sessie verlopen...</div>';
                }
                if (requestId) window.CMA.requestTracker.end(requestId, false, { error: 'Session expired' });
                return;
            }

            if (data.success) {
                if (requestId) {
                    window.CMA.requestTracker.end(requestId, true, {
                        httpStatus: response.status,
                        responseSize: JSON.stringify(data).length
                    });
                }

                // Render the subform list
                if (listEl) {
                    this.renderSubformList(listEl, data);
                }

                // Update count badge via cma-tabs component
                const count = data.count || data.total || (data.items ? data.items.length : 0);
                this.setSubformCount(index, count);

                // Populate subform toolbar with add button
                this.renderSubformToolbar(pane, index, data);
            } else {
                const errorMsg = data.error || 'Laden mislukt';
                this.logSubformError(index, errorMsg);
                if (requestId) window.CMA.requestTracker.end(requestId, false, { httpStatus: response.status, error: errorMsg });

                // Check if this is a fixable error and user is developer
                if (data.fixable && data.fixType === 'missingParentField' && window.CMA_IS_DEVELOPER && listEl) {
                    this.showParentFieldFixDialog(listEl, data, index);
                } else if (listEl) {
                    // Display error with proper error styling
                    // Don't escape if it contains HTML (has <div or <details tags)
                    const hasHtml = /<div\s|<details\s|<span\s|<strong\s/i.test(errorMsg);
                    const displayMsg = hasHtml ? errorMsg : this.escapeHtml(errorMsg);
                    listEl.innerHTML = `<lib-message type="error" style="margin: 10px;">${displayMsg}</lib-message>`;
                }
                this.setSubformCount(index, '!');
            }
        } catch (error) {
            cmaLog.error('%c⚠ Subform netwerkfout: %c' + this.getSubformName(index), 'color: #d32f2f; font-weight: bold;', 'color: #1976d2;', error.message || error);
            if (requestId) window.CMA.requestTracker.end(requestId, false, { error: error.message || String(error) });
            if (listEl) {
                // Display network error with proper error styling
                listEl.innerHTML = '<lib-message type="error" style="margin: 10px;">Netwerkfout bij laden subformulier</lib-message>';
            }
            this.setSubformCount(index, '!');
        } finally {
            // Remove loading state (unfade)
            pane.classList.remove('loading');
            pane.classList.add('loaded');
        }
    }

    /**
     * Toon dat de lijst niet geladen is, met de melding van de server erbij.
     *
     * De meldingen die hier binnenkomen zijn diagnoses, geen ruis: welke
     * kolommen niet bestaan, welke query faalde. Ze horen dus zichtbaar te zijn
     * voor wie het kan oplossen, en niet alleen in een console die niemand
     * openheeft staan.
     */
    showListError(melding) {
        const doel = this.listContent || document.getElementById('listContent');
        if (!doel) return;
        const tekst = String(melding || 'Onbekende fout');
        // Eerste regel is de diagnose, de rest (query, driver-melding) staat
        // eronder in het kleiner gezette blok — beschikbaar zonder te schreeuwen.
        const knip = tekst.indexOf('\n');
        const kop = knip === -1 ? tekst : tekst.slice(0, knip);
        const rest = knip === -1 ? '' : tekst.slice(knip + 1);
        let html = '<div class="list-error">Lijst kon niet worden geladen: ' + this.escapeHtml(kop);
        if (rest.trim() !== '') {
            html += '<span class="error-debug">' + this.escapeHtml(rest) + '</span>';
        }
        html += '</div>';
        doel.innerHTML = html;
    }

    /**
     * Tab position of a subform, by form id. Returns -1 when this form has no
     * such subform. Reads the tab-item elements rather than the component's
     * tabs getter so it also answers before cma-tabs has upgraded.
     *
     * Two id spaces name the same subform. The tab's data-id is what the parent
     * form knows — a number for a database subform, the form name for a JSON
     * one — while the subform list API and a saving popup both report the JSON
     * form name. Matching only data-id therefore finds nothing for exactly the
     * database subforms, and the refresh after a save goes silently missing.
     */
    findSubformIndex(subformFormId) {
        const id = String(subformFormId || '');
        if (id === '') return -1;
        const tabsComponent = document.getElementById('subformTabs');
        if (!tabsComponent) return -1;
        const items = Array.from(tabsComponent.querySelectorAll('tab-item'));
        return items.findIndex(item =>
            String(item.dataset.id || '') === id ||
            String(item.dataset.jsonForm || '') === id);
    }

    /**
     * Reload one subform tab's list from the server — the lazy refresh after a
     * record in that subform was added, changed or deleted. A record saved in a
     * subform popup lives in THIS form's subform list, not in its own list, so
     * the popup asks its opener for this (see refreshParentSubformList).
     *
     * @param {string} subformFormId - Form id of the subform (the tab's data-id)
     * @returns {boolean} true when a matching tab was found and reloaded
     */
    refreshSubformList(subformFormId) {
        const index = this.findSubformIndex(subformFormId);
        if (index < 0) return false;
        this.loadSubformData(index);
        return true;
    }

    /**
     * Activate a subform tab
     * @param {number} index - Tab index
     * @param {boolean} loadData - Whether to load data (default: true)
     * @param {string} subformId - Subform ID (optional, will be looked up if not provided)
     */
    async activateSubformTab(index, loadData = true, subformId = null) {
        const tabsComponent = document.getElementById('subformTabs');

        // Get subformId from component if not provided
        if (!subformId && tabsComponent) {
            const tabs = tabsComponent.tabs;
            if (tabs[index]) {
                subformId = tabs[index].id;
            }
        }

        // Update tab visual state via component (if called programmatically)
        if (tabsComponent && tabsComponent.selectedIndex !== index) {
            tabsComponent.selectTab(index, false); // false = don't emit event (avoid loop)
        }

        // Ensure pane exists (create on demand)
        if (subformId) {
            this.getOrCreateSubformPane(index, subformId);
        }

        // Show corresponding pane, hide others
        document.querySelectorAll('#subformContent > .tab-pane').forEach(pane => {
            const paneIndex = parseInt(pane.id.replace('subform', ''));
            // 'flex', niet 'block': de tab is een kolom van knoppenbalk + scrollende
            // lijst (zie .subform-list in form.css). Een inline display:block zou die
            // kolom overschrijven en dan scrollt de knoppenbalk weer mee weg.
            pane.style.display = paneIndex === index ? 'flex' : 'none';
        });

        // Load subform data if requested and not already loaded
        if (loadData) {
            const pane = document.getElementById('subform' + index);
            if (pane && cmaGetRecordId(this.formLayout)) {
                // Skip loading if data is already loaded (pane has 'loaded' class)
                if (pane.classList.contains('loaded')) {
                    // cmaLog.log('activateSubformTab: skipping load for tab', index, '- already loaded');
                    return;
                }
                await this.loadSubformData(index);
            }
        }
    }

    /**
     * Show dialog to fix missing parentField in subform configuration
     * This allows developers to select the correct FK field and update the JSON definition
     */
    showParentFieldFixDialog(listEl, errorData, subformIndex) {
        const candidates = errorData.candidateFields || [];
        const subformName = errorData.subformName || 'Subform';
        const parentFormName = errorData.parentFormName || '';
        const jsonFormName = errorData.jsonFormName || '';

        let html = '<div class="parentfield-fix-dialog">';
        html += '<div class="fix-error-message">' + (errorData.error || 'parentField ontbreekt') + '</div>';

        if (candidates.length > 0) {
            html += '<div class="fix-description">Selecteer het veld dat de koppeling met het bovenliggende record bevat:</div>';
            html += '<div class="fix-field-select">';
            html += '<select id="parentFieldSelect" class="form-control">';
            html += '<option value="">-- Selecteer veld --</option>';
            for (const field of candidates) {
                const label = field.caption || field.name;
                html += `<option value="${field.name}">${label} (${field.name})</option>`;
            }
            html += '</select>';
            html += '</div>';
            html += '<div class="fix-actions">';
            html += '<button type="button" class="btn btn-primary" id="fixParentFieldBtn">Opslaan in JSON</button>';
            html += '</div>';
        } else {
            html += '<div class="fix-description">Geen geschikte FK velden gevonden in subform.</div>';
        }
        html += '</div>';

        listEl.innerHTML = html;

        // Bind save button
        const saveBtn = listEl.querySelector('#fixParentFieldBtn');
        const selectEl = listEl.querySelector('#parentFieldSelect');
        const self = this;

        if (saveBtn && selectEl) {
            saveBtn.addEventListener('click', async function() {
                const selectedField = selectEl.value;
                if (!selectedField) {
                    lib_Alert('Selecteer eerst een veld');
                    return;
                }

                saveBtn.disabled = true;
                saveBtn.textContent = 'Opslaan...';

                try {
                    const formData = new FormData();
                    formData.append('action', 'updateSubformParentField');
                    formData.append('parentFormName', parentFormName);
                    formData.append('subformIndex', errorData.subformIndex);
                    formData.append('parentField', selectedField);

                    const response = await fetch('/cma/api/form_definition.php', {
                        method: 'POST',
                        body: formData
                    });

                    const result = await response.json();

                    if (result.success) {
                        lib_Alert('parentField opgeslagen. Pagina wordt herladen...');
                        // Reload page to apply the fix
                        setTimeout(() => location.reload(), 1000);
                    } else {
                        lib_Alert('Fout: ' + (result.error || 'Opslaan mislukt'));
                        saveBtn.disabled = false;
                        saveBtn.textContent = 'Opslaan in JSON';
                    }
                } catch (error) {
                    cmaLog.error('Fix parentField error:', error);
                    lib_Alert('Netwerkfout bij opslaan');
                    saveBtn.disabled = false;
                    saveBtn.textContent = 'Opslaan in JSON';
                }
            });
        }
    }

    /**
     * Render subform toolbar
     */
    renderSubformToolbar(pane, index, data) {
        const toolbarEl = pane.querySelector('.toolbar');
        if (!toolbarEl) return;

        // Get singular form name for tooltip
        const subformConfig = this.config.subforms?.[index] || {};
        const singularName = (subformConfig.titleSingular || subformConfig.title || 'record').toLowerCase();
        const addTooltip = 'Voeg ' + singularName + ' toe';

        let html = '';

        // Always show add button - disable if not allowed
        const disabledClass = data.canAdd ? '' : ' disabled';
        const disabledAttr = data.canAdd ? '' : ' aria-disabled="true"';
        html += '<span class="tb-btn' + disabledClass + '" title="' + addTooltip + '">';
        html += '<a href="#" data-action="subform-add" data-subform-id="' + (data.subformId || '') + '" data-subform-index="' + index + '"' + disabledAttr + '>';
        html += '<span class="btn-plus" aria-hidden="true">+</span>';
        html += '<span class="btn-text">Toevoegen</span>';
        html += '</a></span>';

        toolbarEl.innerHTML = html;

        // Store canAdd state on toolbar for the no-data message to check
        toolbarEl.dataset.canAdd = data.canAdd ? 'true' : 'false';

        // Bind subform add click event (only if enabled)
        if (data.canAdd) {
            toolbarEl.querySelectorAll('[data-action="subform-add"]').forEach(btn => {
                btn.addEventListener('click', (e) => {
                    e.preventDefault();
                    this.addSubformRecord(btn.dataset.subformId, btn.dataset.subformIndex);
                });
            });
        }
    }

    /**
     * Add new subform record - uses unified openPopup function
     */
    addSubformRecord(subformId, subformIndex) {
        // Resolve the subform config by matching its form id FIRST. The positional
        // subformIndex can be stale/incorrect — notably the empty-state add button,
        // which derives the index from the pane id and falls back to 0 — which would
        // mislabel the popup with the first tab's name ("Deelnemer toevoegen" instead
        // of "Verklaring toevoegen"). The form id is always correct here (it's what
        // actually loads the popup), so prefer it; fall back to the index.
        const subs = this.config.subforms || [];
        const sid = String(subformId || '');
        const subformConfig =
            (sid !== '' && subs.find(s => s &&
                (String(s.jsonForm || '') === sid || String(s.form || '') === sid)))
            || subs[subformIndex]
            || {};
        // Use linkField (JSON form schema) or parentField (legacy) for parent relationship
        const parentField = subformConfig.parentField || subformConfig.linkField || '';
        // Use subform title with action suffix
        const formName = subformConfig.titleSingular || subformConfig.title || subformId;
        const title = CMA.utils.formActionTitle(formName, { recordId: null }); // new record

        const self = this;
        const parentRecordId = cmaGetRecordId(this.formLayout);
        this.openPopup({
            formId: subformId,
            recordId: null, // null = new record
            parentId: parentRecordId,
            parentField: parentField,
            title: title,
            windowName: 'sub_form_details_' + subformId,
            cascadeOffset: true,
            onClose: function(dataChanged) {
                if (dataChanged === false) return; // only viewed
                // Refresh just this subform's list. Capture the parent record id
                // outside the callback: `this` is not the controller here, and the
                // global record id may have moved on by the time the popup closes.
                if (!self.refreshSubformList(subformId) && parentRecordId) {
                    self.loadRecord(parentRecordId);
                }
            }
        });
    }

    /**
     * Render subform list - uses server-generated table HTML with sorting/filtering
     */
    renderSubformList(listEl, data) {
        // Clean up old filter collection before replacing table HTML
        // This ensures fresh filters are created with new data after CRUD operations
        const oldTable = listEl.querySelector('table.filtering');
        if (oldTable && typeof jQuery !== 'undefined') {
            const $oldTable = jQuery(oldTable);
            if ($oldTable.data('excelTableFilter')) {
                $oldTable.removeData('excelTableFilter');
            }
        }

        // New format: server returns HTML directly
        if (data.html) {
            listEl.innerHTML = data.html;

            // Empty-state add button (server emits [data-subform-add]): route
            // it through the same addSubformRecord path as the pane toolbar.
            const emptyAdd = listEl.querySelector('[data-subform-add]');
            if (emptyAdd) {
                const self = this;
                emptyAdd.addEventListener('click', function() {
                    const pane = listEl.closest('[id^="subform"]');
                    const index = pane ? parseInt(pane.id.replace('subform', ''), 10) || 0 : 0;
                    self.addSubformRecord(data.subformId, index);
                });
            }

            // Initialize table filtering (includes sorting, dropdown filters, export menu)
            const filterableTable = listEl.querySelector('table.filtering');
            if (filterableTable && typeof filtering_init === 'function') {
                filtering_init(jQuery(filterableTable));
            }

            // Initialize CmaInlineEdit for subform table (same class as main table)
            this.initTableEditor(listEl, data);
            return;
        }

        const columns = data.columns || (data.items && data.items.length > 0
            ? Object.keys(data.items[0]).filter(k => !k.startsWith('_') && k.toLowerCase() !== 'id').slice(0, 4)
            : []);

        if (!data.items || data.items.length === 0) {
            const message = 'Geen gegevens' + (data.canAdd ? ', klik op \'Toevoegen\' om een nieuw record aan te maken' : '');
            if (columns.length > 0) {
                // Render empty table with thead for consistency
                let html = '<lib-table><table class="listtable filtering sorttable" cellpadding="0" cellspacing="0">';
                html += '<thead><tr class="listheader">';
                for (const col of columns) {
                    html += '<th>' + this.escapeHtml(col) + '</th>';
                }
                html += '</tr></thead><tbody></tbody></table></lib-table>';
                html += '<div class="no-data">' + message + '</div>';
                listEl.innerHTML = html;
            } else {
                listEl.innerHTML = '<div class="no-data">' + message + '</div>';
            }
            return;
        }

        let html = '<lib-table><table class="listtable filtering sorttable" cellpadding="0" cellspacing="0">';
        html += '<thead><tr class="listheader">';
        for (const col of columns) {
            html += '<th>' + this.escapeHtml(col) + '</th>';
        }
        html += '</tr></thead>';

        html += '<tbody>';
        for (const item of data.items) {
            const id = item._id || item.ID || item.id;
            const menuTrigger = '<span class="row-menu-trigger" data-id="' + this.escapeHtml(id) + '">&#8942;</span>';
            html += '<tr class="listrow" data-id="' + this.escapeHtml(id) + '">';
            let isFirst = true;
            for (const col of columns) {
                const prefix = isFirst ? menuTrigger : '';
                isFirst = false;
                html += '<td>' + prefix + this.escapeHtml(item[col] || '') + '</td>';
            }
            html += '</tr>';
        }
        html += '</tbody></table></lib-table>';
        listEl.innerHTML = html;

        // Initialize CmaInlineEdit for subform table
        this.initTableEditor(listEl, data);
    }

    /**
     * Initialize CmaInlineEdit for any table (main or subform)
     * This is the single entry point for table editing - no duplicate code paths
     */
    initTableEditor(listEl, data) {
        if (typeof CmaInlineEdit === 'undefined') {
            cmaLog.error('initTableEditor: CmaInlineEdit not loaded');
            return;
        }

        const table = listEl.querySelector('table.subform-table, table.listtable');
        if (!table) {
            // No table on this page - normal for non-table views
            return;
        }

        // Ensure table has an ID for the selector
        if (!table.id) {
            const identifier = data.subformId || data.subformName || 'table_' + Date.now();
            table.id = 'table_' + identifier.replace(/[^a-zA-Z0-9_-]/g, '_');
        }

        // Clean up existing editor for this table
        if (!this.subformEditors) {
            this.subformEditors = new Map();
        }
        const existingEditor = this.subformEditors.get(table.id);
        if (existingEditor && typeof existingEditor.destroy === 'function') {
            existingEditor.destroy();
        }

        const self = this;
        // Capture the parent record id at init — never re-read cmaGetRecordId(this.formLayout)
        // after a delete (it gets nulled), which would refresh the wrong record.
        const parentRecordId = cmaGetRecordId(this.formLayout);
        const config = {
            tableSelector: '#' + table.id,
            formId: 0,
            jsonForm: data.subformId || data.subformName,
            formName: data.subformName || data.subformId || 'Subform',
            formNameSingular: data.subformNameSingular || data.subformName || data.subformId || 'Record',
            accessLevel: this.config.accessLevel || 0,
            canAdd: data.canAdd !== false,
            canEdit: data.canEdit !== false,
            canCopy: false,
            canDelete: data.canDelete !== false,
            fields: data.fields || [],
            comboOptions: data.comboOptions || {},
            apiUrl: '/cma/form_api.php',
            isSubform: true,
            parentRecordId: parentRecordId,
            parentField: data.parentField,
            // Callbacks - same pattern as main table
            onRowClick: (rowId) => {
                self.openSubformRecord(rowId, data);
            },
            onSaveSuccess: (rowId, record) => {
                self._dataChanged = true;
                self.showNotification('Opgeslagen', 'success');
            },
            onDeleteSuccess: (rowId) => {
                self._dataChanged = true;
                self.showNotification('Verwijderd', 'success');
                // Guard (mirrors the popup path): make sure the deleted row is
                // actually gone. CmaInlineEdit removes it in place, but if that
                // selector ever misses, remove it here too — never relying on a
                // global record id that a delete may have changed.
                const delRow = listEl.querySelector('tr[data-id="' + rowId + '"]');
                if (delRow) { delRow.remove(); }
                // Update subform count badge
                const pane = listEl.closest('[id^="subform"]');
                if (pane) {
                    const index = pane.id.replace('subform', '');
                    const currentCount = self.getSubformCount(index);
                    if (currentCount > 0) {
                        self.setSubformCount(index, currentCount - 1);
                    }
                }
            }
        };

        // cmaLog.log('initTableEditor: Initializing CmaInlineEdit for', table.id);
        const editor = new CmaInlineEdit(config);
        this.subformEditors.set(table.id, editor);
    }

    /**
     * Destroy all subform inline editors
     * Called when loading a new record or destroying the controller
     */
    destroySubformEditors() {
        if (!this.subformEditors || this.subformEditors.size === 0) {
            return;
        }
        // cmaLog.log('destroySubformEditors: Destroying', this.subformEditors.size, 'editors');
        this.subformEditors.forEach((editor, tableId) => {
            if (editor && typeof editor.destroy === 'function') {
                try {
                    editor.destroy();
                } catch (e) {
                    cmaLog.warn('Failed to destroy subform editor:', tableId, e);
                }
            }
        });
        this.subformEditors.clear();
    }

    /**
     * Open subform record in popup - uses unified openPopup function
     */
    openSubformRecord(recordId, data) {
        const subformId = data.subformId;
        const parentField = data.parentField || '';
        // Popup titles use the singular subform name (server-derived), so the
        // title opens as e.g. "Order wijzigen" instead of "Orders wijzigen"
        const formName = data.subformNameSingular || data.subformName || subformId;
        // For subforms, check if parent form allows edit (accessLevel >= 2).
        // recordId is always an existing record here (never new), so the shared
        // helper resolves to wijzigen/bekijken.
        const title = CMA.utils.formActionTitle(formName, {
            recordId: recordId,
            canEdit: this.config.accessLevel >= 2
        });

        // cmaLog.log('openSubformRecord: subformId=', subformId, 'recordId=', recordId, 'parentField=', parentField);

        const self = this;
        // Capture the PARENT record id now. We must NOT rely on cmaGetRecordId(this.formLayout)
        // inside onClose: after the popup interaction (esp. a delete, which sets
        // the record id to null/the deleted id) the global no longer points at
        // the parent menu, so the subform list was reloaded for the wrong record
        // — or not at all — and the deleted row appeared to "never disappear".
        const parentRecordId = cmaGetRecordId(this.formLayout);
        this.openPopup({
            formId: subformId,
            recordId: recordId,
            parentId: parentRecordId,
            parentField: parentField,
            title: title,
            windowName: 'sub_form_details_' + subformId,
            cascadeOffset: true,
            onClose: function(dataChanged) {
                if (dataChanged === false) return; // only viewed
                // Refresh just this subform's list; reloading the whole parent
                // record would also throw away edits in the detail form above it.
                if (!self.refreshSubformList(subformId) && parentRecordId) {
                    self.loadRecord(parentRecordId);
                }
            }
        });
    }

    // =========================================================================
    // UI Helpers
    // =========================================================================

    /**
     * Show detail panel - uses CSS classes for visibility
     * CSS rules: body.has-record #detailContent, body.is-creating #detailContent { display: block }
     */
    showDetailPanel() {
        // Visibility is controlled by CSS via body.has-record or body.is-creating classes
        // The classes are managed by loadRecord(), prepareNewRecord(), etc.
        // This method is kept for backwards compatibility but the actual display
        // is determined by CSS based on body classes
    }

    /**
     * Hide detail panel - removes record state classes
     */
    hideDetailPanel() {
        document.body.classList.remove('has-record');
        document.body.classList.remove('is-creating');
        // Zonder record ook geen subtabs: na Verwijderen bleven "Login", "Neemt deel aan" … staan onder "Selecteer een record"
        // (11 december 2026, deelnemers).
        document.body.classList.remove('has-subform');
        this.updateFormLayoutState({ hasRecord: false, isCreating: false });
    }

    /**
     * Show loading overlay
     */
    showLoading(source = 'unknown') {
        // Clear any previous error when starting a new operation
        this.clearError();
        this.loadingActive = true;
        this.loadingTimer = setTimeout(() => {
            // Only show if still active (not cancelled by hideLoading)
            if (this.loadingActive && this.loadingOverlay) {
                this.loadingOverlay.style.display = 'flex';
            }
        }, this.loadingTimeout);

        // Add spinner to detail toolbar for record loading
        if (source === 'loadRecord' || source === 'loadRecordForCopy') {
            this.showToolbarSpinner();
        }
    }

    /**
     * Hide loading overlay
     */
    hideLoading(source = 'unknown') {
        this.loadingActive = false;
        clearTimeout(this.loadingTimer);
        if (this.loadingOverlay) {
            this.loadingOverlay.style.display = 'none';
        }

        // Remove toolbar spinner
        this.hideToolbarSpinner();
    }

    /**
     * Show spinner in the detail toolbar right section
     */
    showToolbarSpinner() {
        // Find the detail toolbar by ID
        const toolbar = document.getElementById('detailToolbar');
        if (!toolbar) return;

        // Find or create the right section
        let toolbarRight = toolbar.querySelector('.toolbar-right');
        if (!toolbarRight) {
            toolbarRight = document.createElement('div');
            toolbarRight.className = 'toolbar-right';
            toolbar.appendChild(toolbarRight);
        }

        // Don't add if already present
        if (toolbarRight.querySelector('.toolbar-spinner')) return;

        // Create spinner element using lib-loader web component
        const spinner = document.createElement('div');
        spinner.className = 'toolbar-spinner';
        spinner.innerHTML = '<lib-loader active size="small" delay="0"></lib-loader>';

        toolbarRight.appendChild(spinner);
    }

    /**
     * Hide spinner from the detail toolbar
     */
    hideToolbarSpinner() {
        const spinner = document.querySelector('#detailToolbar .toolbar-spinner');
        if (spinner) {
            spinner.remove();
        }
    }

    /**
     * Set dirty state
     */
    setDirty(dirty) {
        // cmaSetIsDirty zet het attribuut én de class op dít formulier. Hieronder
        // stond dat nog een keer, plus een kopie op document.body en een
        // document.querySelector die opnieuw naar "een" formulier zocht.
        cmaSetIsDirty(dirty, this.formLayout);

        // Save button state: 'muted' when clean. It behaves like disabled (no
        // clicks, see .tb-btn.muted and the click guard in bindEvents) and only
        // looks lighter, so it does not read as "saving is not allowed".
        //
        // Both looks come from this one hand: 'muted' when clean, 'dirty' (the red
        // save-pulse) when not. They are two halves of the same state, and painted
        // from two places they drift apart — a half-transparent button pulsing red
        // reads as "disabled yet unsaved", which is a contradiction on screen.
        // cma.js still paints 'dirty' itself on legacy toolbars (tb_DoSave pages);
        // on a page with this controller it delegates here instead.
        const saveBtns = this.formLayout?.querySelectorAll('[data-action="save"], [data-action="saveClose"]') || [];
        saveBtns.forEach(saveBtn => {
            const tbBtn = saveBtn.closest('.tb-btn');
            if (tbBtn) {
                tbBtn.classList.toggle('muted', !dirty);
                tbBtn.classList.toggle('dirty', dirty);
            }
        });

        // Update title dirty indicator without overwriting the page name
        var baseTitle = document.title.replace(/^\*\s*/, '');
        document.title = (dirty ? '* ' : '') + baseTitle;
    }

    /**
     * Check if form has real unsaved changes (not just dirty flag, but actual field changes)
     * This handles cases where isDirty flag is set but values haven't actually changed
     * (e.g., boolean empty → N which are semantically equal)
     * @returns {boolean} True if there are actual unsaved changes
     */
    hasUnsavedChanges() {
        // Quick check: if not dirty, no changes
        if (!cmaGetIsDirty(this.formLayout)) return false;

        // If no record is loaded and not in "creating" mode, this is just an empty form
        // - no unsaved changes to worry about
        const isCreating = document.body.classList.contains('is-creating');
        if (!cmaGetRecordId(this.formLayout) && !isCreating) {
            return false;
        }

        // Check for actual field changes (handles semantic equivalence)
        const changes = this.getChangedFields();
        return changes.length > 0;
    }

    /**
     * Value of a lib-combo / lib-datepicker / lib-timepicker / lib-radio-group as it
     * is posted: a multi-select combo joined with commas, like collectFormData().
     */
    componentFieldValue(field) {
        const value = field.value;
        if (Array.isArray(value)) return value.join(',');
        return (value === null || value === undefined) ? '' : String(value);
    }

    /**
     * Display text of such a component for the changelog: the selected option
     * label(s) of a combo, otherwise the value itself.
     */
    componentFieldLabel(field) {
        const selected = field.tagName === 'LIB-COMBO' ? (field.selectedOptions || []) : [];
        if (selected.length > 0) return selected.map(opt => opt.label ?? opt.text ?? opt.value).join(';');
        return this.componentFieldValue(field);
    }

    /**
     * Get list of changed fields with their labels and values
     * @returns {Array} Array of { label, oldValue, newValue } objects
     */
    getChangedFields() {
        const mainForm = this.mainForm;
        if (!mainForm) return [];

        const changes = [];
        const formData = new FormData(mainForm);

        // Read original values once (getter reads from DOM data attributes)
        const origValues = this.originalValues;

        // Build a map of field labels from the form
        const labelMap = {};
        mainForm.querySelectorAll('label').forEach(label => {
            const forAttr = label.getAttribute('for');
            const text = label.textContent.trim().replace('*', '').trim();
            if (forAttr && text) {
                labelMap[forAttr.toLowerCase()] = text;
            }
        });
        // Also check data-label attributes on fields
        mainForm.querySelectorAll('[data-label]').forEach(field => {
            const name = field.name || field.dataset.field;
            if (name) {
                labelMap[name.toLowerCase()] = field.dataset.label;
            }
        });

        // Helper to check if value represents "false" for boolean fields
        const isBoolFalse = (val) => {
            const s = String(val || '').toLowerCase();
            return s === '' || s === 'n' || s === '0' || s === 'false' || s === 'nee' || s === 'null' || s === 'undefined';
        };
        const isBoolTrue = (val) => {
            const s = String(val || '').toLowerCase();
            return s === 'j' || s === 'y' || s === '1' || s === '-1' || s === 'true' || s === 'ja' || s === 'yes';
        };

        const seenInFormData = new Set();
        for (const [name, newValue] of formData.entries()) {
            seenInFormData.add(name);
            // Skip hidden/system fields, __label fields (display-only), and _changelog fields
            if (name.startsWith('_') || name.endsWith('__label') || name === 'ID' || name === 'FormID') continue;

            const originalValue = origValues[name] ?? origValues[name.toLowerCase()] ?? '';
            const origStr = String(originalValue || '');
            const newStr = String(newValue || '');

            // Skip if values are the same
            if (origStr === newStr) continue;

            // For boolean fields (name starts with b or is checkbox-like value), normalize comparison
            // Empty and 'N' both mean false, so don't flag as change
            const isBoolField = name.startsWith('b') ||
                (isBoolFalse(origStr) && isBoolFalse(newStr)) ||
                (isBoolTrue(origStr) && isBoolTrue(newStr));

            if (isBoolField) {
                // Both are false-ish or both are true-ish = no change
                if ((isBoolFalse(origStr) && isBoolFalse(newStr)) ||
                    (isBoolTrue(origStr) && isBoolTrue(newStr))) {
                    continue;
                }
            }

            const label = labelMap[name.toLowerCase()] || name;
            changes.push({
                field: name,
                label: label,
                oldValue: origStr,
                newValue: newStr
            });
        }

        // Web components whose value FormData does not carry (CMA_VALUE_COMPONENTS).
        // Without this a change made only in a dropdown counted as "no change" and
        // saveRecord() skipped the save. Names FormData did carry are already compared.
        mainForm.querySelectorAll(CMA_VALUE_COMPONENTS).forEach(field => {
            const name = field.getAttribute('name');
            if (!name || name.startsWith('_') || seenInFormData.has(name)) return;

            const origStr = field.dataset.originalValue ?? '';
            const newStr = this.componentFieldValue(field);
            if (origStr === newStr) return;

            changes.push({
                field: name,
                label: labelMap[(field.dataset.field || name).toLowerCase()] || name,
                oldValue: origStr,
                newValue: newStr
            });
        });

        // Also check checkboxes (they don't appear in FormData when unchecked)
        mainForm.querySelectorAll('input[type="checkbox"], lib-switch').forEach(field => {
            const name = field.name;
            if (!name || name.startsWith('_')) return;

            const isChecked = field.checked;
            const originalValue = origValues[name] ?? origValues[name.toLowerCase()];
            const wasChecked = originalValue === true || originalValue === 'true' || originalValue === '1' || originalValue === 'True' || originalValue === -1;

            if (isChecked !== wasChecked) {
                const label = labelMap[name.toLowerCase()] || name;
                changes.push({
                    field: name,
                    label: label,
                    oldValue: wasChecked ? 'Ja' : 'Nee',
                    newValue: isChecked ? 'Ja' : 'Nee'
                });
            }
        });

        return changes;
    }

    /**
     * Capture current form values as original values for change tracking
     * Should be called after form is fully populated (including combos)
     */
    captureOriginalValues() {
        const mainForm = this.mainForm;
        if (!mainForm) return;

        // Clear any existing original values first
        mainForm.querySelectorAll('[data-original-value]').forEach(field => {
            delete field.dataset.originalValue;
        });

        // Set data-original-value directly on each field (DOM-based state)
        // IMPORTANT: Capture ALL fields including empty ones for proper changelog detection
        const formData = new FormData(mainForm);
        let capturedCount = 0;
        const processedFields = new Set();

        for (const [name, value] of formData.entries()) {
            // Skip underscore-prefixed fields (system/changelog/internal fields)
            if (name.startsWith('_')) continue;
            // Skip __label fields (display-only fields for combo/FK lookups)
            if (name.endsWith('__label')) continue;
            // Skip array fields in FormData iteration (handle separately)
            if (name.endsWith('[]')) continue;

            const field = mainForm.querySelector(`[name="${name}"]`);
            if (field) {
                // Capture value even if empty (important for changelog detection)
                field.dataset.originalValue = value ?? '';
                processedFields.add(name);
                capturedCount++;
            }
        }

        // Capture all text inputs, textareas, selects that weren't in FormData (e.g., disabled fields)
        mainForm.querySelectorAll('input[type="text"], input[type="hidden"], textarea, select').forEach(field => {
            const name = field.name;
            if (!name || processedFields.has(name)) return;
            if (name.startsWith('_') || name.endsWith('__label') || name.endsWith('[]')) return;

            field.dataset.originalValue = field.value ?? '';
            processedFields.add(name);
            capturedCount++;
        });

        // Capture checkboxes (they don't appear in FormData when unchecked)
        mainForm.querySelectorAll('input[type="checkbox"], lib-switch').forEach(field => {
            const name = field.name;
            if (name && !name.startsWith('_')) {
                field.dataset.originalValue = field.checked ? 'true' : 'false';
                capturedCount++;
            }
        });

        // Capture the value components (see getChangedFields), also the ones FormData did carry (a form-associated
        // lib-combo, the pickers where the engine has ElementInternals): same value, and the label is kept too, so the
        // changelog can show "was" as text, not an id.
        mainForm.querySelectorAll(CMA_VALUE_COMPONENTS).forEach(field => {
            const name = field.getAttribute('name');
            if (!name || name.startsWith('_')) return;
            field.dataset.originalValue = this.componentFieldValue(field);
            field.dataset.originalLabel = this.componentFieldLabel(field);
            capturedCount++;
        });

        // Log capture result for debugging Notificatie issue
        // console.info('[captureOriginalValues] Captured', capturedCount, 'field values');
    }

    /**
     * Format changed fields for display in confirm dialog
     * @param {number} maxItems - Maximum number of changes to show (default 5)
     * @param {number} maxValueLength - Maximum length of value to show (default 50)
     * @returns {string} HTML string with change summary
     */
    formatChangeSummary(maxItems = 5, maxValueLength = 50) {
        const changes = this.getChangedFields();
        if (changes.length === 0) return '';

        const truncate = (str, len) => {
            if (!str || str.length <= len) return str;
            return str.substring(0, len) + '...';
        };

        // Wrap in <details> so changes are hidden by default
        let html = '<details style="margin-top:12px;font-size:var(--font-size-sm);text-align:left;">';
        const countLabel = changes.length === 1 ? '1 wijziging' : changes.length + ' wijzigingen';
        html += '<summary style="cursor:pointer;color:var(--color-primary, #204496);font-weight:500;user-select:none;">Toon ' + countLabel + '</summary>';

        // Table format for changes
        html += '<table style="border-collapse:collapse;width:100%;font-size:var(--font-size-xs);margin-top:8px;">';
        html += '<thead><tr style="background:var(--bg-surface-alt, #f5f5f5);border-bottom:1px solid var(--border-color, #ddd);">';
        html += '<th style="padding:4px 8px;text-align:left;font-weight:500;">Veld</th>';
        html += '<th style="padding:4px 8px;text-align:left;font-weight:500;">Was</th>';
        html += '<th style="padding:4px 8px;text-align:left;font-weight:500;">Wordt</th>';
        html += '</tr></thead><tbody>';

        const showCount = Math.min(changes.length, maxItems);
        for (let i = 0; i < showCount; i++) {
            const change = changes[i];
            const isLongValue = change.newValue.length > maxValueLength || change.oldValue.length > maxValueLength;
            const oldDisplay = isLongValue ? '<span class="cma-js__em">(gewijzigd)</span>' : (change.oldValue || '<span class="cma-js__em">leeg</span>');
            const newDisplay = isLongValue ? '<span class="cma-js__em">(gewijzigd)</span>' : (change.newValue || '<span class="cma-js__em">leeg</span>');

            html += `<tr style="border-bottom:1px solid var(--border-color-light, #eee);">`;
            html += `<td style="padding:4px 8px;font-weight:500;">${change.label}</td>`;
            html += `<td style="padding:4px 8px;color:var(--color-danger, #c00);">${truncate(oldDisplay, maxValueLength)}</td>`;
            html += `<td style="padding:4px 8px;color:var(--color-success, #060);">${truncate(newDisplay, maxValueLength)}</td>`;
            html += `</tr>`;
        }

        html += '</tbody></table>';

        if (changes.length > maxItems) {
            html += `<div style="margin-top:6px;font-style:italic;color:var(--text-muted, #666);">... en ${changes.length - maxItems} meer ...</div>`;
        }

        html += '</details>';
        return html;
    }

    /**
     * Update form-layout state classes (is-creating, has-record, is-dirty)
     * @param {Object} state - State flags: { isCreating, hasRecord, isDirty }
     */
    updateFormLayoutState(state) {
        const formLayout = document.querySelector('.form-layout');
        if (!formLayout) return;

        if (state.isCreating !== undefined) {
            formLayout.classList.toggle('is-creating', state.isCreating);
        }
        if (state.hasRecord !== undefined) {
            formLayout.classList.toggle('has-record', state.hasRecord);
        }
        if (state.isDirty !== undefined) {
            formLayout.classList.toggle('is-dirty', state.isDirty);
        }
    }

    /**
     * Update URL without reload
     * Updates the main window URL (either directly or via parent if in iframe)
     * so refresh preserves the current record selection.
     *
     * Uses clean URL format: /cma/form/formname/recordId
     */
    updateUrl() {
        const currentRecordIdForUrl = cmaGetRecordId(this.formLayout);

        // Determine which window to update (parent if in iframe, current otherwise)
        let targetWindow = window;
        let inSidepanel = false;

        try {
            // Check if we're in an iframe
            if (window !== window.top && window.frameElement) {
                inSidepanel = !!window.frameElement.closest('.lib_sidepanel_container');
                if (!inSidepanel && window.parent) {
                    targetWindow = window.parent;
                }
            }
        } catch (e) {
            // Cross-origin - use current window
            cmaLog.warn('[updateUrl] Cross-origin check failed:', e.message);
        }

        // Skip URL update if we're in a sidepanel: the sidepanel's own open/close
        // handlers (CMA.url) already reflect the nested record in the URL.
        if (inSidepanel) {
            // cmaLog.log('[updateUrl] Skipping - in sidepanel');
            return;
        }

        try {
            // Use clean URL format via CMA.url manager
            if (targetWindow.CMA && targetWindow.CMA.url) {
                const formName = this.jsonForm || this.getFormName();
                if (formName) {
                    // Preserve any existing subform state from the current URL
                    // (e.g. when loading /form/rooster/67/rooster_aanwezigheid/4849 from scratch)
                    const currentState = targetWindow.CMA.url.parse();
                    const state = {
                        form: formName,
                        recordId: currentRecordIdForUrl || null,
                        isNew: false
                    };
                    // Keep subform info if the main form matches
                    if (currentState.subform && currentState.form === formName) {
                        state.subform = currentState.subform;
                        state.subformId = currentState.subformId;
                        state.isSubformNew = currentState.isSubformNew;
                        state.subsubform = currentState.subsubform;
                        state.subsubformId = currentState.subsubformId;
                        state.isSubsubformNew = currentState.isSubsubformNew;
                    }
                    const newUrl = targetWindow.CMA.url.build(state);
                    targetWindow.history.replaceState({ cmaState: state }, '', newUrl);
                    // cmaLog.log('[updateUrl] Updated URL:', newUrl, 'form:', formName, 'recordId:', currentRecordIdForUrl);
                }
            } else {
                cmaLog.warn('[updateUrl] CMA.url not available');
            }
        } catch (e) {
            cmaLog.warn('[updateUrl] Could not update URL:', e.message);
        }
    }

    /**
     * Check if API response requires login and handle redirect
     * @param {object} data - API response data
     * @returns {boolean} - true if login is required (redirect happens)
     */
    checkRequireLogin(data) {
        if (data && data.requireLogin) {
            this.showError('Sessie verlopen. Opnieuw inloggen...');
            setTimeout(() => {
                window.top.location = 'default.php?forcelogin=J';
            }, 1500);
            return true;
        }
        return false;
    }

    /**
     * Show error message persistently in the detail panel
     * @param {string} message - Error message to display
     * @param {boolean|object} options - If boolean: alsoNotify. If object: { alsoNotify, details, level }
     *   level 'warning': the message is about the user's input (a required field left
     *   empty, no record selected), not a fault — it is shown as a neutral 'validation'
     *   message, goes to the dev panel as a warning and never to the server error log.
     */
    showError(message, options = false) {
        // Handle legacy boolean parameter for backwards compatibility
        const opts = typeof options === 'object' ? options : { alsoNotify: options };
        let alsoNotify = opts.alsoNotify || false;
        const details = opts.details || '';
        const source = opts.source || 'FormController';
        const messageType = opts.level === 'warning' ? 'validation' : 'error';

        if (opts.level === 'warning') {
            cmaLog.warn('[CMA Warning]', message);
            if (typeof CmaErrorHandler !== 'undefined') {
                CmaErrorHandler.reportWarning(message, { source: source, url: window.location.href });
            }
        } else {
            cmaLog.error('[CMA Error]', message);
            if (details) {
                cmaLog.error('[CMA Error Details]', details);
            }

            // Report to dev error panel
            if (typeof CmaErrorHandler !== 'undefined') {
                CmaErrorHandler.reportServerError(source, message, {
                    url: window.location.href,
                    debug: details || null,
                    form: this.jsonForm
                });
            }
        }

        // Show persistent error in detail panel content area
        const detailContent = this.detailPanel?.querySelector('.detail-content');
        if (detailContent) {
            // Remove any existing error
            const existingError = detailContent.querySelector('lib-message.persistent-error, .persistent-error');
            if (existingError) existingError.remove();

            // Use lib-message web component if available
            if (customElements.get('lib-message')) {
                const errorEl = document.createElement('lib-message');
                errorEl.className = 'persistent-error';
                errorEl.setAttribute('type', messageType);
                errorEl.setAttribute('closable', '');
                // Only show details to admins/developers
                if (details && window.CMA?.formConfig?.showDetails) {
                    errorEl.setAttribute('details', details);
                }
                // If message contains HTML (like <br> from field captions), use innerHTML
                // Otherwise use textContent for safety
                if (message.includes('<br>') || message.includes('<br/>') || message.includes('<br />') || message.includes('<')) {
                    errorEl.innerHTML = message;
                } else {
                    errorEl.textContent = message;
                }
                detailContent.insertBefore(errorEl, detailContent.firstChild);
            } else {
                // Fallback to legacy HTML
                const errorDiv = document.createElement('div');
                errorDiv.className = 'persistent-error';
                let detailsHtml = '';
                if (details && window.CMA?.formConfig?.showDetails) {
                    detailsHtml = `<details class="error-details"><summary>Details</summary><pre>${this.escapeHtml(details)}</pre></details>`;
                }
                errorDiv.innerHTML = `
                    <div class="error-icon">⚠</div>
                    <div class="error-message">${this.escapeHtml(message)}${detailsHtml}</div>
                    <button class="error-close" onclick="this.parentElement.remove()">×</button>
                `;
                detailContent.insertBefore(errorDiv, detailContent.firstChild);
            }
        } else {
            // Fallback to top notification if no detail panel
            alsoNotify = true;
        }

        if (alsoNotify) {
            this.showTopNotification(message, messageType, 0); // 0 = persistent
        }
    }

    /**
     * Clear any persistent error display
     */
    clearError() {
        const errorDiv = this.detailPanel?.querySelector('lib-message.persistent-error, .persistent-error');
        if (errorDiv) {
            errorDiv.remove();
        }
    }

    /**
     * Show success message as top notification
     */
    /**
     * Server-side failures that did not stop the save (an audit-log insert
     * that failed after the record was written). The server only fills this
     * for admins and developers; everyone else gets an empty list.
     */
    showWarnings(warnings) {
        if (!Array.isArray(warnings) || warnings.length === 0) return;
        warnings.forEach((text) => {
            if (window.libToast) libToast.error(text, { duration: 15000 });
        });
    }

    showSuccess(message) {
        this.showTopNotification(message, 'success');
    }

    /**
     * Show a top notification bar using lib-toaster component
     * @param {string} message - Message to display
     * @param {string} type - 'success', 'error', 'warning', or 'info'
     * @param {number} duration - Duration in ms (0 for persistent)
     */
    showTopNotification(message, type = 'info', duration = 3000) {
        // duration=0 means persistent (no auto-dismiss)
        libToast.show(message, type, duration);
    }

    /**
     * Mark the fields the server rejected (result.validation = {field: message}) and
     * focus the first one, switching to its tab if needed.
     * @param {Object} validation
     */
    markServerValidationErrors(validation) {
        if (!this.mainForm) return;
        let first = null;
        for (const name of Object.keys(validation)) {
            const el = this.mainForm.querySelector(`[name="${name}"]`)
                || this.mainForm.querySelector(`[data-field="${name}"]`);
            if (!el) continue;
            el.classList.add('invalid');
            el.setAttribute('data-error-short', validation[name]);
            if (!first) first = el;
        }
        if (first) {
            this.focusInvalidField(first);
        }
    }

    /**
     * The form's field values as the afterPostUrl receives them: new FormData(form)
     * plus the value components (CMA_VALUE_COMPONENTS). lib-combo is not
     * form-associated, so FormData only carries its `<field>__label` input; the
     * pickers and the radio group only are where the engine has ElementInternals.
     * Their .value is set the way collectFormData() posts it for the save, so the
     * afterpost handler sees the same field values the record was saved with.
     * Fields whose name starts with `_` are internal and stay as FormData has them.
     *
     * @returns {FormData}
     */
    afterPostFormData() {
        const body = this.mainForm ? new FormData(this.mainForm) : new FormData();
        if (!this.mainForm) return body;
        this.mainForm.querySelectorAll(CMA_VALUE_COMPONENTS).forEach(field => {
            const name = field.getAttribute('name');
            if (!name || name.startsWith('_')) return;
            body.set(name, this.componentFieldValue(field));
        });
        return body;
    }

    /**
     * Execute the form's afterPostUrl after a save or delete.
     *
     * The classic CMA posted the whole form to this URL from the browser (a hidden
     * auto-submitted form): every field, its `_old_*` value, the changelog and
     * `formid/recid/recdescr/table/copy_id/close/nextpage`. Sites use that page as the
     * database trigger Access does not have (cma_afterpost: mail, sync, cache
     * invalidation). Same contract here: a same-origin POST with the session cookies,
     * `_changelog_type` = add | edit | delete. The response is shown only when it has
     * visible content (redirect/close-only pages are ignored).
     *
     * @param {number|string} recordId  saved or deleted record id
     * @param {string} [changeType]     'add' | 'edit' | 'delete' (default from the form)
     * @param {FormData} [snapshot]     field values captured before the form was cleared (delete)
     */
    async executeAfterPost(recordId, changeType = null, snapshot = null) {
        this._dataChanged = true;
        if (!this.afterPostUrl) return;
        const url = this.afterPostUrl.replace('[ID]', recordId);
        try {
            const body = snapshot || this.afterPostFormData();
            for (const key of Array.from(body.keys())) {
                if (key.startsWith('action')) body.delete(key);
            }
            const type = changeType || (document.getElementById('_changelog_type')?.value) || 'edit';
            body.set('_changelog_type', type);
            body.set('formid', String(this.config.sourceFormId || this.formId || ''));
            body.set('formname', String(this.jsonForm || ''));
            body.set('recid', String(recordId ?? ''));
            body.set('recdescr', String(this.getRecordDescription ? (this.getRecordDescription() || '') : ''));
            body.set('table', String(this.config.tableName || ''));
            body.set('copy_id', String(document.getElementById('_changelog_copy_id')?.value || ''));
            body.set('close', '');
            body.set('nextpage', '');
            const parentField = this.mainForm?.querySelector('[name="__ParentField"]')?.value;
            const parentValue = this.mainForm?.querySelector('[name="__ParentValue"]')?.value;
            if (parentField && !body.has(parentField)) body.set(parentField, parentValue || '');

            const response = await fetch(url, { method: 'POST', body, credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status} ${response.statusText}`);
            }
            const html = await response.text();

            // Check if response has visible content (not just redirects/close scripts)
            if (html) {
                const withoutScripts = html.replace(/<script[\s\S]*?<\/script>/gi, '');
                const textOnly = withoutScripts.replace(/<[^>]*>/g, '').trim();
                if (textOnly.length > 0) {
                    this.showHtmlResponsePopup(html, 'Nabewerking');
                }
            }
        } catch (error) {
            cmaLog.error('[executeAfterPost] Failed:', error.message);
            this.showTopNotification('Nabewerking mislukt: ' + error.message, 'error', 0);
        }
    }

    /**
     * Show HTML response in a popup window
     * Used when form post returns HTML instead of JSON (e.g., cma_afterpost.php output)
     * @param {string} htmlContent - HTML content to display
     * @param {string} title - Window title
     */
    showHtmlResponsePopup(htmlContent, title = 'Resultaat') {
        // The HTML goes in as window content (6th argument). Writing into the window
        // afterwards is not possible: lib_OpenWindowCentered builds a div in this
        // document and returns no handle.
        lib_OpenWindowCentered('', 'post_result', 800, 600, title, htmlContent);

        // Also refresh the list since a post occurred
        this.loadList();
    }

    /**
     * Check if we're running in a popup context (either window.open, iframe popup, or sidepanel)
     * NOTE: Being inside main.php's content iframe is NOT a popup - it's the main content area
     */
    isInPopup() {
        // Check for real popup (window.open)
        if (window.opener) {
            return true;
        }
        // Check for sidepanel
        try {
            if (lib_IsInSidePanel()) {
                return true;
            }
        } catch (e) {
            // cmaLog.log('[isInPopup] Cross-origin sidepanel check:', e.message);
        }
        // Check for iframe popup (lib_OpenWindowCentered creates iframe-based popups)
        // But exclude main.php's content iframe - that's not a popup
        try {
            if (self !== top) {
                // Check if we're in a centered popup (has close function) but NOT main content area
                const hasPopupClose = typeof parent.lib_OpenWindowCenteredClose === 'function';
                const isMainContent = parent.document && parent.document.getElementById('frmContent');
                // Only consider it a popup if it has popup close AND we're not the main content frame
                if (hasPopupClose && !isMainContent) {
                    return true;
                }
                // Also check if parent explicitly marked us as a popup
                if (parent.window && parent.window._isPopupContext) {
                    return true;
                }
            }
        } catch (e) {
            // cmaLog.log('[isInPopup] Cross-origin popup check:', e.message);
        }
        return false;
    }

    /**
     * Close form and refresh parent list
     * @param {string|null} recordId - Record ID for targeted refresh
     * @param {boolean} deleted - True if record was deleted
     */
    async closeForm(recordId = null, deleted = false) {
        if (this.hasUnsavedChanges()) {
            const changeSummary = this.formatChangeSummary();
            const confirmed = await libConfirm('Je hebt niet-opgeslagen wijzigingen.' + changeSummary, {
                title: 'Niet-opgeslagen wijzigingen',
                confirmText: 'Scherm verlaten',
                cancelText: 'Annuleren',
                type: 'warning',
                html: true
            });
            if (!confirmed) {
                return;
            }
        }

        // Check if this is an "add related record" popup (updatevalues parameter)
        const urlParams = new URLSearchParams(window.location.search);
        const updateValuesField = urlParams.get('updatevalues');
        // Nothing was written while this form was open: the parent's list is still
        // current, so closing must not reload it (or the whole parent page).
        const parentNeedsRefresh = this._dataChanged || deleted;
        // cmaLog.log('closeForm: recordId=', recordId, 'deleted=', deleted, 'updateValuesField=', updateValuesField, 'url=', window.location.href);

        // Handle real popup (window.open)
        if (window.opener) {
            try {
                // Find the opener's cmaForm - check .form-layout first (sidebar layout)
                let openerCmaForm = null;
                const openerFormLayout = window.opener.document.querySelector('.form-layout');
                if (openerFormLayout && openerFormLayout._cmaController) {
                    openerCmaForm = openerFormLayout._cmaController;
                    // cmaLog.log('closeForm: Found _cmaController on opener .form-layout');
                } else if (window.opener.cmaForm) {
                    openerCmaForm = window.opener.cmaForm;
                    // cmaLog.log('closeForm: Found cmaForm on opener');
                }

                // Special handling for "add related record" - refresh specific combobox
                if (updateValuesField && recordId && !deleted && openerCmaForm) {
                    if (typeof openerCmaForm.refreshComboOptions === 'function') {
                        openerCmaForm.refreshComboOptions(updateValuesField, recordId);
                        // cmaLog.log('Refreshed combobox in opener:', updateValuesField, 'with new ID:', recordId);
                    }
                } else if (!parentNeedsRefresh) {
                    // viewed only — leave the opener as it is
                } else if (this.parentID && openerCmaForm &&
                    typeof openerCmaForm.refreshSubformList === 'function' &&
                    openerCmaForm.refreshSubformList(this.jsonForm || this.formId)) {
                    // Subform record: its list is a subform tab in the opener,
                    // not the opener's own list
                } else if (openerCmaForm) {
                    if (deleted && recordId && typeof openerCmaForm.removeRowFromList === 'function') {
                        // Delete: remove row immediately (sync)
                        openerCmaForm.removeRowFromList(recordId);
                    } else if (recordId && typeof openerCmaForm.refreshRow === 'function') {
                        // Save with recordId: use refreshRow (preserves search/filter state)
                        // refreshRow handles fallback to loadList if row not found (new record)
                        openerCmaForm.refreshRow(recordId);
                    } else if (typeof openerCmaForm.loadList === 'function') {
                        // Fallback: reload the list
                        openerCmaForm.loadList();
                    } else {
                        window.opener.location.reload();
                    }
                } else {
                    // Fall back to full page reload
                    window.opener.location.reload();
                }
            } catch (e) {
                // cmaLog.log('[closeForm] Cross-origin opener access, trying reload:', e.message);
                try {
                    window.opener.location.reload();
                } catch (e2) {
                    // cmaLog.log('[closeForm] Cannot access opener for reload:', e2.message);
                }
            }
            window.close();
            return;
        }

        // Handle sidepanel
        try {
            if (lib_IsInSidePanel()) {
                cmaLog.log('[closeForm] in sidepanel, updateValuesField=', updateValuesField, 'recordId=', recordId, 'deleted=', deleted);
                if (updateValuesField && recordId && !deleted) {
                    cmaLog.log('[closeForm] calling refreshParentCombobox');
                    this.refreshParentCombobox(updateValuesField, recordId);
                } else if (parentNeedsRefresh) {
                    // Try to refresh the parent's list before closing
                    this.refreshParentList(recordId, deleted);
                }
                // Close the sidepanel
                parent.lib_CloseSidePanel(true); // skipConfirm since we already checked
                return;
            }
        } catch (e) {
            cmaLog.warn('Error closing sidepanel:', e);
        }

        // Handle iframe popup (lib_OpenWindowCentered)
        // Note: lib_OpenWindowCentered creates the popup in top.document, so parent=top
        try {
            // cmaLog.log('closeForm: self!==top:', self !== top, 'lib_OpenWindowCenteredClose exists:', typeof parent.lib_OpenWindowCenteredClose === 'function');
            if (self !== top && typeof parent.lib_OpenWindowCenteredClose === 'function') {
                // For "add related record" popup, refresh the combobox instead of the list
                // cmaLog.log('closeForm: iframe popup, updateValuesField=', updateValuesField, 'recordId=', recordId, 'deleted=', deleted);
                if (updateValuesField && recordId && !deleted) {
                    // cmaLog.log('closeForm: calling refreshParentCombobox');
                    this.refreshParentCombobox(updateValuesField, recordId);
                } else if (parentNeedsRefresh) {
                    // Try to refresh the parent's list before closing
                    this.refreshParentList(recordId, deleted);
                }
                // URL parity with the sidepanel: clear the popup's URL state so
                // closing a popup updates the URL just like closing a sidepanel
                // does. Best-effort — never block the close.
                try {
                    const topWin = window.top || window;
                    if (topWin.CMA && topWin.CMA.url) {
                        const urlState = topWin.CMA.url.parse();
                        topWin.CMA.url.update({
                            form: urlState.form,
                            recordId: urlState.recordId || null,
                            isNew: false,
                            subform: null, subformId: null, isSubformNew: false,
                            subsubform: null, subsubformId: null, isSubsubformNew: false
                        }, true);
                    }
                } catch (e) {
                    cmaLog.warn('[closeForm] Could not clear popup URL:', e.message);
                }
                // Close the popup
                parent.lib_OpenWindowCenteredClose();
                return;
            }
        } catch (e) {
            cmaLog.warn('Error closing iframe popup:', e);
        }

        // Not in a popup. Return to the list deterministically. history.back()
        // is unreliable for a deep-linked record: there may be no in-app history
        // entry to return to, so the URL would not revert to the list (this is
        // the recurring "close doesn't change the URL" bug). The unsaved-changes
        // prompt was already handled at the top of closeForm; clear the dirty
        // flag so the navigation below doesn't prompt a second time.
        this.setDirty(false);
        try {
            const topWin = window.top || window;
            if (topWin.CMA && topWin.CMA.url) {
                const st = topWin.CMA.url.parse();
                if (st.form) {
                    const listPage = topWin.CMA.url.toPageUrl({ form: st.form });
                    if (typeof topWin.loadPage === 'function') {
                        topWin.loadPage(listPage); // loads the list + sets /cma/form/<form>
                    } else {
                        topWin.location.href = topWin.CMA.url.build({ form: st.form });
                    }
                    return;
                }
            }
        } catch (e) {
            cmaLog.warn('[closeForm] Could not navigate to list on close:', e.message);
        }

        // Fallback: no form context available — go back.
        history.back();
    }

    /**
     * Find the controller of the form that opened this popup/sidepanel.
     * Handles the page structures the CMA opens forms in: the opener/parent
     * document itself, a details_iframe, or any other iframe inside it.
     * @returns {Object|null} The opener's controller, or null when not found
     */
    findParentController() {
        const host = window.opener || parent;
        if (!host || host === window) {
            return null;
        }

        // Structure 1: controller on the host's .form-layout element (sidebar layout)
        const hostFormLayout = host.document.querySelector('.form-layout');
        if (hostFormLayout && hostFormLayout._cmaController &&
            typeof hostFormLayout._cmaController.loadList === 'function') {
            return hostFormLayout._cmaController;
        }

        // Structure 2: host has cmaForm directly (legacy/global reference)
        if (host.cmaForm && typeof host.cmaForm.loadList === 'function') {
            return host.cmaForm;
        }

        // Structure 3: details_iframe containing form.php with a controller
        const detailsIframe = host.document.getElementById('details_iframe');
        if (detailsIframe && detailsIframe.contentWindow) {
            const iframeFormLayout = detailsIframe.contentWindow.document.querySelector('.form-layout');
            if (iframeFormLayout && iframeFormLayout._cmaController &&
                typeof iframeFormLayout._cmaController.loadList === 'function') {
                return iframeFormLayout._cmaController;
            }
            if (detailsIframe.contentWindow.cmaForm &&
                typeof detailsIframe.contentWindow.cmaForm.loadList === 'function') {
                return detailsIframe.contentWindow.cmaForm;
            }
        }

        // Structure 4: any other iframe in the host document
        const iframes = host.document.getElementsByTagName('iframe');
        for (let i = 0; i < iframes.length; i++) {
            try {
                const iframeFormLayout = iframes[i].contentWindow?.document?.querySelector('.form-layout');
                if (iframeFormLayout && iframeFormLayout._cmaController &&
                    typeof iframeFormLayout._cmaController.loadList === 'function') {
                    return iframeFormLayout._cmaController;
                }
                if (iframes[i].contentWindow &&
                    iframes[i].contentWindow.cmaForm &&
                    typeof iframes[i].contentWindow.cmaForm.loadList === 'function') {
                    return iframes[i].contentWindow.cmaForm;
                }
            } catch (e) {
                // Cross-origin iframe - skip
            }
        }

        return null;
    }

    /**
     * A record edited in a subform popup is shown in a list that belongs to the
     * parent form, not to this one. Ask the nearest form with that tab to reload it, so
     * the change is visible right away, without waiting for the popup to close.
     * @returns {boolean} true when the parent refreshed a subform list
     */
    refreshParentSubformList() {
        if (!this.parentID) {
            return false;
        }
        try {
            return this.formLayersBelow().some(layout => layout._cmaController &&
                typeof layout._cmaController.refreshSubformList === 'function' &&
                layout._cmaController.refreshSubformList(this.jsonForm || this.formId));
        } catch (e) {
            cmaLog.warn('refreshParentSubformList error:', e);
            return false;
        }
    }

    /**
     * Refresh the parent page's list after save/delete in popup
     * Handles various page structures (form.php, frameset, etc.)
     * @param {string|null} recordId - If provided, try to update just this row
     * @param {boolean} deleted - If true, remove the row instead of updating it
     */
    refreshParentList(recordId = null, deleted = false) {
        try {
            // A subform record lives in a subform tab of the parent, not in the
            // parent's own list — refreshRow() there would look up an id from a
            // different table, and the changed row would stay as it was.
            if (this.refreshParentSubformList()) {
                return;
            }

            // Find the parent's cmaForm instance
            const parentCmaForm = this.findParentController();

            // If we found cmaForm, refresh the list
            if (parentCmaForm) {
                if (deleted && recordId) {
                    // Delete: remove the row from the list immediately (sync operation)
                    if (typeof parentCmaForm.removeRowFromList === 'function') {
                        // cmaLog.log('refreshParentList: Removing row', recordId);
                        parentCmaForm.removeRowFromList(recordId);
                        return;
                    }
                }
                // For save: try refreshRow first (preserves search/filter state)
                // refreshRow updates just the changed row; if row not found (new record), it falls back to loadList
                if (recordId && typeof parentCmaForm.refreshRow === 'function') {
                    // cmaLog.log('refreshParentList: Using refreshRow for record', recordId);
                    // Call refreshRow - it handles fallback to loadList internally
                    parentCmaForm.refreshRow(recordId);
                    return;
                }
                // Fallback: reload the full list
                // cmaLog.log('refreshParentList: Reloading full list with forceRefresh');
                parentCmaForm.loadList(true);
                return;
            }

            // No cmaForm found - try to reload details_iframe or parent
            const detailsIframe = parent.document.getElementById('details_iframe');
            if (detailsIframe && detailsIframe.contentWindow) {
                // cmaLog.log('refreshParentList: Reloading details_iframe');
                detailsIframe.contentWindow.location.reload();
                return;
            }

            // Last resort - schedule reload after popup closes
            // cmaLog.log('refreshParentList: No cmaForm found, will reload parent');
            setTimeout(function() {
                try {
                    parent.location.reload();
                } catch (e) {
                    // cmaLog.log('[refreshParentList] Cannot reload parent:', e.message);
                }
            }, 100);
        } catch (e) {
            cmaLog.warn('refreshParentList error:', e);
        }
    }

    /**
     * The .form-layout of every other form on screen, the layer just below this one first. Every sidepanel hangs in the top document, so
     * "parent" is the same window for each layer: the panels from the top one down, and the host document itself last.
     * @returns {HTMLElement[]}
     */
    formLayersBelow() {
        const host = window.opener || parent;
        const vensters = Array.from(host.document.getElementsByTagName('iframe')).reverse().map(f => f.contentWindow);
        const layouts = [];
        for (const venster of [...vensters, host]) {
            try {
                const layout = venster && venster !== window ? venster.document.querySelector('.form-layout') : null;
                if (layout) layouts.push(layout);
            } catch (e) {
                // Cross-origin iframe: not a form of the CMA
            }
        }
        return layouts;
    }

    /**
     * The .form-layout whose plus button opened this form.
     * @returns {HTMLElement|null}
     */
    findAddRelatedOpener() {
        return this.formLayersBelow().find(layout => typeof layout._addRelatedCallback === 'function') || null;
    }

    /**
     * Refresh a specific combobox in the parent page after adding a related record
     * @param {string} fieldName - Field name of the combobox to refresh
     * @param {string} newRecordId - ID of the newly created record to select
     */
    refreshParentCombobox(fieldName, newRecordId) {
        try {
            // The form (or inline row) with the plus button left a callback on its own .form-layout: that is the one to refresh.
            const opener = this.findAddRelatedOpener();
            if (opener) {
                cmaLog.log('[refreshParentCombobox] Using formLayout._addRelatedCallback, newRecordId:', newRecordId);
                opener._addRelatedCallback(newRecordId);
                return;
            }

            // Find the parent's cmaForm instance (same logic as refreshParentList)
            let parentCmaForm = null;

            // Structure 1: Parent has cmaForm directly
            if (parent.cmaForm && typeof parent.cmaForm.refreshComboOptions === 'function') {
                parentCmaForm = parent.cmaForm;
            }

            // Structure 2: Parent has details_iframe containing form.php with cmaForm
            if (!parentCmaForm) {
                const detailsIframe = parent.document.getElementById('details_iframe');
                if (detailsIframe && detailsIframe.contentWindow &&
                    detailsIframe.contentWindow.cmaForm &&
                    typeof detailsIframe.contentWindow.cmaForm.refreshComboOptions === 'function') {
                    parentCmaForm = detailsIframe.contentWindow.cmaForm;
                }
            }

            // Structure 3: Look for cmaForm in any iframe
            if (!parentCmaForm) {
                const iframes = parent.document.getElementsByTagName('iframe');
                for (let i = 0; i < iframes.length; i++) {
                    try {
                        if (iframes[i].contentWindow &&
                            iframes[i].contentWindow.cmaForm &&
                            typeof iframes[i].contentWindow.cmaForm.refreshComboOptions === 'function') {
                            parentCmaForm = iframes[i].contentWindow.cmaForm;
                            break;
                        }
                    } catch (e) {
                        // cmaLog.log('[refreshParentCombobox] Cross-origin iframe skipped:', e.message);
                    }
                }
            }

            // If we found cmaForm, refresh the combobox (detail form context)
            if (parentCmaForm) {
                cmaLog.log('[refreshParentCombobox] Refreshing', fieldName, 'with new ID', newRecordId);
                parentCmaForm.refreshComboOptions(fieldName, newRecordId);
                return;
            }

            // Fallback: try the global callback if set (on parent or top)
            if (typeof parent._cmaAddRelatedCallback === 'function') {
                // cmaLog.log('refreshParentCombobox: Using parent callback');
                parent._cmaAddRelatedCallback(newRecordId);
                return;
            }
            if (typeof top._cmaAddRelatedCallback === 'function') {
                // cmaLog.log('refreshParentCombobox: Using top callback');
                top._cmaAddRelatedCallback(newRecordId);
                return;
            }

            cmaLog.warn('refreshParentCombobox: Could not find parent cmaForm or callback');
        } catch (e) {
            cmaLog.warn('refreshParentCombobox error:', e);
        }
    }

    /**
     * Escape HTML
     */
    escapeHtml(text) {
        if (text === null || text === undefined) return '';
        const div = document.createElement('div');
        div.textContent = String(text);
        return div.innerHTML;
    }

    // =========================================================================
    // SUSPEND / RESUME - Used by DOM page cache for instant navigation
    // =========================================================================

    /**
     * Suspend the controller when caching the page.
     * Removes document/window-level listeners, aborts fetches, clears timers,
     * and saves body classes so the page can be detached from the DOM.
     */
    suspend() {
        if (this._suspended) return;
        this._suspended = true;
        // cmaLog.log('[CmaFormController] Suspending:', this._instanceId, 'form:', this.jsonForm);

        // Save form-related body classes before they get cleared
        const FORM_CLASSES = ['has-record', 'is-creating', 'mode-detail', 'mode-tree', 'mode-table', 'has-subform', 'is-dirty', 'data-loading'];
        this._savedBodyClasses = FORM_CLASSES.filter(cls => document.body.classList.contains(cls));

        // Remove document/window-level listeners (keep element-level ones intact)
        // These would fire for the wrong form if left attached while suspended
        this._suspendedListeners = [];
        const keepListeners = [];
        for (const entry of this._trackedListeners) {
            if (entry.element === document || entry.element === window) {
                try {
                    entry.element.removeEventListener(entry.event, entry.handler, entry.options);
                } catch (e) {
                    cmaLog.warn('[suspend] Failed to remove listener:', entry.event, e);
                }
                this._suspendedListeners.push(entry);
            } else {
                keepListeners.push(entry);
            }
        }
        this._trackedListeners = keepListeners;

        // Abort any pending fetches
        if (this._abortController) {
            this._abortController.abort();
            this._abortController = null;
        }

        // Note: cmaCheckUnsavedChanges is now a persistent DOM-driven handler,
        // no need to clear/reassign per form.

        // Clear timers
        CMA.utils.cancelPopupWatch();
        if (this.listLoadingTimer) {
            clearTimeout(this.listLoadingTimer);
            this.listLoadingTimer = null;
        }
        if (this.loadingTimer) {
            clearTimeout(this.loadingTimer);
            this.loadingTimer = null;
        }
    }

    /**
     * Resume a suspended controller when restoring from cache.
     * Re-adds document/window listeners, creates a new AbortController,
     * restores body classes, and refreshes list data in the background.
     */
    resume() {
        if (!this._suspended) return;
        this._suspended = false;
        // cmaLog.log('[CmaFormController] Resuming:', this._instanceId, 'form:', this.jsonForm);

        // Re-add suspended document/window listeners
        if (this._suspendedListeners) {
            for (const entry of this._suspendedListeners) {
                try {
                    entry.element.addEventListener(entry.event, entry.handler, entry.options);
                } catch (e) {
                    cmaLog.warn('[resume] Failed to re-add listener:', entry.event, e);
                }
                this._trackedListeners.push(entry);
            }
            this._suspendedListeners = null;
        }

        // Create new AbortController for future fetches
        this._abortController = new AbortController();

        // Restore saved body classes
        if (this._savedBodyClasses) {
            for (const cls of this._savedBodyClasses) {
                document.body.classList.add(cls);
            }
            this._savedBodyClasses = null;
        }

        // Note: cmaCheckUnsavedChanges is now a persistent DOM-driven handler,
        // no need to re-register per form.

        // Re-bind DOM references that loadList/loadRecord read from document
        // (the cached elements are back in the DOM now)
        this.listContent = document.getElementById('listContent');
        this.listPanel = document.getElementById('listPanel');
        this.detailPanel = document.getElementById('detailPanel');
        this.detailContent = document.getElementById('detailContent');
        this.loadingOverlay = document.getElementById('loadingOverlay');
        this.noDataMessage = document.getElementById('noDataMessage');

        // NOTE: We intentionally do NOT call loadList() here.
        // The cached DOM already contains the visible list data.
        // Calling loadList would clear the list and show a loading state,
        // defeating the purpose of instant cache restore.
    }

    /**
     * Destroy the form controller and clean up all resources
     * Called before creating a new controller when navigating between forms
     */
    destroy() {
        // cmaLog.log('CmaFormController: Destroying instance for formId:', this.formId);

        // State is now stored in DOM (data attributes and classes), so it automatically
        // cleans up when the DOM is replaced. We just need to clean up non-DOM references.
        // The getters/setters for isDirty, originalValues, mainForm, currentRecordId
        // all read from DOM, so no manual cleanup needed for those.

        // Clean up DOM reference to prevent stale controller access
        if (this.formLayout && this.formLayout._cmaController === this) {
            delete this.formLayout._cmaController;
        }

        // Remove tracked event listeners (document, window, etc.)
        this.removeTrackedListeners();

        // Destroy all CKEditor instances to prevent stale references
        if (typeof CKEDITOR !== 'undefined' && CKEDITOR.instances) {
            for (const name in CKEDITOR.instances) {
                if (CKEDITOR.instances.hasOwnProperty(name)) {
                    try {
                        CKEDITOR.instances[name].destroy(true);
                    } catch (e) {
                        cmaLog.warn('Failed to destroy CKEditor instance:', name, e);
                    }
                }
            }
        }

        // Destroy inline editor (removes document-level event listeners)
        if (this.inlineEditor && typeof this.inlineEditor.destroy === 'function') {
            this.inlineEditor.destroy();
            this.inlineEditor = null;
        }

        // Destroy all subform inline editors
        this.destroySubformEditors();
        this.subformEditors = null;

        // Destroy column manager
        if (this.columnManager && typeof this.columnManager.destroy === 'function') {
            this.columnManager.destroy();
            this.columnManager = null;
        }

        // Destroy infinite scroll
        if (this.infiniteScroll && typeof this.infiniteScroll.destroy === 'function') {
            this.infiniteScroll.destroy();
            this.infiniteScroll = null;
        }

        // Disconnect toolbar resize observer
        if (this._toolbarResizeObserver) {
            this._toolbarResizeObserver.disconnect();
            this._toolbarResizeObserver = null;
        }

        // Clear abort controller
        if (this._abortController) {
            this._abortController.abort();
            this._abortController = null;
        }

        // Clear popup check interval
        CMA.utils.cancelPopupWatch();

        // Clear list loading timer
        if (this.listLoadingTimer) {
            clearTimeout(this.listLoadingTimer);
            this.listLoadingTimer = null;
        }

        // Clear tree event handler references (listeners are removed by removeTrackedListeners)
        this._treeEventsBound = false;
        this._treeClickHandler = null;
        this._treeDblclickHandler = null;

        // Clear list item event handler references
        this._listItemEventsBound = false;
        this._listItemClickHandler = null;

        // Clean up callbacks stored on form-layout element (NO GLOBALS)
        // Use different name since formLayout already declared above in this method
        const formLayoutForCleanup = document.querySelector('.form-layout');
        if (formLayoutForCleanup) {
            delete formLayoutForCleanup._fileSelectCallback;
            delete formLayoutForCleanup._cropCallback;
            delete formLayoutForCleanup._addRelatedCallback;
            // Clear controller reference
            if (formLayoutForCleanup._cmaController === this) {
                formLayoutForCleanup._cmaController = null;
            }
        }
    }
}

// Export to CMA namespace (NOT directly on window)
// CMA is the single namespace for this application
window.CMA = window.CMA || {};
CMA.FormController = CmaFormController;

// Persistent unsaved changes handler — registered once, not per form.
// Looks up the active controller via DOM at check time.
// Mag dit scherm verlaten worden? Vraagt het bij een echte wijziging, met de lijst van gewijzigde velden. De schil vraagt het bij
// het openen van een andere pagina (main.js, loadPage), het zijpaneel bij het sluiten (library.js, lib_CloseSidePanel) met
// opties.confirmText 'Scherm verlaten'.
window.cmaCheckUnsavedChanges = (opties = {}) => {
    return new Promise(resolve => {
        // Vraag het aan de formulieren zelf. Elk formulier weet of er een record
        // geladen is én of er echt een veld veranderd is; een losse class weet dat
        // niet. Die class was hier de terugval en ging vanzelf aan — lib-combo en
        // lib-switch sturen bij het vullen een change uit — waardoor de vraag ook
        // kwam in een lijstweergave zonder record.
        const dirty = Array.from(document.querySelectorAll('.form-layout')).some(fl => {
            const c = fl._cmaController;
            return c && typeof c.hasUnsavedChanges === 'function'
                ? c.hasUnsavedChanges()
                : fl.dataset.isdirty === 'true';
        });
        if (!dirty) {
            resolve(true);
            return;
        }
        // Toon wélke velden het betreft. Een waarschuwing zonder die lijst dwingt je
        // te gokken of je iets kwijtraakt; de andere drie dialogen tonen hem al.
        // De opsomming komt van het formulier dat daadwerkelijk wijzigingen heeft.
        const viesFormulier = Array.from(document.querySelectorAll('.form-layout'))
            .find(fl => fl._cmaController && fl._cmaController.hasUnsavedChanges());
        const changeSummary = viesFormulier
            ? viesFormulier._cmaController.formatChangeSummary()
            : '';
        libConfirm('Er zijn niet-opgeslagen wijzigingen.' + changeSummary, {
            title: 'Niet-opgeslagen wijzigingen',
            confirmText: opties.confirmText || 'Pagina verlaten',
            cancelText: 'Annuleren',
            type: 'warning',
            html: true
        }).then(function(leave) {
            resolve(leave);
        });
    });
};

/**
 * Get the storage key for form state (uses DOM-based controller lookup)
 */
function getFormStateKey() {
    // Try to get form name from multiple sources for robustness
    // 1. From controller (if initialized)
    const controller = CMA.FormController.getController();
    if (controller && controller.jsonForm) {
        // cmaLog.log('[FormState] Key from controller:', controller.jsonForm);
        return 'form_state_' + controller.jsonForm;
    }

    // 2. From URL parameter (works before controller is initialized)
    const urlParams = new URLSearchParams(window.location.search);
    const formParam = urlParams.get('form') || urlParams.get('jsonForm');
    if (formParam) {
        // cmaLog.log('[FormState] Key from URL param:', formParam);
        return 'form_state_' + formParam;
    }

    // 3. From clean URL path: /cma/form/{formName} or /cma/form/{formName}/{id}
    const pathMatch = window.location.pathname.match(/\/form\/([^\/]+)/);
    if (pathMatch && pathMatch[1]) {
        // cmaLog.log('[FormState] Key from clean URL:', pathMatch[1]);
        return 'form_state_' + pathMatch[1];
    }

    // 4. From data attribute on form-layout element
    const formLayout = document.querySelector('.form-layout[data-json-form]');
    if (formLayout && formLayout.dataset.jsonForm) {
        // cmaLog.log('[FormState] Key from data attribute:', formLayout.dataset.jsonForm);
        return 'form_state_' + formLayout.dataset.jsonForm;
    }

    // cmaLog.log('[FormState] No form key found');
    return null;
}

/**
 * Save form layout state (list panel width) to localStorage
 */
function saveFormState() {
    const formKey = getFormStateKey();
    // cmaLog.log('[FormState] saveFormState called, formKey=', formKey);
    if (!formKey) return;

    const leftList = document.getElementById('leftlist');
    const state = {};

    // Save list width (vertical fold position)
    if (leftList) {
        state.listWidth = leftList.style.width || leftList.offsetWidth + 'px';
    }

    // De hoogte van de subform-sectie staat hier NIET. Die hoort bij de sleepbalk
    // en wordt door cma-fold zelf bewaard (cma_fold_form_foldH). Hem hier ook
    // opschrijven levert twee opslagplekken voor dezelfde maat op, die uiteen
    // gaan lopen zodra je er aan sleept.

    // cmaLog.log('[FormState] saving state=', state);
    try {
        localStorage.setItem(formKey, JSON.stringify(state));
        // cmaLog.log('[FormState] saved to localStorage key:', formKey);
    } catch (e) {
        cmaLog.error('[FormState] localStorage error', e.message);
    }
}

/**
 * Restore form layout state from localStorage
 */
function restoreFormState() {
    const formKey = getFormStateKey();
    // cmaLog.log('[FormState] restoreFormState called, formKey=', formKey);
    if (!formKey) return;


    try {
        const saved = localStorage.getItem(formKey);
        // cmaLog.log('[FormState] loaded from localStorage:', saved);
        if (saved) {
            const state = JSON.parse(saved);
            // cmaLog.log('[FormState] parsed state=', state);

            // Restore list width (vertical fold position)
            const leftList = document.getElementById('leftlist');
            if (leftList && state.listWidth) {
                leftList.style.width = state.listWidth;
                // Disable transition for initial load
                leftList.style.transition = 'none';
                setTimeout(() => {
                    leftList.style.transition = '';
                }, 50);
            }

        }
    } catch (e) {
        cmaLog.error('[FormState] restoreFormState error', e.message);
    }

}

/**
 * Initialize draggable fold bar
 */
// @deprecated Fold bars now use <cma-fold> web component — these are no-op stubs
function initFoldBar() {}


/**
 * Initialize horizontal fold bar between detail form and subforms
 * Uses CSS variables for height calculations
 */
function initHorizontalFoldBar() {}


// Record counter and column filters. CMA.utils.setRecordCount keeps the counter
// empty while a column filter is on; the event clears it at once when a filter
// is set, and writes it again when the last filter is removed. The owner of the
// count is asked, not remembered: the table's infinite scroller when it has one,
// otherwise the controller of the form on screen.
if (!window._cmaKolomFilterTellerGebonden) {
    window._cmaKolomFilterTellerGebonden = true;
    // "Kolommen kiezen" in a table's menu opens the side panel instead of lib-table's own dialog.
    document.addEventListener('lib-table-choose-columns', function (e) {
        const listContent = document.getElementById('listContent');
        if (!listContent || !listContent.contains(e.target)) return;
        const formLayout = document.querySelector('.form-layout');
        const ctrl = formLayout ? formLayout._cmaController : null;
        if (ctrl && typeof ctrl.showColumnSelector === 'function') {
            e.preventDefault();
            ctrl.showColumnSelector();
        }
    });

    document.addEventListener('column-filter-change', function (e) {
        const listContent = document.getElementById('listContent');
        if (!listContent || !listContent.contains(e.target)) return;
        if (e.detail && e.detail.active) {
            CMA.utils.setRecordCount(null);
            return;
        }
        const table = e.target.querySelector('table');
        if (table && table._cmaScroller && !table._cmaScroller.destroyed) {
            table._cmaScroller.updateRecordCountDisplay();
            return;
        }
        const formLayout = document.querySelector('.form-layout');
        const ctrl = formLayout ? formLayout._cmaController : null;
        if (ctrl && ctrl._tableData) {
            ctrl.updateRecordCount(ctrl._tableData.count || 0, ctrl._tableData.totalCount);
        }
    });
}

// Initialize when DOM is ready
document.addEventListener('DOMContentLoaded', function() {
    // cmaLog.log('[FormState] DOMContentLoaded fired');
    // Small delay to ensure cmaForm is initialized
    setTimeout(function() {
        // cmaLog.log('[FormState] Starting initialization after delay');
        restoreFormState();
        initFoldBar();
        initHorizontalFoldBar();
    }, 100);
});
