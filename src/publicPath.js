// Must be the first import in index.js: it sets where webpack loads lazy
// chunks from before any chunk is requested. PHP passes the real dist/ URL
// (simplyconf_add_chunk_path) because the automatic guess comes from this
// script's own URL, which is wrong on hosts that concatenate scripts, such as
// WordPress.com's /_static/. Without the value, the automatic guess stays.
if (window.simplyconf?.chunkUrl) {
	// biome-ignore lint/correctness/noUndeclaredVariables: webpack runtime global
	__webpack_public_path__ = window.simplyconf.chunkUrl;
}
