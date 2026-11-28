/**
 * Browser-side half of debug mode (SimplyConf > Settings > Support).
 *
 * Only active when the page says debug mode is on (window.simplyconf.debug,
 * set by SimplyConf_Debug::flag_scripts). Records what the server cannot see
 * for itself: script errors in the SimplyConf bundles, requests that never
 * reached WordPress, and answers that came back as an HTML page instead of
 * JSON (another plugin redirecting the request, BUG-F059).
 *
 * Uses fetch rather than the shared axios instance so a failing report can
 * never trigger another report.
 */

const MAX_PER_PAGE = 20;
let sent = 0;
const seen = new Set();

const isOn = () =>
	typeof window !== 'undefined' && window.simplyconf?.debug === true;

const describeRequest = (config) => {
	if (!config) {
		return '';
	}
	const method = (config.method || 'get').toUpperCase();
	// Path only: query strings can carry search terms or ids, and add-ons
	// pass absolute URLs where core passes relative ones.
	const url = String(config.url || '')
		.split('?')[0]
		.replace(/^https?:\/\/[^/]+/, '');
	return `${method} ${url}`;
};

export const reportToDebugLog = (entry) => {
	if (!isOn() || sent >= MAX_PER_PAGE) {
		return;
	}
	const key = `${entry.kind}|${entry.message}|${entry.request || ''}`;
	if (seen.has(key)) {
		return;
	}
	seen.add(key);
	sent += 1;

	try {
		fetch(`${window.simplyconf.apiUrl}/debug/client-log`, {
			method: 'POST',
			credentials: 'same-origin',
			keepalive: true,
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({
				...entry,
				page: window.location.pathname,
			}),
		}).catch(() => {});
	} catch (_error) {
		// Reporting must never break the page.
	}
};

/** A response that should have been JSON but was not. */
export const reportUnexpectedResponse = (response) => {
	const config = response?.config;
	if (!isOn() || String(config?.url || '').includes('/debug')) {
		return;
	}
	// JSON answers arrive parsed. A string that is empty or starts with "<"
	// is an HTML page or nothing at all (a JSON string is never empty here).
	const data = response?.data;
	if (typeof data !== 'string') {
		return;
	}
	const text = data.trim();
	if (text !== '' && !text.startsWith('<')) {
		return;
	}
	const finalUrl = response?.request?.responseURL || '';
	reportToDebugLog({
		kind: 'request',
		message: 'The answer was not JSON (an HTML page or empty)',
		request: describeRequest(config),
		status: response?.status || 0,
		// The query is kept: "?login=failed" is the clue. The server masks
		// emails and tokens in it.
		detail: finalUrl ? `Ended at ${finalUrl.slice(0, 200)}` : '',
	});
};

/** A request that failed without a JSON error from WordPress. */
export const reportFailedRequest = (error) => {
	const config = error?.config;
	if (!isOn() || String(config?.url || '').includes('/debug')) {
		return;
	}
	const data = error?.response?.data;
	// JSON errors from SimplyConf routes are already logged by the server.
	if (data && typeof data === 'object') {
		return;
	}
	reportToDebugLog({
		kind: 'request',
		message: error?.response
			? 'The request failed with a non-JSON answer'
			: `The request did not reach the site (${error?.message || 'network error'})`,
		request: describeRequest(config),
		status: error?.response?.status || 0,
		detail: error?.request?.responseURL
			? `Ended at ${String(error.request.responseURL).slice(0, 200)}`
			: '',
	});
};

/**
 * Install once per page. Add-on bundles also carry a copy of this module
 * (they import core helpers that pull in core's axios), so each copy would
 * otherwise add its own listeners and replace the recorder with whatever
 * version that add-on was built with. Core's bundle loads first, so the
 * first copy to run is core's, and every copy then reports through it.
 */
export const installDebugReporter = () => {
	if (typeof window === 'undefined') {
		return;
	}
	window.simplyconf = window.simplyconf || {};
	if (window.simplyconf.debugReporter) {
		return;
	}
	// Add-ons' own axios instances call these from their interceptors.
	window.simplyconf.debugReporter = {
		reportFailedRequest,
		reportUnexpectedResponse,
	};

	window.addEventListener('error', (event) => {
		if (!isOn()) {
			return;
		}
		const file = String(event?.filename || '');
		if (!file.includes('simplyconf')) {
			return;
		}
		reportToDebugLog({
			kind: 'script',
			message: String(event?.message || 'Script error'),
			detail: `${file.split('/').slice(-2).join('/')}:${event?.lineno || 0}`,
		});
	});

	window.addEventListener('unhandledrejection', (event) => {
		if (!isOn()) {
			return;
		}
		const reason = event?.reason;
		const stack = String(reason?.stack || '');
		// Failed requests are reported by the axios interceptor already.
		if (!stack.includes('simplyconf') || reason?.isAxiosError) {
			return;
		}
		reportToDebugLog({
			kind: 'script',
			message: String(reason?.message || reason || 'Unhandled error'),
		});
	});
};
