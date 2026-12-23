const originalFetch = globalThis.fetch;
globalThis.fetch = (input, options) => {
    const url = new URL(input instanceof Request ? input.url : input);
    if (url.origin === 'https://api.telegram.org') {
        return originalFetch(process.env.YASB_TEST_BOT_ORIGIN + url.pathname, options);
    }
    return originalFetch(input, options);
};
