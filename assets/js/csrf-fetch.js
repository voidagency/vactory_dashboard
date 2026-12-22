/**
 * @file
 * Sends the CSRF token with the write requests of the dashboard.
 *
 * The write routes of the module require the X-CSRF-Token header. The
 * dashboard calls them with fetch(): the same-origin requests other than
 * GET, HEAD and OPTIONS get the token of the session (/session/token), unless
 * they already carry the header.
 */
((window) => {
  const nativeFetch = window.fetch;
  if (!nativeFetch || nativeFetch.vactoryDashboardCsrf) {
    return;
  }
  const safeMethods = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];
  let tokenPromise = null;

  const getToken = () => {
    if (!tokenPromise) {
      const settings = window.drupalSettings || {};
      const basePath = (settings.path && settings.path.baseUrl) || '/';
      tokenPromise = nativeFetch(`${basePath}session/token`, { credentials: 'same-origin' })
        .then((response) => {
          if (!response.ok) {
            throw new Error(`CSRF token request failed: ${response.status}`);
          }
          return response.text();
        })
        .catch((error) => {
          // Try again on the next request.
          tokenPromise = null;
          throw error;
        });
    }
    return tokenPromise;
  };

  const csrfFetch = (input, init) => {
    const request = input instanceof Request ? input : null;
    const method = ((init && init.method) || (request && request.method) || 'GET').toUpperCase();
    const url = new URL(request ? request.url : String(input), window.location.href);
    if (safeMethods.includes(method) || url.origin !== window.location.origin) {
      return nativeFetch(input, init);
    }
    const headers = new Headers((init && init.headers) || (request && request.headers) || undefined);
    if (headers.has('X-CSRF-Token')) {
      return nativeFetch(input, init);
    }
    return getToken().then((token) => {
      headers.set('X-CSRF-Token', token);
      return nativeFetch(input, { ...init, headers });
    });
  };
  csrfFetch.vactoryDashboardCsrf = true;
  window.fetch = csrfFetch;
})(window);
