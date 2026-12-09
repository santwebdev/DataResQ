'use strict';

const backupForm = document.querySelector('[data-backup-form]');
backupForm?.addEventListener('submit', () => {
  const button = backupForm.querySelector('button[type="submit"]');
  button.disabled = true;
  button.textContent = 'Submitting backup…';
});

// Restore submit controls when navigating back to a cached page.
window.addEventListener('pageshow', (event) => {
  if (event.persisted && backupForm) window.location.reload();
});

document.querySelector('[data-print]')?.addEventListener('click', () => window.print());

if (document.body.dataset.page === 'dashboard') {
  const liveStatus = document.querySelector('#live-status');
  const update = async () => {
    if (document.hidden) return;
    try {
      const response = await fetch('/index.php?page=status', {
        credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store',
        signal: AbortSignal.timeout(8000),
      });
      if (response.status === 401) {
        window.location.assign('/index.php?page=login');
        return;
      }
      if (!response.ok) throw new Error('Status is unavailable');
      const data = await response.json();
      for (const key of ['queued', 'running']) {
        document.querySelector(`[data-stat="${key}"]`).textContent = data.summary[key];
      }
      document.querySelector('[data-stat="verified"]').textContent = data.verified_count;
      document.querySelector('[data-stat="attention"]').textContent = data.summary.failed + data.summary.needs_review;
      document.querySelector('[data-worker-label]').textContent = data.worker_online
        ? 'Recent worker heartbeat' : 'No recent worker heartbeat';
      document.querySelector('.connection-strip .status-dot').classList.toggle('online', data.worker_online);
      liveStatus.textContent = 'Counters are up to date. Refresh the page for the latest operation details.';
    } catch {
      liveStatus.textContent = 'Live status is unavailable. Displayed counters may be out of date. Refresh to reconnect.';
    }
  };
  window.setInterval(update, 10000);
}
