(function () {
    'use strict';
    var config = window.HF_SYSTEM_STATUS;
    if (!config) return;
    function render(status) {
        ['device', 'wifi', 'gsm'].forEach(function (key) {
            var value = status[key];
            var color = {ONLINE: 'green', CONNECTED: 'green', AVAILABLE: 'green',
                OFFLINE: 'red', DISCONNECTED: 'red', UNAVAILABLE: 'yellow'}[value] || 'gray';
            document.querySelectorAll('[data-system-dot="' + key + '"]').forEach(function (dot) {
                dot.classList.remove('hf-dot--green', 'hf-dot--red', 'hf-dot--yellow', 'hf-dot--gray');
                dot.classList.add('hf-dot--' + color);
                dot.parentElement.title = key.toUpperCase() + ': ' + value;
            });
            document.querySelectorAll('[data-system-text="' + key + '"]').forEach(function (label) {
                label.textContent = value;
            });
        });
    }
    render(config.status);
    async function refresh() {
        try {
            var response = await fetch(config.url, {cache: 'no-store', credentials: 'same-origin'});
            if (!response.ok) throw new Error('Status unavailable');
            var status = await response.json();
            if (!status.device || !status.wifi || !status.gsm) throw new Error('Invalid status');
            render(status);
        } catch (error) {
            render({device: 'OFFLINE', wifi: 'UNKNOWN', gsm: 'UNKNOWN'});
        }
        setTimeout(refresh, 5000);
    }
    refresh();
})();
