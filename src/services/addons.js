// Add-on installer service — powers the "connect your license and install your
// add-ons" flow on the Licenses page and in the per-feature upgrade prompts.
import axios from '@utils/axios';

const AddonService = {
	/**
	 * Connect a license key and resolve which add-ons the customer owns.
	 * Returns { success, count, addons, message }.
	 */
	connect: async (licenseKey) => {
		const response = await axios.post('/addons/connect', {
			license_key: licenseKey,
		});
		return response.data;
	},

	/**
	 * Install, activate, and license a single entitled add-on by slug.
	 * Returns { success, slug, licensed, message }.
	 */
	install: async (slug) => {
		const response = await axios.post('/addons/install', { slug });
		return response.data;
	},
};

export default AddonService;
