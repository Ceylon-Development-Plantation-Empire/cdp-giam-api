<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <meta name="description" content="GIAM Central Identity & Access Management Platform. Centralized authentication, access control, and enterprise SSO across the CDP ecosystem.">
    <meta name="theme-color" content="#1A1618">
    <meta name="color-scheme" content="dark">

    <title>GIAM Central API Platform — Global Identity & Access Management</title>

    <!-- Favicon: Official GIAM Identity Symbol -->
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('assets/branding/giam-favicon.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('assets/branding/giam-favicon.png') }}">
    <link rel="shortcut icon" type="image/png" href="{{ asset('assets/branding/giam-favicon.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('assets/branding/giam-favicon.png') }}">

    <!-- Typography: Fraunces & Inter (Canonical GIAM Design System) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,400;9..144,500;9..144,600&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <style>
        /* ==========================================================================
           GIAM CANONICAL DARK-THEME DESIGN TOKENS
           Strictly extracted from empire-hub-fe & docs/GIAM_FRONTEND_COLOR_PALETTE.md
           ========================================================================== */
        :root {
            --bg: #1A1618;
            --bg-main: #1A1618;
            --bg-elevated: #241F22;
            --bg-card: #241F22;
            --bg-card-hover: #2E272C;
            --surface-sunken: #1F1A1D;
            --bg-surface-subtle: #1F1A1D;

            --border: #3D3338;
            --border-color: #3D3338;
            --border-subtle: #2E262B;

            --text-primary: #F5EFEB;
            --text-secondary: #C7B8BF;
            --text-muted: #9E8E95;

            /* Brand Accents */
            --rose-300: #C7A9A3;
            --rose-500: #9E8189;
            --rose-600: #B597A0;
            --primary: #C7A9A3;
            --primary-hover: #B597A0;
            --primary-foreground: #1A1618;
            --primary-soft: #2E272C;

            /* Semantics */
            --success: #5CA663;
            --success-bg: rgba(92, 166, 99, 0.16);
            --success-border: rgba(92, 166, 99, 0.35);
            --focus-ring: rgba(199, 169, 163, 0.35);

            /* Typography */
            --font-display: 'Fraunces', Georgia, serif;
            --font-body: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            --font-mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace;
        }

        *, *::before, *::after {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html, body {
            width: 100%;
            height: 100%;
            overflow: hidden;
            background-color: var(--bg);
            color: var(--text-primary);
            font-family: var(--font-body);
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
            user-select: none;
        }

        /* Ambient subtle vignette to enhance kinetic typography focus */
        .viewport-wrapper {
            position: relative;
            width: 100vw;
            height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            overflow: hidden;
            background: radial-gradient(circle at 50% 50%, rgba(36, 31, 34, 0.45) 0%, rgba(26, 22, 24, 0.95) 75%, #1A1618 100%);
        }

        /* Fullscreen Kinetic Typography Canvas */
        #kinetic-canvas {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            z-index: 1;
            display: block;
            cursor: crosshair;
        }

        /* --------------------------------------------------------------------------
           TOP HEADER NAVIGATION (Minimal & Enterprise-Grade)
           -------------------------------------------------------------------------- */
        .giam-header {
            position: relative;
            z-index: 10;
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            padding: 2rem 2.5rem;
            pointer-events: none;
        }

        .header-brand {
            pointer-events: auto;
            display: flex;
            flex-direction: column;
            gap: 0.2rem;
            align-items: flex-start;
        }

        .brand-logo-link {
            display: inline-flex;
            align-items: center;
            text-decoration: none;
            line-height: 1;
        }

        .brand-logo-img {
            display: block;
            height: 31px;
            width: auto;
            max-width: 135px;
            object-fit: contain;
        }

        .brand-subtitle {
            font-size: 0.625rem;
            font-weight: 500;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: var(--text-muted);
            margin-top: 0;
            line-height: 1.2;
        }

        .header-meta {
            pointer-events: auto;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.375rem 0.75rem;
            border-radius: 9999px;
            background-color: var(--surface-sunken);
            border: 1px solid var(--border);
            font-size: 0.75rem;
            font-weight: 500;
            color: var(--text-secondary);
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .status-badge:hover {
            border-color: var(--primary);
            color: var(--text-primary);
            background-color: var(--bg-card);
        }

        .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background-color: var(--success);
            box-shadow: 0 0 8px rgba(92, 166, 99, 0.7);
            position: relative;
        }

        .status-dot::after {
            content: '';
            position: absolute;
            inset: -3px;
            border-radius: 50%;
            border: 1px solid var(--success);
            opacity: 0.4;
            animation: pulse-ring 2.4s cubic-bezier(0.215, 0.61, 0.355, 1) infinite;
        }

        @keyframes pulse-ring {
            0% { transform: scale(0.8); opacity: 0.8; }
            70% { transform: scale(2.2); opacity: 0; }
            100% { transform: scale(2.2); opacity: 0; }
        }

        .version-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.375rem 0.875rem;
            border-radius: 9999px;
            background-color: var(--bg-card);
            border: 1px solid var(--border);
            font-size: 0.75rem;
            font-family: var(--font-mono);
            letter-spacing: 0.05em;
        }

        .version-label {
            color: var(--text-muted);
            font-size: 0.6875rem;
            letter-spacing: 0.12em;
            text-transform: uppercase;
        }

        .version-number {
            color: var(--primary);
            font-weight: 600;
        }

        /* --------------------------------------------------------------------------
           CENTER-BOTTOM HERO CONTENT (Restrained, Editorial, Negative Space)
           -------------------------------------------------------------------------- */
        .giam-footer {
            position: relative;
            z-index: 10;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 0 1.5rem 3.25rem 1.5rem;
            pointer-events: none;
        }

        .hero-panel {
            pointer-events: auto;
            max-width: 620px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 0.75rem;
        }

        .hero-heading {
            font-family: var(--font-display);
            font-size: 1.625rem;
            font-weight: 500;
            color: var(--text-primary);
            letter-spacing: -0.01em;
            line-height: 1.25;
            text-shadow: 0 2px 12px rgba(26, 22, 24, 0.8);
        }

        .hero-description {
            font-size: 0.875rem;
            line-height: 1.6;
            color: var(--text-secondary);
            max-width: 520px;
        }

        .action-cluster {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.875rem;
            margin-top: 0.75rem;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.625rem 1.25rem;
            font-size: 0.8125rem;
            font-weight: 600;
            font-family: var(--font-body);
            border-radius: 8px;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.18s ease;
            line-height: 1;
            border: 1px solid transparent;
        }

        .btn:focus-visible {
            outline: 2px solid var(--primary);
            outline-offset: 2px;
        }

        .btn-primary {
            background-color: var(--primary);
            color: var(--primary-foreground);
            border-color: var(--primary);
            box-shadow: 0 4px 16px rgba(199, 169, 163, 0.2);
        }

        .btn-primary:hover {
            background-color: var(--primary-hover);
            border-color: var(--primary-hover);
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(199, 169, 163, 0.28);
        }

        .btn-secondary {
            background-color: var(--bg-card);
            color: var(--text-primary);
            border-color: var(--border);
        }

        .btn-secondary:hover {
            background-color: var(--bg-card-hover);
            border-color: var(--primary);
            color: var(--text-primary);
            transform: translateY(-1px);
        }

        /* --------------------------------------------------------------------------
           MODALS & INSPECTION PANELS (Pure Enterprise Aesthetic)
           -------------------------------------------------------------------------- */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background-color: rgba(18, 14, 16, 0.78);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            z-index: 100;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            opacity: 0;
            transition: opacity 0.2s ease;
        }

        .modal-overlay.active {
            display: flex;
            opacity: 1;
        }

        .modal-card {
            background-color: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 14px;
            width: 100%;
            max-width: 580px;
            box-shadow: 0 20px 48px rgba(0, 0, 0, 0.6);
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transform: translateY(12px);
            transition: transform 0.2s ease;
        }

        .modal-overlay.active .modal-card {
            transform: translateY(0);
        }

        .modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid var(--border);
            background-color: var(--surface-sunken);
        }

        .modal-title {
            font-family: var(--font-display);
            font-size: 1.125rem;
            font-weight: 600;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 0.625rem;
        }

        .modal-close {
            background: transparent;
            border: none;
            color: var(--text-muted);
            cursor: pointer;
            padding: 0.375rem;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: color 0.15s, background-color 0.15s;
        }

        .modal-close:hover {
            color: var(--text-primary);
            background-color: var(--bg-card-hover);
        }

        .modal-body {
            padding: 1.5rem;
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }

        .code-container {
            background-color: var(--surface-sunken);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 1rem;
            font-family: var(--font-mono);
            font-size: 0.8125rem;
            color: var(--text-primary);
            overflow-x: auto;
            line-height: 1.55;
        }



        /* Reduced Motion Fallback */
        @media (prefers-reduced-motion: reduce) {
            #kinetic-canvas {
                display: none;
            }
            .reduced-motion-fallback {
                display: flex !important;
            }
        }

        .reduced-motion-fallback {
            display: none;
            position: absolute;
            inset: 0;
            align-items: center;
            justify-content: center;
            z-index: 1;
            pointer-events: none;
        }

        .fallback-brand {
            font-family: var(--font-display);
            font-size: 6rem;
            letter-spacing: 0.25em;
            color: var(--text-primary);
            opacity: 0.15;
            text-align: center;
            font-weight: 600;
        }

        /* Responsive Breakpoints */
        @media (max-width: 768px) {
            .giam-header {
                padding: 1.35rem 1.25rem;
                flex-direction: column;
                gap: 1rem;
            }
            .header-brand {
                align-items: flex-start;
                gap: 0.15rem;
            }
            .brand-logo-img {
                height: 25px;
                max-width: 110px;
            }
            .brand-subtitle {
                font-size: 0.5625rem;
                letter-spacing: 0.12em;
            }
            .header-meta {
                width: 100%;
                justify-content: space-between;
            }
            .giam-footer {
                padding: 0 1.25rem 2.25rem 1.25rem;
            }
            .hero-heading {
                font-size: 1.35rem;
            }
            .hero-description {
                font-size: 0.8125rem;
            }
            .action-cluster {
                display: flex;
                justify-content: center;
                width: auto;
            }
            .action-cluster .btn {
                width: auto;
            }
        }
    </style>
</head>
<body>

<div class="viewport-wrapper">
    <!-- Top Left: Branding & Top Right: API Version -->
    <header class="giam-header">
        <div class="header-brand">
            <a href="{{ url('/') }}" class="brand-logo-link" aria-label="GIAM Central Identity & Access Management">
                <img src="{{ asset('assets/branding/giam-main-logo.png') }}"
                     alt="GIAM — Global Identity & Access Management"
                     class="brand-logo-img"
                     width="673"
                     height="173"
                     loading="eager"
                     decoding="sync">
            </a>
            <span class="brand-subtitle">Central Identity & Access Management</span>
        </div>

        <div class="header-meta">
            <div class="status-badge" id="btn-status" title="Check live API health">
                <span class="status-dot" id="status-indicator-dot"></span>
                <span id="status-indicator-text">System Operational</span>
            </div>

            <div class="version-badge">
                <span class="version-label">API VERSION</span>
                <span class="version-number">v{{ $version }}</span>
            </div>
        </div>
    </header>

    <!-- Kinetic Typography Interactive Canvas -->
    <canvas id="kinetic-canvas" aria-label="Interactive kinetic typography particle canvas"></canvas>

    <!-- Accessible Static Fallback for prefers-reduced-motion -->
    <div class="reduced-motion-fallback" aria-hidden="true">
        <div class="fallback-brand">GIAM</div>
    </div>

    <!-- Center-Bottom: Minimal Narrative & Direct Functional Endpoints -->
    <footer class="giam-footer">
        <div class="hero-panel">
            <h2 class="hero-heading">One identity. Connected enterprise.</h2>
            <p class="hero-description">
                Centralized authentication, access control and secure project integration across the CDP ecosystem.
            </p>

            <div class="action-cluster">
                <button class="btn btn-primary" id="btn-open-health">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M22 12h-4l-3 9L9 3l-3 9H2"/>
                    </svg>
                    API Health Check
                </button>
            </div>
        </div>
    </footer>
</div>

<!-- Live Health Check Modal -->
<div class="modal-overlay" id="modal-health">
    <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="health-title">
        <div class="modal-header">
            <div class="modal-title" id="health-title">
                <span class="status-dot"></span>
                <span>Live Health Verification</span>
            </div>
            <button class="modal-close" id="btn-close-health" aria-label="Close modal">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <div class="modal-body">
            <p style="font-size: 0.8125rem; color: var(--text-secondary);">
                Direct response evaluated from endpoint: <code style="color: var(--primary);">/api/health-check</code>
            </p>
            <pre class="code-container" id="health-raw-output">Querying backend API...</pre>
            <div style="display: flex; justify-content: flex-end;">
                <button class="btn btn-secondary" id="btn-retest-health">Re-run Verification</button>
            </div>
        </div>
    </div>
</div>



<!-- ==========================================================================
     CINEMATIC KINETIC TYPOGRAPHY PARTICLES ENGINE
     Inspired by reference MP4:
     - Ambient scattering of tiny letters ('G', 'I', 'A', 'M')
     - Organic noise-driven drifting
     - Gravitational central clustering
     - Razor-sharp morphing into 'GIAM'
     - Abstract identity network transformation
     - Proximity mouse repulsion & click impulse wave
     ========================================================================== -->
<script>
(function() {
    'use strict';

    // Check prefers-reduced-motion
    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (prefersReducedMotion) {
        return;
    }

    const canvas = document.getElementById('kinetic-canvas');
    const ctx = canvas.getContext('2d', { alpha: false });

    // Design Tokens
    const COLOR_BG = '#1A1618';
    const COLOR_TEXT = '#F5EFEB';
    const COLOR_ACCENT = '#C7A9A3';
    const LETTER_SET = ['G', 'I', 'A', 'M'];

    let width = 0;
    let height = 0;
    let dpr = 1;
    let animationFrameId = null;
    let isTabVisible = true;

    // Mouse Tracking
    const mouse = {
        x: -9999,
        y: -9999,
        radius: 125,
        isActive: false
    };

    // Click Shockwaves
    const shockwaves = [];

    // Animation States & Timeline
    const STATE_SCATTERED = 0;
    const STATE_CLUSTERING = 1;
    const STATE_FORMATION = 2;
    const STATE_NETWORK = 3;
    const STATE_DISPERSING = 4;

    let currentState = STATE_SCATTERED;
    let stateTime = 0;

    // Timeline durations in seconds
    const DURATIONS = {
        [STATE_SCATTERED]: 4.5,
        [STATE_CLUSTERING]: 3.5,
        [STATE_FORMATION]: 7.0,
        [STATE_NETWORK]: 5.5,
        [STATE_DISPERSING]: 3.5
    };

    // Target glyph coordinates extracted from offscreen rasterizer
    let wordTargets = [];
    let networkTargets = [];

    // Particle Class
    class TypographyParticle {
        constructor() {
            this.char = LETTER_SET[Math.floor(Math.random() * LETTER_SET.length)];
            this.isAccent = Math.random() < 0.12; // 12% subtle Rose accent
            this.fontSize = Math.floor(10 + Math.random() * 4); // 10px - 14px

            // Current coordinates
            this.x = Math.random() * width;
            this.y = Math.random() * height;

            // Velocities
            this.vx = (Math.random() - 0.5) * 0.8;
            this.vy = (Math.random() - 0.5) * 0.8;

            // Target coordinates for word and network formation
            this.targetX = this.x;
            this.targetY = this.y;

            // Ambient drift parameters
            this.noiseOffsetX = Math.random() * 1000;
            this.noiseOffsetY = Math.random() * 1000;
            this.driftSpeed = 0.0012 + Math.random() * 0.0015;

            // Opacity & breathing
            this.baseAlpha = 0.38 + Math.random() * 0.54; // 0.38 - 0.92
            this.alpha = this.baseAlpha;
            this.pulsePhase = Math.random() * Math.PI * 2;
            this.pulseSpeed = 0.02 + Math.random() * 0.03;
        }

        update(dt, timeSec) {
            this.pulsePhase += this.pulseSpeed;
            const alphaPulse = Math.sin(this.pulsePhase) * 0.15;
            this.alpha = Math.max(0.18, Math.min(0.98, this.baseAlpha + alphaPulse));

            // State-specific steering
            if (currentState === STATE_SCATTERED || currentState === STATE_DISPERSING) {
                // Organic ambient noise drifting (harmonic sine/cosine field)
                const angle = (Math.sin(this.noiseOffsetX + timeSec * 0.4) + Math.cos(this.noiseOffsetY + timeSec * 0.3)) * Math.PI;
                const force = 0.28;
                this.vx += Math.cos(angle) * force * 0.1;
                this.vy += Math.sin(angle) * force * 0.1;

                // Center gravitation with wide damping to keep letters in viewport
                const dxCenter = (width / 2) - this.x;
                const dyCenter = (height / 2) - this.y;
                const distToCenter = Math.hypot(dxCenter, dyCenter);
                if (distToCenter > width * 0.42) {
                    this.vx += (dxCenter / distToCenter) * 0.08;
                    this.vy += (dyCenter / distToCenter) * 0.08;
                }

                // Drag
                this.vx *= 0.975;
                this.vy *= 0.975;

            } else if (currentState === STATE_CLUSTERING) {
                // Ingathering toward center cloud
                const dxCenter = (width / 2) - this.x;
                const dyCenter = (height / 2) - this.y;
                const dist = Math.hypot(dxCenter, dyCenter) || 1;

                // Gravitational pull + subtle swirling tangential velocity
                const pull = Math.min(dist * 0.002, 1.2);
                this.vx += (dxCenter / dist) * pull;
                this.vy += (dyCenter / dist) * pull;

                // Tangential swirl
                this.vx += (-dyCenter / dist) * 0.35;
                this.vy += (dxCenter / dist) * 0.35;

                this.vx *= 0.94;
                this.vy *= 0.94;

            } else if (currentState === STATE_FORMATION || currentState === STATE_NETWORK) {
                // Spring lerp toward crisp glyph target coordinate
                const dx = this.targetX - this.x;
                const dy = this.targetY - this.y;

                // Micro vibration to keep formation alive like the reference MP4
                const microJitterX = Math.sin(timeSec * 3 + this.noiseOffsetX) * 0.4;
                const microJitterY = Math.cos(timeSec * 3 + this.noiseOffsetY) * 0.4;

                this.vx += (dx * 0.045) + microJitterX * 0.08;
                this.vy += (dy * 0.045) + microJitterY * 0.08;

                this.vx *= 0.88;
                this.vy *= 0.88;
            }

            // Mouse proximity repulsion
            if (mouse.isActive) {
                const mdx = this.x - mouse.x;
                const mdy = this.y - mouse.y;
                const mdist = Math.hypot(mdx, mdy);
                if (mdist < mouse.radius && mdist > 0.1) {
                    const repelPower = (1 - (mdist / mouse.radius)) * 2.8;
                    this.vx += (mdx / mdist) * repelPower;
                    this.vy += (mdy / mdist) * repelPower;
                }
            }

            // Click shockwaves
            for (let i = 0; i < shockwaves.length; i++) {
                const wave = shockwaves[i];
                const wdx = this.x - wave.x;
                const wdy = this.y - wave.y;
                const wdist = Math.hypot(wdx, wdy);
                const diff = Math.abs(wdist - wave.radius);
                if (diff < 35 && wdist > 0.1) {
                    const waveForce = (1 - (diff / 35)) * wave.power;
                    this.vx += (wdx / wdist) * waveForce;
                    this.vy += (wdy / wdist) * waveForce;
                }
            }

            // Apply velocity
            this.x += this.vx;
            this.y += this.vy;

            // Screen boundary bounce
            const pad = 20;
            if (this.x < pad) { this.x = pad; this.vx = Math.abs(this.vx) * 0.8; }
            if (this.x > width - pad) { this.x = width - pad; this.vx = -Math.abs(this.vx) * 0.8; }
            if (this.y < pad) { this.y = pad; this.vy = Math.abs(this.vy) * 0.8; }
            if (this.y > height - pad) { this.y = height - pad; this.vy = -Math.abs(this.vy) * 0.8; }
        }

        draw(ctx) {
            ctx.save();
            ctx.font = `600 ${this.fontSize}px 'Inter', monospace, sans-serif`;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';

            if (this.isAccent) {
                ctx.fillStyle = COLOR_ACCENT;
                ctx.globalAlpha = this.alpha * 0.95;
            } else {
                ctx.fillStyle = COLOR_TEXT;
                ctx.globalAlpha = this.alpha;
            }

            ctx.fillText(this.char, this.x, this.y);
            ctx.restore();
        }
    }

    let particles = [];

    // Target Sampling for 'GIAM' Text
    function sampleGlyphTargets() {
        const offscreen = document.createElement('canvas');
        const offCtx = offscreen.getContext('2d');

        offscreen.width = width;
        offscreen.height = height;

        // Draw GIAM in the center with bold tracking
        const fontSize = Math.min(width * 0.24, height * 0.32, 220);
        offCtx.fillStyle = '#FFFFFF';
        offCtx.font = `700 ${fontSize}px 'Inter', sans-serif`;
        offCtx.textAlign = 'center';
        offCtx.textBaseline = 'middle';

        // Offset slightly higher than center to leave room for bottom hero content
        const textY = height * 0.44;
        offCtx.fillText('GIAM', width / 2, textY);

        const imgData = offCtx.getImageData(0, 0, width, height);
        const data = imgData.data;
        const sampledPoints = [];

        // Grid density sampling
        const step = Math.max(9, Math.floor(width / 130));

        for (let y = 0; y < height; y += step) {
            for (let x = 0; x < width; x += step) {
                const index = (y * width + x) * 4;
                if (data[index + 3] > 120) {
                    sampledPoints.push({
                        x: x + (Math.random() - 0.5) * 4,
                        y: y + (Math.random() - 0.5) * 4
                    });
                }
            }
        }

        // Shuffle points to distribute naturally across characters
        for (let i = sampledPoints.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [sampledPoints[i], sampledPoints[j]] = [sampledPoints[j], sampledPoints[i]];
        }

        wordTargets = sampledPoints;

        // Generate Identity Network Targets (orbital constellation)
        const netPoints = [];
        const centerX = width / 2;
        const centerY = height * 0.44;
        const rings = [70, 130, 200, 280];

        for (let r = 0; r < rings.length; r++) {
            const radius = Math.min(rings[r], width * 0.38);
            const count = 12 + r * 14;
            for (let i = 0; i < count; i++) {
                const angle = (i / count) * Math.PI * 2 + (r * 0.35);
                netPoints.push({
                    x: centerX + Math.cos(angle) * radius + (Math.random() - 0.5) * 12,
                    y: centerY + Math.sin(angle) * radius * 0.62 + (Math.random() - 0.5) * 12
                });
            }
        }
        networkTargets = netPoints;
    }

    function initParticles() {
        // Responsive particle count
        let count = 420;
        if (width < 640) count = 180;
        else if (width < 1024) count = 280;

        particles = [];
        for (let i = 0; i < count; i++) {
            particles.push(new TypographyParticle());
        }

        sampleGlyphTargets();
        assignTargets(STATE_SCATTERED);
    }

    function assignTargets(state) {
        if (state === STATE_FORMATION && wordTargets.length > 0) {
            for (let i = 0; i < particles.length; i++) {
                const target = wordTargets[i % wordTargets.length];
                particles[i].targetX = target.x;
                particles[i].targetY = target.y;
            }
        } else if (state === STATE_NETWORK && networkTargets.length > 0) {
            for (let i = 0; i < particles.length; i++) {
                const target = networkTargets[i % networkTargets.length];
                particles[i].targetX = target.x;
                particles[i].targetY = target.y;
            }
        }
    }

    function resizeCanvas() {
        dpr = Math.min(window.devicePixelRatio || 1, 2);
        width = window.innerWidth;
        height = window.innerHeight;

        canvas.width = width * dpr;
        canvas.height = height * dpr;
        canvas.style.width = width + 'px';
        canvas.style.height = height + 'px';

        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.scale(dpr, dpr);

        sampleGlyphTargets();
        assignTargets(currentState);
    }

    // Main Animation Loop
    let lastTime = performance.now();

    function render(currentTime) {
        if (!isTabVisible) return;

        const dt = Math.min((currentTime - lastTime) / 1000, 0.05);
        lastTime = currentTime;
        stateTime += dt;

        // State Machine progression
        if (stateTime >= DURATIONS[currentState]) {
            stateTime = 0;
            currentState = (currentState + 1) % 5;
            assignTargets(currentState);
        }

        // Clear Canvas
        ctx.fillStyle = COLOR_BG;
        ctx.fillRect(0, 0, width, height);

        // Update shockwaves
        for (let i = shockwaves.length - 1; i >= 0; i--) {
            const wave = shockwaves[i];
            wave.radius += wave.speed;
            wave.power *= 0.94;
            if (wave.radius > wave.maxRadius || wave.power < 0.1) {
                shockwaves.splice(i, 1);
            }
        }

        // Draw faint constellation lines when in Identity Network phase
        if (currentState === STATE_NETWORK) {
            ctx.save();
            ctx.lineWidth = 0.5;
            const threshold = 55;
            for (let i = 0; i < particles.length; i += 3) {
                for (let j = i + 1; j < particles.length; j += 4) {
                    const dx = particles[i].x - particles[j].x;
                    const dy = particles[i].y - particles[j].y;
                    const d = Math.hypot(dx, dy);
                    if (d < threshold) {
                        const alpha = (1 - (d / threshold)) * 0.12;
                        ctx.strokeStyle = `rgba(199, 169, 163, ${alpha})`;
                        ctx.beginPath();
                        ctx.moveTo(particles[i].x, particles[i].y);
                        ctx.lineTo(particles[j].x, particles[j].y);
                        ctx.stroke();
                    }
                }
            }
            ctx.restore();
        }

        // Update and draw particles
        const timeSec = currentTime * 0.001;
        for (let i = 0; i < particles.length; i++) {
            particles[i].update(dt, timeSec);
            particles[i].draw(ctx);
        }

        animationFrameId = requestAnimationFrame(render);
    }

    // Window events
    window.addEventListener('resize', () => {
        resizeCanvas();
    });

    window.addEventListener('mousemove', (e) => {
        mouse.x = e.clientX;
        mouse.y = e.clientY;
        mouse.isActive = true;
    });

    window.addEventListener('mouseleave', () => {
        mouse.isActive = false;
    });

    // Touch support
    window.addEventListener('touchmove', (e) => {
        if (e.touches.length > 0) {
            mouse.x = e.touches[0].clientX;
            mouse.y = e.touches[0].clientY;
            mouse.isActive = true;
        }
    }, { passive: true });

    window.addEventListener('touchend', () => {
        mouse.isActive = false;
    });

    // Canvas click wave
    canvas.addEventListener('click', (e) => {
        shockwaves.push({
            x: e.clientX,
            y: e.clientY,
            radius: 5,
            maxRadius: Math.min(width * 0.35, 300),
            speed: 6.5,
            power: 7.0
        });
    });

    // Visibility management
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            isTabVisible = false;
            cancelAnimationFrame(animationFrameId);
        } else {
            isTabVisible = true;
            lastTime = performance.now();
            animationFrameId = requestAnimationFrame(render);
        }
    });

    // Initialize
    resizeCanvas();
    initParticles();
    animationFrameId = requestAnimationFrame(render);

    // ==========================================================================
    // MODAL DIALOGS & HEALTH VERIFICATION LOGIC
    // ==========================================================================
    const modalHealth = document.getElementById('modal-health');
    const healthOutput = document.getElementById('health-raw-output');
    const statusDot = document.getElementById('status-indicator-dot');
    const statusText = document.getElementById('status-indicator-text');

    async function queryHealthEndpoint() {
        healthOutput.textContent = 'Contacting /api/health-check ...';
        const start = performance.now();
        try {
            const res = await fetch('/api/health-check', {
                headers: { 'Accept': 'application/json' }
            });
            const latency = Math.round(performance.now() - start);
            if (res.ok) {
                const data = await res.json();
                healthOutput.textContent = JSON.stringify({
                    http_status: res.status,
                    latency_ms: latency,
                    response: data
                }, null, 2);

                if (statusDot && statusText) {
                    statusDot.style.backgroundColor = '#5CA663';
                    statusText.textContent = `Operational (${latency}ms)`;
                }
            } else {
                throw new Error(`HTTP ${res.status}`);
            }
        } catch (err) {
            healthOutput.textContent = JSON.stringify({
                status: 'degraded',
                error: err.message,
                timestamp: new Date().toISOString()
            }, null, 2);

            if (statusDot && statusText) {
                statusDot.style.backgroundColor = '#D9A441';
                statusText.textContent = 'Degraded Connectivity';
            }
        }
    }

    // Modal Triggers
    document.getElementById('btn-open-health').addEventListener('click', () => {
        modalHealth.classList.add('active');
        queryHealthEndpoint();
    });

    document.getElementById('btn-status').addEventListener('click', () => {
        modalHealth.classList.add('active');
        queryHealthEndpoint();
    });

    document.getElementById('btn-retest-health').addEventListener('click', () => {
        queryHealthEndpoint();
    });

    document.getElementById('btn-close-health').addEventListener('click', () => {
        modalHealth.classList.remove('active');
    });

    // Close on backdrop click
    modalHealth.addEventListener('click', (e) => {
        if (e.target === modalHealth) modalHealth.classList.remove('active');
    });

    // Close on Escape key
    window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            modalHealth.classList.remove('active');
        }
    });

    // Run passive background health check on load
    queryHealthEndpoint();
})();
</script>

</body>
</html>
