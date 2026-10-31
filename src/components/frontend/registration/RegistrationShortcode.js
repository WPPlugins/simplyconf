import Login from '@components/frontend/auth/Login';
import { checkSession, setAuthenticated } from '@state/authSlice';
import { getSettings } from '@state/settingSlice';
import { createAddonComponent } from '@utils/addonFactory';
import { __ } from '@wordpress/i18n';
import { Spin } from 'antd';
import { useEffect, useState } from 'react';
import { useDispatch, useSelector } from 'react-redux';

const RegistrationForm = createAddonComponent(
	'payments',
	'RegistrationForm',
	'Conference Registration'
);

/**
 * [simplyconf_registration type="12"]: sign-up for one registration type.
 *
 * Visitors sign in or create an account first, so the registration belongs
 * to a user; then the Payments form opens with the type already chosen.
 */
const RegistrationShortcode = () => {
	const dispatch = useDispatch();
	const isAuthenticated = useSelector((state) => state.auth.isAuthenticated);
	const [sessionChecked, setSessionChecked] = useState(false);
	const eventId = window.simplyconf?.eventId;
	const registrationTypeId = window.simplyconf?.registrationTypeId;

	useEffect(() => {
		dispatch(checkSession())
			.then((res) => {
				const loggedIn =
					res.meta.requestStatus === 'fulfilled' && Boolean(res.payload);
				dispatch(setAuthenticated(loggedIn));
				if (loggedIn) {
					dispatch(getSettings(eventId));
				}
			})
			.catch(() => dispatch(setAuthenticated(false)))
			.finally(() => setSessionChecked(true));
	}, [dispatch, eventId]);

	if (!sessionChecked) {
		return (
			<div style={{ textAlign: 'center', padding: '40px' }}>
				<Spin size='large' />
				<div style={{ marginTop: 16 }}>{__('Loading...', 'simplyconf')}</div>
			</div>
		);
	}

	if (!isAuthenticated) {
		// Reload after signing in so the page gets a REST nonce for the new
		// session, and stay here rather than following Login Redirect URL.
		return (
			<Login
				followLoginRedirect={false}
				onLogin={() => window.location.reload()}
			/>
		);
	}

	return <RegistrationForm registrationTypeId={registrationTypeId} />;
};

export default RegistrationShortcode;
