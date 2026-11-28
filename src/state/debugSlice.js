import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import DebugService from '@services/debug';

const errorText = (error) =>
	error.response?.data?.message || error.message || 'Request failed';

export const fetchDebugStatus = createAsyncThunk(
	'debug/status',
	async (_, { rejectWithValue }) => {
		try {
			return await DebugService.getStatus();
		} catch (error) {
			return rejectWithValue(errorText(error));
		}
	}
);

export const setDebugMode = createAsyncThunk(
	'debug/setEnabled',
	async (enabled, { rejectWithValue }) => {
		try {
			return await DebugService.setEnabled(enabled);
		} catch (error) {
			return rejectWithValue(errorText(error));
		}
	}
);

export const clearDebugLog = createAsyncThunk(
	'debug/clear',
	async (_, { rejectWithValue }) => {
		try {
			return await DebugService.clearLog();
		} catch (error) {
			return rejectWithValue(errorText(error));
		}
	}
);

export const fetchDebugReport = createAsyncThunk(
	'debug/report',
	async (_, { getState, rejectWithValue }) => {
		try {
			return await DebugService.getReport({
				includeEvent: getState().debug.includeEvent,
			});
		} catch (error) {
			return rejectWithValue(errorText(error));
		}
	}
);

const initialState = {
	enabled: false,
	until: null,
	count: 0,
	report: '',
	filename: 'simplyconf-debug.txt',
	// The Current event section is long; support asks for it when needed.
	includeEvent: false,
	isLoading: false,
	reportLoading: false,
	errorMessage: '',
};

const applyStatus = (state, action) => {
	state.enabled = Boolean(action.payload?.enabled);
	state.until = action.payload?.until || null;
	state.count = Number(action.payload?.count) || 0;
	state.isLoading = false;
	state.errorMessage = '';
};

const debugSlice = createSlice({
	name: 'debug',
	initialState,
	reducers: {
		setIncludeEvent: (state, action) => {
			state.includeEvent = Boolean(action.payload);
		},
	},
	extraReducers: (builder) => {
		for (const thunk of [fetchDebugStatus, setDebugMode, clearDebugLog]) {
			builder
				.addCase(thunk.pending, (state) => {
					state.isLoading = true;
				})
				.addCase(thunk.fulfilled, applyStatus)
				.addCase(thunk.rejected, (state, action) => {
					state.isLoading = false;
					state.errorMessage = action.payload || '';
				});
		}
		builder
			.addCase(fetchDebugReport.pending, (state) => {
				state.reportLoading = true;
			})
			.addCase(fetchDebugReport.fulfilled, (state, action) => {
				state.report = action.payload?.report || '';
				state.filename = action.payload?.filename || state.filename;
				state.reportLoading = false;
				state.errorMessage = '';
			})
			.addCase(fetchDebugReport.rejected, (state, action) => {
				state.reportLoading = false;
				state.errorMessage = action.payload || '';
			});
	},
});

export const { setIncludeEvent } = debugSlice.actions;

export default debugSlice.reducer;
