
/**
 * HydroFilt Filtration Control
 * Queues manual commands and displays only ESP32-confirmed physical state.
 */
(function () {
    'use strict';

    var cfg = window.HydroFiltFiltration || {};
    cfg.currentReasons = cfg.initialReasons || [];

    var state = {
        filtrationOn: cfg.filtrationOn === true,
        online: cfg.deviceOnline === true,
        confirmed: ['on', 'running', 'off', 'idle', 'completed'].indexOf(
            String(cfg.filtStatus || '').toLowerCase()
        ) !== -1,
        canControl: cfg.canControl === true,
        pendingAction: cfg.hasPending ? cfg.pendingAction : '',
        pendingCommandId: cfg.pendingCommandId || 0,
        commandExecuted: false,
        commandBaseFiltrationOn: cfg.filtrationOn === true,
        commandControlledState: false,
        inFlight: false,
        csrfToken: cfg.csrfToken || ''
    };

    function byId(id) {
        return document.getElementById(id);
    }

    var btnStart = byId('hf-btn-start');
    var btnStop = byId('hf-btn-stop');

    var normalPumpBtn = byId('normalPumpBtn');

    var normalPumpOn = String(
        (byId('normalPumpStatusText') || {}).textContent || ''
    ).trim().toUpperCase() === 'ON';

    var normalPumpCommandControlled = false;
    var statusRequestInFlight = false;
    var commandStatusRequestInFlight = false;

    var confirmStart = byId('hf-confirm-start');
    var statusBadge = byId('hf-filt-status-badge');
    var statusText = byId('hf-filt-status-text');
    var deviceIndicator = byId('hf-device-online-indicator');

    var pendingNotice = byId('hf-pending-notice');
    var pendingCmdText = byId('hf-pending-cmd-text');
    var pendingStatusText = byId('hf-pending-status-text');

    var spinner = byId('hf-cmd-spinner');
    var spinnerText = byId('hf-cmd-spinner-text');

    var resultArea = byId('hf-cmd-result');

    var conditionBox = byId('hf-water-condition');
    var conditionIcon = byId('hf-condition-icon');
    var conditionLabel = byId('hf-condition-label');
    var conditionReasons = byId('hf-condition-reasons');
    var conditionNote = byId('hf-condition-note');

    var modalElement = byId('hf-start-confirm-modal');
    var modalSummary = byId('hf-start-confirm-summary');
    var modalReasons = byId('hf-start-confirm-reasons');

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function showResult(type, message) {
        if (!resultArea) return;

        resultArea.innerHTML =
            '<div class="alert ' +
            (type === 'success' ? 'alert-success' : 'alert-danger') +
            ' small mt-2 mb-0 py-2">' +
            escapeHtml(message) +
            '</div>';
    }

    function isNormalAction(action) {
        return action === 'start_normal_pump' ||
               action === 'stop_normal_pump';
    }

    function renderButtonAvailability() {
        var busy = state.inFlight || !!state.pendingAction;

        if (btnStart) {
            btnStart.disabled =
                busy ||
                !state.online ||
                !state.canControl ||
                !state.confirmed;
        }

        if (btnStop) {
            btnStop.disabled =
                busy ||
                !state.online ||
                !state.canControl ||
                !state.confirmed;
        }

        if (normalPumpBtn) {
            normalPumpBtn.disabled =
                busy ||
                !state.online ||
                !state.canControl;
        }
    }

    function setLoading(loading, action) {
        state.inFlight = loading;

        renderButtonAvailability();

        if (confirmStart) {
            confirmStart.disabled = loading;
        }

        if (spinner) {
            spinner.classList.toggle('d-none', !loading);
        }

        if (spinnerText && loading) {
            spinnerText.textContent = isNormalAction(action)
                ? 'Sending pump command...'
                : action === 'start'
                    ? 'Sending filtration start command...'
                    : 'Sending filtration stop command...';
        }
    }

    function setDeviceOnline(online) {
        state.online = online;

        if (deviceIndicator) {
            deviceIndicator.className =
                'fw-semibold ' +
                (online ? 'text-success' : 'text-secondary');

            deviceIndicator.innerHTML =
                '<span class="hf-dot ' +
                (online ? 'hf-dot--green' : 'hf-dot--gray') +
                ' me-1"></span>' +
                (online ? 'Online' : 'Offline');
        }

        renderButtonAvailability();
    }

    function setPhysicalStatus(filtrationStatus, online) {
        var running =
            online &&
            (
                filtrationStatus === 'on' ||
                filtrationStatus === 'running'
            );

        var stopped =
            online &&
            ['off', 'idle', 'completed'].indexOf(
                filtrationStatus
            ) !== -1;

        state.confirmed = running || stopped;

        if (
            state.pendingAction &&
            !isNormalAction(state.pendingAction)
        ) {
            renderButtonAvailability();
            return;
        }

        state.filtrationOn = running;
        state.commandBaseFiltrationOn = running;

        if (statusText) {
            statusText.textContent =
                !state.confirmed
                    ? 'UNKNOWN'
                    : running ? 'ON' : 'OFF';
        }

        if (statusBadge) {
            statusBadge.className =
                (
                    running
                        ? 'hf-filtration-status-running'
                        : 'hf-filtration-status-off'
                ) + ' mb-3';
        }

        if (btnStart) {
            btnStart.classList.toggle('d-none', running);
        }

        if (btnStop) {
            btnStop.classList.toggle('d-none', !running);

            btnStop.innerHTML =
                '<i class="bi bi-stop-circle me-2"></i>' +
                'STOP FILTRATION';
        }

        renderButtonAvailability();
    }

    function getReasons(reading) {
        var limits = cfg.thresholds || {};
        var reasons = [];

        var ph =
            reading.ph !== null &&
            reading.ph !== undefined
                ? parseFloat(reading.ph)
                : null;

        var turbidity =
            reading.turbidity_before !== null &&
            reading.turbidity_before !== undefined
                ? parseFloat(reading.turbidity_before)
                : null;

        var temperature =
            reading.temperature !== null &&
            reading.temperature !== undefined
                ? parseFloat(reading.temperature)
                : null;

        if (
            ph !== null &&
            (ph < limits.phMin || ph > limits.phMax)
        ) {
            reasons.push({
                reason: 'pH is outside the configured range',
                reading: ph.toFixed(2) + ' pH',
                limit: limits.phMin + '–' +
                       limits.phMax + ' pH'
            });
        }

        if (
            turbidity !== null &&
            (
                turbidity < 0 ||
                turbidity > limits.turbidityMax
            )
        ) {
            reasons.push({
                reason: 'Turbidity exceeds the configured limit',
                reading: turbidity.toFixed(1) + ' NTU',
                limit: '≤ ' + limits.turbidityMax + ' NTU'
            });
        }

        if (
            temperature !== null &&
            (
                temperature < limits.tempMin ||
                temperature > limits.tempMax
            )
        ) {
            reasons.push({
                reason: 'Temperature is outside the configured range',
                reading: temperature.toFixed(1) + ' °C',
                limit: limits.tempMin + '–' +
                       limits.tempMax + ' °C'
            });
        }

        var tds =
            reading.tds !== null &&
            reading.tds !== undefined
                ? parseFloat(reading.tds)
                : null;

        if (
            tds !== null &&
            limits.tdsMax !== null &&
            limits.tdsMax !== undefined &&
            (tds < 0 || tds > limits.tdsMax)
        ) {
            reasons.push({
                reason: 'TDS is outside the configured range',
                reading: tds.toFixed(1) + ' ppm',
                limit: '0–' + limits.tdsMax + ' ppm'
            });
        }

        return {
            reasons: reasons,
            hasData:
                ph !== null ||
                turbidity !== null ||
                temperature !== null ||
                tds !== null
        };
    }

    function renderReasons(reasons) {
        return reasons.map(function (item) {
            return (
                '<div class="small mb-2">' +
                '<strong>Reason:</strong> ' +
                escapeHtml(item.reason) +
                '<br><strong>Reading:</strong> ' +
                escapeHtml(item.reading) +
                '<br><strong>Limit:</strong> ' +
                escapeHtml(item.limit) +
                '</div>'
            );
        }).join('');
    }

    var serverClockOffset =
        cfg.serverTime - Date.now();

    var currentReading = cfg.initialReading;

    function readingIsFresh(reading) {
        if (!reading || !reading.recorded_at) {
            return false;
        }

        var timestamp = Date.parse(
            reading.recorded_at.replace(' ', 'T') +
            cfg.timezoneOffset
        );

        var age =
            Date.now() +
            serverClockOffset -
            timestamp;

        return (
            Number.isFinite(age) &&
            age >= 0 &&
            age < cfg.freshnessSeconds * 1000
        );
    }

    function updateWaterCondition(reading, online) {
        online = online && readingIsFresh(reading);

        [
            ['ph', 'ph', 2, 'pH'],
            ['turbidity', 'turbidity_before', 1, 'NTU'],
            ['temperature', 'temperature', 1, '°C'],
            ['tds', 'tds', 1, 'ppm']
        ].forEach(function (metric) {
            var element =
                byId('hf-reading-' + metric[0]);

            var value =
                online && reading
                    ? reading[metric[1]]
                    : null;

            if (element) {
                element.textContent =
                    value !== null &&
                    value !== undefined &&
                    Number.isFinite(Number(value))
                        ? Number(value).toFixed(metric[2]) +
                          ' ' + metric[3]
                        : 'NO DATA';
            }
        });

        var condition =
            online && reading
                ? getReasons(reading)
                : {
                    reasons: [],
                    hasData: false
                };

        var needsAttention =
            condition.reasons.length > 0;

        var normal =
            condition.hasData &&
            !needsAttention;

        if (conditionBox) {
            conditionBox.className =
                'alert mb-0 ' +
                (
                    needsAttention
                        ? 'alert-warning'
                        : normal
                            ? 'alert-success'
                            : 'alert-secondary'
                );
        }

        if (conditionIcon) {
            conditionIcon.className =
                'bi fs-4 ' +
                (
                    needsAttention
                        ? 'bi-exclamation-triangle-fill'
                        : normal
                            ? 'bi-check-circle-fill'
                            : 'bi-dash-circle'
                );
        }

        if (conditionLabel) {
            conditionLabel.textContent =
                needsAttention
                    ? 'NEEDS FILTRATION'
                    : normal
                        ? 'WITHIN MONITORED LIMITS'
                        : 'NO DATA';
        }

        if (conditionReasons) {
            conditionReasons.innerHTML =
                renderReasons(condition.reasons);

            conditionReasons.classList.toggle(
                'd-none',
                !needsAttention
            );
        }

        if (conditionNote) {
            conditionNote.textContent =
                normal
                    ? 'Current readings are within the configured monitoring thresholds.'
                    : 'A water condition will appear after current sensor data is received.';

            conditionNote.classList.toggle(
                'd-none',
                needsAttention
            );
        }

        cfg.currentReasons = condition.reasons;
        cfg.hasCurrentReadings = condition.hasData;
    }

    function updateStartModal() {
        var reasons = cfg.currentReasons || [];

        if (modalSummary) {
            modalSummary.textContent =
                reasons.length
                    ? 'Current monitored readings indicate that filtration is needed.'
                    : cfg.hasCurrentReadings
                        ? 'Current monitored readings do not indicate an abnormal condition. You may still start filtration manually.'
                        : 'No current sensor data is available. You may still request filtration manually.';
        }

        if (modalReasons) {
            modalReasons.innerHTML =
                renderReasons(reasons);
        }
    }

    function renderNormalPump(confirmedOn) {
        normalPumpOn = confirmedOn;

        var pumpStatusText =
            byId('normalPumpStatusText');

        var pumpStatusBox =
            byId('normalPumpStatusBox');

        if (pumpStatusText) {
            pumpStatusText.textContent =
                confirmedOn ? 'ON' : 'OFF';
        }

        if (pumpStatusBox) {
            pumpStatusBox.className =
                (
                    confirmedOn
                        ? 'hf-filtration-status-running'
                        : 'hf-filtration-status-off'
                ) + ' mb-3';
        }

        if (normalPumpBtn) {
            normalPumpBtn.innerHTML =
                confirmedOn
                    ? '<i class="bi bi-stop-circle me-2"></i>STOP PUMP'
                    : '<i class="bi bi-play-circle me-2"></i>START PUMP';

            normalPumpBtn.classList.toggle(
                'btn-danger',
                confirmedOn
            );

            normalPumpBtn.classList.toggle(
                'btn-primary',
                !confirmedOn
            );
        }

        renderButtonAvailability();
    }

    function updatePending(action, commandId) {
        state.pendingAction = action;
        state.pendingCommandId =
            Number(commandId) || 0;

        state.commandBaseFiltrationOn =
            state.filtrationOn;

        if (action === 'start') {
            if (btnStart) {
                btnStart.classList.add('d-none');
            }

            if (btnStop) {
                btnStop.classList.remove('d-none');

                btnStop.innerHTML =
                    '<i class="bi bi-hourglass-split me-2"></i>' +
                    'STARTING...';
            }

            if (statusText) {
                statusText.textContent = 'STARTING';
            }

        } else if (action === 'stop') {
            if (btnStop) {
                btnStop.innerHTML =
                    '<i class="bi bi-hourglass-split me-2"></i>' +
                    'STOPPING...';
            }

            if (statusText) {
                statusText.textContent = 'STOPPING';
            }

        } else if (normalPumpBtn) {
            normalPumpBtn.innerHTML =
                action === 'start_normal_pump'
                    ? '<i class="bi bi-hourglass-split me-2"></i>STARTING PUMP...'
                    : '<i class="bi bi-hourglass-split me-2"></i>STOPPING PUMP...';
        }

        if (pendingNotice) {
            pendingNotice.classList.remove('d-none');
        }

        if (pendingCmdText) {
            pendingCmdText.textContent =
                action.replace(/_/g, ' ');
        }

        if (pendingStatusText) {
            pendingStatusText.textContent = 'pending';
        }

        renderButtonAvailability();
    }

    function sendCommand(action) {
        if (!state.online || !state.canControl) {
            showResult(
                'error',
                'Device offline or control unavailable.'
            );
            return;
        }

        if (state.inFlight || state.pendingAction) {
            showResult(
                'error',
                'A pump command is still pending. Wait for confirmation before another command.'
            );
            return;
        }

        if (
            !isNormalAction(action) &&
            !state.confirmed
        ) {
            showResult(
                'error',
                'Filtration state is not confirmed.'
            );
            return;
        }

        setLoading(true, action);

        if (resultArea) {
            resultArea.innerHTML = '';
        }

        // Show immediate request state.
        // Do not claim that the physical relay is ON yet.

        if (action === 'start') {
            if (btnStart) {
                btnStart.classList.add('d-none');
            }

            if (btnStop) {
                btnStop.classList.remove('d-none');
                btnStop.disabled = true;

                btnStop.innerHTML =
                    '<i class="bi bi-hourglass-split me-2"></i>' +
                    'STARTING...';
            }

        } else if (action === 'stop') {
            if (btnStop) {
                btnStop.innerHTML =
                    '<i class="bi bi-hourglass-split me-2"></i>' +
                    'STOPPING...';
            }

        } else if (normalPumpBtn) {
            normalPumpBtn.innerHTML =
                action === 'start_normal_pump'
                    ? 'STARTING PUMP...'
                    : 'STOPPING PUMP...';
        }

        fetch(cfg.commandUrl, {
            method: 'POST',
            credentials: 'same-origin',

            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },

            body: JSON.stringify({
                action: action,
                device_id: cfg.deviceId,
                _csrf_token: state.csrfToken
            })

        }).then(function (response) {
            return response.json().then(function (data) {
                return {
                    status: response.status,
                    data: data
                };
            });

        }).then(function (result) {
            if (
                !result.data.success ||
                !result.data.command_id
            ) {
                throw new Error(
                    result.data.message ||
                    'The command could not be queued.'
                );
            }

            updatePending(
                action,
                result.data.command_id
            );

            showResult(
                'success',
                result.data.message ||
                'Command queued; waiting for ESP32 confirmation.'
            );

            pollCommandStatus();

        }).catch(function (error) {
            showResult(
                'error',
                error.message ||
                'Network error: could not reach the server.'
            );

            // A command may have reached the server
            // even if its response was lost.

            pollStatus();

            if (action === 'start' && btnStop) {
                btnStop.innerHTML =
                    '<i class="bi bi-stop-circle me-2"></i>' +
                    'STOP FILTRATION';
            }

        }).finally(function () {
            setLoading(false, action);

            if (!state.pendingAction) {
                if (btnStart) {
                    btnStart.classList.toggle(
                        'd-none',
                        state.filtrationOn
                    );
                }

                if (btnStop) {
                    btnStop.classList.toggle(
                        'd-none',
                        !state.filtrationOn
                    );
                }

                if (normalPumpBtn) {
                    renderNormalPump(normalPumpOn);
                }
            }

            renderButtonAvailability();
        });
    }

    function pollCommandStatus() {
        if (
            !cfg.commandStatusUrl ||
            !state.pendingCommandId ||
            commandStatusRequestInFlight
        ) {
            return;
        }

        commandStatusRequestInFlight = true;

        var url =
            cfg.commandStatusUrl +
            '?ajax=command_status&command_id=' +
            encodeURIComponent(state.pendingCommandId);

        fetch(url, {
            method: 'GET',
            cache: 'no-store',
            credentials: 'same-origin',

            headers: {
                'Accept': 'application/json'
            }

        }).then(function (response) {
            if (!response.ok) {
                throw new Error(
                    'HTTP ' + response.status
                );
            }

            return response.json();

        }).then(function (data) {
            if (!data.success || !data.command) {
                return;
            }

            var commandStatus =
                String(
                    data.command.status || ''
                ).toLowerCase();

            if (pendingStatusText) {
                pendingStatusText.textContent =
                    commandStatus || 'pending';
            }

            if (
                ['executed', 'failed', 'cancelled'].indexOf(
                    commandStatus
                ) === -1
            ) {
                return;
            }

            var completedAction =
                state.pendingAction;

            state.pendingAction = '';
            state.pendingCommandId = 0;

            if (pendingNotice) {
                pendingNotice.classList.add('d-none');
            }

            if (commandStatus === 'executed') {
                if (
                    completedAction === 'start' ||
                    completedAction === 'stop'
                ) {
                    state.filtrationOn =
                        completedAction === 'start';

                    setPhysicalStatus(
                        completedAction === 'start'
                            ? 'on'
                            : 'off',
                        state.online
                    );

                    showResult(
                        'success',
                        completedAction === 'start'
                            ? 'Filtration started successfully.'
                            : 'Filtration stopped successfully.'
                    );

                } else if (
                    isNormalAction(completedAction)
                ) {
                    renderNormalPump(
                        completedAction ===
                        'start_normal_pump'
                    );

                    showResult(
                        'success',
                        completedAction ===
                        'start_normal_pump'
                            ? 'Normal pump started successfully.'
                            : 'Normal pump stopped successfully.'
                    );
                }

            } else {
                showResult(
                    'error',
                    commandStatus === 'failed'
                        ? 'COMMAND FAILED' +
                          (
                              data.command.result_note
                                  ? ': ' +
                                    data.command.result_note
                                  : ''
                          )
                        : 'Command was cancelled.'
                );
            }

            // Refresh the ESP32-reported status.
            pollStatus();

            renderButtonAvailability();

        }).catch(function () {
            // Do not assume that a pump changed
            // state when confirmation fails.

        }).finally(function () {
            commandStatusRequestInFlight = false;
        });
    }

    function pollStatus() {
        if (
            !cfg.statusUrl ||
            statusRequestInFlight
        ) {
            return;
        }

        pollCommandStatus();

        statusRequestInFlight = true;

        fetch(cfg.statusUrl, {
            method: 'GET',
            cache: 'no-store',
            credentials: 'same-origin',

            headers: {
                'Accept': 'application/json'
            }

        }).then(function (response) {
            if (!response.ok) {
                throw new Error(
                    'HTTP ' + response.status
                );
            }

            return response.json();

        }).then(function (data) {
            var reading =
                data.reading || data.data;

            currentReading = reading;

            if (data.thresholds) {
                cfg.thresholds = {
                    phMin: data.thresholds.ph_min,
                    phMax: data.thresholds.ph_max,

                    turbidityMax:
                        data.thresholds.turbidity_before_max,

                    tempMin:
                        data.thresholds.temp_min,

                    tempMax:
                        data.thresholds.temp_max,

                    tdsMax:
                        data.thresholds.tds_max
                };
            }

            var online = !!(
                data.success &&
                reading &&
                reading.device_online === true
            );

            setDeviceOnline(online);

            if (
                !state.pendingAction ||
                isNormalAction(state.pendingAction)
            ) {
                setPhysicalStatus(
                    reading &&
                    reading.filtration_status
                        ? String(
                            reading.filtration_status
                        ).toLowerCase()
                        : 'unknown',
                    online
                );
            }

            if (
                !state.pendingAction &&
                reading &&
                reading.normal_pump_status
            ) {
                var normalStatus =
                    String(
                        reading.normal_pump_status
                    ).toLowerCase();

                if (
                    normalStatus === 'on' ||
                    normalStatus === 'off'
                ) {
                    renderNormalPump(
                        normalStatus === 'on'
                    );
                }
            }

            updateWaterCondition(
                reading,
                online
            );

        }).catch(function () {
            currentReading = null;

            setDeviceOnline(false);

            setPhysicalStatus(
                'unknown',
                false
            );

            updateWaterCondition(
                null,
                false
            );

        }).finally(function () {
            statusRequestInFlight = false;
        });
    }

    if (btnStart) {
        btnStart.addEventListener(
            'click',
            function () {
                if (!state.online) {
                    return;
                }

                updateStartModal();

                if (
                    window.bootstrap &&
                    modalElement
                ) {
                    window.bootstrap.Modal
                        .getOrCreateInstance(
                            modalElement
                        ).show();
                }
            }
        );
    }

    if (confirmStart) {
        confirmStart.addEventListener(
            'click',
            function () {
                if (
                    window.bootstrap &&
                    modalElement
                ) {
                    window.bootstrap.Modal
                        .getOrCreateInstance(
                            modalElement
                        ).hide();
                }

                sendCommand('start');
            }
        );
    }

    if (btnStop) {
        btnStop.addEventListener(
            'click',
            function () {
                if (
                    window.confirm(
                        'Stop Filtration? The stop command will be queued for ESP32 confirmation.'
                    )
                ) {
                    sendCommand('stop');
                }
            }
        );
    }

    if (normalPumpBtn) {
        normalPumpBtn.addEventListener(
            'click',
            function () {
                if (!state.online) {
                    return;
                }

                if (normalPumpOn) {
                    sendCommand(
                        'stop_normal_pump'
                    );
                } else {
                    sendCommand(
                        'start_normal_pump'
                    );
                }
            }
        );
    }

    // Expire outdated readings automatically.
    // Never queue automatic pump commands.

    window.setInterval(function () {
        updateWaterCondition(
            currentReading,
            state.online
        );
    }, 1000);

    if (
        cfg.statusUrl &&
        cfg.refreshMs > 0
    ) {
        window.setInterval(
            pollStatus,
            cfg.refreshMs
        );

        window.setInterval(function () {
            if (state.pendingCommandId) {
                pollCommandStatus();
            }
        }, 250);

        window.setTimeout(
            pollStatus,
            1500
        );
    }

}());