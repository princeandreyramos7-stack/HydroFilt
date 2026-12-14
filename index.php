<?php
/** HydroFilt public landing page. */
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="HydroFilt Water Quality Monitoring and Filtration System for Barangay San Jose, Quirino, Isabela.">
    <title><?= e(APP_NAME) ?> — Water Monitoring and Filtration System</title>
    <link href="<?= asset('vendor/bootstrap-icons/font/bootstrap-icons.min.css') ?>" rel="stylesheet">
    <style>
        :root { color-scheme: dark; font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
        * { box-sizing: border-box; }
        html, body { margin: 0; min-height: 100%; }
        body { background: #031a35; }

        .landing {
            position: relative; isolation: isolate; min-height: 100svh; overflow: hidden;
            display: grid; grid-template-rows: auto 1fr auto; color: #fff;
            background: #031a35 url('<?= e(asset('images/hydrofilt-landing-water.png')) ?>') center / cover no-repeat;
        }
        .landing::before {
            content: ""; position: absolute; inset: 0; z-index: -2;
            background: rgba(2, 20, 45, .62);
        }
        .landing::after {
            content: ""; position: absolute; inset: 0; z-index: -1;
            background: linear-gradient(180deg, rgba(1, 17, 39, .4) 0%, transparent 44%, rgba(1, 15, 34, .54) 100%);
        }
        .landing-header {
            display: flex; align-items: center; justify-content: space-between; gap: 1rem;
            width: min(1180px, calc(100% - 2rem)); margin: 0 auto; padding: 1.25rem 0;
        }
        .brand {
            display: inline-flex; align-items: center; gap: .6rem; color: #fff;
            font-size: 1.15rem; font-weight: 750; letter-spacing: .01em; text-decoration: none;
        }
        .brand-mark {
            display: grid; place-items: center; width: 2.25rem; height: 2.25rem;
            border-radius: 50%; color: #79d5ff; background: rgba(25, 142, 230, .18);
            border: 1px solid rgba(151, 220, 255, .28);
        }
        .header-actions, .hero-actions { display: flex; align-items: center; justify-content: center; gap: .75rem; }
        .button {
            display: inline-flex; align-items: center; justify-content: center;
            min-width: 7.25rem; min-height: 2.75rem; padding: .7rem 1.25rem;
            border: 1px solid transparent; border-radius: .55rem; color: #fff;
            font-weight: 650; line-height: 1; text-decoration: none;
            transition: background-color .15s ease, border-color .15s ease;
        }
        button.button { font-family: inherit; font-size: inherit; cursor: pointer; }
        .button-primary { background: #168eea; border-color: #168eea; }
        .button-primary:hover, .button-primary:focus-visible { background: #0879ce; border-color: #0879ce; }
        .button-outline { background: rgba(4, 29, 59, .2); border-color: rgba(255, 255, 255, .72); }
        .button-outline:hover, .button-outline:focus-visible { background: rgba(255, 255, 255, .12); border-color: #fff; }
        .header-actions .button { min-width: auto; min-height: 2.35rem; padding: .58rem 1rem; font-size: .9rem; }
        .hero {
            align-self: center; width: min(760px, calc(100% - 2rem)); margin: 0 auto;
            padding: 3rem 0 7rem; text-align: center;
        }
        .hero h1 {
            margin: 0; font-size: clamp(3.4rem, 10vw, 6.6rem); line-height: .95;
            letter-spacing: -.055em; text-shadow: 0 3px 24px rgba(0, 13, 32, .38);
        }
        .hero p {
            margin: 1.25rem auto 2rem; color: rgba(255, 255, 255, .86);
            font-size: clamp(1rem, 2.5vw, 1.3rem); line-height: 1.55;
        }
        .landing-footer {
            position: relative; z-index: 2; padding: 1.35rem 1rem;
            color: rgba(255, 255, 255, .68); font-size: .85rem; text-align: center;
        }
        .waves {
            position: absolute; right: 0; bottom: 0; left: 0; z-index: 0;
            width: 100%; height: clamp(80px, 13vw, 150px); pointer-events: none;
        }
        .registration-overlay {
            display: none; position: fixed; inset: 0; z-index: 1000;
            align-items: center; justify-content: center; padding: 1rem;
            background: rgba(1, 16, 36, .76);
        }
        .registration-overlay.is-open { display: flex; }
        .registration-frame {
            width: min(900px, 92vw); height: min(700px, 88vh); border: 0;
            border-radius: 14px; background: #fff; box-shadow: 0 24px 70px rgba(0, 0, 0, .4);
        }
        body.modal-open { overflow: hidden; }
        @media (max-width: 540px) {
            .landing-header { align-items: flex-start; }
            .header-actions { gap: .4rem; }
            .header-actions .button { padding-inline: .72rem; }
            .hero { padding-top: 2rem; }
            .hero-actions { flex-direction: column; }
            .hero-actions .button { width: min(100%, 17rem); }
        }
    </style>
    <link href="<?= asset('css/sjqibms-theme.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/sjqibms-theme.css') ?>" rel="stylesheet">
</head>
<body>
<div class="landing">
    <header class="landing-header">
        <a class="brand" href="<?= e(url('index.php')) ?>" aria-label="HydroFilt home">
            <span class="brand-mark"><i class="bi bi-droplet-fill" aria-hidden="true"></i></span>
            <span>HydroFilt</span>
        </a>
    </header>

    <main class="hero">
        <h1>HydroFilt</h1>
        <p>Water Monitoring and Filtration System</p>
        <div class="hero-actions">
            <a class="button button-primary" href="<?= e(url('login.php')) ?>">Login</a>
            <button class="button button-outline" type="button" data-open-registration>Register</button>
        </div>
    </main>

    <footer class="landing-footer">HydroFilt &copy; 2026 | Barangay San Jose, Quirino, Isabela</footer>

    <svg class="waves" viewBox="0 0 1440 150" preserveAspectRatio="none" aria-hidden="true">
        <path fill="rgba(22, 142, 234, .16)" d="M0,86 C220,135 380,38 620,83 C850,126 1060,48 1440,91 L1440,150 L0,150 Z"/>
        <path fill="rgba(3, 30, 61, .76)" d="M0,112 C260,65 445,142 720,104 C995,67 1180,124 1440,88 L1440,150 L0,150 Z"/>
    </svg>
</div>

<div class="registration-overlay" id="landingRegistrationModal" aria-hidden="true">
    <iframe class="registration-frame" id="registrationFrame"
            title="HydroFilt registration form"
            data-src="<?= e(url('register.php?embedded=1')) ?>"></iframe>
</div>
<script>
(function () {
    'use strict';
    var modal = document.getElementById('landingRegistrationModal');
    var frame = document.getElementById('registrationFrame');
    function openRegistration() {
        if (!frame.getAttribute('src')) frame.src = frame.dataset.src;
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open');
    }
    function closeRegistration() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');
    }
    document.querySelectorAll('[data-open-registration]').forEach(function (button) {
        button.addEventListener('click', openRegistration);
    });
    modal.addEventListener('click', function (event) {
        if (event.target === modal) closeRegistration();
    });
    window.addEventListener('message', function (event) {
        if (event.origin === window.location.origin && event.data === 'close-hydrofilt-registration') closeRegistration();
    });
    // Fit the popup to the form so there is no empty space below it.
    var resizeObserver = null;
    function fitFrame() {
        try {
            var doc = frame.contentDocument;
            var header = doc && doc.querySelector('.hf-register-modal-header');
            var body = doc && doc.querySelector('.hf-register-modal-body');
            if (!header || !body || !doc.querySelector('.hf-register-modal.is-open')) { frame.style.height = ''; return; }
            var maxHeight = Math.floor(window.innerHeight * 0.88);
            frame.style.height = Math.min(header.offsetHeight + body.scrollHeight, maxHeight) + 'px';
        } catch (error) {
            frame.style.height = '';
        }
    }
    window.addEventListener('resize', fitFrame);
    frame.addEventListener('load', function () {
        try {
            var frameUrl = new URL(frame.contentWindow.location.href);
            if (frameUrl.origin === window.location.origin && !frameUrl.pathname.endsWith('/register.php')) {
                window.location.href = frameUrl.href;
                return;
            }
            if (resizeObserver) resizeObserver.disconnect();
            var form = frame.contentDocument && frame.contentDocument.querySelector('.hf-register-modal-body');
            if (form && 'ResizeObserver' in window) {
                resizeObserver = new ResizeObserver(fitFrame);
                Array.prototype.forEach.call(form.children, function (child) { resizeObserver.observe(child); });
            }
            fitFrame();
        } catch (error) {
            // Ignore the iframe's initial blank document.
        }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal.classList.contains('is-open')) closeRegistration();
    });
    if (new URLSearchParams(window.location.search).get('register') === '1') {
        openRegistration();
        window.history.replaceState({}, document.title, window.location.pathname);
    }
})();
</script>
</body>
</html>
