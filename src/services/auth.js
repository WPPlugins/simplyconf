import axios from '@utils/axios';
import { __ } from '@wordpress/i18n';

// The auth routes always answer with a JSON object. Anything else (an HTML
// page, an empty body) means another plugin on the site took over the
// request, usually by redirecting it. Say so instead of failing silently.
const unexpectedResponse = () =>
	__(
		'Sign-in could not be completed because the site sent back an unexpected page. Another plugin may be redirecting sign-ins. Please contact the site administrator.',
		'simplyconf'
	);

const authResult = (resp) => {
	const data = resp?.data;
	if (data && typeof data === 'object' && !Array.isArray(data)) {
		return data;
	}
	return { success: false, message: unexpectedResponse(), unexpected: true };
};

class AuthService {
	async login({ username, password, recaptcha_token }) {
		const event_id = window.simplyconf?.eventId || null;
		const resp = await axios.post('/auth/login', {
			username,
			password,
			recaptcha_token,
			event_id,
			// Where to come back to if the account needs its two-factor step
			// on wp-login.php.
			redirect_to: window.location.href,
		});

		const data = authResult(resp);
		if (data.success && data.token) {
			// Store token in localStorage
			localStorage.setItem('simplyconf_token', data.token);
			// Update axios default headers
			axios.defaults.headers.common.Authorization = `Bearer ${data.token}`;
		}

		return data;
	}

	async register({
		login,
		email,
		password,
		display_name,
		custom_fields,
		recaptcha_token,
	}) {
		const event_id = window.simplyconf?.eventId || null;
		const resp = await axios.post('/auth/register', {
			login,
			email,
			password,
			display_name,
			custom_fields,
			recaptcha_token,
			event_id,
		});
		return authResult(resp);
	}

	async forgotPassword(email) {
		const resp = await axios.post('/auth/forgot', { email });
		return authResult(resp);
	}

	async resetPassword({ key, login, password }) {
		const resp = await axios.post('/auth/reset', { key, login, password });
		return authResult(resp);
	}

	async logout() {
		// Call backend FIRST while JWT is still present so wp_logout()
		// can identify the user and clear the WP auth cookies.
		try {
			await axios.post('/auth/logout');
		} catch (_error) {
			// Ignore — we'll clear client state regardless
		}

		// Now clear client-side auth state
		localStorage.removeItem('simplyconf_token');
		axios.defaults.headers.common.Authorization = undefined;

		// The page was rendered for the signed-in user: its REST nonce belongs
		// to the session that just ended. Sent with the next sign-in it fails
		// with "Cookie check failed" (Answyr #95). Treat the page as signed out
		// from here; a successful sign-in reloads it with a fresh nonce.
		if (window.simplyconf) {
			window.simplyconf.isLoggedIn = false;
			window.simplyconf.nonce = '';
		}

		return { success: true };
	}

	async getSession() {
		// Use the frontend profile endpoint to get current user roles and info for a specific event
		const event_id = window.simplyconf?.eventId || null;
		const config = event_id
			? { params: { event_id }, _treat401AsNull: true }
			: { _treat401AsNull: true };
		const resp = await axios.get('/frontend/profile', config);

		// Handle the mock response from axios interceptor (when user is not authenticated)
		if (resp.status === 401 && resp.data === null) {
			return null;
		}

		return resp.data;
	}
}

export default new AuthService();
