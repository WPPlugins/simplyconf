import axios from 'axios';
import { installDebugReporter } from './debugReporter';

// Reports go through the one recorder installed on the page (see
// debugReporter.js), not this module's copy, which may be older.
installDebugReporter();
const debugReporter = () => window.simplyconf?.debugReporter;

// Create axios instance
const axiosInstance = axios.create({
	// eslint-disable-next-line no-undef
	baseURL: simplyconf.apiUrl,
	withCredentials: true, // Enable cookies for WordPress cookie auth (admin area) and JWT for frontend
});

// Initialize with JWT token from localStorage if it exists
const token = localStorage.getItem('simplyconf_token');
if (token) {
	axiosInstance.defaults.headers.common.Authorization = `Bearer ${token}`;
}

// Store reference for Redux dispatch
let store = null;
let clearAuth = null;

export const setStore = (storeInstance) => {
	store = storeInstance;
	// Store the clearAuth action to avoid circular dependency
	if (storeInstance?.dispatch) {
		// Import the action dynamically to avoid circular dependency
		import('@state/authSlice')
			.then(({ clearAuth: clearAuthAction }) => {
				clearAuth = clearAuthAction;
			})
			.catch(() => {
				// Ignore if import fails
			});
	}
};

// add a request interceptor
axiosInstance.interceptors.request.use(
	(config) => {
		// Always use the current token from localStorage
		const currentToken = localStorage.getItem('simplyconf_token');
		if (currentToken) {
			config.headers.Authorization = `Bearer ${currentToken}`;
		}
		// Send the WP REST nonce in ADDITION to any Bearer token, but ONLY when
		// there is a session it could authenticate. The browser also sends the
		// auth cookie (withCredentials), and WordPress requires a valid nonce on
		// cookie-authenticated REST requests, so sending both lets either auth
		// path succeed.
		//
		// For a logged-out visitor the nonce authenticates nothing and can only
		// do harm: rest_cookie_check_errors() rejects the WHOLE request with 403
		// once the nonce is stale, even on routes whose permission_callback is
		// __return_true. The login and register pages are served from the page
		// cache to anonymous visitors, so their embedded nonce goes stale after
		// a day while the HTML is served for days — which took down public
		// registration entirely. Omitting the header makes WordPress treat the
		// request as anonymous, which is exactly what it is.
		// Absent flag means "unknown", not "logged out" — an entry point that
		// does not localize isLoggedIn (or an older cached page) must keep the
		// original always-send behaviour, or cookie-authenticated requests
		// silently downgrade to anonymous and 401.
		const flag = window.simplyconf?.isLoggedIn;
		const knownLoggedOut =
			flag === '' || flag === false || flag === '0' || flag === 0;
		const hasSession = currentToken || !knownLoggedOut;
		// A retry after "Cookie check failed" must go without the nonce, or
		// this would put the stale one straight back.
		if (hasSession && window.simplyconf?.nonce && !config._nonceRetry) {
			config.headers['X-WP-Nonce'] = window.simplyconf.nonce;
		}
		return config;
	},
	(error) => {
		// Do something with request error
		return Promise.reject(error);
	}
);

// Add a response interceptor
axiosInstance.interceptors.response.use(
	(response) => {
		// WordPress returns a refreshed X-WP-Nonce on valid cookie-authenticated
		// requests. Adopt it so a long session never drifts to a stale nonce
		// (which would later fail with "Cookie check failed").
		debugReporter()?.reportUnexpectedResponse?.(response);
		const freshNonce = response?.headers?.['x-wp-nonce'];
		if (freshNonce && window.simplyconf) {
			window.simplyconf.nonce = freshNonce;
		}
		return response;
	},
	(error) => {
		// A stale nonce fails the request before any permission callback runs,
		// so even public routes 403. Retry once without it: the request then
		// resolves as anonymous, which is enough for every public endpoint
		// (settings/public, auth/login, auth/register). Guards against cached
		// HTML that advertises a session the visitor does not actually have.
		if (
			error.response?.status === 403 &&
			error.response?.data?.code === 'rest_cookie_invalid_nonce' &&
			error.config &&
			!error.config._nonceRetry
		) {
			const retryConfig = { ...error.config, _nonceRetry: true };
			delete retryConfig.headers['X-WP-Nonce'];
			return axiosInstance(retryConfig);
		}

		// Mirror image of the above. We suppress the nonce when the page says
		// the visitor is logged out — but that page may have been served from
		// the cache to someone who does hold a valid auth cookie. WordPress
		// then treats the request as anonymous and the route answers 401.
		// Retry once WITH the nonce so a real session is never lost to a stale
		// isLoggedIn flag.
		if (
			error.response?.status === 401 &&
			error.config &&
			// A _treat401AsNull probe expects 401 as a normal answer ("am I
			// logged in?"), so retrying it just doubles the request.
			!error.config._treat401AsNull &&
			!error.config._nonceAddRetry &&
			!error.config.headers?.['X-WP-Nonce'] &&
			window.simplyconf?.nonce
		) {
			const retryConfig = {
				...error.config,
				_nonceAddRetry: true,
				headers: {
					...error.config.headers,
					'X-WP-Nonce': window.simplyconf.nonce,
				},
			};
			return axiosInstance(retryConfig);
		}

		// Handle 401/403 errors (unauthorized/token expired)
		// But only clear token if we actually sent one (to avoid clearing on first request)
		if (
			error.response &&
			(error.response.status === 401 || error.response.status === 403)
		) {
			const hadToken = error.config?.headers?.Authorization;

			// Call sites can opt into "treat 401 as null" by setting _treat401AsNull: true
			// in their axios request config, instead of hard-coding URL patterns here.
			if (!hadToken && error.config?._treat401AsNull) {
				return Promise.resolve({
					data: null,
					status: 401,
					statusText: 'Unauthorized',
					headers: {},
					config: error.config,
				});
			}

			if (hadToken) {
				// Clear token
				localStorage.removeItem('simplyconf_token');
				axiosInstance.defaults.headers.common.Authorization = undefined;

				// Clear authentication state using Redux if available
				if (store && clearAuth) {
					store.dispatch(clearAuth());
				}
			}
		}

		debugReporter()?.reportFailedRequest?.(error);
		return Promise.reject(error);
	}
);

export default axiosInstance;
