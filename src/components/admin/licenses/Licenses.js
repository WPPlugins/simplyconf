import {
	CheckCircleOutlined,
	CloseCircleOutlined,
	ReloadOutlined,
	SafetyCertificateOutlined,
	WarningOutlined,
} from '@ant-design/icons';
import AddonService from '@services/addons';
import LicenseService from '@services/licenses';
import { fetchEnabledFeatures } from '@state/featureSlice';
import { showError, showSuccess, showWarning } from '@utils/feedback';
import { __ } from '@wordpress/i18n';
import {
	Alert,
	Button,
	Card,
	Col,
	Descriptions,
	Divider,
	Form,
	Input,
	Row,
	Space,
	Spin,
	Tag,
	Typography,
} from 'antd';
import { useEffect, useState } from 'react';
import { useDispatch } from 'react-redux';

const { Title, Text, Paragraph } = Typography;

const Licenses = () => {
	const dispatch = useDispatch();
	const [licenses, setLicenses] = useState({});
	const [loading, setLoading] = useState({});
	const [initialLoading, setInitialLoading] = useState(true);
	const [connecting, setConnecting] = useState(false);
	const [entitlements, setEntitlements] = useState(null);
	const [installing, setInstalling] = useState({});
	const isSaas = window.simplyconf?.isSaas === 'true';

	useEffect(() => {
		if (!isSaas) {
			fetchAllLicenses();
		} else {
			setInitialLoading(false);
		}
	}, [isSaas]);

	const fetchAllLicenses = async () => {
		setInitialLoading(true);
		try {
			const response = await LicenseService.getAllStatus();
			setLicenses(response.licenses);
		} catch (_error) {
			showError(__('Failed to load license information', 'simplyconf'));
		} finally {
			setInitialLoading(false);
		}
	};

	const refetchFeatures = async () => {
		// Dispatch Redux action to fetch and update features
		dispatch(fetchEnabledFeatures());
	};

	// Freemius-style: paste one license key, resolve everything the customer
	// owns, and install/activate/license each add-on in place.
	const handleConnect = async (values) => {
		setConnecting(true);
		try {
			const response = await AddonService.connect(values.master_key);
			if (response.success) {
				setEntitlements(response.addons);
				if (response.count > 0) {
					showSuccess(response.message);
				} else {
					showWarning(
						__('No add-ons were found on that license.', 'simplyconf')
					);
				}
			} else {
				showError(response.message);
			}
		} catch (error) {
			showError(
				error.response?.data?.message ||
					__('Could not verify that license key.', 'simplyconf')
			);
		} finally {
			setConnecting(false);
		}
	};

	const handleInstall = async (slug) => {
		setInstalling((prev) => ({ ...prev, [slug]: true }));
		try {
			const response = await AddonService.install(slug);
			if (response.success) {
				// Installed, but the store may not have confirmed the license yet
				// (e.g. a transient timeout). Be honest so the customer can retry
				// activation rather than assuming everything is done.
				if (response.licensed === false) {
					showWarning(
						__(
							'Add-on installed, but its license didn’t activate. Enter its key below to finish.',
							'simplyconf'
						)
					);
				} else {
					showSuccess(response.message);
				}
				setEntitlements((prev) =>
					prev
						? prev.map((a) => (a.slug === slug ? { ...a, installed: true } : a))
						: prev
				);
				await fetchAllLicenses();
				await refetchFeatures();
			} else {
				showError(response.message);
			}
		} catch (error) {
			showError(
				error.response?.data?.message ||
					__('Installation failed. Please try again.', 'simplyconf')
			);
		} finally {
			setInstalling((prev) => ({ ...prev, [slug]: false }));
		}
	};

	const handleInstallAll = async () => {
		const pending = (entitlements || []).filter(
			(a) => a.installable && !a.installed
		);
		for (const addon of pending) {
			// Sequential: each install writes to the filesystem and activates a
			// plugin; running them in parallel risks upgrader/FS contention.
			await handleInstall(addon.slug);
		}
	};

	const handleActivate = async (addon, values) => {
		setLoading({ ...loading, [addon]: true });

		try {
			const response = await LicenseService.activate(addon, values.license_key);

			if (response.success) {
				showSuccess(response.message);
				fetchAllLicenses();
				// Refetch enabled features to update UI
				await refetchFeatures();
			} else {
				showError(response.message);
			}
		} catch (error) {
			showError(
				error.response?.data?.message || __('Activation failed', 'simplyconf')
			);
		} finally {
			setLoading({ ...loading, [addon]: false });
		}
	};

	const handleDeactivate = async (addon) => {
		setLoading({ ...loading, [addon]: true });

		try {
			const response = await LicenseService.deactivate(addon);

			if (response.success) {
				showSuccess(response.message);
				fetchAllLicenses();
				// Refetch enabled features to update UI
				await refetchFeatures();
			} else {
				showError(response.message);
			}
		} catch (_error) {
			showError(__('Deactivation failed', 'simplyconf'));
		} finally {
			setLoading({ ...loading, [addon]: false });
		}
	};

	const handleValidate = async (addon) => {
		setLoading({ ...loading, [`${addon}_validate`]: true });

		try {
			const response = await LicenseService.validate(addon);

			if (response.valid) {
				showSuccess(__('License validated successfully', 'simplyconf'));
			} else {
				showWarning(
					response.message || __('License validation failed', 'simplyconf')
				);
			}

			fetchAllLicenses();
		} catch (_error) {
			showError(__('Validation failed', 'simplyconf'));
		} finally {
			setLoading({ ...loading, [`${addon}_validate`]: false });
		}
	};

	const getStatusTag = (status) => {
		const statusMap = {
			valid: {
				color: 'success',
				icon: <CheckCircleOutlined />,
				text: __('Active', 'simplyconf'),
			},
			active: {
				color: 'success',
				icon: <CheckCircleOutlined />,
				text: __('Active', 'simplyconf'),
			},
			expired: {
				color: 'error',
				icon: <CloseCircleOutlined />,
				text: __('Expired', 'simplyconf'),
			},
			suspended: {
				color: 'error',
				icon: <CloseCircleOutlined />,
				text: __('Suspended', 'simplyconf'),
			},
			invalid: {
				color: 'error',
				icon: <CloseCircleOutlined />,
				text: __('Invalid', 'simplyconf'),
			},
			deactivated: {
				color: 'default',
				icon: <WarningOutlined />,
				text: __('Deactivated', 'simplyconf'),
			},
			inactive: {
				color: 'default',
				icon: <WarningOutlined />,
				text: __('No License', 'simplyconf'),
			},
		};

		const config = statusMap[status] || statusMap.inactive;

		return (
			<Tag color={config.color} icon={config.icon}>
				{config.text}
			</Tag>
		);
	};

	const renderAddonLicense = (addon, title) => {
		const license = licenses[addon];

		if (!license) return null;

		// Add-on plugin isn't installed yet — there is no license field to show
		// until it is. Give a clear download + install path instead of a blank
		// space, so the customer is never stuck with "nowhere to enter keys".
		if (license.installed === false) {
			return (
				<Card
					title={
						<Space>
							<SafetyCertificateOutlined />
							{title}
						</Space>
					}
					extra={<Tag>{__('Not installed', 'simplyconf')}</Tag>}
					style={{ height: '100%' }}
					styles={{ body: { display: 'flex', flexDirection: 'column' } }}
				>
					{license.description && (
						<Paragraph type='secondary'>{license.description}</Paragraph>
					)}

					<Paragraph style={{ marginBottom: 8 }}>
						<Text strong>{__('To activate this add-on:', 'simplyconf')}</Text>
					</Paragraph>
					<ol style={{ margin: '0 0 16px 0', paddingLeft: 20 }}>
						<li>
							{__('Download the add-on from your account.', 'simplyconf')}
						</li>
						<li>
							{__(
								'Install and activate it under Plugins → Add New → Upload Plugin.',
								'simplyconf'
							)}
						</li>
						<li>
							{__(
								'Return here — a license key field will appear for it.',
								'simplyconf'
							)}
						</li>
					</ol>

					<Space style={{ marginTop: 'auto' }}>
						<Button
							type='primary'
							href={license.download_url || 'https://simplyconf.com/account'}
							target='_blank'
							rel='noopener noreferrer'
						>
							{__('Download add-on', 'simplyconf')}
						</Button>
						{license.buy_url && (
							<Button
								type='link'
								href={license.buy_url}
								target='_blank'
								rel='noopener noreferrer'
							>
								{__("Don't own it yet?", 'simplyconf')}
							</Button>
						)}
					</Space>
				</Card>
			);
		}

		return (
			<Card
				title={
					<Space>
						<SafetyCertificateOutlined />
						{title}
					</Space>
				}
				style={{ height: '100%' }}
				styles={{ body: { display: 'flex', flexDirection: 'column' } }}
			>
				{license.has_license ? (
					<>
						<Descriptions column={1} bordered size='small'>
							<Descriptions.Item label={__('Status', 'simplyconf')}>
								{getStatusTag(license.status)}
							</Descriptions.Item>
							<Descriptions.Item label={__('License Key', 'simplyconf')}>
								<Text code>{license.license_key}</Text>
							</Descriptions.Item>
							{license.expires && (
								<Descriptions.Item label={__('Expires', 'simplyconf')}>
									{new Date(license.expires).toLocaleDateString()}
								</Descriptions.Item>
							)}
							<Descriptions.Item label={__('Activations', 'simplyconf')}>
								{license.activations} / {license.max_activations}
							</Descriptions.Item>
							{license.activated_at && (
								<Descriptions.Item label={__('Activated', 'simplyconf')}>
									{new Date(license.activated_at).toLocaleString()}
								</Descriptions.Item>
							)}
							{license.last_checked && (
								<Descriptions.Item label={__('Last Checked', 'simplyconf')}>
									{new Date(license.last_checked).toLocaleString()}
								</Descriptions.Item>
							)}
						</Descriptions>

						<Space style={{ marginTop: 16 }}>
							<Button
								danger
								onClick={() => handleDeactivate(addon)}
								loading={loading[addon]}
							>
								{__('Deactivate License', 'simplyconf')}
							</Button>
							<Button
								icon={<ReloadOutlined />}
								onClick={() => handleValidate(addon)}
								loading={loading[`${addon}_validate`]}
							>
								{__('Validate Now', 'simplyconf')}
							</Button>
						</Space>

						{license.status === 'expired' && (
							<Alert
								message={__('License Expired', 'simplyconf')}
								description={
									<span>
										{__('Your license has expired. Please', 'simplyconf')}{' '}
										<a
											href={`https://simplyconf.com/account/renew?license=${license.license_key}`}
											target='_blank'
											rel='noopener noreferrer'
										>
											{__('renew your license', 'simplyconf')}
										</a>{' '}
										{__(
											'to continue receiving updates and support.',
											'simplyconf'
										)}
									</span>
								}
								type='warning'
								showIcon
								style={{ marginTop: 16 }}
							/>
						)}
					</>
				) : (
					<>
						<Paragraph type='secondary'>
							{__(
								'Activate your license key to receive updates, support, and access to premium features.',
								'simplyconf'
							)}
						</Paragraph>

						<Form onFinish={(values) => handleActivate(addon, values)}>
							<Form.Item
								name='license_key'
								label={__('License Key', 'simplyconf')}
								rules={[
									{
										required: true,
										message: __('Please enter your license key', 'simplyconf'),
									},
									{
										pattern: /^[a-f0-9]{32}$/i,
										message: __(
											'Invalid license key format. Please enter a valid 32-character license key.',
											'simplyconf'
										),
									},
								]}
							>
								<Input
									placeholder={__(
										'Enter your license key from simplyconf.com',
										'simplyconf'
									)}
								/>
							</Form.Item>

							<Form.Item>
								<Button
									type='primary'
									htmlType='submit'
									loading={loading[addon]}
								>
									{__('Activate License', 'simplyconf')}
								</Button>
							</Form.Item>
						</Form>

						<Alert
							message={__("Don't have a license?", 'simplyconf')}
							description={
								<span>
									{__('Purchase a license for this add-on at', 'simplyconf')}{' '}
									<a
										href='https://simplyconf.com/pricing'
										target='_blank'
										rel='noopener noreferrer'
									>
										simplyconf.com/pricing
									</a>
								</span>
							}
							type='info'
							showIcon
						/>
					</>
				)}
			</Card>
		);
	};

	if (initialLoading) {
		return (
			<div style={{ padding: 24, textAlign: 'center' }}>
				<Spin size='large' />
			</div>
		);
	}

	if (isSaas) {
		return (
			<div style={{ padding: 24, maxWidth: 1600 }}>
				<Title level={2}>{__('License Management', 'simplyconf')}</Title>
				<Card>
					<Alert
						message={__('SaaS Mode Active', 'simplyconf')}
						description={__(
							'License management is not available in SaaS mode. All premium features are automatically included with your subscription.',
							'simplyconf'
						)}
						type='info'
						showIcon
						icon={<SafetyCertificateOutlined />}
					/>
				</Card>
			</div>
		);
	}

	return (
		<div style={{ padding: 24, maxWidth: 1600 }}>
			<Title level={2}>{__('Add-Ons & Licenses', 'simplyconf')}</Title>
			<Paragraph>
				{__(
					'Download and install your purchased add-ons, then activate each license key below. Each add-on is a separate plugin and needs its own key for updates and support.',
					'simplyconf'
				)}
			</Paragraph>

			<Divider />

			<Card
				style={{ marginBottom: 24 }}
				title={
					<Space>
						<SafetyCertificateOutlined />
						{__('Install your add-ons automatically', 'simplyconf')}
					</Space>
				}
			>
				<Paragraph type='secondary'>
					{__(
						'Enter any of your SimplyConf license keys and we’ll find every add-on your purchase includes, then download and install them for you — no manual uploads.',
						'simplyconf'
					)}
				</Paragraph>

				<Form layout='inline' onFinish={handleConnect}>
					<Form.Item
						name='master_key'
						style={{ flex: 1, minWidth: 260 }}
						rules={[
							{
								required: true,
								message: __('Please enter your license key', 'simplyconf'),
							},
						]}
					>
						<Input
							placeholder={__(
								'Enter your license key from simplyconf.com',
								'simplyconf'
							)}
						/>
					</Form.Item>
					<Form.Item>
						<Button type='primary' htmlType='submit' loading={connecting}>
							{__('Find my add-ons', 'simplyconf')}
						</Button>
					</Form.Item>
				</Form>

				{entitlements && entitlements.length > 0 && (
					<div style={{ marginTop: 16 }}>
						<Space
							style={{
								width: '100%',
								justifyContent: 'space-between',
								marginBottom: 8,
							}}
						>
							<Text strong>{__('Add-ons on your license', 'simplyconf')}</Text>
							<Button
								type='primary'
								onClick={handleInstallAll}
								disabled={entitlements.every(
									(a) => a.installed || !a.installable
								)}
								loading={Object.values(installing).some(Boolean)}
							>
								{__('Install all', 'simplyconf')}
							</Button>
						</Space>
						{entitlements.map((addon) => (
							<Row
								key={addon.slug}
								align='middle'
								justify='space-between'
								style={{
									padding: '8px 0',
									borderTop: '1px solid #f0f0f0',
								}}
							>
								<Col>
									<Space>
										<Text>{addon.name}</Text>
										{addon.version && (
											<Text type='secondary'>v{addon.version}</Text>
										)}
									</Space>
								</Col>
								<Col>
									{addon.installed ? (
										<Tag color='success' icon={<CheckCircleOutlined />}>
											{__('Installed', 'simplyconf')}
										</Tag>
									) : (
										<Button
											size='small'
											type='primary'
											ghost
											onClick={() => handleInstall(addon.slug)}
											loading={installing[addon.slug]}
											disabled={!addon.installable}
										>
											{__('Install', 'simplyconf')}
										</Button>
									)}
								</Col>
							</Row>
						))}
					</div>
				)}
			</Card>

			<Row gutter={[24, 24]}>
				{['reviews', 'emails', 'payments', 'schedules', 'exports']
					.filter((slug) => licenses[slug]) // Guard against a missing catalog entry
					.map((addonSlug) => {
						// Localized add-on card titles (product names, but shown in the
						// admin UI so they follow the site language like everything else).
						const addonTitles = {
							reviews: __('Reviews Add-On', 'simplyconf'),
							emails: __('Emails Add-On', 'simplyconf'),
							payments: __('Payments Add-On', 'simplyconf'),
							schedules: __('Schedules Add-On', 'simplyconf'),
							exports: __('Exports Add-On', 'simplyconf'),
						};
						const addonTitle =
							addonTitles[addonSlug] ||
							licenses[addonSlug]?.addon ||
							`${addonSlug.charAt(0).toUpperCase() + addonSlug.slice(1)} Add-On`;

						return (
							<Col xs={24} lg={12} key={addonSlug}>
								{renderAddonLicense(addonSlug, addonTitle)}
							</Col>
						);
					})}
			</Row>

			<Card style={{ marginTop: 24, background: '#f5f5f5' }}>
				<Title level={4}>{__('License Information', 'simplyconf')}</Title>
				<Paragraph>
					<ul>
						<li>
							{__(
								'Licenses are validated automatically every 24 hours',
								'simplyconf'
							)}
						</li>
						<li>
							{__(
								'You can deactivate and transfer licenses between sites',
								'simplyconf'
							)}
						</li>
						<li>
							{__('Contact support for license-related issues', 'simplyconf')}
						</li>
					</ul>
				</Paragraph>
			</Card>
		</div>
	);
};

export default Licenses;
