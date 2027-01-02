(() => {
    const root = document.documentElement;
    let preference = 'system';

    try {
        const saved = localStorage.getItem('gasflow-theme');
        if (saved === 'light' || saved === 'dark') {
            preference = saved;
        }
    } catch {
        // Use the system preference if storage is unavailable.
    }

    root.dataset.themePreference = preference;
    root.classList.toggle(
        'dark',
        preference === 'dark' ||
            (preference === 'system' &&
                matchMedia('(prefers-color-scheme: dark)').matches),
    );
})();
