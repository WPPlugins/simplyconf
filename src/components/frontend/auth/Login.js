import { LockOutlined, MailOutlined, UserOutlined } from '@ant-design/icons';
import useRecaptcha from '@hooks/useRecaptcha';
import ProgressIndicator from '@shared/progress/ProgressIndicator';
import {
	clearMessages,
	forgotPassword,
	login,
	resetPassword,
} from '@state/authSlice';
import { showSuccess } from '@utils/feedback';
import {
	resolveLoginRedirect,
	useLoginRedirect,
	useRegistrationEnabled,
	useSmartUserSettings,
} from '@utils/userSettings';
import { __ } from '@wordpress/i18n';
import { Button, Card, Col, Form, Input, Row, Space, Typography } from 'antd';
import PropTypes from 'prop-types';
import { useState } from 'react';
import { useDispatch, useSelector } from 'react-redux';
import { useNavigate } from 'react-router-dom';
import Register from './Register';

const { Title, Paragraph, Text } = Typography;

const Login = ({ onLogin, followLoginRedirect = true }) => {
	const dispatch = useDispatch();
	const navigate = useNavigate();
	const isRegistrationEnabled = useRegistrationEnabled();
	const loginRedirect = useLoginRedirect();
	const { executeRecaptcha } = useRecaptcha();
	const { isLoading, hasError, errorMessage, successMessage, progress } =
		useSelector((state) => state.auth);

	// Load user-category settings (e.g. enable_user_registration, which gates
	// the "Create one" link). The login page is normally viewed while logged
	// out, so this must use the PUBLIC settings endpoint — useSmartUserSettings
	// picks public vs. authenticated automatically. Fetching the admin-only
	// /settings here 403s for anonymous visitors and left the register link
	// permanently hidden.
	useSmartUserSettings();
	// Check URL for password reset params (from email link redirect)
	const urlParams = new URLSearchParams(window.location.search);
	const urlResetKey = urlParams.get('reset_key') || '';
	const urlResetLogin = urlParams.get('reset_login') || '';

	const [formType, setFormType] = useState(
		urlResetKey && urlResetLogin ? 'reset' : 'login'
	);
	const [resetKey] = useState(urlResetKey);
	const [resetLogin] = useState(urlResetLogin);
	const [loginForm] = Form.useForm();
	const [forgotForm] = Form.useForm();
	const [resetForm] = Form.useForm();

	// Define login steps for progress indicator
	const loginSteps = [
		{ label: __('Validate', 'simplyconf') },
		{ label: __('Authenticate', 'simplyconf') },
		{ label: __('Profile', 'simplyconf') },
		{ label: __('Complete', 'simplyconf') },
	];

	// Clear messages when switching form types
	const switchFormType = (type) => {
		dispatch(clearMessages());
		setFormType(type);
	};

	const handleLogin = async (values) => {
		const recaptcha_token = await executeRecaptcha('login');
		const res = await dispatch(login({ ...values, recaptcha_token }));
		if (res.meta.requestStatus === 'fulfilled' && res.payload.success) {
			showSuccess(__('Login successful!', 'simplyconf'));
			// A host that keeps the user on its own page (the registration
			// shortcode) handles the rest itself.
			if (!followLoginRedirect && onLogin) {
				await onLogin();
				return;
			}
			// Login Redirect URL names another page: load it. A full page load
			// also gives the new session a fresh REST nonce, which is what the
			// host's onLogin reload is for, so skip that.
			const target = resolveLoginRedirect(loginRedirect);
			if (target.url) {
				window.location.assign(target.url);
				return;
			}
			// A route on this page: set it before onLogin, which may reload.
			if (target.route !== '/dashboard') {
				navigate(target.route);
			}
			// Trigger session check BEFORE navigation to ensure authentication state is ready
			if (onLogin) {
				await onLogin();
			}
			// Small delay to ensure state updates have propagated
			await new Promise((resolve) => setTimeout(resolve, 100));
			navigate(target.route);
		} else {
			// Error is already handled by Redux state and displayed in UI
		}
	};

	const handleRegistrationComplete = () => {
		showSuccess(__('Registration successful! Please login.', 'simplyconf'));
		switchFormType('login');
	};

	const handleForgot = (values) => {
		dispatch(forgotPassword(values.email)).then((res) => {
			if (res.meta.requestStatus === 'fulfilled') {
				showSuccess(
					__(
						'If an account exists for that email, we have sent a link to reset the password.',
						'simplyconf'
					)
				);
				switchFormType('login');
			}
		});
	};

	const handleReset = (values) => {
		dispatch(
			resetPassword({ ...values, key: resetKey, login: resetLogin })
		).then((res) => {
			if (res.meta.requestStatus === 'fulfilled') {
				showSuccess(
					__('Password reset successful! Please login.', 'simplyconf')
				);
				switchFormType('login');
			}
		});
	};

	return (
		<div
			style={{
				display: 'flex',
				alignItems: 'center',
				justifyContent: 'center',
				padding: '20px',
			}}
		>
			<Row
				justify='center'
				align='middle'
				style={{ width: '100%', maxWidth: '800px' }}
			>
				<Col xs={24} sm={20} md={16} lg={12} xl={10}>
					{formType === 'register' ? (
						<Register
							onRegistrationComplete={handleRegistrationComplete}
							onBackToLogin={() => switchFormType('login')}
						/>
					) : (
						<Card
							style={{
								boxShadow: '0 4px 12px rgba(0, 0, 0, 0.1)',
								borderRadius: '8px',
							}}
						>
							<div style={{ textAlign: 'center', marginBottom: '32px' }}>
								<Title level={2} style={{ margin: 0, color: '#262626' }}>
									{formType === 'login'
										? __('Welcome Back', 'simplyconf')
										: formType === 'forgot'
											? __('Reset Password', 'simplyconf')
											: __('New Password', 'simplyconf')}
								</Title>
								<Paragraph type='secondary' style={{ margin: '8px 0 0 0' }}>
									{formType === 'login'
										? __(
												'Enter your credentials to access your account',
												'simplyconf'
											)
										: formType === 'forgot'
											? __(
													'Enter your email to receive reset instructions',
													'simplyconf'
												)
											: __('Enter your new password', 'simplyconf')}
								</Paragraph>
							</div>

							{formType === 'login' && (
								<Form
									form={loginForm}
									layout='vertical'
									onFinish={handleLogin}
									autoComplete='off'
									size='large'
								>
									<Form.Item
										name='username'
										initialValue=''
										rules={[
											{
												required: true,
												message: __(
													'Please enter your username or email',
													'simplyconf'
												),
											},
										]}
									>
										<Input
											prefix={<UserOutlined />}
											placeholder={__('Username or Email', 'simplyconf')}
											autoFocus
										/>
									</Form.Item>
									<Form.Item
										name='password'
										initialValue=''
										rules={[
											{
												required: true,
												message: __('Please enter your password', 'simplyconf'),
											},
										]}
									>
										<Input.Password
											prefix={<LockOutlined />}
											value=''
											placeholder={__('Password', 'simplyconf')}
										/>
									</Form.Item>
									{hasError && (
										<div style={{ marginBottom: '16px' }}>
											<Text type='danger' style={{ display: 'block' }}>
												{errorMessage}
											</Text>
										</div>
									)}

									{/* Progress Indicator */}
									{progress.isActive && (
										<div style={{ marginBottom: '24px' }}>
											<ProgressIndicator
												currentStep={progress.currentStep}
												steps={loginSteps}
												message={progress.message}
												percentage={progress.percentage}
												showPercentage={false}
												size='small'
											/>
										</div>
									)}

									<Form.Item>
										<Button
											type='primary'
											htmlType='submit'
											loading={isLoading}
											block
											size='large'
											style={{ height: '48px', fontSize: '16px' }}
										>
											{__('Sign In', 'simplyconf')}
										</Button>
									</Form.Item>

									<div style={{ textAlign: 'center' }}>
										<Space direction='vertical' size='small'>
											{isRegistrationEnabled && (
												<Text type='secondary'>
													{__("Don't have an account?", 'simplyconf')}{' '}
													<Button
														type='link'
														onClick={() => navigate('/register')}
														style={{
															padding: 0,
															height: 'auto',
															fontWeight: 600,
														}}
													>
														{__('Create one', 'simplyconf')}
													</Button>
												</Text>
											)}
											<Button
												type='link'
												onClick={() => switchFormType('forgot')}
												style={{ padding: 0, fontSize: '14px' }}
											>
												{__('Forgot your password?', 'simplyconf')}
											</Button>
										</Space>
									</div>
								</Form>
							)}
							{formType === 'forgot' && (
								<Form
									form={forgotForm}
									layout='vertical'
									onFinish={handleForgot}
									autoComplete='off'
									size='large'
								>
									<Form.Item
										name='email'
										rules={[
											{
												required: true,
												message: __('Please enter your email', 'simplyconf'),
											},
											{
												type: 'email',
												message: __('Please enter a valid email', 'simplyconf'),
											},
										]}
									>
										<Input
											prefix={<MailOutlined style={{ color: '#bfbfbf' }} />}
											placeholder={__('Email address', 'simplyconf')}
										/>
									</Form.Item>
									{hasError && (
										<div style={{ marginBottom: '16px' }}>
											<Text type='danger' style={{ display: 'block' }}>
												{errorMessage}
											</Text>
										</div>
									)}
									<Form.Item>
										<Button
											type='primary'
											htmlType='submit'
											loading={isLoading}
											block
											size='large'
											style={{ height: '48px', fontSize: '16px' }}
										>
											{__('Send Reset Email', 'simplyconf')}
										</Button>
									</Form.Item>

									<div style={{ textAlign: 'center' }}>
										<Button
											type='link'
											onClick={() => switchFormType('login')}
											style={{ padding: 0 }}
										>
											{__('← Back to Login', 'simplyconf')}
										</Button>
									</div>
								</Form>
							)}
							{formType === 'reset' && (
								<Form
									form={resetForm}
									layout='vertical'
									onFinish={handleReset}
									autoComplete='off'
									size='large'
								>
									<Form.Item
										name='password'
										rules={[
											{
												required: true,
												message: __(
													'Please enter your new password',
													'simplyconf'
												),
											},
											{
												min: 6,
												message: __(
													'Password must be at least 6 characters',
													'simplyconf'
												),
											},
										]}
									>
										<Input.Password
											prefix={<LockOutlined />}
											placeholder={__('New password', 'simplyconf')}
										/>
									</Form.Item>
									{hasError && (
										<div style={{ marginBottom: '16px' }}>
											<Text type='danger' style={{ display: 'block' }}>
												{errorMessage}
											</Text>
										</div>
									)}
									<Form.Item>
										<Button
											type='primary'
											htmlType='submit'
											loading={isLoading}
											block
											size='large'
											style={{ height: '48px', fontSize: '16px' }}
										>
											{__('Reset Password', 'simplyconf')}
										</Button>
									</Form.Item>

									<div style={{ textAlign: 'center' }}>
										<Button
											type='link'
											onClick={() => switchFormType('login')}
											style={{ padding: 0 }}
										>
											{__('← Back to Login', 'simplyconf')}
										</Button>
									</div>
								</Form>
							)}
							{successMessage && (
								<div style={{ marginTop: '16px', textAlign: 'center' }}>
									<Text type='success'>{successMessage}</Text>
								</div>
							)}
						</Card>
					)}
				</Col>
			</Row>
		</div>
	);
};

Login.propTypes = {
	onLogin: PropTypes.func,
	followLoginRedirect: PropTypes.bool,
};

export default Login;
