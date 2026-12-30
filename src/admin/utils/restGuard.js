/**
 * Checks a REST URL before the admin app sends it: it must stay inside the plugin's REST base.
 */

// Params of WordPress REST that the admin app does not use
const OVERRIDE_PARAMS = ['_method', '_jsonp', '_envelope'];

/** The name that PHP gives a query key */
export function phpParamName(key) {
    const name = key.split('\0')[0].replace(/^ +/, '');
    const open = name.indexOf('[');
    if (open !== -1 && name.indexOf(']', open) !== -1) {
        return name.slice(0, open).replace(/[ .]/g, '_');
    }
    return name.replace(/[ .[]/g, '_');
}

const parsedBases = {};

function parseBase(raw, pageUrl) {
    if (!parsedBases[raw]) {
        const url = new URL(raw, pageUrl);
        const route = url.searchParams.get('rest_route'); // set on sites with plain permalinks
        parsedBases[raw] = {
            origin: url.origin,
            pathname: url.pathname,
            plain: route !== null,
            prefix: (route !== null ? route : url.pathname).replace(/\/$/, '') + '/'
        };
    }

    return parsedBases[raw];
}

/**
 * @param {string} fullUrl          The final URL, query string included
 * @param {string} baseUrl          The plugin's REST base (wpJobBoardsAdmin.rest.root)
 * @param {string} querySeparators  PHP's arg_separator.input (wpJobBoardsAdmin.rest.query_separators)
 * @param {string} pageUrl          Resolves a relative base; the admin page URL in the browser
 */
export function isSafeRestUrl(fullUrl, baseUrl, querySeparators = '', pageUrl = undefined) {
    fullUrl = String(fullUrl);
    baseUrl = String(baseUrl);

    // Data values are encoded, so a valid URL holds none of these
    if (/[#\\;\u0000-\u001F\u007F]/.test(fullUrl)) {
        return false;
    }

    if (!fullUrl.startsWith(baseUrl)) {
        return false;
    }

    let base;
    try {
        base = parseBase(baseUrl, pageUrl);
    } catch (e) {
        return false;
    }
    const rest = fullUrl.slice(baseUrl.length);

    // PHP can split the query on other characters than "&". On plain permalinks the route itself is in the query.
    const query = base.plain ? rest : rest.split('?').slice(1).join('?');
    for (const separator of String(querySeparators || '')) {
        if (separator !== '&' && query.includes(separator)) {
            return false;
        }
    }

    // On pretty permalinks "&" is part of the path; on plain ones the route ends at the next query param.
    const routePath = rest.split(base.plain ? '&' : '?')[0];
    let decodedPath;
    try {
        decodedPath = decodeURIComponent(routePath);
    } catch (e) {
        return false;
    }
    if (/%2f|%5c/i.test(routePath) || decodedPath.split('/').some(part => part === '.' || part === '..')) {
        return false;
    }

    let url;
    try {
        url = new URL(fullUrl, pageUrl);
    } catch (e) {
        return false;
    }

    let routeParams = 0;
    for (const key of url.searchParams.keys()) {
        const name = phpParamName(key);
        if (OVERRIDE_PARAMS.includes(name)) {
            return false;
        }
        if (name === 'rest_route') {
            routeParams++;
        }
    }

    const path = (base.plain ? url.searchParams.get('rest_route') : url.pathname) || '';

    return url.origin === base.origin
        // only plain permalinks have rest_route, and only once
        && routeParams === (base.plain ? 1 : 0)
        && (!base.plain || url.pathname === base.pathname)
        && path.startsWith(base.prefix)
        && !path.split('/').some(part => part === '.' || part === '..');
}
