import {
	BugOutlined,
	CopyOutlined,
	DeleteOutlined,
	DownloadOutlined,
	QuestionCircleOutlined,
	ReloadOutlined,
} from '@ant-design/icons';
import {
	clearDebugLog,
	fetchDebugReport,
	fetchDebugStatus,
	setDebugMode,
	setIncludeEvent,
} from '@state/debugSlice';
import { showError, showSuccess } from '@utils/feedback';
import { __ } from '@wordpress/i18n';
import {
	Alert,
	Button,
	Card,
	Input,
	Space,
	Switch,
	Tag,
	Tooltip,
	Typography,
} from 'antd';
import { useEffect, useRef } from 'react';
import { useDispatch, useSelector } from 'react-redux';
import { sprintf } from 'sprintf-js';

const { Paragraph, Text } = Typography;

/**
 * SimplyConf > Settings > Support: debug mode and the debug report a site
 * administrator copies into a support ticket. Nothing is sent from here.
 */
const Support = () => {
	const dispatch = useDispatch();
	const {
		enabled,
		until,
		count,
		report,
		filename,
		isLoading,
		reportLoading,
		includeEvent,
	} = useSelector((state) => state.debug);

	useEffect(() => {
		dispatch(fetchDebugStatus());
		dispatch(fetchDebugReport());
	}, [dispatch]);

	const refreshReport = () => dispatch(fetchDebugReport());

	const toggle = async (checked) => {
		const result = await dispatch(setDebugMode(checked));
		if (setDebugMode.rejected.match(result)) {
			showError(__('Could not change debug mode.', 'simplyconf'));
			return;
		}
		showSuccess(
			checked
				? __('Debug mode is on', 'simplyconf')
				: __('Debug mode is off', 'simplyconf')
		);
		refreshReport();
	};

	const toggleEventDetails = (checked) => {
		dispatch(setIncludeEvent(checked));
		refreshReport();
	};

	const clear = async () => {
		const result = await dispatch(clearDebugLog());
		if (clearDebugLog.fulfilled.match(result)) {
			showSuccess(__('Debug log cleared', 'simplyconf'));
			refreshReport();
		}
	};

	const reportBox = useRef(null);

	// The Clipboard API only exists on https (and localhost). Many sites,
	// LocalWP included, are plain http, so fall back to the older
	// select-and-copy command, which still works there.
	const copyText = async (text) => {
		if (window.isSecureContext && navigator.clipboard?.writeText) {
			try {
				await navigator.clipboard.writeText(text);
				return true;
			} catch (_error) {
				// Refused (browser setting): try the fallback below.
			}
		}
		const area = document.createElement('textarea');
		area.value = text;
		area.setAttribute('readonly', '');
		area.style.position = 'fixed';
		area.style.top = '-1000px';
		document.body.appendChild(area);
		area.select();
		let copied = false;
		try {
			copied = document.execCommand('copy');
		} catch (_error) {
			copied = false;
		}
		area.remove();
		return copied;
	};

	const copy = async () => {
		if (await copyText(report)) {
			showSuccess(
				__('Debug report copied', 'simplyconf'),
				__('Paste it into your reply to SimplyConf support.', 'simplyconf')
			);
			return;
		}
		// Select the whole report so one keyboard shortcut copies it.
		const box = reportBox.current?.resizableTextArea?.textArea;
		if (box) {
			box.focus();
			box.select();
		}
		showError(
			__('Could not copy automatically', 'simplyconf'),
			__(
				'The report is selected below. Press Ctrl+C (Cmd+C on a Mac) to copy it.',
				'simplyconf'
			)
		);
	};

	const download = () => {
		const blob = new Blob([report], { type: 'text/plain' });
		const url = URL.createObjectURL(blob);
		const link = document.createElement('a');
		link.href = url;
		link.download = filename;
		document.body.appendChild(link);
		link.click();
		link.remove();
		URL.revokeObjectURL(url);
	};

	const untilText = until ? new Date(until).toLocaleString() : '';

	return (
		<Space direction='vertical' size='large' style={{ width: '100%' }}>
			<Card
				title={
					<Space>
						<BugOutlined />
						{__('Debug mode', 'simplyconf')}
					</Space>
				}
				extra={
					enabled ? (
						<Tag color='orange'>{__('On', 'simplyconf')}</Tag>
					) : (
						<Tag>{__('Off', 'simplyconf')}</Tag>
					)
				}
			>
				<Paragraph>
					{__(
						'Turn this on when SimplyConf support asks you to, or when something is not working. Then repeat what went wrong, for example try to log in again. SimplyConf records what fails so support can see it in the debug report.',
						'simplyconf'
					)}
				</Paragraph>
				<Paragraph type='secondary'>
					{__(
						'It turns itself off after 7 days. The record stays on your site and never includes passwords, keys or payment details.',
						'simplyconf'
					)}
				</Paragraph>
				<Space size='large' wrap>
					<Space>
						<Switch
							checked={enabled}
							loading={isLoading}
							onChange={toggle}
							data-testid='debug-mode-switch'
						/>
						<Text>{__('Debug mode', 'simplyconf')}</Text>
					</Space>
					{enabled && untilText && (
						<Text type='secondary' data-testid='debug-mode-until'>
							{sprintf(
								/* translators: %s: date and time debug mode turns off */
								__('On until %s', 'simplyconf'),
								untilText
							)}
						</Text>
					)}
					<Text type='secondary' data-testid='debug-log-count'>
						{sprintf(
							/* translators: %d: number of recorded entries */
							__('%d entries recorded', 'simplyconf'),
							count
						)}
					</Text>
					<Button
						icon={<DeleteOutlined />}
						onClick={clear}
						disabled={!count}
						data-testid='debug-clear-log'
					>
						{__('Clear log', 'simplyconf')}
					</Button>
				</Space>
			</Card>

			<Card
				title={__('Debug report', 'simplyconf')}
				extra={
					<Button
						icon={<ReloadOutlined />}
						onClick={refreshReport}
						loading={reportLoading}
						data-testid='debug-refresh-report'
					>
						{__('Refresh', 'simplyconf')}
					</Button>
				}
			>
				<Alert
					type='info'
					showIcon
					style={{ marginBottom: 16 }}
					message={__(
						'Copy this report and paste it into your reply to SimplyConf support, or download it and attach the file.',
						'simplyconf'
					)}
					description={__(
						'It lists your versions, plugins and theme, and anything debug mode recorded. Passwords, keys and payment details are left out, and email addresses are shortened.',
						'simplyconf'
					)}
				/>
				<Space style={{ marginBottom: 16 }} align='center' wrap>
					<Button
						type='primary'
						icon={<CopyOutlined />}
						onClick={copy}
						disabled={!report}
						data-testid='debug-copy-report'
					>
						{__('Copy debug report', 'simplyconf')}
					</Button>
					<Button
						icon={<DownloadOutlined />}
						onClick={download}
						disabled={!report}
						data-testid='debug-download-report'
					>
						{__('Download', 'simplyconf')}
					</Button>
					<Tooltip
						title={__(
							"Adds your current event's dates, contents and settings. Turn this on only if SimplyConf support asks for it.",
							'simplyconf'
						)}
					>
						<Space size='small' style={{ marginLeft: 8 }}>
							<Switch
								size='small'
								checked={includeEvent}
								onChange={toggleEventDetails}
								disabled={reportLoading}
								data-testid='debug-include-event'
							/>
							<Text>{__('Include event details', 'simplyconf')}</Text>
							<QuestionCircleOutlined style={{ color: 'rgba(0,0,0,0.45)' }} />
						</Space>
					</Tooltip>
				</Space>
				<Input.TextArea
					ref={reportBox}
					value={report}
					readOnly
					autoSize={{ minRows: 10, maxRows: 24 }}
					style={{ fontFamily: 'monospace', fontSize: 12 }}
					data-testid='debug-report-text'
				/>
			</Card>
		</Space>
	);
};

export default Support;
