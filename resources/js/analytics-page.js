export function installAnalyticsPage() {
    const page = document.querySelector('.analytics-dashboard');
    if (!page || page.dataset.refinementsInstalled) return;
    page.dataset.refinementsInstalled = 'true';

    page.addEventListener('click', event => {
        const button = event.target.closest('[data-analysis-row-toggle]');
        if (button) {
            const details = document.getElementById(button.getAttribute('aria-controls'));
            if (details) {
                const expanded = button.getAttribute('aria-expanded') !== 'true';
                button.setAttribute('aria-expanded', String(expanded));
                details.hidden = !expanded;
                button.querySelector('i')?.classList.toggle('fa-chevron-down', expanded);
                button.querySelector('i')?.classList.toggle('fa-chevron-right', !expanded);
            }
            return;
        }

        const link = event.target.closest('#institution-list a[href]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        let target;
        try { target = new URL(link.href, window.location.href); } catch { return; }
        if (target.origin !== window.location.origin || target.pathname !== window.location.pathname || target.hash) return;
        event.preventDefault();
        loadPriorityList(target, { history: 'push' });
    });

    let requestController = null;
    let searchTimer = null;
    let requestSequence = 0;

    function formUrl(form) {
        const url = new URL(window.location.href);
        url.searchParams.delete('page');
        for (const name of ['q', 'barangay', 'type', 'risk', 'audit_status', 'analysis_status']) url.searchParams.delete(name);
        new FormData(form).forEach((value, key) => {
            if (typeof value === 'string' && value !== '') url.searchParams.set(key, value);
        });
        return url;
    }

    async function loadPriorityList(url, { history = 'replace' } = {}) {
        const section = page.querySelector('#institution-list');
        const status = section?.querySelector('[data-priority-filter-status]');
        if (!section) return;

        requestController?.abort();
        requestController = new AbortController();
        const controller = requestController;
        const sequence = ++requestSequence;
        section.setAttribute('aria-busy', 'true');
        section.classList.add('opacity-70');
        if (status) status.textContent = 'Updating priority list…';

        try {
            const response = await fetch(url, {
                signal: controller.signal,
                credentials: 'same-origin',
                headers: {
                    Accept: 'text/html',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Talastas-Fragment': 'analytics-priority',
                },
            });
            if (!response.ok) throw new Error(`Request failed (${response.status})`);
            const html = await response.text();
            const parsed = new DOMParser().parseFromString(html, 'text/html');
            const replacement = parsed.querySelector('#institution-list');
            const current = page.querySelector('#institution-list');
            if (!replacement || !current || sequence !== requestSequence) throw new Error('Priority list response was incomplete.');

            current.replaceWith(replacement);
            const nextUrl = new URL(url, window.location.href);
            if (history === 'push') window.history.pushState({}, '', nextUrl);
            else window.history.replaceState({}, '', nextUrl);
        } catch (error) {
            if (error.name !== 'AbortError') {
                window.TalastasToast?.notify('error', 'The priority list could not be updated. Please try again.');
                const current = page.querySelector('#institution-list');
                current?.setAttribute('aria-busy', 'false');
                current?.classList.remove('opacity-70');
                const currentStatus = current?.querySelector('[data-priority-filter-status]');
                if (currentStatus) currentStatus.textContent = 'Priority list update failed.';
            }
        }
    }

    document.addEventListener('talastas:analytics-completed', () => {
        const url = new URL(window.location.href);
        url.searchParams.delete('page');
        loadPriorityList(url, { history: 'replace' });
    });

    if (!page.querySelector('[data-priority-filters]')) return;

    page.addEventListener('submit', event => {
        const form = event.target.closest('[data-priority-filters]');
        if (!form) return;
        event.preventDefault();
        clearTimeout(searchTimer);
        loadPriorityList(formUrl(form));
    });
    page.addEventListener('input', event => {
        const input = event.target.closest('[data-priority-filters] input[name="q"]');
        if (!input) return;
        clearTimeout(searchTimer);
        searchTimer = window.setTimeout(() => loadPriorityList(formUrl(input.form)), 300);
    });
    page.addEventListener('change', event => {
        const select = event.target.closest('[data-priority-filters] select');
        if (!select) return;
        clearTimeout(searchTimer);
        loadPriorityList(formUrl(select.form));
    });
    page.addEventListener('click', event => {
        const reset = event.target.closest('[data-priority-reset]');
        if (!reset) return;
        const form = reset.closest('[data-priority-filters]');
        clearTimeout(searchTimer);
        form.elements.q.value = '';
        form.elements.barangay.value = '';
        form.elements.type.value = '';
        form.elements.analysis_status.value = 'not_analyzed';
        form.elements.risk.value = '';
        form.elements.audit_status.value = 'all';
        loadPriorityList(new URL(form.action, window.location.href));
    });

    window.addEventListener('popstate', () => {
        loadPriorityList(new URL(window.location.href), { history: 'none' });
    });
}
