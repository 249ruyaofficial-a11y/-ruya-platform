/**
 * Ruya Platform — Main Application JS
 * Organized, no inline scripts needed
 */
'use strict';

// ---- CSRF Token Helper ----
const Ruya = {
    csrfToken: () => document.querySelector('meta[name="csrf-token"]')?.content || '',

    // Fetch wrapper with CSRF
    async fetch(url, options = {}) {
        const defaults = {
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': this.csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
        };
        return fetch(url, { ...defaults, ...options });
    },

    // Flash message display
    flash(type, message, duration = 4000) {
        const el = document.createElement('div');
        el.className = `flash-msg flash-${type}`;
        el.textContent = message;
        el.style.cssText = `
            position:fixed;top:20px;right:20px;z-index:9999;
            padding:14px 24px;border-radius:8px;font-size:14px;font-weight:600;
            background:${type==='success'?'#2D7D46':type==='error'?'#C0392B':'#1B6CA8'};
            color:#fff;box-shadow:0 4px 20px rgba(0,0,0,.25);
            animation:slideIn .3s ease;
        `;
        document.body.appendChild(el);
        setTimeout(() => el.remove(), duration);
    },

    // Confirm dialog
    confirm(message) {
        return window.confirm(message);
    },

    // Format numbers (Arabic locale)
    formatNumber(n) {
        return new Intl.NumberFormat('ar-SA').format(n);
    },

    // Debounce
    debounce(fn, ms = 300) {
        let t;
        return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), ms); };
    },
};

// ---- Tab Switching ----
function initTabs() {
    document.querySelectorAll('[data-tab-target]').forEach(btn => {
        btn.addEventListener('click', () => {
            const target = btn.dataset.tabTarget;
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            document.querySelectorAll('[data-tab-target]').forEach(b => b.classList.remove('active'));
            document.getElementById(target)?.classList.add('active');
            btn.classList.add('active');
        });
    });
}

// ---- Password Toggle ----
function initPasswordToggle() {
    document.querySelectorAll('[data-toggle-password]').forEach(btn => {
        btn.addEventListener('click', () => {
            const input = document.getElementById(btn.dataset.togglePassword);
            if (input) input.type = input.type === 'password' ? 'text' : 'password';
        });
    });
}

// ---- Confirm Delete/Action ----
function initConfirmActions() {
    document.querySelectorAll('[data-confirm]').forEach(el => {
        el.addEventListener('click', e => {
            if (!Ruya.confirm(el.dataset.confirm)) e.preventDefault();
        });
    });
}

// ---- Auto-dismiss alerts ----
function initAlerts() {
    document.querySelectorAll('.alert[data-dismiss]').forEach(el => {
        const ms = parseInt(el.dataset.dismiss) || 4000;
        setTimeout(() => {
            el.style.transition = 'opacity .4s';
            el.style.opacity = '0';
            setTimeout(() => el.remove(), 400);
        }, ms);
    });
}

// ---- Search with debounce ----
function initSearch() {
    const searchInputs = document.querySelectorAll('[data-search-url]');
    searchInputs.forEach(input => {
        const handler = Ruya.debounce(() => {
            const url = input.dataset.searchUrl + '?q=' + encodeURIComponent(input.value);
            const target = document.getElementById(input.dataset.searchTarget);
            if (!target) return;
            fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(r => r.text())
                .then(html => { target.innerHTML = html; });
        }, 400);
        input.addEventListener('input', handler);
    });
}

// ---- AJAX Forms ----
function initAjaxForms() {
    document.querySelectorAll('form[data-ajax]').forEach(form => {
        form.addEventListener('submit', async e => {
            e.preventDefault();
            const btn = form.querySelector('[type=submit]');
            if (btn) btn.disabled = true;

            try {
                const fd   = new FormData(form);
                const resp = await fetch(form.action || window.location.href, {
                    method: form.method || 'POST',
                    body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                });
                const data = await resp.json();

                if (data.success) {
                    Ruya.flash('success', data.message || 'تم بنجاح');
                    if (data.redirect) setTimeout(() => window.location = data.redirect, 1000);
                    form.reset();
                } else {
                    Ruya.flash('error', data.error || 'حدث خطأ');
                }
            } catch {
                Ruya.flash('error', 'فشل الاتصال بالخادم');
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    });
}

// ---- Progress Bars ----
function initProgressBars() {
    document.querySelectorAll('[data-progress]').forEach(bar => {
        const val = parseInt(bar.dataset.progress) || 0;
        requestAnimationFrame(() => {
            bar.style.transition = 'width 0.8s ease';
            bar.style.width = Math.min(100, val) + '%';
        });
    });
}

// ---- Init on DOMContentLoaded ----
document.addEventListener('DOMContentLoaded', () => {
    initTabs();
    initPasswordToggle();
    initConfirmActions();
    initAlerts();
    initSearch();
    initAjaxForms();
    initProgressBars();
});

// CSS animation for flash
const style = document.createElement('style');
style.textContent = `@keyframes slideIn{from{transform:translateX(100%);opacity:0}to{transform:translateX(0);opacity:1}}`;
document.head.appendChild(style);

// =====================================================
// Real-time Notifications — SSE Client
// يُضاف في نهاية app.js الحالي
// =====================================================
(function () {
  'use strict';

  if (!window.EventSource || !document.getElementById('notif-badge')) return;

  const badge = document.getElementById('notif-badge');
  const list  = document.getElementById('notif-list');
  let lastId  = badge?.dataset.lastId || 0;
  let retries = 0;
  const MAX_RETRIES = 5;

  function connect() {
    const es = new EventSource(`/api/v1/notifications/stream?lastEventId=${lastId}`);

    es.addEventListener('notification', (e) => {
      const n = JSON.parse(e.data);
      lastId  = e.lastEventId || n.id;

      // Update badge
      const current = parseInt(badge.textContent, 10) || 0;
      badge.textContent = current + 1;
      badge.classList.remove('hidden');

      // Prepend to dropdown list
      if (list) {
        const item = document.createElement('div');
        item.className = 'notif-item unread';
        item.innerHTML = `<strong>${escHtml(n.title)}</strong><p>${escHtml(n.body)}</p>`;
        if (n.link) item.addEventListener('click', () => { window.location.href = n.link; });
        list.prepend(item);
      }

      // Browser notification (if permitted)
      if (Notification.permission === 'granted') {
        new Notification(n.title, { body: n.body, icon: '/favicon.ico' });
      }

      retries = 0;
    });

    es.addEventListener('error', () => {
      es.close();
      if (retries >= MAX_RETRIES) return;
      retries++;
      setTimeout(connect, Math.min(1000 * Math.pow(2, retries), 30000));
    });

    es.addEventListener('close', () => es.close());
  }

  // Request permission once
  if (Notification.permission === 'default') {
    Notification.requestPermission();
  }

  connect();

  function escHtml(str) {
    return String(str).replace(/[&<>"']/g, c => ({
      '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[c]));
  }
})();

// ---- Intersection Observer — Lazy Images ----
function initLazyImages() {
    if (!('IntersectionObserver' in window)) {
        // Fallback: load all
        document.querySelectorAll('img[loading="lazy"][data-src]').forEach(img => {
            img.src = img.dataset.src;
            img.classList.add('loaded');
        });
        return;
    }

    const obs = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (!entry.isIntersecting) return;
            const img = entry.target;
            if (img.dataset.src) {
                img.src = img.dataset.src;
                img.addEventListener('load', () => img.classList.add('loaded'), { once: true });
            }
            obs.unobserve(img);
        });
    }, { rootMargin: '200px' });

    document.querySelectorAll('img[loading="lazy"][data-src]').forEach(img => obs.observe(img));
}

// ---- Form Client-side Validation UX ----
function initFormValidation() {
    document.querySelectorAll('form[data-validate]').forEach(form => {
        const controls = form.querySelectorAll('[required], [data-min], [data-max], [data-pattern]');

        function validate(el) {
            const val   = el.value.trim();
            const min   = parseInt(el.dataset.min  || el.minLength) || 0;
            const max   = parseInt(el.dataset.max  || el.maxLength) || Infinity;
            const pat   = el.dataset.pattern;
            let   error = '';

            if (el.required && !val)         error = 'هذا الحقل مطلوب';
            else if (val && val.length < min) error = `يجب أن يكون ${min} حرف على الأقل`;
            else if (val && val.length > max) error = `يجب ألا يتجاوز ${max} حرف`;
            else if (pat && !new RegExp(pat).test(val)) error = 'صيغة غير صحيحة';
            else if (el.type === 'email' && val && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)) error = 'بريد إلكتروني غير صحيح';

            const errEl = form.querySelector(`[data-error-for="${el.name || el.id}"]`);
            el.classList.toggle('is-invalid', !!error);
            el.classList.toggle('is-valid', !error && !!val);
            if (errEl) errEl.textContent = error;
            return !error;
        }

        controls.forEach(el => {
            el.addEventListener('blur', () => validate(el));
            el.addEventListener('input', Ruya.debounce(() => {
                if (el.classList.contains('is-invalid')) validate(el);
            }, 400));
        });

        form.addEventListener('submit', e => {
            let valid = true;
            controls.forEach(el => { if (!validate(el)) valid = false; });
            if (!valid) {
                e.preventDefault();
                form.querySelector('.is-invalid')?.focus();
            }
        });
    });
}

// ---- Search Table Filter (client-side fallback) ----
function initTableSearch() {
    document.querySelectorAll('[data-search-table]').forEach(input => {
        const tableId = input.dataset.searchTable;
        const table   = document.getElementById(tableId);
        if (!table) return;

        const rows = table.querySelectorAll('tbody tr');
        input.addEventListener('input', Ruya.debounce(() => {
            const q = input.value.trim().toLowerCase();
            let visible = 0;
            rows.forEach(row => {
                const match = !q || row.textContent.toLowerCase().includes(q);
                row.style.display = match ? '' : 'none';
                if (match) visible++;
            });

            // Show/hide empty state
            let empty = table.parentElement.querySelector('.empty-state');
            if (!visible && q) {
                if (!empty) {
                    empty = document.createElement('div');
                    empty.className = 'empty-state';
                    empty.innerHTML = `<div class="empty-icon">🔍</div><h3>لا توجد نتائج لـ "${Ruya.escHtml(q)}"</h3>`;
                    table.parentElement.appendChild(empty);
                }
                empty.style.display = '';
            } else if (empty) {
                empty.style.display = 'none';
            }
        }, 250));
    });
}

// ---- Progress bars — animate on load ----
function initProgressBars() {
    const obs = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (!entry.isIntersecting) return;
            const bar  = entry.target;
            const pct  = bar.dataset.progress || '0';
            bar.style.width = pct + '%';
            obs.unobserve(bar);
        });
    }, { threshold: 0.1 });

    document.querySelectorAll('[data-progress]').forEach(bar => {
        bar.style.width = '0%';
        obs.observe(bar);
    });
}

// ---- Skeleton → Content swap ----
function initSkeletonLoader() {
    document.querySelectorAll('[data-skeleton-for]').forEach(skeleton => {
        const targetId = skeleton.dataset.skeletonFor;
        const target   = document.getElementById(targetId);
        if (target && !target.classList.contains('loading')) {
            skeleton.style.display = 'none';
        }
    });
}

// ---- Back to top ----
function initBackToTop() {
    const btn = document.querySelector('.back-to-top');
    if (!btn) return;
    window.addEventListener('scroll', Ruya.debounce(() => {
        btn.style.display = window.scrollY > 400 ? 'flex' : 'none';
    }, 100));
    btn.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
}

// ---- Escape HTML helper ----
Ruya.escHtml = (str) => String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

// ---- AJAX search (calls /api/v1/search) ----
function initGlobalSearch() {
    const input = document.getElementById('global-search');
    if (!input) return;

    const dropdown = document.getElementById('search-results');
    if (!dropdown) return;

    let controller = null;

    input.addEventListener('input', Ruya.debounce(async () => {
        const q = input.value.trim();
        if (q.length < 2) { dropdown.innerHTML = ''; dropdown.hidden = true; return; }

        if (controller) controller.abort();
        controller = new AbortController();

        try {
            const res = await fetch(
                `/api/v1/search?q=${encodeURIComponent(q)}&type=courses,announcements`,
                {
                    headers: { 'Authorization': `Bearer ${Ruya.apiToken || ''}` },
                    signal: controller.signal,
                }
            );
            if (!res.ok) return;
            const { results } = await res.json();
            renderSearchResults(results, dropdown);
        } catch (e) {
            if (e.name !== 'AbortError') console.warn('Search error', e);
        }
    }, 350));

    document.addEventListener('click', e => {
        if (!input.contains(e.target) && !dropdown.contains(e.target)) {
            dropdown.hidden = true;
        }
    });
}

function renderSearchResults(results, dropdown) {
    if (!results || results.length === 0) {
        dropdown.innerHTML = `<div class="search-empty">لا نتائج</div>`;
        dropdown.hidden = false;
        return;
    }
    dropdown.innerHTML = results.slice(0, 8).map(r => `
        <a href="${Ruya.escHtml(r.url || '#')}" class="search-result-item">
            <span class="search-type badge">${Ruya.escHtml(r.entity_type)}</span>
            <span class="search-title">${Ruya.escHtml(r.title)}</span>
            ${r.subtitle ? `<span class="search-sub">${Ruya.escHtml(r.subtitle)}</span>` : ''}
        </a>
    `).join('');
    dropdown.hidden = false;
}

// ---- Init All ----
document.addEventListener('DOMContentLoaded', () => {
    initLazyImages();
    initFormValidation();
    initTableSearch();
    initProgressBars();
    initSkeletonLoader();
    initBackToTop();
    initGlobalSearch();
});

// Service Worker registration (for PWA/offline caching)
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}
