/* Site Backups for VitoDeploy — runs on Vito's own pages.
 *
 * On Vito's Backups pages (all servers, and the one of a single server) it shows the backups this plugin takes, in
 * place of Vito's own list: that is where one looks for backups. The plugin's page runs in a frame inside Vito's
 * layout, so neither side's styles or scripts disturb the other. Vito's own list stays one click away.
 *
 * Vito renders its pages with React and offers plugins no place in them. If its markup changes and the content area
 * is not found, nothing happens: the page stays reachable at its own address and from the features of every server. */
(() => {
  'use strict';

  const me = document.currentScript;
  if (!me || window.__siteBackups) return;
  window.__siteBackups = true;

  const PAGE = me.dataset.page;
  const NATIVE = 'vito-backups';
  const HOST = 'site-backups-host';
  const OPEN = 'site-backups-open';
  let scheduled = false;

  const STYLE = `
html.${OPEN} main[data-slot="sidebar-inset"] > :not(header):not(#${HOST}) { display: none !important; }
#${HOST} { display: flex; flex: 1 1 auto; min-height: 0; }
#${HOST} > iframe { flex: 1 1 auto; width: 100%; height: calc(100svh - 3rem); border: 0; background: transparent; }`;

  /** The address of the plugin's page for where Vito is right now, or null when this is not a Backups page. */
  function wanted() {
    if (new URLSearchParams(location.search).has(NATIVE)) return null;
    const path = location.pathname.replace(/\/+$/, '');
    const server = path.match(/^\/servers\/(\d+)\/backups$/);
    if (!server && path !== '/backups') return null;
    const url = new URL(PAGE, location.href);
    url.searchParams.set('embed', '1');
    if (server) url.searchParams.set('server', server[1]);
    return url.pathname + url.search;
  }

  function render() {
    const main = document.querySelector('main[data-slot="sidebar-inset"]');
    let host = document.getElementById(HOST);
    const src = wanted();

    if (src && main) {
      if (host && host.dataset.src !== src) {
        host.remove();
        host = null;
      }
      if (!host) {
        host = document.createElement('div');
        host.id = HOST;
        host.dataset.src = src;
        const frame = document.createElement('iframe');
        frame.title = 'Site backups';
        frame.src = src;
        host.append(frame);
        const header = main.querySelector(':scope > header');
        header ? header.after(host) : main.prepend(host);
      }
      document.documentElement.classList.add(OPEN);
    } else {
      if (host) host.remove();
      document.documentElement.classList.remove(OPEN);
    }
  }

  function schedule() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(() => {
      scheduled = false;
      try {
        render();
      } catch {
        // Vito's markup is not what this script expects. It stays out of the way.
      }
    });
  }

  const style = document.createElement('style');
  style.textContent = STYLE;
  document.head.append(style);

  // The frame asks for Vito's own list with a link; that is a navigation of the page around it.
  window.addEventListener('message', (event) => {
    if (event.origin === location.origin && event.data === 'site-backups:native') {
      const url = new URL(location.href);
      url.searchParams.set(NATIVE, '1');
      history.pushState(history.state, '', url.pathname + url.search);
      schedule();
    }
  });
  window.addEventListener('popstate', schedule);
  new MutationObserver(schedule).observe(document.documentElement, { childList: true, subtree: true });
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', schedule) : schedule();
})();
