/**
 * Programmatic SPA navigation — pushes the nav key onto history and
 * dispatches `popstate`, which Dashboard's popstate listener uses to
 * switch activeKey from the URL segment. Lets any page deep-link into
 * another page (e.g. Products → Print Labels) without prop threading.
 */
export function navigateTo(key) {
    window.history.pushState(null, '', key);
    window.dispatchEvent(new PopStateEvent('popstate'));
}
