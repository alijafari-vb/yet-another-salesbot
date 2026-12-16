document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-copy-reference]');
    if (!button) return;

    const container = button.closest('.record-copy');
    const reference = container.querySelector('[data-reference-text]');
    const status = container.querySelector('[role="status"]');
    status.textContent = '';
    try {
        await navigator.clipboard.writeText(reference.textContent);
        status.textContent = 'کپی شد';
    } catch (error) {
        const range = document.createRange();
        range.selectNodeContents(reference);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        status.textContent = 'کد انتخاب شد';
    }
});
