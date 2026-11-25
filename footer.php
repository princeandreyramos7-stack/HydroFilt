        <!-- ═══ PAGE CONTENT ENDS ═══ -->

    </div><!-- /.hf-content-inner -->
</main><!-- /.hf-main -->

</div><!-- /.hf-wrapper -->

<!-- =========================================================
     SCRIPTS
     ========================================================= -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz"
        crossorigin="anonymous"></script>

<script>
(function () {
    'use strict';

    /* ── Sidebar toggle ──────────────────────────────────────────────── */
    var toggleBtn = document.getElementById('sidebarToggle');
    var sidebar   = document.getElementById('hfSidebar');

    if (toggleBtn && sidebar) {
        function updateSidebarExpanded() {
            var expanded = window.innerWidth < 992
                ? sidebar.classList.contains('hf-sidebar--open')
                : !document.body.classList.contains('sidebar-collapsed');
            toggleBtn.setAttribute('aria-expanded', String(expanded));
        }

        toggleBtn.addEventListener('click', function () {
            if (window.innerWidth < 992) {
                sidebar.classList.toggle('hf-sidebar--open');
            } else {
                document.body.classList.toggle('sidebar-collapsed');
            }
            updateSidebarExpanded();
        });

        document.addEventListener('click', function (e) {
            if (window.innerWidth < 992
                && !sidebar.contains(e.target)
                && !toggleBtn.contains(e.target)) {
                sidebar.classList.remove('hf-sidebar--open');
                updateSidebarExpanded();
            }
        });
        window.addEventListener('resize', updateSidebarExpanded);
        updateSidebarExpanded();
    }

    /* ── Settings sub-menu accordion ────────────────────────────────── */
    /* ── Session timeout warning ─────────────────────────────────────── */
    var SESSION_MS  = <?= SESSION_LIFETIME * 1000 ?>;
    var WARN_BEFORE = 60000;   // warn 60 s before expiry
    var lastActive  = Date.now();
    var warnShown   = false;

    ['click','keydown','mousemove','touchstart'].forEach(function (ev) {
        document.addEventListener(ev, function () {
            lastActive = Date.now();
            warnShown  = false;
            var w = document.getElementById('sessionWarning');
            if (w) w.classList.add('d-none');
        }, { passive: true });
    });

    setInterval(function () {
        var idle = Date.now() - lastActive;
        if (!warnShown && idle >= SESSION_MS - WARN_BEFORE) {
            warnShown = true;
            var w = document.getElementById('sessionWarning');
            if (w) w.classList.remove('d-none');
        }
        if (idle >= SESSION_MS) {
            window.location.href = '<?= url('logout.php') ?>?reason=timeout';
        }
    }, 10000);

})();
</script>

<!-- Session expiry warning toast -->
<div id="sessionWarning" class="position-fixed bottom-0 end-0 p-3 d-none" style="z-index:9999">
    <div class="toast show shadow border-warning" role="alert" aria-live="assertive">
        <div class="toast-header bg-warning text-dark">
            <i class="bi bi-clock-fill me-2"></i>
            <strong class="me-auto">Session Expiring Soon</strong>
            <button type="button" class="btn-close"
                    onclick="document.getElementById('sessionWarning').classList.add('d-none')"
                    aria-label="Close"></button>
        </div>
        <div class="toast-body">
            Your session will expire in about 1 minute.
            Click anywhere or interact with the page to stay logged in.
            <div class="mt-2 d-flex gap-2">
                <a href="<?= url('logout.php') ?>" class="btn btn-sm btn-outline-danger">
                    Logout now
                </a>
            </div>
        </div>
    </div>
</div>

<script>
window.HF_SYSTEM_STATUS = <?= json_encode(['status' => $systemStatus, 'url' => url('system_status_feed.php')], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="<?= asset('js/system-status.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/system-status.js') ?>"></script>
</body>
</html>
