/**
 * EduCore Mobile Enhancements
 * Include at bottom of layout_end.php (or as a separate <script> before </body>)
 *
 * Features:
 *  1. Wraps bottom nav icons in .mbn-icon-wrap for pill indicator
 *  2. Closes sidebar on outside tap with velocity detection
 *  3. Prevents double-tap zoom on buttons
 *  4. Adds swipe-right to open sidebar gesture
 *  5. Auto-hides topbar on scroll down, shows on scroll up
 */

(function () {
  'use strict';

  // ── Only run on mobile ──────────────────────────────────
  const isMobile = () => window.innerWidth <= 768;

  // ── 1. Enhance bottom nav icon wrapping ────────────────
  function enhanceBottomNav() {
    const nav = document.getElementById('mobileBottomNav');
    if (!nav) return;
    nav.querySelectorAll('.mbn-item').forEach(item => {
      const svg = item.querySelector('svg');
      if (!svg || item.querySelector('.mbn-icon-wrap')) return;
      const wrap = document.createElement('span');
      wrap.className = 'mbn-icon-wrap';
      wrap.appendChild(svg.cloneNode(true));
      svg.replaceWith(wrap);
    });
  }

  // ── 2. Close sidebar on outside tap ────────────────────
  function initSidebarDismiss() {
    const overlay = document.querySelector('.sidebar-overlay');
    if (!overlay) return;
    overlay.addEventListener('click', () => {
      if (typeof closeSidebar === 'function') closeSidebar();
      else {
        const sidebar = document.getElementById('sidebar');
        if (sidebar) sidebar.classList.remove('open');
        overlay.classList.remove('visible');
        document.body.classList.remove('sidebar-open');
      }
    });
  }

  // ── 3. Swipe right to open sidebar ─────────────────────
  function initSwipeGesture() {
    if (!isMobile()) return;
    let startX = 0, startY = 0, tracking = false;
    const EDGE_ZONE = 24; // px from left edge to start swipe

    document.addEventListener('touchstart', e => {
      const t = e.touches[0];
      if (t.clientX <= EDGE_ZONE) {
        startX = t.clientX;
        startY = t.clientY;
        tracking = true;
      }
    }, { passive: true });

    document.addEventListener('touchend', e => {
      if (!tracking) return;
      tracking = false;
      const t = e.changedTouches[0];
      const dx = t.clientX - startX;
      const dy = Math.abs(t.clientY - startY);
      if (dx > 60 && dy < 60) {
        // Open sidebar
        const sidebar = document.getElementById('sidebar');
        const overlay = document.querySelector('.sidebar-overlay');
        if (sidebar && !sidebar.classList.contains('open')) {
          sidebar.classList.add('open');
          if (overlay) overlay.classList.add('visible');
        }
      }
    }, { passive: true });
  }

  // ── 4. Auto-hide topbar on scroll (mobile only) ─────────
  function initScrollTopbar() {
    if (!isMobile()) return;
    const topbar = document.querySelector('.topbar');
    if (!topbar) return;

    let lastY = 0, ticking = false;
    const THRESHOLD = 80; // px scrolled before hiding

    window.addEventListener('scroll', () => {
      if (ticking) return;
      requestAnimationFrame(() => {
        const y = window.scrollY;
        if (y > THRESHOLD && y > lastY) {
          // Scrolling down — hide topbar
          topbar.style.transform = 'translateY(-100%)';
          topbar.style.transition = 'transform 0.25s ease';
        } else {
          // Scrolling up — show topbar
          topbar.style.transform = 'translateY(0)';
        }
        lastY = y;
        ticking = false;
      });
      ticking = true;
    }, { passive: true });
  }

  // ── 5. Prevent double-tap zoom on buttons ─────────────
  function preventDoubleTapZoom() {
    if (!isMobile()) return;
    let lastTap = 0;
    document.addEventListener('touchend', e => {
      const now = Date.now();
      if (now - lastTap < 300) {
        const el = e.target.closest('button, .btn, .nav-item, .mbn-item');
        if (el) e.preventDefault();
      }
      lastTap = now;
    }, { passive: false });
  }

  // ── 6. Close dropdowns when tapping outside ────────────
  function initDropdownDismiss() {
    document.addEventListener('touchstart', e => {
      ['notifPanel', 'userMenu', 'sidebarUserMenu'].forEach(id => {
        const panel = document.getElementById(id);
        if (!panel || panel.style.display === 'none') return;
        const btn = panel.previousElementSibling || panel.parentElement;
        if (!panel.contains(e.target) && btn && !btn.contains(e.target)) {
          panel.style.display = 'none';
        }
      });
    }, { passive: true });
  }

  // ── 7. Ripple effect on list items & buttons ───────────
  function initRipple() {
    if (!isMobile()) return;
    document.addEventListener('touchstart', e => {
      const el = e.target.closest('.btn, .nav-item, .mobile-list-item, .mbn-item');
      if (!el || el.dataset.noRipple) return;
      const t = e.touches[0];
      const rect = el.getBoundingClientRect();
      const ripple = document.createElement('span');
      const size = Math.max(rect.width, rect.height) * 1.5;
      ripple.style.cssText = `
        position:absolute; border-radius:50%; pointer-events:none;
        width:${size}px; height:${size}px;
        left:${t.clientX - rect.left - size/2}px;
        top:${t.clientY - rect.top - size/2}px;
        background:rgba(255,255,255,0.18);
        transform:scale(0); opacity:1;
        transition:transform 0.4s ease, opacity 0.3s ease 0.1s;
        z-index:9999;
      `;
      const prev = getComputedStyle(el).position;
      if (prev === 'static') el.style.position = 'relative';
      el.style.overflow = 'hidden';
      el.appendChild(ripple);
      requestAnimationFrame(() => {
        ripple.style.transform = 'scale(1)';
        ripple.style.opacity = '0';
      });
      setTimeout(() => ripple.remove(), 500);
    }, { passive: true });
  }

  // ── INIT ────────────────────────────────────────────────
  function init() {
    enhanceBottomNav();
    initSidebarDismiss();
    initSwipeGesture();
    initScrollTopbar();
    preventDoubleTapZoom();
    initDropdownDismiss();
    initRipple();

    // Re-enhance if bottom nav is injected after DOMContentLoaded
    const observer = new MutationObserver(() => {
      if (document.getElementById('mobileBottomNav')) {
        enhanceBottomNav();
        observer.disconnect();
      }
    });
    observer.observe(document.body, { childList: true, subtree: true });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

})();
