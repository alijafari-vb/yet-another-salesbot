const roles = new Set(['primary', 'seller']);

export function stagingRecipientPolicy(raw, send) {
    const ids = JSON.parse(raw);
    if (!Array.isArray(ids) || ids.length === 0 || ids.length > 100
        || ids.some(id => !Number.isSafeInteger(id) || id <= 0)
        || new Set(ids).size !== ids.length) {
        throw new Error('Invalid staging recipient policy');
    }
    const allowed = new Set(ids);
    return async (channel, chatId, ...args) => {
        if (!roles.has(channel) || !allowed.has(chatId)) return false;
        return send(channel, chatId, ...args);
    };
}
