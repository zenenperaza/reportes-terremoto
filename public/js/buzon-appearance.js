document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-buzon-appearance]').forEach(scope => {
        const form = scope.querySelector('form[data-buzon-entry], form[data-public-buzon-form]');
        if (!form) return;
        const radios = Array.from(form.querySelectorAll('input[name="age_group"]'));
        const banner = scope.querySelector('[data-buzon-child-banner]');
        const sync = () => {
            const child = radios.some(radio => radio.checked && radio.value === 'nna');
            scope.classList.toggle('buzon-nna', child);
            if (banner) banner.hidden = !child;
        };
        radios.forEach(radio => radio.addEventListener('change', sync));
        form.addEventListener('reset', () => setTimeout(sync, 0));
        window.addEventListener('pageshow', sync);
        sync();
    });
});
