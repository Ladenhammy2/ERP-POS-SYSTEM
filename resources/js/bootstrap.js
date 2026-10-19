import axios from 'axios';
import { installCsrfRecovery, syncCsrfMeta } from './lib/csrfRecovery';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

window.axios.defaults.withCredentials = true;

// CSRF rides the XSRF-TOKEN cookie (sent automatically by axios on
// same-origin requests) — never a pinned header; see csrfRecovery.js.
installCsrfRecovery(window.axios);

window.refreshCsrfToken = syncCsrfMeta;
