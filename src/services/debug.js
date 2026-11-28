// Debug mode and the debug report (SimplyConf > Settings > Support).
import axios from '@utils/axios';

const DebugService = {
	/** { enabled, until, count } */
	getStatus: async () => {
		const response = await axios.get('/debug');
		return response.data;
	},

	setEnabled: async (enabled) => {
		const response = await axios.post('/debug', { enabled });
		return response.data;
	},

	clearLog: async () => {
		const response = await axios.delete('/debug/log');
		return response.data;
	},

	/** { report, filename } */
	getReport: async ({ includeEvent = false } = {}) => {
		const response = await axios.get('/debug/report', {
			params: includeEvent ? { include_event: 1 } : {},
		});
		return response.data;
	},
};

export default DebugService;
