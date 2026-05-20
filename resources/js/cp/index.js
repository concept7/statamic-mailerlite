/**
 * Addon CP Vite entry point.
 *
 * Registers Vue components into Statamic's Inertia addon registry
 * (vendor resources/js/components/Inertia.ts:6 + bootstrap/statamic.js:218-220).
 * Each registered name MUST match the controller's Inertia::render(...) call.
 */

import EditPage from './Settings/EditPage.vue';
import DashboardIndex from './Dashboard/Index.vue';
import ActivityShow from './Activity/Show.vue';

Statamic.$inertia.register('MailerLiteSettings', EditPage);
Statamic.$inertia.register('MailerLiteDashboard', DashboardIndex);
Statamic.$inertia.register('MailerLiteActivity', ActivityShow);

/**
 * D-15 + CP-03 — Fragment focus pulse.
 *
 * When the form-edit URL carries the #mailerlite hash, scroll the MailerLite
 * blueprint section into view and apply a 1.5s blue ring pulse.
 *
 * The selector [data-handle="mailerlite"] targets Statamic's blueprint section
 * heading (per 04-RESEARCH Pattern 7 fallback). If the actual DOM contract
 * differs in this Statamic 6 minor version, the executor flags it as Rule 1
 * deviation and uses the discovered selector — the behavior contract (scroll
 * + 1.5s ring pulse on hash match) stays.
 *
 * Fires on:
 *  - DOMContentLoaded (initial page load with hash already in URL)
 *  - popstate (browser back/forward — hash changes preserved)
 *  - Statamic Inertia navigate event (SPA navigation between pages)
 */
function focusMailerLiteFragment() {
  if (typeof window === 'undefined') return;
  if (window.location.hash !== '#mailerlite') return;

  // Try the documented data-handle selector first; fall back to id="mailerlite"
  // for hosts that wrap the section in a custom anchor.
  const el = document.querySelector('[data-handle="mailerlite"]')
    || document.getElementById('mailerlite');

  if (!el) return;

  el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  el.classList.add('ring-2', 'ring-offset-2', 'ring-blue-500', 'rounded-md', 'transition-all');
  setTimeout(() => {
    el.classList.remove('ring-2', 'ring-offset-2', 'ring-blue-500', 'rounded-md');
  }, 1500);
}

if (typeof window !== 'undefined') {
  // Initial page load — DOMContentLoaded fires once.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', focusMailerLiteFragment);
  } else {
    // Document already parsed — schedule one tick to let any pending Vue mounts
    // populate the section.
    setTimeout(focusMailerLiteFragment, 0);
  }

  // Browser back/forward — popstate retains the URL hash.
  window.addEventListener('popstate', focusMailerLiteFragment);

  // Inertia SPA navigation — Statamic.$inertia exposes an `on` listener for
  // navigate-style events. Guard for availability across Statamic versions.
  if (typeof Statamic !== 'undefined' && Statamic.$inertia && typeof Statamic.$inertia.on === 'function') {
    Statamic.$inertia.on('navigate', focusMailerLiteFragment);
  }
}
