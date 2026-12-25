const defaultRoles = ['primary', 'seller'];

export function stagingTesterPolicy(raw, allowedRoles = defaultRoles) {
    if (!Array.isArray(allowedRoles) || allowedRoles.length === 0
        || allowedRoles.some(role => typeof role !== 'string' || !/^[a-z][a-z0-9-]{0,63}$/.test(role))) {
        throw new Error('Invalid staging recipient roles');
    }
    const roles = new Set(allowedRoles);
    const ids = JSON.parse(raw);
    if (!Array.isArray(ids) || ids.length === 0 || ids.length > 100
        || ids.some(id => !Number.isSafeInteger(id) || id <= 0)
        || new Set(ids).size !== ids.length) {
        throw new Error('Invalid staging recipient policy');
    }
    const allowed = new Set(ids);
    return (channel, chatId) => roles.has(channel) && allowed.has(chatId);
}

export function stagingRecipientPolicy(allowTester, send) {
    return async (channel, chatId, ...args) => {
        if (!allowTester(channel, chatId)) return false;
        return send(channel, chatId, ...args);
    };
}
